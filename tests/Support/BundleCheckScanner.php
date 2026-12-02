<?php

namespace Victual\Tests\Support;

/**
 * Finds every place the application names a permission, and reports the ones that name a
 * bundle. Issue 1111, ADR-0057 piece 2; tests/Pgsql/BundleCheckTest.php is the test that uses it.
 *
 * A bundle is a permission with children in permission_hierarchy. ADR-0057 decision 2 makes a
 * check against a bundle a defect once the leaves exist, because a leaf granted alone does not
 * satisfy it. The caller passes the bundle names; this class reads no database.
 *
 * WHAT COUNTS AS NAMING A PERMISSION. Every occurrence, in code, of:
 *
 *   - PHP: a class constant reference `...::PERMISSION_<NAME>` (User::, self::, a fully
 *     qualified \Victual\Controllers\Users\User::), and a string literal whose whole value is a
 *     permission name or `permission-<NAME>`. Found with token_get_all(), so comments and
 *     docblocks do not count.
 *   - Blade templates: the same constant references, `permission-<NAME>` CSS classes, and
 *     quoted permission names. Blade comments (`{{-- --}}`) do not count.
 *   - JavaScript in public/ and TypeScript in mcp/src/: string literals whose whole value is a
 *     permission name or `permission-<NAME>` (userHasPermission("STOCK_CONSUME"), an MCP tool's
 *     `permission: "STOCK_VIEW"`). Comments do not count.
 *
 * Every occurrence is treated as a check, without asking which function receives it. The
 * places that name a permission without checking it are the declarations in User.php, which are
 * not references, and the files in TREE_DEFINITION_FILES, which build the tree.
 * Reading every reference as a check over-reports by design: a map such as
 * GenericEntityApiController's read map, or a permission passed to RolesService::Mutate(),
 * is a check one call away, and a scanner that tried to tell those apart would miss the next
 * new shape. .devtools/issue1111/extract-route-permissions.py, the inventory's extractor,
 * follows routes into controllers and so cannot see services, views, scripts or MCP tools.
 *
 * WHAT AN OCCURRENCE IS NAMED BY. A path relative to the repository root, a symbol and the
 * permission, so that an allow-list entry survives unrelated edits to the file:
 *
 *   - PHP: Class::method for code in a method (a closure belongs to its method),
 *     Class::CONSTANT or Class::$property for a class-level initializer, the function name for
 *     a plain function, and "(file)" for code outside all of these.
 *   - Blade: "(template)". A template has no smaller unit with a stable name.
 *   - JavaScript and TypeScript: the innermost enclosing named function, method or object
 *     (`function canConsume(`, `canConsume = function (`, `export const consumeProductTool = {`),
 *     and "(file)" at the top level.
 *
 * Occurrences with the same path, symbol and permission are counted, so a second check of a
 * listed bundle in a listed method is still a new check.
 */
final class BundleCheckScanner
{
	/**
	 * The directories and files scanned, relative to the repository root, and the extensions
	 * read in each. plan 42 names controllers/, services/, middleware/ and views/; helpers/,
	 * routes.php, the browser scripts and the MCP tools also check permissions, and a check
	 * there ignores a leaf granted alone as surely as one in a controller does.
	 */
	public const ROOTS = [
		'controllers' => ['php'],
		'services' => ['php'],
		'middleware' => ['php'],
		'helpers' => ['php'],
		'routes.php' => ['php'],
		'app.php' => ['php'],
		'views' => ['blade.php'],
		'public/js' => ['js'],
		'public/viewjs' => ['js'],
		'mcp/src' => ['ts'],
	];

	/**
	 * Files that write the permission tree rather than check it. Each names permissions as data:
	 * a parent-child pair to insert, or a gate the import comparison reads.
	 */
	public const TREE_DEFINITION_FILES = [
		// The bootstrap tree for a fresh install, which migrations then extend.
		'services/Database/InitialDataSeeder.php',
		// IMPORT_PERMISSION_GATES: the gates ADR-0057 decision 2's comparison reads after an import.
		'services/Database/DatabaseImporter.php',
	];

