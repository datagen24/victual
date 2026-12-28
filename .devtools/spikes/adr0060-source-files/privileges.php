<?php

// ADR-0060 acceptance prerequisite 2: which privileges the owner role needs for each operation
// the pass performs on a SECURITY DEFINER function, on this server's PostgreSQL version.
// Runs as victual_migrate. Every probe is one transaction that is rolled back, so nothing is
// committed. The owner under test is <prefix>catalog_owner, which holds no standing grant.
//
//   SPIKE_DB=... MIGRATE_PASSWORD=... php privileges.php
//
// A probe first takes away everything the owner holds on schema public, then grants the
// configuration under test: nothing, USAGE, CREATE, or USAGE and CREATE. victual_migrate is
// the schema's owner, so it can grant and revoke both. Then it runs one operation and prints
// "ok" or the SQLSTATE and message.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$db = spike_migrate();
$roles = spike_roles();
$owner = spike_quote_ident($roles['catalog_owner']);
$other = spike_quote_ident($roles['household_owner']);
$intruder = spike_quote_ident($roles['intruder']);
$version = $db->query('SHOW server_version')->fetchColumn();
printf("server %s; victual_migrate rolinherit=%s; owner %s\n", $version,
	tf($db->query("SELECT rolinherit FROM pg_roles WHERE rolname = 'victual_migrate'")->fetchColumn()), $roles['catalog_owner']);
foreach ($db->query(<<<SQL
	SELECT r.rolname AS role, m.admin_option, row_to_json(m)::jsonb ->> 'inherit_option' AS inherit_option, row_to_json(m)::jsonb ->> 'set_option' AS set_option
	FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.roleid
	WHERE m.member = 'victual_migrate'::regrole AND r.rolname IN ('{$roles['catalog_owner']}', '{$roles['household_owner']}')
	SQL) as $m)
{
	printf("membership: victual_migrate in %s: admin=%s inherit=%s set=%s\n", $m['role'], tf($m['admin_option']), $m['inherit_option'] ?? 'n/a (PostgreSQL 15)', $m['set_option'] ?? 'n/a (PostgreSQL 15)');
}

const CREATE_SQL = <<<'SQL'
CREATE FUNCTION public.spike_probe(p INTEGER) RETURNS NUMERIC
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp
AS $$ SELECT coalesce(sum(s.amount), 0)::numeric FROM public.stock AS s WHERE s.product_id = p $$
SQL;
const REPLACE_SQL = <<<'SQL'
CREATE OR REPLACE FUNCTION public.spike_probe(p INTEGER) RETURNS NUMERIC
LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, pg_temp
AS $$ SELECT coalesce(sum(s.amount), 0)::numeric FROM public.stock AS s WHERE s.product_id = p AND s.amount > 0 $$
SQL;

/** The function exists, owned by the owner, with the file's ACL. Built before the probe's own grants. */
$prepare = [
	"GRANT CREATE ON SCHEMA public TO $owner",
	CREATE_SQL,
	'REVOKE ALL ON FUNCTION public.spike_probe(INTEGER) FROM PUBLIC',
	'GRANT EXECUTE ON FUNCTION public.spike_probe(INTEGER) TO victual_app',
	"ALTER FUNCTION public.spike_probe(INTEGER) OWNER TO $owner",
];

