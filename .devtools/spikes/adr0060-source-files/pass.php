<?php

// ADR-0060 acceptance prerequisite 2: a throwaway prototype of the pass, for function files
// only, and the committed-state check. Runs as victual_migrate. Not issue 1157's runner: it
// exists to show the mechanics on PostgreSQL 15 and 16.
//
//   php pass.php --dir=fixtures/v1 [--observe]      apply the files in <dir>/functions
//   php pass.php --check=<function>[,<function>]    check the committed state
//
// For each file, in one transaction under a transaction-scoped advisory lock:
//
// 1. Substitute role placeholders (decision 6) and hash the text (decision 3).
// 2. Read the object's catalog hash: pg_get_functiondef() plus owner plus sorted ACL.
// 3. Apply when the object is missing, the source hash differs from spike_schema_objects, or
//    the catalog hash differs from the recorded one. The last is drift: a row goes to
//    spike_schema_drift with both hashes and what was reverted.
// 4. Apply:
//    - Owner drift. An owner cannot be moved from one owner role to another with ALTER ...
//      OWNER TO (privileges.php shows why). victual_migrate owns schema public, and the
//      schema's owner can drop any object in it, so the pass drops the function and the
//      file recreates it under its owner.
//    - ACL. CREATE OR REPLACE keeps an existing ACL, so replaying the file's GRANTs would
//      leave an out-of-band grant in place. The pass first revokes everything from every
//      grantee in the current ACL other than the owner, PUBLIC included.
//    - GRANT CREATE ON SCHEMA public to the owner role, as victual_migrate (the schema's
//      owner), SET LOCAL ROLE to the owner, run the file, RESET ROLE, REVOKE CREATE. The
//      owner never holds CREATE outside this transaction.
//    - A CREATE OR REPLACE that fails with SQLSTATE 42P13 (a changed result type) is rolled
//      back to a savepoint, and the function is dropped and recreated (decision 2's drop
//      path, for a function).
// 5. Record the source and catalog hashes. COMMIT.
//
// --observe opens two more connections, victual_app and victual_migrate, and at each pause
// point inside the transaction reports what they see: whether victual_app can call the
// function, and what the committed catalog says about the owner's CREATE and PUBLIC's EXECUTE.

declare(strict_types=1);

require __DIR__ . '/lib.php';

$options = getopt('', ['dir:', 'observe', 'check:', 'label:']);
$label = $options['label'] ?? '';

if (isset($options['check']))
{
	$db = spike_migrate();
	$ok = true;
	foreach (explode(',', $options['check']) as $name)
	{
		$ok = check_committed($db, $name, $label) && $ok;
	}
	exit($ok ? 0 : 1);
}

$dir = rtrim($options['dir'] ?? '', '/');
if ($dir === '' || !is_dir("$dir/functions"))
{
	fwrite(STDERR, "usage: php pass.php --dir=<dir with functions/> [--observe]\n");
	exit(2);
}

$db = spike_migrate();
$observe = isset($options['observe']) ? ['app' => spike_app(), 'migrate' => spike_migrate()] : null;
$status = 0;

foreach (glob("$dir/functions/*.sql") as $file)
{
	$name = basename($file, '.sql');
	unset($GLOBALS['pending_drift']);
	try
	{
		apply_function($db, $name, (string)file_get_contents($file), $observe);
	}
	catch (Throwable $e)
	{
		if ($db->inTransaction())
		{
			$db->rollBack();
		}
		printf("%s: REFUSED, the pass's transaction rolled back: SQLSTATE %s, %s\n", $name, spike_sqlstate($e), spike_message($e));
		if (isset($GLOBALS['pending_drift']))
		{
			// The refusal rolled back the pass, drift row included, so the drift is recorded in
			// a transaction of its own: a refused pass must still surface what it found.
			$st = $db->prepare("INSERT INTO spike_schema_drift (kind, name, recorded_catalog_sha256, found_catalog_sha256, reverted) VALUES ('function', ?, ?, ?, ?)");
			$st->execute(array_merge($GLOBALS['pending_drift'], ['not reverted: ' . spike_message($e)]));
			printf("%s: drift recorded in spike_schema_drift in its own transaction, as not reverted\n", $name);
		}
		$status = 1;
	}
}
exit($status);

