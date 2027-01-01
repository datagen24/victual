<?php

namespace Victual\Tests\Pgsql;

use Gettext\Translations;
use Victual\Services\PermissionCatalog;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/** Plan 42, piece 13. Check the editor against a migrated tree, including the later group and service grants. */
final class PermissionCatalogTest extends PgsqlSchemaTestCase
{
	public function testAllPermissionsHaveLabelsAndResourceGroups(): void
	{
		$entries = PermissionCatalog::Entries();
		$template = Translations::fromPoFile(VICTUAL_ROOT_PATH . '/localization/permissions.pot');
		$translations = Translations::fromPoFile(VICTUAL_ROOT_PATH . '/localization/en/permissions.po');
		$ids = self::Pdo()->query('SELECT name, id FROM permission_hierarchy')->fetchAll(\PDO::FETCH_KEY_PAIR);
		self::assertCount(238, $entries);
		self::assertCount(count($entries), $template);
		self::assertCount(count($entries), $translations);
		self::assertEqualsCanonicalizing(array_keys($ids), array_keys($entries));
		foreach ($entries as $name => $entry)
		{
			self::assertSame((int)$ids[$name], $entry['id']);
			self::assertNotFalse($template->find('', $name), $name);
			self::assertNotEmpty($entry['label'], $name);
			self::assertNotSame($name, $entry['label']);
			self::assertSame($entry['label'], $translations->find('', $name)->getTranslation());
			self::assertNotSame('Other permissions', $entry['feature'], $name);
			self::assertNotEmpty($entry['resource'], $name);
		}
		self::assertSame('Master data', $entries['PRODUCTS_CREATE']['feature']);
		self::assertSame('Products', $entries['PRODUCTS_CREATE']['resource']);
		self::assertSame('Products', $entries['PRODUCTS_READ']['resource']);
		self::assertSame('Product barcodes', $entries['PRODUCT_BARCODES_READ']['resource']);
		self::assertSame('Users and access', $entries['GROUP_MEMBERS_UPDATE']['feature']);
		self::assertSame('Service accounts', $entries['SERVICE_ACCOUNTS_MANAGE']['resource']);
	}

	public function testKeyPresetsCopyExplicitIdsAndReadOnlyNeverSelectsABundle(): void
	{
		$catalog = PermissionCatalog::Editor()['catalog'];
		$presets = PermissionCatalog::KeyPresets($catalog);
		self::assertContains($catalog['STOCK_CONSUME']['id'], $presets['consume']);
		self::assertNotContains($catalog['STOCK_PURCHASE']['id'], $presets['consume']);
		self::assertContains($catalog['SHOPPING_LIST_ITEMS_CREATE']['id'], $presets['shopping']);
		self::assertContains($catalog['PRODUCTS_READ']['id'], $presets['read']);
		foreach ($catalog as $name => $entry)
		{
			if (in_array($entry['id'], $presets['read'], true))
			{
				self::assertSame([], $entry['includes'], $name);
				self::assertMatchesRegularExpression('/_(READ|VIEW)$/D', $name);
			}
		}
	}

	public function testLocalizedPermissionsFallBackToEnglishForUntranslatedNames(): void
	{
		$entries = PermissionCatalog::Entries('de');
		self::assertSame('Alle Berechtigungen', $entries['ADMIN']['label']);
		self::assertSame('Create products', $entries['PRODUCTS_CREATE']['label']);
		self::assertSame('All permissions', PermissionCatalog::Entries('en')['ADMIN']['label']);
	}