$operations = [
	'create as the owner (SET LOCAL ROLE)' => ['pre' => [], 'op' => ["SET LOCAL ROLE $owner", CREATE_SQL], 'cfb' => true],
	'create as victual_migrate, then ALTER ... OWNER TO the owner (ADR-0063 decision 5)' => ['pre' => [], 'op' => [CREATE_SQL,
		'REVOKE ALL ON FUNCTION public.spike_probe(INTEGER) FROM PUBLIC', "ALTER FUNCTION public.spike_probe(INTEGER) OWNER TO $owner"], 'cfb' => true],
	'replace as the owner (SET LOCAL ROLE)' => ['pre' => $prepare, 'op' => ["SET LOCAL ROLE $owner", REPLACE_SQL], 'cfb' => true],
	'replace as victual_migrate, without SET ROLE' => ['pre' => $prepare, 'op' => [REPLACE_SQL], 'cfb' => false],
	'REVOKE and GRANT as the owner' => ['pre' => $prepare, 'op' => ["SET LOCAL ROLE $owner", 'REVOKE ALL ON FUNCTION public.spike_probe(INTEGER) FROM PUBLIC',
		'GRANT EXECUTE ON FUNCTION public.spike_probe(INTEGER) TO victual_app'], 'cfb' => false],
	'REVOKE as victual_migrate, without SET ROLE' => ['pre' => $prepare, 'op' => ['REVOKE ALL ON FUNCTION public.spike_probe(INTEGER) FROM victual_app'], 'cfb' => false],
	'drop as the owner (SET LOCAL ROLE)' => ['pre' => $prepare, 'op' => ["SET LOCAL ROLE $owner", 'DROP FUNCTION public.spike_probe(INTEGER)'], 'cfb' => false],
	'drop as victual_migrate, without SET ROLE' => ['pre' => $prepare, 'op' => ['DROP FUNCTION public.spike_probe(INTEGER)'], 'cfb' => false],
	'ALTER OWNER from the owner to another owner role, as the owner' => ['pre' => array_merge($prepare, ["GRANT CREATE ON SCHEMA public TO $other"]),
		'op' => ["SET LOCAL ROLE $owner", "ALTER FUNCTION public.spike_probe(INTEGER) OWNER TO $other"], 'cfb' => false],
	'ALTER OWNER from the owner to another owner role, as victual_migrate' => ['pre' => array_merge($prepare, ["GRANT CREATE ON SCHEMA public TO $other"]),
		'op' => ["ALTER FUNCTION public.spike_probe(INTEGER) OWNER TO $other"], 'cfb' => false],
	'SET ROLE to a role victual_migrate is not a member of' => ['pre' => [], 'op' => ["SET LOCAL ROLE $intruder"], 'cfb' => false],
];

$configs = [
	'nothing' => [],
	'USAGE' => ["GRANT USAGE ON SCHEMA public TO $owner"],
	'CREATE' => ["GRANT CREATE ON SCHEMA public TO $owner"],
	'USAGE, CREATE' => ["GRANT USAGE, CREATE ON SCHEMA public TO $owner"],
];

$results = [];
foreach ($operations as $label => $o)
{
	foreach ($o['cfb'] ? ['on', 'off'] : ['off'] as $cfb)
	{
		foreach ($configs as $config => $grants)
		{
			$db->beginTransaction();
			$db->exec("SET LOCAL check_function_bodies = $cfb");
			$db->exec("REVOKE ALL ON SCHEMA public FROM $owner");
			foreach ($o['pre'] as $sql)
			{
				$db->exec($sql);
			}
			$db->exec("REVOKE ALL ON SCHEMA public FROM $owner");
			foreach ($grants as $sql)
			{
				$db->exec($sql);
			}
			try
			{
				foreach ($o['op'] as $sql)
				{
					$db->exec($sql);
				}
				$result = 'ok';
			}
			catch (PDOException $e)
			{
				$result = spike_sqlstate($e) . ' ' . spike_message($e);
			}
			$db->rollBack();
			$results[$label][$cfb][$config] = $result;
			printf("%-82s | cfb=%-3s | owner holds %-13s | %s\n", $label, $cfb, $config, $result);
		}
	}
}

echo "\nsummary: the schema privileges each operation needed, on PostgreSQL $version\n";
foreach ($results as $label => $byCfb)
{
	foreach ($byCfb as $cfb => $byConfig)
	{
		$ok = array_keys(array_filter($byConfig, fn($r) => $r === 'ok'));
		$need = $ok === [] ? 'refused in every configuration' : ('succeeds with: ' . implode(' | ', $ok));
		printf("  %-82s cfb=%-3s %s\n", $label, $cfb, $need);
	}
}

function tf($v): string
{
	return $v === null ? 'n/a' : ($v === true || $v === 't' || $v === 1 || $v === '1' ? 'true' : 'false');
}
