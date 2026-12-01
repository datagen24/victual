<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\Depends;
use Victual\Tests\Support\BundleCheckScanner;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Issue 1111, ADR-0057 piece 2 (plan 42, "Later pieces"): no new code check names a bundle.
 *
 * A bundle is a permission with children in permission_hierarchy. ADR-0057 decision 2 makes a
 * check against one a defect once the leaves exist: an account granted PRODUCTS_READ alone does
 * not hold STOCK_VIEW, so a check of STOCK_VIEW refuses it. Today every check names a bundle or
 * one of the 41 older permissions, so tests/Pgsql/fixtures/bundle-checks.tsv lists each bundle
 * check the code makes now, by file, symbol, bundle and count. Pieces 3 to 9 move their areas'
 * checks to leaves and delete the lines they no longer need.
 *
 * The bundle set is read from a database migrated from empty, so a re-parented leaf changes it
 * without anyone editing this file. BundleCheckScanner says what counts as a check and how each
 * one is named.
 *
 * The test fails both ways. An occurrence the list does not cover is a new bundle check: move
 * it to the leaf (plan 42's Catalog names one per operation), or, if a bundle is meant, add it to
 * the list in the same pull request and say why. A list entry the code no longer has is stale:
 * delete it, so the list only shrinks.
 */
class BundleCheckTest extends PgsqlSchemaTestCase
{
	private const ALLOW_LIST = __DIR__ . '/fixtures/bundle-checks.tsv';
	private const FIXTURES = __DIR__ . '/fixtures/bundle-checks';
	private const FIXTURE_PATH = 'tests/Pgsql/fixtures/bundle-checks/';

	/**
	 * A scanner over the migrated tree's permissions and bundles.
	 */
	private static function Scanner(): BundleCheckScanner
	{
		$db = self::Pdo();
		$permissions = $db->query('SELECT name FROM permission_hierarchy')->fetchAll(\PDO::FETCH_COLUMN);
		$bundles = $db->query('SELECT p.name FROM permission_hierarchy p
			WHERE EXISTS (SELECT 1 FROM permission_hierarchy c WHERE c.parent = p.id)')->fetchAll(\PDO::FETCH_COLUMN);

		return new BundleCheckScanner($permissions, $bundles);
	}

	/**
	 * What the scanner reports for one fixture file.
	 *
	 * @return array<string, int>
	 */
	private static function ScanFixture(string $name): array
	{
		return self::Scanner()->ScanFile(self::FIXTURES . '/' . $name, self::FIXTURE_PATH . $name);
	}

	/**
	 * Builds the expected scan result for a fixture from symbol, bundle and count triples.
	 *
	 * @param list<array{0: string, 1: string, 2: int}> $entries
	 * @return array<string, int>
	 */
	private static function Expected(string $name, array $entries): array
	{
		$expected = [];
		foreach ($entries as [$symbol, $bundle, $count])
		{
			$expected[self::FIXTURE_PATH . "$name\t$symbol\t$bundle"] = $count;
		}
		ksort($expected);
		return $expected;
	}

	/**
	 * Proves the scanner reports each bundle check in a PHP controller under Class::method,
	 * Class::CONSTANT or a plain function's name, counts two checks in one method (a closure
	 * belongs to its method), reads a string literal as a check, and skips comments, docblocks
	 * and leaf checks.
	 */
	public function testScannerReportsBundleChecksInPhp(): void
	{
		self::assertSame(self::Expected('FixtureController.php.fixture', [
			['FixtureController::ByName', 'MASTER_DATA_EDIT', 1],
			['FixtureController::Overview', 'STOCK', 2],
			['FixtureController::READ_PERMISSIONS', 'CHORES_VIEW', 1],
			['FixtureController::READ_PERMISSIONS', 'STOCK_VIEW', 1],
			['fixture_helper', 'ADMIN', 1],
		]), self::ScanFixture('FixtureController.php.fixture'));
	}

	/**
	 * Proves the scanner reports a Blade template's constant checks and permission-<NAME>
	 * classes, and skips a Blade comment and a leaf class.
	 */
	public function testScannerReportsBundleChecksInBlade(): void
	{
		self::assertSame(self::Expected('fixture.blade.php.fixture', [
			['(template)', 'RECIPES', 1],
			['(template)', 'SHOPPINGLIST_ITEMS_ADD', 1],
		]), self::ScanFixture('fixture.blade.php.fixture'));
	}

	/**
	 * Proves the scanner reports JavaScript string literals under their enclosing function,
	 * object method or the file, reads a .permission-<NAME> selector, and is not moved by a
	 * brace inside a string or misled by a comment.
	 */
	public function testScannerReportsBundleChecksInJavaScript(): void
	{
		self::assertSame(self::Expected('fixture.js.fixture', [
			['(file)', 'CHORES', 1],
			['canConsume', 'STOCK_CONSUME', 1],
			['canEdit', 'MASTER_DATA_EDIT', 1],
		]), self::ScanFixture('fixture.js.fixture'));
	}

	/**
	 * Proves the scanner reports an MCP tool's permission under the tool's name and a check in
	 * a method with a destructured parameter under the method, and skips a leaf in alsoRequires.
	 */
	public function testScannerReportsBundleChecksInTypeScript(): void
	{
		self::assertSame(self::Expected('fixture-tool.ts.fixture', [
			['fixtureTool', 'STOCK_VIEW', 1],
			['handler', 'RECIPES_VIEW', 1],
		]), self::ScanFixture('fixture-tool.ts.fixture'));
	}

	/**
	 * Proves the comparison fails on a new bundle check: a fixture scanned against an
	 * allow-list that lacks one of its entries, and one that allows one check where the method
	 * makes two, both report the difference as unlisted. And an entry the code no longer has is
	 * reported as stale.
	 */
	#[Depends('testScannerReportsBundleChecksInPhp')]
	public function testComparisonRefusesANewBundleCheckAndAStaleEntry(): void
	{
		$found = self::ScanFixture('FixtureController.php.fixture');
		$helper = self::FIXTURE_PATH . "FixtureController.php.fixture\tfixture_helper\tADMIN";
		$overview = self::FIXTURE_PATH . "FixtureController.php.fixture\tFixtureController::Overview\tSTOCK";

		self::assertSame(['unlisted' => [], 'stale' => []], BundleCheckScanner::Compare($found, $found), 'A list equal to the scan passes');

		$withoutHelper = $found;
		unset($withoutHelper[$helper]);
		self::assertSame(['unlisted' => [$helper => 1], 'stale' => []], BundleCheckScanner::Compare($found, $withoutHelper), 'A check missing from the list fails');

		$oneOverview = array_merge($found, [$overview => 1]);
		self::assertSame(['unlisted' => [$overview => 1], 'stale' => []], BundleCheckScanner::Compare($found, $oneOverview), 'A second check in a listed method fails');

		$removed = 'controllers/Gone.php' . "\tGone::Method\tSTOCK";
		self::assertSame(['unlisted' => [], 'stale' => [$removed => 1]], BundleCheckScanner::Compare($found, array_merge($found, [$removed => 1])), 'An entry the code no longer has fails');
	}

	/**
	 * Proves a malformed allow-list line is refused with its line number rather than read as
	 * an empty list.
	 */
	public function testAllowListRefusesAMalformedLine(): void
	{
		$file = tempnam(sys_get_temp_dir(), 'bundle-checks');
		file_put_contents($file, "# comment\ncontrollers/A.php\tA::B\tSTOCK\n");

		try
		{
			$this->expectException(\UnexpectedValueException::class);
			$this->expectExceptionMessage(':2: expected');
			BundleCheckScanner::ReadAllowList($file);
		}
		finally
		{
			unlink($file);
		}
	}

	/**
	 * Proves the application's bundle checks are exactly the allow-list: none unlisted, none
	 * stale. On failure the message carries the lines to add or delete.
	 */
	#[Depends('testComparisonRefusesANewBundleCheckAndAStaleEntry')]
	public function testEveryBundleCheckIsOnTheAllowList(): void
	{
		$found = self::Scanner()->ScanRepository(VICTUAL_ROOT_PATH);
		$comparison = BundleCheckScanner::Compare($found, BundleCheckScanner::ReadAllowList(self::ALLOW_LIST));

		self::assertSame([], $comparison['unlisted'], "Bundle checks not on tests/Pgsql/fixtures/bundle-checks.tsv. ADR-0057 decision 2: check the leaf instead (plan 42's Catalog names one per operation). Occurrences beyond the list, by count:\n"
			. BundleCheckScanner::Lines($comparison['unlisted']));
		self::assertSame([], $comparison['stale'], "Entries on tests/Pgsql/fixtures/bundle-checks.tsv the code no longer has. Delete them or lower their counts, by:\n"
			. BundleCheckScanner::Lines($comparison['stale']));
		self::assertNotEmpty($found, 'The scan found the bundle checks the code makes today; an empty scan means the roots moved');
	}
}
