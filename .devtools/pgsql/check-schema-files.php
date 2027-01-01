<?php

// Checks the files under db/pgsql/schema/ (ADR-0060 decision 8).
//
//   php check-schema-files.php                    the files alone; needs no database
//   php check-schema-files.php --base=<revision>  also: a file deleted since <revision> has a tombstone
//   php check-schema-files.php --database=<name>  also: every @depends header matches what
//                                                 PostgreSQL recorded, in a migrated database
//
// The migration runner applies a file by its name, in an order it takes from the headers, and
// records it as the object it is named after. Each rule here keeps one of those three true:
// a file defines the one object it is named after, no name has two definitions, and a header names
// everything a view reads. The rest are the ones a SECURITY DEFINER function has to meet
// (ADR-0059 decision 3c), because a mistake there hands out the owner's privileges.

$root = getenv('VICTUAL_ROOT') ?: dirname(__DIR__, 2);
require_once $root . '/packages/autoload.php';
require_once __DIR__ . '/managed-names.php';

use Victual\Services\Database\Schema\ManagedObject;
use Victual\Services\Database\Schema\ManagedSchema;
use Victual\Services\Database\Schema\RoleNames;
use Victual\Services\Database\Schema\SqlText;

/** The schemas a SECURITY DEFINER function may search. Nobody but the migrating role creates in them. */
const TRUSTED_SCHEMAS = ['pg_catalog', 'public', 'victual_auth'];

/** ADR-0060 and ADR-0072 both allow one trigger definition and its own optional comment. */
function TriggerProblems(ManagedObject $object, string $first, array $statements): array
{
	$problems = [];
	if ($object->IsConstraintTrigger())
	{
		$definition = '/^CREATE\s+CONSTRAINT\s+TRIGGER\s+(' . MANAGED_IDENTIFIER . ')'
			. '\s+AFTER\s+INSERT\s+ON\s+(' . MANAGED_NAME . ')'
			. '\s+DEFERRABLE\s+INITIALLY\s+IMMEDIATE\s+FOR\s+EACH\s+ROW'
			. '(?:\s+WHEN\s*\(.+\))?\s+EXECUTE\s+(?:FUNCTION|PROCEDURE)\s+' . MANAGED_NAME . '\s*\(.*\)$/is';
		$expected = 'must define an AFTER INSERT constraint trigger with DEFERRABLE INITIALLY IMMEDIATE FOR EACH ROW';
	}
	else
	{
		$definition = '/^CREATE\s+OR\s+REPLACE\s+TRIGGER\s+(' . MANAGED_IDENTIFIER . ')\s.*?\sON\s+(' . MANAGED_NAME . ')/is';
		$expected = 'does not start with "CREATE OR REPLACE TRIGGER" or a supported "CREATE CONSTRAINT TRIGGER"';
	}

	if (preg_match($definition, $first, $match) !== 1)
	{
		$problems[] = $expected;
	}
	else
	{
		$defined = ManagedName($match[2]) . '/' . ManagedName($match[1]);
		if ($defined !== $object->Name)
		{
			$problems[] = 'defines "' . $defined . '" and is named for "' . $object->Name . '"';
		}
	}

	if (isset($statements[1]))
	{
		$comment = '/^COMMENT\s+ON\s+TRIGGER\s+(' . MANAGED_IDENTIFIER . ')\s+ON\s+(' . MANAGED_NAME . ")\\s+IS\\s+(?:''|NULL)$/i";
		if (count($statements) !== 2 || preg_match($comment, trim(SqlText::Skeleton($statements[1])), $match) !== 1
			|| ManagedName($match[2]) . '/' . ManagedName($match[1]) !== $object->Name)
		{
			$problems[] = 'may contain only its definition and one matching COMMENT ON TRIGGER';
		}
	}

	return $problems;
}