	/** @var array<string, true> */
	private array $Permissions;

	/** @var array<string, true> */
	private array $Bundles;

	/**
	 * @param list<string> $permissions Every name in permission_hierarchy
	 * @param list<string> $bundles The names in permission_hierarchy that have children
	 */
	public function __construct(array $permissions, array $bundles)
	{
		$this->Permissions = array_fill_keys($permissions, true);
		$this->Bundles = array_fill_keys($bundles, true);
	}

	/**
	 * Scans ROOTS under $root and returns the bundle occurrences.
	 *
	 * @return array<string, int> "path\tsymbol\tPERMISSION" => count, sorted by key
	 */
	public function ScanRepository(string $root): array
	{
		$found = [];

		foreach (self::ROOTS as $relative => $extensions)
		{
			foreach (self::Files($root, $relative, $extensions) as $path)
			{
				if (in_array($path, self::TREE_DEFINITION_FILES, true))
				{
					continue;
				}

				foreach ($this->ScanFile($root . '/' . $path, $path) as $key => $count)
				{
					$found[$key] = ($found[$key] ?? 0) + $count;
				}
			}
		}

		ksort($found);
		return $found;
	}

	/**
	 * Scans one file and returns its bundle occurrences. The kind is read from $path's
	 * extension after a trailing ".fixture" is removed, so a test fixture need not be a file
	 * the autoloader or a linter would pick up.
	 *
	 * @param string $file The file to read
	 * @param string $path The name occurrences are reported under
	 * @return array<string, int> "path\tsymbol\tPERMISSION" => count
	 */
	public function ScanFile(string $file, string $path): array
	{
		$source = file_get_contents($file);
		$kind = preg_replace('/\.fixture$/', '', $path);

		if (str_ends_with($kind, '.blade.php'))
		{
			$names = self::BladeNames($source);
		}
		elseif (str_ends_with($kind, '.php'))
		{
			$names = self::PhpNames($source);
		}
		else
		{
			$names = self::ScriptNames($source);
		}

		$found = [];
		foreach ($names as [$symbol, $name])
		{
			if (isset($this->Bundles[$name]))
			{
				$key = "$path\t$symbol\t$name";
				$found[$key] = ($found[$key] ?? 0) + 1;
			}
		}

		ksort($found);
		return $found;
	}

	/**
	 * The permission an occurrence names, or null: the token itself for a constant, or a string
	 * literal's whole value: a permission name, permission-<NAME>, or the selector
	 * .permission-<NAME>.
	 */
	private function PermissionIn(string $value): ?string
	{
		$value = preg_replace('/^\.?permission-/', '', $value);
		$name = $value;
		return isset($this->Permissions[$name]) ? $name : null;
	}

	/**
	 * @return list<string> Repository-relative paths of the files under $relative with one of
	 *                      $extensions, sorted
	 */
	private static function Files(string $root, string $relative, array $extensions): array
	{
		$matches = function (string $path) use ($extensions): bool
		{
			foreach ($extensions as $extension)
			{
				// views/ holds only Blade templates; a .php file there is read as one.
				if (str_ends_with($path, '.' . $extension) || ($extension === 'blade.php' && str_ends_with($path, '.php')))
				{
					return true;
				}
			}
			return false;
		};

		$full = $root . '/' . $relative;
		if (is_file($full))
		{
			return $matches($relative) ? [$relative] : [];
		}
		if (!is_dir($full))
		{
			return [];
		}

		$paths = [];
		$iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($full, \FilesystemIterator::SKIP_DOTS));
		foreach ($iterator as $file)
		{
			$path = $relative . '/' . substr($file->getPathname(), strlen($full) + 1);
			if ($file->isFile() && $matches($path) && !str_contains($path, '/node_modules/'))
			{
				$paths[] = $path;
			}
		}

