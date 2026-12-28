<?php

// Shared helpers for the ADR-0060 spike. Throwaway code: nothing in the application loads it.
// Plain PDO, so it runs on the PHP 8.3 and 8.4 the spike meets; no composer dependency.

declare(strict_types=1);

const SPIKE_FORMAT_VERSION = 'adr0060-spike-1';
const SPIKE_LOCK_KEY = 60600060;

/** A connection as $user, with errors as exceptions. Host, port and database come from the environment. */
function spike_connect(string $user, string $password): PDO
{
	$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('PGHOST') ?: '127.0.0.1', getenv('PGPORT') ?: '5432', getenv('SPIKE_DB') ?: 'victual_spike');
	$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
	$pdo->exec("SET application_name = 'adr0060-spike'");
	return $pdo;
}

function spike_migrate(): PDO
{
	return spike_connect('victual_migrate', spike_env('MIGRATE_PASSWORD'));
}

function spike_app(): PDO
{
	return spike_connect('victual_app', spike_env('APP_PASSWORD'));
}

function spike_super(): PDO
{
	return spike_connect(spike_env('SUPER_USER'), spike_env('SUPER_PASSWORD'));
}

function spike_env(string $name): string
{
	$value = getenv($name);
	if ($value === false || $value === '')
	{
		fwrite(STDERR, "set $name\n");
		exit(2);
	}
	return $value;
}

function spike_prefix(): string
{
	return getenv('SPIKE_ROLE_PREFIX') ?: 'spike_';
}

/** Placeholder => role name. ADR-0060 decision 6: files name roles by placeholder. */
function spike_roles(): array
{
	$roles = ['app' => 'victual_app', 'migrate' => 'victual_migrate'];
	foreach (['auth_owner', 'access_owner', 'stock_owner', 'household_owner', 'catalog_owner', 'labels_owner', 'events_owner', 'control_owner', 'intruder'] as $suffix)
	{
		$roles[$suffix] = spike_prefix() . $suffix;
	}
	return $roles;
}

function spike_quote_ident(string $name): string
{
	return '"' . str_replace('"', '""', $name) . '"';
}

/** Replaces {{role:x}} with the configured role, quoted as an identifier. */
function spike_substitute(string $text): string
{
	$roles = spike_roles();
	return preg_replace_callback('/\{\{role:([a-z_]+)\}\}/', function ($m) use ($roles)
	{
		if (!isset($roles[$m[1]]))
		{
			throw new RuntimeException("unknown role placeholder {$m[1]}");
		}
		return spike_quote_ident($roles[$m[1]]);
	}, $text);
}

/**
 * Splits SQL into statements at top-level semicolons. Knows '...' strings, "..." identifiers,
 * -- and block comments, and $tag$ dollar quotes. Enough for the files this spike writes and
 * for the catalog's own renderings.
 */
function spike_split(string $sql): array
{
	$out = [];
	$buf = '';
	$len = strlen($sql);
	for ($i = 0; $i < $len; $i++)
	{
		$c = $sql[$i];
		if ($c === '-' && ($sql[$i + 1] ?? '') === '-')
		{
			$end = strpos($sql, "\n", $i);
			$end = $end === false ? $len : $end;
			$buf .= substr($sql, $i, $end - $i);
			$i = $end - 1;
			continue;
		}
		if ($c === '/' && ($sql[$i + 1] ?? '') === '*')
		{
			$end = strpos($sql, '*/', $i + 2);
			$end = $end === false ? $len : $end + 2;
			$buf .= substr($sql, $i, $end - $i);
			$i = $end - 1;
			continue;
		}
		if ($c === "'" || $c === '"')
		{
			$j = $i + 1;
			while ($j < $len)
			{
				if ($sql[$j] === $c)
				{
					if (($sql[$j + 1] ?? '') === $c)
					{
						$j += 2;
						continue;
					}
					break;
				}
				$j++;
			}
			$buf .= substr($sql, $i, $j - $i + 1);
			$i = $j;
			continue;
		}
		if ($c === '$' && preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $m, 0, $i))
		{
			$tag = $m[0];
			$end = strpos($sql, $tag, $i + strlen($tag));
			$end = $end === false ? $len : $end + strlen($tag);
			$buf .= substr($sql, $i, $end - $i);
			$i = $end - 1;
			continue;
		}
		if ($c === ';')
		{
			if (trim(spike_strip_comments($buf)) !== '')
			{
				$out[] = trim($buf);
			}
			$buf = '';
			continue;
		}
		$buf .= $c;
	}
	if (trim(spike_strip_comments($buf)) !== '')
	{
		$out[] = trim($buf);
	}
	return $out;
}