function apply_function(PDO $db, string $name, string $raw, ?array $observe): void
{
	$text = spike_substitute($raw);
	if (!preg_match('/^-- @owner: "([^"]+)"$/m', $text, $m))
	{
		throw new RuntimeException("$name: no -- @owner: header");
	}
	$owner = $m[1];
	if (preg_match('/\bSECURITY\s+DEFINER\b/i', $text) && !preg_match('/\bSET\s+search_path\s*(=|TO)\s*[^;\n]*\bpg_temp\s*$/mi', $text))
	{
		throw new RuntimeException("$name: SECURITY DEFINER without SET search_path ending in pg_temp");
	}
	$source = hash('sha256', SPIKE_FORMAT_VERSION . "\n" . $text);
	$statements = spike_split($text);

	$t0 = spike_now();
	$db->beginTransaction();
	$db->exec('SELECT pg_advisory_xact_lock(' . SPIKE_LOCK_KEY . ')');
	$db->exec('SET LOCAL check_function_bodies = off');

	$state = spike_function_state($db, $name);
	$st = $db->prepare("SELECT source_sha256, catalog_sha256 FROM spike_schema_objects WHERE kind = 'function' AND name = ?");
	$st->execute([$name]);
	$recorded = $st->fetch() ?: null;

	$reasons = [];
	if ($state === null)
	{
		$reasons[] = 'missing from the catalog';
	}
	if ($recorded === null || $recorded['source_sha256'] !== $source)
	{
		$reasons[] = 'source hash ' . ($recorded === null ? 'not recorded' : 'changed');
	}
	$drift = $state !== null && $recorded !== null && $recorded['catalog_sha256'] !== $state['hash'];
	if ($drift)
	{
		$reasons[] = 'catalog hash differs from the recorded one (drift)';
	}
	if ($reasons === [])
	{
		$locks = spike_lock_summary($db);
		$db->rollBack();
		printf("%s: unchanged, nothing applied (%d lock entries held: the advisory lock and the transaction's own)\n", $name, $locks['total']);
		return;
	}
	printf("%s: apply: %s\n", $name, implode('; ', $reasons));
	$foundHash = $state['hash'] ?? null;
	if ($drift)
	{
		$GLOBALS['pending_drift'] = [$name, $recorded['catalog_sha256'], $foundHash];
		printf("%s: drift: recorded catalog sha256 %s, found %s, owner now %s\n", $name, $recorded['catalog_sha256'], $state['hash'], $state['owner']);
	}

	$reverted = [];
	if ($state !== null && $state['owner'] !== $owner)
	{
		// ALTER ... OWNER TO cannot move a function from one role to another here: as the
		// current owner it needs SET on the new owner, and as victual_migrate it needs to
		// own the function (privileges.php). The owner of schema public can drop any object
		// in it, whoever owns the object, so victual_migrate drops the function itself and
		// the file recreates it under the right owner.
		$db->exec("DROP FUNCTION public.{$state['signature']}");
		printf("%s: owner %s is not the file's %s: dropped by victual_migrate as owner of schema public, to recreate as %s\n", $name, $state['owner'], $owner, $owner);
		$reverted[] = "owner {$state['owner']} -> $owner (drop and recreate)";
		$state = null;
	}
	if ($state !== null)
	{
		$grantees = spike_function_grantees($db, $name);
		if ($grantees !== [])
		{
			$db->exec('SET LOCAL ROLE ' . spike_quote_ident($owner));
			foreach ($grantees as $g)
			{
				$db->exec("REVOKE ALL ON FUNCTION public.{$state['signature']} FROM " . ($g === 'PUBLIC' ? 'PUBLIC' : spike_quote_ident($g)));
			}
			$db->exec('RESET ROLE');
			printf("%s: ACL reset before replay: revoked from %s\n", $name, implode(', ', $grantees));
			if ($drift)
			{
				$reverted[] = 'ACL reset (revoked from ' . implode(', ', $grantees) . ')';
			}
		}
	}

	$db->exec('GRANT CREATE ON SCHEMA public TO ' . spike_quote_ident($owner));
	observe($observe, $name, $owner, 'CREATE granted to the owner, function not yet replaced', $db);
	$db->exec('SET LOCAL ROLE ' . spike_quote_ident($owner));
	$operation = $state === null ? 'created' : 'replaced';
	foreach ($statements as $i => $sql)
	{
		if ($i === 0)
		{
			$db->exec('SAVEPOINT create_function');
			try
			{
				$db->exec($sql);
				$db->exec('RELEASE SAVEPOINT create_function');
			}
			catch (PDOException $e)
			{
				if (spike_sqlstate($e) !== '42P13' || $state === null)
				{
					throw $e;
				}
				$db->exec('ROLLBACK TO SAVEPOINT create_function');
				printf("%s: CREATE OR REPLACE refused with SQLSTATE 42P13 (%s): dropping and recreating\n", $name, spike_message($e));
				$db->exec("DROP FUNCTION public.{$state['signature']}");
				$db->exec($sql);
				$operation = 'dropped and recreated';
			}
			observe($observe, $name, $owner, "function $operation, before the file's REVOKE and GRANT", $db);
			continue;
		}
		$db->exec($sql);
	}
	$db->exec('RESET ROLE');
	$db->exec('REVOKE CREATE ON SCHEMA public FROM ' . spike_quote_ident($owner));
	observe($observe, $name, $owner, 'file applied, CREATE revoked, not yet committed', $db);

	$after = spike_function_state($db, $name);
	if ($drift)
	{
		$st = $db->prepare('INSERT INTO spike_schema_drift (kind, name, recorded_catalog_sha256, found_catalog_sha256, reverted) VALUES (?, ?, ?, ?, ?)');
		$st->execute(['function', $name, $recorded['catalog_sha256'], $foundHash, implode('; ', array_merge($reverted, ['definition, owner and ACL replayed from the file']))]);
		printf("%s: drift recorded in spike_schema_drift: %s\n", $name, implode('; ', array_merge($reverted, ['definition, owner and ACL replayed from the file'])));
	}
	$st = $db->prepare(<<<'SQL'
		INSERT INTO spike_schema_objects (kind, name, source_sha256, catalog_sha256, applied_at)
		VALUES ('function', ?, ?, ?, clock_timestamp())
		ON CONFLICT (kind, name) DO UPDATE SET source_sha256 = EXCLUDED.source_sha256, catalog_sha256 = EXCLUDED.catalog_sha256, applied_at = EXCLUDED.applied_at
		SQL);
	$st->execute([$name, $source, $after['hash']]);
	$locks = spike_lock_summary($db);
	$db->commit();
	printf("%s: %s as %s and committed in %.1f ms; %d lock entries held at commit; catalog sha256 now %s\n",
		$name, $operation, $owner, 1000 * (spike_now() - $t0), $locks['total'], $after['hash']);
}