		sort($paths);
		return $paths;
	}

	/**
	 * Permission names in PHP source, each with its enclosing symbol.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private function PhpNames(string $source): array
	{
		$tokens = token_get_all($source);
		$names = [];

		// Each scope is [kind, name, brace depth at which it opened].
		$scopes = [];
		$depth = 0;
		$pendingClass = null;
		$pendingFunction = null;
		$member = null;
		$previous = null;

		foreach ($tokens as $index => $token)
		{
			[$id, $text] = is_array($token) ? [$token[0], $token[1]] : [null, $token];

			if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
			{
				continue;
			}

			if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true) && $previous !== T_DOUBLE_COLON)
			{
				$pendingClass = '';
			}
			elseif ($id === T_FUNCTION)
			{
				$pendingFunction = '';
			}
			elseif ($id === T_STRING && $pendingClass === '')
			{
				$pendingClass = $text;
			}
			elseif ($id === T_STRING && $pendingFunction === '' && $previous === T_FUNCTION)
			{
				$pendingFunction = $text;
			}
			elseif ($id === T_CONST && self::Top($scopes, 'class') !== null)
			{
				$member = '';
			}
			elseif ($id === T_STRING && $member === '')
			{
				$member = $text;
			}
			elseif ($id === T_VARIABLE && $member === null && $pendingFunction === null && self::Top($scopes, 'class') !== null && end($scopes)[0] === 'class')
			{
				$member = $text;
			}

			if ($text === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES)
			{
				if ($text === '{' && $pendingClass !== null)
				{
					$scopes[] = ['class', $pendingClass, $depth];
					$pendingClass = null;
				}
				elseif ($text === '{' && $pendingFunction !== null)
				{
					// A closure has no name and belongs to its enclosing method.
					if ($pendingFunction !== '')
					{
						$scopes[] = ['function', $pendingFunction, $depth];
					}
					$pendingFunction = null;
				}
				$depth++;
			}
			elseif ($text === '}')
			{
				$depth--;
				while (!empty($scopes) && end($scopes)[2] >= $depth)
				{
					array_pop($scopes);
				}
			}
			elseif ($text === ';')
			{
				// An abstract or interface method has no body.
				$pendingFunction = null;
				if (!empty($scopes) && end($scopes)[0] === 'class')
				{
					$member = null;
				}
			}

			$name = null;
			if ($id === T_STRING && $previous === T_DOUBLE_COLON && str_starts_with($text, 'PERMISSION_'))
			{
				$name = $this->PermissionIn(substr($text, strlen('PERMISSION_')));
			}
			elseif ($id === T_CONSTANT_ENCAPSED_STRING && !($member !== null && str_starts_with($member, 'PERMISSION_')))
			{
				// User.php's `const PERMISSION_X = 'X';` declares a name; it checks nothing.
				$name = $this->PermissionIn(substr($text, 1, -1));
			}

			if ($name !== null)
			{
				$names[] = [self::PhpSymbol($scopes, $member), $name];
			}

			$previous = $id ?? $text;
		}

		return $names;
	}

	/**
	 * The innermost scope of the given kind, or null.
	 */
	private static function Top(array $scopes, string $kind): ?array
	{
		for ($i = count($scopes) - 1; $i >= 0; $i--)
		{
			if ($scopes[$i][0] === $kind)
			{
				return $scopes[$i];
			}
		}
		return null;
	}

	/**
	 * Class::method, Class::CONSTANT, Class::$property, a plain function's name, or "(file)".
	 */
	private static function PhpSymbol(array $scopes, ?string $member): string
	{
		$class = self::Top($scopes, 'class');
		$function = self::Top($scopes, 'function');

		if ($function !== null)
		{
			return $class !== null && $class[2] < $function[2] ? $class[1] . '::' . $function[1] : $function[1];
		}
		if ($class !== null)
		{
			return $class[1] . ($member !== null && $member !== '' ? '::' . $member : '');
		}
		return '(file)';
	}

	/**
	 * Permission names in a Blade template, all under the symbol "(template)".
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private function BladeNames(string $source): array
	{
		$source = preg_replace('/\{\{--.*?--\}\}/s', '', $source);
		$names = [];

		preg_match_all('/::PERMISSION_([A-Z0-9_]+)|(?<![\w-])permission-([A-Z][A-Z0-9_]*)|[\'"]([A-Z][A-Z0-9_]*)[\'"]/', $source, $matches, PREG_SET_ORDER);
		foreach ($matches as $match)
		{
			$name = $this->PermissionIn($match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? ''));
			if ($name !== null)
			{
				$names[] = ['(template)', $name];
			}
		}

		return $names;
	}

	/**
	 * Permission names in JavaScript or TypeScript string literals, each with its enclosing
	 * named function, method or object.
	 *
	 * The tokenizer knows strings, template literals and comments, which is what keeps a brace
	 * or a quote inside one from moving a scope. It does not know regular expression literals;
	 * none of the scanned files has a brace in one, and a symbol that came out wrong would show
	 * as an allow-list entry under the wrong name, not as a missed occurrence.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	private function ScriptNames(string $source): array
	{
		$names = [];
		$scopes = [];
		$code = '';
		$length = strlen($source);

		for ($i = 0; $i < $length; $i++)
		{
			$char = $source[$i];
			$next = $source[$i + 1] ?? '';

			if ($char === '/' && $next === '/')
			{
				$end = strpos($source, "\n", $i);
				$i = $end === false ? $length : $end - 1;
				continue;
			}
			if ($char === '/' && $next === '*')
			{
				$end = strpos($source, '*/', $i + 2);
				$i = $end === false ? $length : $end + 1;
				continue;
			}
			if ($char === '"' || $char === "'" || $char === '`')
			{
				$value = '';
				for ($j = $i + 1; $j < $length && $source[$j] !== $char; $j++)
				{
					if ($source[$j] === '\\')
					{
						$j++;
					}
					$value .= $source[$j] ?? '';
				}
				$i = $j;

				$name = $this->PermissionIn($value);
				if ($name !== null)
				{
					$names[] = [self::ScriptSymbol($scopes), $name];
				}
				$code .= '""';
				continue;
			}
			if ($char === '{')
			{
				// A brace inside an unclosed parenthesis (a destructured parameter, an object
				// argument) opens nothing with a name, and the code around it is still the
				// header of whatever comes next.
				$inline = substr_count($code, '(') > substr_count($code, ')');
				$scopes[] = [$inline ? null : self::ScriptScopeName($code), $inline];
				if ($inline)
				{
					$code .= $char;
				}
				else
				{
					$code = '';
				}
				continue;
			}
			if ($char === '}')
			{
				$scope = array_pop($scopes);
				if ($scope !== null && $scope[1])
				{
					$code .= $char;
				}
				else
				{
					$code = '';
				}
				continue;
			}
			if ($char === ';')
			{
				$code = '';
				continue;
			}

			$code .= $char;
		}

		return $names;
	}

	/**
	 * The name a "{" opens, read from the code since the last statement or brace: a function
	 * declaration, a function or arrow assigned to a name or property, a method, or an object
	 * literal assigned to a name. Null for a block that has none of these (if, for, a bare
	 * object in an argument list).
	 */
	private static function ScriptScopeName(string $code): ?string
	{
		$code = rtrim($code);
		$patterns = [
			'/function\s*\*?\s*([A-Za-z_$][\w$]*)\s*\([^()]*\)(?:\s*:\s*[^{]*)?$/',
			'/([A-Za-z_$][\w$]*)\s*[:=]\s*(?:async\s+)?function\s*\*?\s*(?:[A-Za-z_$][\w$]*)?\s*\([^()]*\)(?:\s*:\s*[^{]*)?$/',
			'/([A-Za-z_$][\w$]*)\s*[:=]\s*(?:async\s+)?(?:\([^()]*\)|[A-Za-z_$][\w$]*)(?:\s*:\s*[^=]*)?\s*=>$/',
			'/(?:const|let|var)\s+([A-Za-z_$][\w$]*)(?:\s*:\s*[^=]+)?\s*=$/',
			'/(?:^|[\s,;])(?:(?:public|private|protected|static|async|export|default)\s+)*([A-Za-z_$][\w$]*)\s*\([^()]*\)(?:\s*:\s*[^{}()]*)?$/',
		];

		foreach ($patterns as $pattern)
		{
			if (preg_match($pattern, $code, $match) && !in_array($match[1], ['if', 'for', 'while', 'switch', 'catch', 'with', 'function', 'return'], true))
			{
				return $match[1];
			}
		}

		return null;
	}

	/**
	 * The innermost named scope, or "(file)".
	 */
	private static function ScriptSymbol(array $scopes): string
	{
		for ($i = count($scopes) - 1; $i >= 0; $i--)
		{
			if ($scopes[$i][0] !== null)
			{
				return $scopes[$i][0];
			}
		}
		return '(file)';
	}

	/**
	 * Reads an allow-list file: one entry per line, "path<TAB>symbol<TAB>PERMISSION<TAB>count".
	 * Blank lines and lines starting with "#" are skipped.
	 *
	 * @return array<string, int> Keyed as ScanRepository() keys its result
	 */
	public static function ReadAllowList(string $file): array
	{
		$entries = [];

		foreach (file($file, FILE_IGNORE_NEW_LINES) as $number => $line)
		{
			if (trim($line) === '' || str_starts_with($line, '#'))
			{
				continue;
			}

			$fields = explode("\t", $line);
			if (count($fields) !== 4 || !ctype_digit($fields[3]) || (int)$fields[3] < 1)
			{
				throw new \UnexpectedValueException($file . ':' . ($number + 1) . ': expected "path<TAB>symbol<TAB>PERMISSION<TAB>count", got "' . $line . '"');
			}

			$key = "$fields[0]\t$fields[1]\t$fields[2]";
			if (isset($entries[$key]))
			{
				throw new \UnexpectedValueException($file . ':' . ($number + 1) . ': duplicate entry ' . str_replace("\t", ' ', $key));
			}
			$entries[$key] = (int)$fields[3];
		}

		ksort($entries);
		return $entries;
	}

	/**
	 * Compares what a scan found with an allow-list.
	 *
	 * @param array<string, int> $found
	 * @param array<string, int> $allowed
	 * @return array{unlisted: array<string, int>, stale: array<string, int>}
	 *         unlisted: occurrences beyond what the list allows, by how many;
	 *         stale: list entries beyond what the code has, by how many
	 */
	public static function Compare(array $found, array $allowed): array
	{
		$unlisted = [];
		$stale = [];

		foreach ($found as $key => $count)
		{
			if ($count > ($allowed[$key] ?? 0))
			{
				$unlisted[$key] = $count - ($allowed[$key] ?? 0);
			}
		}
		foreach ($allowed as $key => $count)
		{
			if ($count > ($found[$key] ?? 0))
			{
				$stale[$key] = $count - ($found[$key] ?? 0);
			}
		}

		return ['unlisted' => $unlisted, 'stale' => $stale];
	}

	/**
	 * Formats occurrences as allow-list lines.
	 *
	 * @param array<string, int> $entries
	 */
	public static function Lines(array $entries): string
	{
		$lines = [];
		foreach ($entries as $key => $count)
		{
			$lines[] = "$key\t$count";
		}
		return implode("\n", $lines);
	}
}
