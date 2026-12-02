<?php

namespace Victual\Tests\Pgsql;

use Victual\Controllers\Users\User;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Issue 1111, ADR-0057 piece 2 (plan 42, "Later pieces"): User.php declares one PERMISSION_*
 * constant per row of permission_hierarchy, named after the row.
 *
 * The two sides are written in different places: a migration adds rows, and a pull request
 * adds constants. This test fails when either side gains a name the other lacks, so a code
 * check cannot name a permission the tree does not hold, and a seeded leaf cannot exist without
 * a constant for the code to check it by.
 */
class PermissionConstantsTest extends PgsqlSchemaTestCase
{
	/**
	 * User.php's PERMISSION_* constants, name => value.
	 *
	 * @return array<string, string>
	 */
	private static function Constants(): array
	{
		$constants = (new \ReflectionClass(User::class))->getConstants();
		return array_filter($constants, fn($value, $name) => str_starts_with($name, 'PERMISSION_'), ARRAY_FILTER_USE_BOTH);
	}

	/**
	 * Proves the set of constant values equals the set of permission_hierarchy names on a
	 * database migrated from empty, and reports each side's extras by name.
	 */
	public function testConstantsEqualThePermissionTree(): void
	{
		$constants = array_values(self::Constants());
		$rows = self::Pdo()->query('SELECT name FROM permission_hierarchy')->fetchAll(\PDO::FETCH_COLUMN);

		self::assertSame([], array_values(array_diff($rows, $constants)), 'Rows of permission_hierarchy with no PERMISSION_* constant in User.php');
		self::assertSame([], array_values(array_diff($constants, $rows)), 'PERMISSION_* constants in User.php with no row in permission_hierarchy');
		self::assertCount(count($rows), array_unique($constants), 'No two constants name the same permission');
	}

	/**
	 * Proves each constant is named after its leaf: PERMISSION_<NAME> holds '<NAME>'.
	 */
	public function testEachConstantIsNamedAfterItsLeaf(): void
	{
		foreach (self::Constants() as $name => $value)
		{
			self::assertSame('PERMISSION_' . $value, $name, "$name holds the leaf it is named after");
		}
	}
}
