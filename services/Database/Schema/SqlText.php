<?php

namespace Victual\Services\Database\Schema;

/**
 * Splits and scans PostgreSQL source text, for the managed schema files and their checkers.
 *
 * It knows where strings, quoted identifiers, comments and dollar-quoted bodies begin and end,
 * and nothing else about SQL. That is enough to find the statements of a file and to look for a
 * name outside comments, which is all ADR-0060 asks of it: dependencies are declared in a header
 * and never parsed out of a definition.
 */
class SqlText
{
	/**
	 * One alternative per lexical element that can hide a semicolon or a name. Block comments
	 * nest in PostgreSQL, hence the recursion; an E'' string is the only kind in which a
	 * backslash escapes a quote.
	 */
	private const TOKEN = <<<'REGEX'
		~
		(?<line>--[^\n]*)
		|(?<block>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&block))*+\*/)
		|(?<estring>\b[eE]'(?:[^'\\]++|\\.|'')*+')
		|(?<string>'(?:[^']++|'')*+')
		|(?<ident>"(?:[^"]++|"")*+")
		|(?<dollar>(?<![A-Za-z0-9_])\$(?<tag>(?:[A-Za-z_][A-Za-z0-9_]*)?)\$.*?\$\k<tag>\$)
		|(?<semicolon>;)
		|(?<other>[A-Za-z0-9_$]+|\s+|.)
		~xs
		REGEX;

	/**
	 * The statements of a file, without their closing semicolons. Comments stay with the
	 * statement they precede; text that holds only comments is not a statement.
	 *
	 * @return string[]
	 */
	public static function Statements(string $sql): array
	{
		$statements = [];
		$current = '';
		$hasCode = false;

		foreach (self::Tokens($sql) as [$kind, $text])
		{
			if ($kind === 'semicolon')
			{
				if ($hasCode)
				{
					$statements[] = trim($current);
				}

				$current = '';
				$hasCode = false;
				continue;
			}

			$current .= $text;
			$hasCode = $hasCode || ($kind !== 'line' && $kind !== 'block' && trim($text) !== '');
		}

		if ($hasCode)
		{
			$statements[] = trim($current);
		}

		return $statements;
	}

	/**
	 * The text with every comment replaced by a space, inside dollar-quoted bodies too: a
	 * function's body is code, and a comment in it names objects as freely as any other.
	 */
	public static function WithoutComments(string $sql): string
	{
		$out = '';

		foreach (self::Tokens($sql) as [$kind, $text])
		{
			if ($kind === 'line' || $kind === 'block')
			{
				$out .= ' ';
			}
			elseif ($kind === 'dollar')
			{
				$tagLength = strpos($text, '$', 1) + 1;
				$out .= substr($text, 0, $tagLength)
					. self::WithoutComments(substr($text, $tagLength, -$tagLength))
					. substr($text, -$tagLength);
			}
			else
			{
				$out .= $text;
			}
		}

		return $out;
	}

	/**
	 * The text with comments, string literals and dollar-quoted bodies blanked: what is left is
	 * the statement's own keywords and names.
	 */
	public static function Skeleton(string $sql): string
	{
		$out = '';

		foreach (self::Tokens($sql) as [$kind, $text])
		{
			$out .= match ($kind)
			{
				'line', 'block' => ' ',
				'string', 'estring', 'dollar' => "''",
				default => $text
			};
		}

		return $out;
	}

	/** The condition inside WHEN (...) in a pg_get_triggerdef rendering. */
	public static function TriggerCondition(string $definition): string
	{
		$condition = '';
		$inWhen = false;
		$depth = 0;
		foreach (self::Tokens($definition) as [$kind, $text])
		{
			if (!$inWhen)
			{
				$inWhen = $kind === 'other' && strtoupper($text) === 'WHEN';
				continue;
			}
			if ($text === '(')
			{
				if (++$depth === 1)
				{
					continue;
				}
			}
			elseif ($text === ')' && --$depth === 0)
			{
				return $condition;
			}
			if ($depth > 0)
			{
				$condition .= $text;
			}
		}
		return '';
	}

	/**
	 * The code of a text: comments and string literals blanked, and what is inside dollar quotes
	 * kept, because a DO block or a function body names objects too.
	 */
	public static function Code(string $sql): string
	{
		$out = '';

		foreach (self::Tokens($sql) as [$kind, $text])
		{
			if ($kind === 'dollar')
			{
				$tagLength = strpos($text, '$', 1) + 1;
				$out .= ' ' . self::Code(substr($text, $tagLength, -$tagLength)) . ' ';
			}
			else
			{
				$out .= match ($kind)
				{
					'line', 'block' => ' ',
					'string', 'estring' => "''",
					default => $text
				};
			}
		}

		return $out;
	}

	/**
	 * The SQL in a migration file: the file itself, or every string of a PHP file, which is where
	 * its SQL is.
	 */
	public static function OfMigration(string $file): string
	{
		$text = file_get_contents($file);

		if (!str_ends_with($file, '.php'))
		{
			return $text;
		}

		$sql = [];

		foreach (token_get_all($text) as $token)
		{
			if (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE)
			{
				$sql[] = $token[1];
			}
			elseif (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING)
			{
				$sql[] = stripslashes(substr($token[1], 1, -1));
			}
		}

		return implode(";\n", $sql);
	}

	/** @return \Generator<array{0: string, 1: string}> */
	public static function Tokens(string $sql): \Generator
	{
		$offset = 0;
		$length = strlen($sql);

		while ($offset < $length)
		{
			// Anchored, so a token is never found by skipping text that did not match.
			if (preg_match(self::TOKEN . 'A', $sql, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1)
			{
				throw new \RuntimeException('The SQL text could not be read at byte ' . $offset . ': ' . preg_last_error_msg());
			}

			foreach (['line', 'block', 'estring', 'string', 'ident', 'dollar', 'semicolon', 'other'] as $kind)
			{
				if ($match[$kind] !== null)
				{
					// A lone quote or an unclosed dollar quote only matches "other". Reading on
					// would take the rest of the literal for code.
					if ($kind === 'other' && ($match[0] === "'" || $match[0] === '"'))
					{
						throw new \RuntimeException('Unterminated quote at byte ' . $offset . ' of the SQL text');
					}

					yield [$kind, $match[0]];
					break;
				}
			}

			$offset += strlen($match[0]);
		}
	}
}