function spike_strip_comments(string $sql): string
{
	return preg_replace('/--[^\n]*/', '', $sql);
}

/** The SQLSTATE of a PDOException, or of the PostgreSQL error inside it. */
function spike_sqlstate(Throwable $e): string
{
	if ($e instanceof PDOException && isset($e->errorInfo[0]) && is_string($e->errorInfo[0]))
	{
		return $e->errorInfo[0];
	}
	return 'none';
}

/** First line of a PostgreSQL error message, without PDO's prefix. */
function spike_message(Throwable $e): string
{
	$msg = $e->getMessage();
	$msg = preg_replace('/^SQLSTATE\[[0-9A-Z]+\]: [^:]+: \d+ /', '', $msg);
	return strtok($msg, "\n");
}

/**
 * ADR-0060 decision 3: the catalog's rendering of a function plus its owner and its ACL in
 * sorted order. A NULL proacl is PostgreSQL's default, which grants EXECUTE to PUBLIC, so it
 * is expanded with acldefault() rather than hashed as empty.
 */
const SPIKE_FUNCTION_HASH_SQL = <<<'SQL'
SELECT encode(sha256(convert_to(
         pg_get_functiondef(p.oid)
         || E'\nowner=' || pg_get_userbyid(p.proowner)
         || E'\nacl=' || coalesce((
              SELECT string_agg(format('%s:%s:%s', CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END,
                                       a.privilege_type, a.is_grantable), ',' ORDER BY 1)
              FROM aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a), ''),
       'UTF8')), 'hex') AS h,
       pg_get_userbyid(p.proowner) AS owner,
       quote_ident(p.proname) || '(' || pg_get_function_identity_arguments(p.oid) || ')' AS signature
FROM pg_proc p
WHERE p.oid = to_regproc(:name)
SQL;

/** ['hash' => ..., 'owner' => ..., 'signature' => ...] for public.<name>, or null. */
function spike_function_state(PDO $db, string $name): ?array
{
	$st = $db->prepare(SPIKE_FUNCTION_HASH_SQL);
	$st->execute(['name' => "public.$name"]);
	$row = $st->fetch();
	return $row === false ? null : ['hash' => $row['h'], 'owner' => $row['owner'], 'signature' => $row['signature']];
}

/** Grantees in a function's current ACL other than its owner; 'PUBLIC' for grantee 0. */
function spike_function_grantees(PDO $db, string $name): array
{
	$st = $db->prepare(<<<'SQL'
		SELECT DISTINCT CASE WHEN a.grantee = 0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END AS g
		FROM pg_proc p, aclexplode(coalesce(p.proacl, acldefault('f', p.proowner))) AS a
		WHERE p.oid = to_regproc('public.' || :name) AND a.grantee <> p.proowner
		ORDER BY 1
		SQL);
	$st->execute(['name' => $name]);
	return $st->fetchAll(PDO::FETCH_COLUMN);
}