/** What other sessions see while the pass's transaction is open. */
function observe(?array $observe, string $name, string $owner, string $point, PDO $db): void
{
	if ($observe === null)
	{
		return;
	}
	$inside = $db->query("SELECT has_schema_privilege(" . $db->quote($owner) . ", 'public', 'CREATE') AS c,
		(SELECT has_function_privilege('public', p.oid, 'EXECUTE') FROM pg_proc p WHERE p.oid = to_regproc('public.$name')) AS e")->fetch();
	try
	{
		$observe['app']->query("SELECT public.$name(1)")->fetchColumn();
		$app = 'can call it';
	}
	catch (PDOException $e)
	{
		$app = 'refused: SQLSTATE ' . spike_sqlstate($e);
	}
	$committed = $observe['migrate']->query("SELECT has_schema_privilege(" . $db->quote($owner) . ", 'public', 'CREATE') AS c,
		(SELECT has_function_privilege('public', p.oid, 'EXECUTE') FROM pg_proc p WHERE p.oid = to_regproc('public.$name')) AS e,
		(SELECT pg_get_userbyid(p.proowner) FROM pg_proc p WHERE p.oid = to_regproc('public.$name')) AS o")->fetch();
	printf("%s:   [%s]\n", $name, $point);
	printf("%s:     inside the transaction: owner CREATE on public=%s, PUBLIC EXECUTE=%s\n", $name, tf($inside['c']), tf($inside['e']));
	printf("%s:     another session, committed catalog: owner CREATE on public=%s, function %s, PUBLIC EXECUTE=%s\n", $name, tf($committed['c']),
		$committed['o'] === null ? 'not visible' : "visible, owned by {$committed['o']}", tf($committed['e']));
	printf("%s:     victual_app calling it: %s\n", $name, $app);
}

function tf($v): string
{
	return $v === null ? 'n/a' : ($v === true || $v === 't' || $v === 1 ? 'true' : 'false');
}

/**
 * The committed state, read by victual_migrate: every owner role lacks CREATE on public,
 * PUBLIC cannot execute the function, victual_app can, the intruder cannot, and the function
 * is SECURITY DEFINER with search_path pg_catalog, pg_temp.
 */
function check_committed(PDO $db, string $name, string $label): bool
{
	$roles = spike_roles();
	$ownerList = implode("', '", array_filter($roles, fn($k) => str_ends_with($k, '_owner'), ARRAY_FILTER_USE_KEY));
	$row = $db->query(<<<SQL
		SELECT p.oid::regprocedure::text AS sig, pg_get_userbyid(p.proowner) AS owner, p.prosecdef AS secdef,
		       array_to_string(p.proconfig, ' ') AS config,
		       has_function_privilege('public', p.oid, 'EXECUTE') AS public_exec,
		       has_function_privilege('victual_app', p.oid, 'EXECUTE') AS app_exec,
		       has_function_privilege('{$roles['intruder']}', p.oid, 'EXECUTE') AS intruder_exec,
		       (SELECT string_agg(format('%s=%s', CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END, a.privilege_type), ', ' ORDER BY 1)
		          FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a) AS acl
		FROM pg_proc p WHERE p.oid = to_regproc('public.$name')
		SQL)->fetch();
	$owners = $db->query(<<<SQL
		SELECT string_agg(rolname, ', ' ORDER BY rolname) FILTER (WHERE has_schema_privilege(rolname, 'public', 'CREATE')) AS with_create,
		       count(*) AS n
		FROM pg_roles WHERE rolname IN ('$ownerList')
		SQL)->fetch();
	$tag = $label === '' ? $name : "$name [$label]";
	if ($row === false)
	{
		printf("%s: committed state: function absent; owner roles with CREATE on public: %s\n", $tag, $owners['with_create'] ?? 'none');
		return $owners['with_create'] === null;
	}
	$safe = !tfb($row['public_exec']) && $owners['with_create'] === null;
	printf("%s: committed state: %s owned by %s, SECURITY DEFINER=%s, %s\n", $tag, $row['sig'], $row['owner'], tf($row['secdef']), $row['config']);
	printf("%s: committed state: ACL %s\n", $tag, $row['acl']);
	printf("%s: committed state: PUBLIC EXECUTE=%s, victual_app EXECUTE=%s, %s EXECUTE=%s; owner roles with CREATE on public (of %d): %s -> %s\n",
		$tag, tf($row['public_exec']), tf($row['app_exec']), $roles['intruder'], tf($row['intruder_exec']), $owners['n'], $owners['with_create'] ?? 'none',
		$safe ? 'SAFE' : 'UNSAFE');
	return $safe;
}

function tfb($v): bool
{
	return $v === true || $v === 't' || $v === 1;
}