/** @return string[] */
function ProblemsWithFile(ManagedObject $object): array
{
	$statements = SqlText::Statements($object->Text);

	if ($statements === [])
	{
		return ['holds no statement'];
	}

	$problems = RoleProblems($object->Text);

	if ($object->Kind === ManagedObject::RECONCILER)
	{
		if ($object->Depends === [])
		{
			$problems[] = 'has no "-- @depends:" header, so nothing would ever make it run again';
		}

		return $problems;
	}

	$first = trim(SqlText::Skeleton($statements[0]));
	if ($object->Kind === ManagedObject::TRIGGER)
	{
		array_push($problems, ...TriggerProblems($object, $first, $statements));
	}
	else
	{
		$definition = $object->Kind === ManagedObject::FUNCTION
			? '/^CREATE\s+OR\s+REPLACE\s+FUNCTION\s+(' . MANAGED_NAME . ')\s*\(/i'
			: '/^CREATE\s+OR\s+REPLACE\s+VIEW\s+(' . MANAGED_NAME . ')/i';
		$defined = preg_match($definition, $first, $match) === 1 ? ManagedName($match[1]) : null;

		if ($defined === null)
		{
			$problems[] = 'does not start with "CREATE OR REPLACE ' . strtoupper($object->Kind) . '"';
		}
		elseif ($defined !== $object->Name)
		{
			$problems[] = 'defines "' . $defined . '" and is named for "' . $object->Name . '"';
		}

		foreach (array_slice($statements, 1) as $statement)
		{
			$skeleton = trim(SqlText::Skeleton($statement));

			if (preg_match('/^(?:GRANT|REVOKE|COMMENT\s+ON)\b/i', $skeleton) !== 1)
			{
				$problems[] = 'holds a second statement that is not a GRANT, a REVOKE or a COMMENT: ' . substr(preg_replace('/\s+/', ' ', $skeleton), 0, 60);
			}
			elseif (preg_match('/^GRANT\b.*\bTO\b.*\bPUBLIC\b/is', $skeleton) === 1)
			{
				$problems[] = 'grants to PUBLIC, which is every role on the server';
			}
		}
	}

	$definer = preg_match('/\bSECURITY\s+DEFINER\b/i', $first) === 1;

	if ($definer !== $object->IsSecurityDefiner())
	{
		$problems[] = $definer
			? 'is SECURITY DEFINER and has no "-- @owner: {{role:<area>_owner}}" header'
			: 'has an "-- @owner:" header and is not SECURITY DEFINER';
	}

	if ($object->IsSecurityDefiner() && !in_array($object->OwnerPurpose, RoleNames::OWNER_PURPOSES, true))
	{
		$problems[] = 'names "' . $object->OwnerPurpose . '" as its owner, which is not one of the owner roles: ' . implode(', ', RoleNames::OWNER_PURPOSES);
	}

	if ($definer)
	{
		$path = preg_match('/\bSET\s+search_path\s*(?:=|\bTO\b)\s*((?:"?[\w$]+"?\s*,\s*)*"?[\w$]+"?)/i', $first, $match) === 1
			? array_map(fn ($name) => strtolower(trim($name, " \t\n\r\"")), explode(',', $match[1]))
			: [];

		if ($path === [] || array_pop($path) !== 'pg_temp' || array_diff($path, TRUSTED_SCHEMAS) !== [])
		{
			$problems[] = 'is SECURITY DEFINER and does not set a search_path of trusted schemas (' . implode(', ', TRUSTED_SCHEMAS) . ') with pg_temp last';
		}
	}

	return $problems;
}