	public function testBundlesUseTheLiveHierarchyEvenAcrossResourceGroups(): void
	{
		$entries = PermissionCatalog::Entries();
		self::assertNull($entries['ADMIN']['parent']);
		self::assertCount(count($entries) - 1, $entries['ADMIN']['includes']);
		self::assertNotContains('ADMIN', $entries['ADMIN']['includes']);
		self::assertSame($entries['MASTER_DATA_ADD']['id'], $entries['PRODUCTS_CREATE']['parent']);
		self::assertContains('MASTER_DATA_ADD', $entries['MASTER_DATA_EDIT']['includes']);
		self::assertContains('PRODUCTS_CREATE', $entries['MASTER_DATA_EDIT']['includes']);
		self::assertNotContains('PRODUCTS_READ', $entries['MASTER_DATA_EDIT']['includes']);
		self::assertSame([], $entries['PRODUCTS_CREATE']['includes']);

		// A database upgraded ahead of the app can have a name the catalog does not know yet.
		self::MigratorPdo()->exec("INSERT INTO permission_hierarchy (name, parent)
			SELECT 'EXTRA_READ', id FROM permission_hierarchy WHERE name = 'MASTER_DATA_ADD'");
		try
		{
			$changed = PermissionCatalog::Entries();
			self::assertContains('EXTRA_READ', $changed['MASTER_DATA_EDIT']['includes']);
			self::assertSame('Other permissions', $changed['EXTRA_READ']['feature']);
			self::assertSame('EXTRA_READ', $changed['EXTRA_READ']['label']);
		}
		finally
		{
			self::MigratorPdo()->exec("DELETE FROM permission_hierarchy WHERE name = 'EXTRA_READ'");
		}
	}

	public function testReadOffersAreExplicitAndSeparateFromInheritedPermissions(): void
	{
		$entries = PermissionCatalog::Entries();
		foreach ($entries as $name => $entry)
		{
			foreach ($entry['requires'] as $read)
			{
				self::assertStringEndsWith('_READ', $read, $name);
				self::assertSame([], $entries[$read]['includes'], $name);
				self::assertNotContains($read, $entry['includes'], $name);
			}
		}
		self::assertEqualsCanonicalizing([
			'LOCATIONS_READ', 'PRODUCT_GROUPS_READ', 'STORES_READ', 'QUANTITY_UNITS_READ', 'PRODUCTS_READ', 'PRODUCT_BARCODES_READ'
		], $entries['PRODUCTS_CREATE']['requires']);
		self::assertSame([...$entries['PRODUCTS_CREATE']['requires'], 'QUANTITY_UNIT_CONVERSIONS_READ', 'PRODUCT_SUBSTITUTIONS_READ'],
			$entries['PRODUCTS_UPDATE']['requires']);
		self::assertSame(['PRODUCTS_READ'], $entries['PRODUCTS_DELETE']['requires']);
		self::assertSame(['LOCATIONS_READ', 'STORAGE_CLASSES_READ', 'QUANTITY_UNITS_READ'], $entries['LOCATIONS_CREATE']['requires']);
		self::assertSame(['SHOPPING_LISTS_READ', 'SHOPPING_LIST_ITEMS_READ'], $entries['SHOPPING_LIST_ITEMS_UPDATE']['requires']);
		self::assertSame(['TASKS_READ', 'TASK_CATEGORIES_READ', 'USER_ACCOUNTS_READ'], $entries['TASKS_CREATE']['requires']);
		self::assertNotContains('STORES_READ', $entries['STOCK_CONSUME']['requires']);
		self::assertContains('STORES_READ', $entries['STOCK_PURCHASE']['requires']);
		self::assertSame(['CONSUMPTION_PRESETS_READ'], $entries['CONSUMPTION_SHARES_CREATE']['requires']);
		self::assertSame(['LABEL_WORKERS_READ', 'LABEL_PRINTERS_READ', 'LABEL_DRIVERS_READ', 'LABEL_MEDIA_PROFILES_READ', 'LABEL_ASSETS_READ'],
			$entries['LABEL_PRINTERS_UPDATE']['requires']);
		self::assertSame($entries['LABEL_PRINTERS_UPDATE']['requires'], $entries['LABEL_PRINTERS_CREATE']['requires']);
		self::assertSame(['ROLES_READ'], $entries['ROLES_CREATE']['requires']);
		self::assertSame(['ROLES_READ', 'ROLE_PERMISSIONS_READ', 'USER_ACCOUNTS_READ', 'PERMISSIONS_READ'], $entries['ROLES_DELETE']['requires']);
		self::assertSame([], $entries['USER_ACCOUNTS_CREATE']['requires']);
		self::assertSame([], $entries['PRODUCTS_READ']['requires']);
	}
}