/** Lock entries this backend holds, by lock type, mode and fast path. */
function spike_lock_summary(PDO $db): array
{
	$rows = $db->query(<<<'SQL'
		SELECT locktype, mode, fastpath, count(*) AS n
		FROM pg_locks WHERE pid = pg_backend_pid()
		GROUP BY 1, 2, 3 ORDER BY 1, 2, 3
		SQL)->fetchAll();
	$total = 0;
	$shared = 0;
	foreach ($rows as $r)
	{
		$total += (int)$r['n'];
		if ($r['fastpath'] !== true && $r['fastpath'] !== 't' && $r['fastpath'] !== 1)
		{
			$shared += (int)$r['n'];
		}
	}
	return ['rows' => $rows, 'total' => $total, 'shared' => $shared];
}

/**
 * The budget ADR-0060 decision 4 uses, max_locks_per_transaction x max_connections, and the
 * size PostgreSQL actually gives the shared lock table: max_locks_per_transaction x
 * (max_connections + autovacuum_max_workers + 1 + max_worker_processes + max_wal_senders +
 * max_prepared_transactions). Any role can read every one of these with SHOW.
 */
function spike_lock_budget(PDO $db): array
{
	$s = [];
	foreach (['max_locks_per_transaction', 'max_connections', 'autovacuum_max_workers', 'max_worker_processes', 'max_wal_senders', 'max_prepared_transactions'] as $name)
	{
		$s[$name] = (int)$db->query("SHOW $name")->fetchColumn();
	}
	$s['decision4_budget'] = $s['max_locks_per_transaction'] * $s['max_connections'];
	$s['lock_table_slots'] = $s['max_locks_per_transaction'] * ($s['max_connections'] + $s['autovacuum_max_workers'] + 1
		+ $s['max_worker_processes'] + $s['max_wal_senders'] + $s['max_prepared_transactions']);
	return $s;
}

function spike_print_locks(string $label, array $locks, array $budget): void
{
	printf("%s: %d lock entries held at the end of the transaction, %d of them outside the fast path\n", $label, $locks['total'], $locks['shared']);
	foreach ($locks['rows'] as $r)
	{
		printf("    %-14s %-24s fastpath=%-5s %5d\n", $r['locktype'], $r['mode'], var_export($r['fastpath'] === true || $r['fastpath'] === 't', true), $r['n']);
	}
	printf("%s: decision 4 budget max_locks_per_transaction x max_connections = %d x %d = %d; %.1f%% used. Shared lock table %d slots.\n",
		$label, $budget['max_locks_per_transaction'], $budget['max_connections'], $budget['decision4_budget'],
		100 * $locks['total'] / $budget['decision4_budget'], $budget['lock_table_slots']);
}

/**
 * Every view, function and trigger in schema public, as the catalog renders it, in the order
 * ADR-0060 decision 2 applies them: functions by name, views by pg_depend, then triggers.
 * Functions that belong to an extension are left out. Used for the cut-over lock count and
 * for the batched prototype over the rehearsal database.
 */
function spike_extract_tree(PDO $db): array
{
	$functions = $db->query(<<<'SQL'
		SELECT p.proname AS name, p.oid::regprocedure::text AS signature, pg_get_functiondef(p.oid) AS def
		FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace
		WHERE n.nspname = 'public' AND p.prokind IN ('f', 'p') AND p.proname NOT LIKE 'spike\_%'
		  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_proc'::regclass AND d.objid = p.oid AND d.deptype = 'e')
		ORDER BY p.proname
		SQL)->fetchAll();

	$views = [];
	foreach ($db->query(<<<'SQL'
		SELECT c.oid, c.relname AS name, pg_get_viewdef(c.oid) AS def, c.reloptions
		FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
		WHERE n.nspname = 'public' AND c.relkind = 'v'
		SQL) as $r)
	{
		$views[$r['name']] = $r + ['deps' => []];
	}
	foreach ($db->query(spike_view_edges_sql()) as $r)
	{
		$views[$r['dependent']]['deps'][] = $r['dependency'];
	}
	$order = spike_toposort(array_map(fn($v) => $v['deps'], $views));

	$triggers = $db->query(<<<'SQL'
		SELECT c.relname AS tbl, c.relkind, t.tgname AS name, pg_get_triggerdef(t.oid) AS def
		FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid JOIN pg_namespace n ON n.oid = c.relnamespace
		WHERE n.nspname = 'public' AND NOT t.tgisinternal
		ORDER BY c.relname, t.tgname
		SQL)->fetchAll();

	return ['functions' => $functions, 'views' => $views, 'view_order' => $order, 'triggers' => $triggers];
}