/** Role names are configuration, so a file spells none of them. @return string[] */
function RoleProblems(string $text): array
{
	$problems = [];
	preg_match_all('/\{\{(.*?)\}\}/', $text, $placeholders);

	foreach (array_unique($placeholders[1]) as $placeholder)
	{
		if (preg_match('/^role:(' . implode('|', [...RoleNames::LOGIN_PURPOSES, ...RoleNames::OWNER_PURPOSES]) . ')$/', $placeholder) !== 1)
		{
			$problems[] = 'has the placeholder {{' . $placeholder . '}}, which names no role';
		}
	}

	$known = implode('|', [...RoleNames::LOGIN_PURPOSES, ...RoleNames::OWNER_PURPOSES]);

	if (preg_match('/\b' . RoleNames::DEFAULT_PREFIX . '(?:' . $known . ')\b/', SqlText::WithoutComments($text), $match) === 1)
	{
		$problems[] = 'spells the role name "' . $match[0] . '"; write {{role:' . substr($match[0], strlen(RoleNames::DEFAULT_PREFIX)) . '}}';
	}

	foreach (SqlText::Statements($text) as $statement)
	{
		$skeleton = trim(SqlText::Skeleton($statement));

		if (preg_match('/^GRANT\b.*\bTO\s+(.+?)(?:\s+WITH\s+.*|\s+GRANTED\s+BY\s+.*)?$/is', $skeleton, $match) === 1
			|| preg_match('/^REVOKE\b.*\bFROM\s+(.+?)(?:\s+(?:CASCADE|RESTRICT))?$/is', $skeleton, $match) === 1)
		{
			foreach (array_map('trim', explode(',', $match[1])) as $role)
			{
				if (preg_match('/^(?:\{\{role:[a-z_]+\}\}|PUBLIC)$/i', $role) !== 1)
				{
					$problems[] = 'names the role "' . $role . '" in a ' . strtoupper(strtok($skeleton, " \t\n")) . '; write a {{role:...}} placeholder';
				}
			}
		}
	}

	return $problems;
}

/** Files in the tree that no directory of the layout reads, which would silently never be applied. @return string[] */
function StrayFiles(string $path, ManagedSchema $schema): array
{
	$read = array_map(fn ($object) => realpath($object->Path), $schema->Objects());
	$stray = [];

	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file)
	{
		if (!in_array($file->getRealPath(), $read, true) && !in_array($file->getBasename(), ['removed.list', 'README.md'], true))
		{
			$stray[] = substr($file->getPathname(), strlen($path) + 1);
		}
	}

	return $stray;
}

/** @return string[] */
function DeletedWithoutTombstone(string $root, string $base, ManagedSchema $schema): array
{
	exec('git -C ' . escapeshellarg($root) . ' ls-tree -r --name-only ' . escapeshellarg($base) . ' -- db/pgsql/schema', $files, $status);

	if ($status !== 0)
	{
		fwrite(STDERR, "The revision $base could not be read.\n");
		exit(2);
	}

	$kinds = ['functions' => 'function', 'views' => 'view', 'triggers' => 'trigger', 'reconcilers' => 'reconciler'];
	$problems = [];

	foreach ($files as $file)
	{
		if (preg_match('~^db/pgsql/schema/(functions|views|triggers|reconcilers)/(.+)\.sql$~', $file, $match) !== 1)
		{
			continue;
		}

		$key = $kinds[$match[1]] . ':' . $match[2];

		if ($schema->Get($key) === null && !isset($schema->Tombstones()[$key]))
		{
			$problems[] = $file . ' is gone since ' . $base . ' and db/pgsql/schema/removed.list has no line for ' . $key
				. '. The migration runner refuses to run without one, so that a lost file never drops an object.';
		}
	}

	return $problems;
}

/**
 * Compares each view's header with what its rewrite rule depends on. A missing name breaks the
 * order on a fresh install; a name that is not used orders nothing and misleads the reader.
 *
 * @return string[]
 */
function DependencyProblems(string $database, ManagedSchema $schema): array
{
	$pdo = new PDO('pgsql:host=' . (getenv('PGHOST') ?: '127.0.0.1') . ';port=' . (getenv('PGPORT') ?: '5432') . ';dbname=' . $database, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null);
	$recorded = [];

	foreach ($pdo->query(<<<'SQL'
		SELECT DISTINCT v.relname, coalesce(c.relname, p.proname)
		FROM pg_rewrite r
			JOIN pg_class v ON v.oid = r.ev_class AND v.relkind = 'v' AND v.relnamespace = 'public'::regnamespace
			JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid
			LEFT JOIN pg_class c ON d.refclassid = 'pg_class'::regclass AND c.oid = d.refobjid AND c.relkind = 'v' AND c.oid <> v.oid
			LEFT JOIN pg_proc p ON d.refclassid = 'pg_proc'::regclass AND p.oid = d.refobjid AND p.pronamespace = 'public'::regnamespace
		WHERE coalesce(c.relname, p.proname) IS NOT NULL
		SQL)->fetchAll(PDO::FETCH_NUM) as [$view, $name])
	{
		$recorded[$view][] = $name;
	}

	$problems = [];

	foreach ($schema->Objects(ManagedObject::VIEW) as $object)
	{
		$uses = $recorded[$object->Name] ?? [];

		foreach (array_diff($uses, $object->Depends) as $name)
		{
			$problems[] = 'views/' . $object->Name . '.sql uses ' . $name . ' and its "@depends" header does not name it';
		}

		foreach (array_diff($object->Depends, $uses) as $name)
		{
			$problems[] = 'views/' . $object->Name . '.sql names ' . $name . ' in its "@depends" header and does not use it';
		}
	}

	return $problems;
}

$options = getopt('', ['base:', 'database:']);
$path = $root . '/db/pgsql/schema';

try
{
	$schema = new ManagedSchema($path);
}
catch (Exception $ex)
{
	echo '  ' . $ex->getMessage() . "\n\nMANAGED SCHEMA FILES: 1 problem\n";
	exit(1);
}

$problems = [];
$constraints = [];

foreach ($schema->Objects() as $object)
{
	foreach (ProblemsWithFile($object) as $problem)
	{
		$problems[] = substr($object->Path, strlen($path) + 1) . ' ' . $problem;
	}

	if ($object->Kind === ManagedObject::TRIGGER && $object->IsConstraintTrigger())
	{
		[$table, $trigger] = explode('/', $object->Name);
		$namespace = str_contains($table, '.') ? explode('.', $table, 2)[0] : 'public';

		if (isset($constraints[$namespace][$trigger]))
		{
			$problems[] = 'Duplicate constraint trigger name in ' . $namespace . ': '
				. $constraints[$namespace][$trigger] . ' and ' . $object->Name;
		}

		$constraints[$namespace][$trigger] = $object->Name;
	}

	foreach ($object->Depends as $name)
	{
		if ($schema->Get('view:' . $name) === null && $schema->Get('function:' . $name) === null && $schema->Get('reconciler:' . $name) === null)
		{
			$problems[] = substr($object->Path, strlen($path) + 1) . ' names ' . $name . ' in its "@depends" header, which has no file';
		}
	}
}

foreach (StrayFiles($path, $schema) as $file)
{
	$problems[] = $file . ' is not where the runner looks: functions/<name>.sql, views/<name>.sql, triggers/<table>/<name>.sql or reconcilers/<name>.sql';
}

if (isset($options['base']))
{
	array_push($problems, ...DeletedWithoutTombstone($root, $options['base'], $schema));
}

if (isset($options['database']))
{
	array_push($problems, ...DependencyProblems($options['database'], $schema));
}

echo 'Checked ' . count($schema->Objects()) . ' managed schema file(s)' . (isset($options['base']) ? ', deletions since ' . $options['base'] : '')
	. (isset($options['database']) ? ', dependencies in ' . $options['database'] : '') . ".\n";

if ($problems === [])
{
	echo "MANAGED SCHEMA FILES OK\n";
	exit(0);
}

foreach ($problems as $problem)
{
	echo '  ' . $problem . "\n";
}

echo "\nMANAGED SCHEMA FILES: " . count($problems) . " problem(s)\n";
exit(1);