/** View-to-view edges from pg_depend through each view's rewrite rule. */
function spike_view_edges_sql(): string
{
	return <<<'SQL'
		SELECT DISTINCT dv.relname AS dependent, rv.relname AS dependency
		FROM pg_rewrite r
		JOIN pg_class dv ON dv.oid = r.ev_class AND dv.relkind = 'v'
		JOIN pg_namespace n ON n.oid = dv.relnamespace AND n.nspname = 'public'
		JOIN pg_depend d ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid AND d.refclassid = 'pg_class'::regclass
		JOIN pg_class rv ON rv.oid = d.refobjid AND rv.relkind = 'v' AND rv.oid <> dv.oid
		SQL;
}

/** Kahn's algorithm over name => [dependency names]; dependencies first, ties by name. */
function spike_toposort(array $deps): array
{
	$order = [];
	$done = [];
	$names = array_keys($deps);
	sort($names);
	while (count($order) < count($names))
	{
		$progress = false;
		foreach ($names as $n)
		{
			if (isset($done[$n]))
			{
				continue;
			}
			$ready = true;
			foreach ($deps[$n] as $d)
			{
				if (isset($deps[$d]) && !isset($done[$d]))
				{
					$ready = false;
					break;
				}
			}
			if ($ready)
			{
				$order[] = $n;
				$done[$n] = true;
				$progress = true;
			}
		}
		if (!$progress)
		{
			throw new RuntimeException('view dependency cycle');
		}
	}
	return $order;
}

/** The managed views that depend, directly or transitively, on any of $tables (decision 5). */
function spike_views_on_tables(PDO $db, array $tables): array
{
	$st = $db->prepare(<<<'SQL'
		WITH RECURSIVE dep(oid) AS (
		  SELECT r.ev_class
		  FROM pg_depend d JOIN pg_rewrite r ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid
		  WHERE d.refclassid = 'pg_class'::regclass AND d.refobjid = ANY (CAST(:tables AS regclass[]))
		  UNION
		  SELECT r.ev_class
		  FROM dep JOIN pg_depend d ON d.refclassid = 'pg_class'::regclass AND d.refobjid = dep.oid
		  JOIN pg_rewrite r ON d.classid = 'pg_rewrite'::regclass AND d.objid = r.oid
		)
		SELECT DISTINCT c.relname FROM dep JOIN pg_class c ON c.oid = dep.oid AND c.relkind = 'v' ORDER BY 1
		SQL);
	$st->execute(['tables' => '{' . implode(',', array_map(fn($t) => "public.$t", $tables)) . '}']);
	return $st->fetchAll(PDO::FETCH_COLUMN);
}

function spike_view_create_sql(array $view): string
{
	$with = '';
	if (!empty($view['reloptions']))
	{
		$opts = is_array($view['reloptions']) ? $view['reloptions'] : str_getcsv(trim((string)$view['reloptions'], '{}'));
		$with = ' WITH (' . implode(', ', $opts) . ')';
	}
	return 'CREATE OR REPLACE VIEW public.' . spike_quote_ident($view['name']) . $with . ' AS ' . rtrim(trim($view['def']), ';');
}

function spike_trigger_create_sql(array $trigger): string
{
	return preg_replace('/^CREATE (CONSTRAINT )?TRIGGER/', 'CREATE OR REPLACE $1TRIGGER', $trigger['def']);
}

function spike_now(): float
{
	return microtime(true);
}
