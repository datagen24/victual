<?php

namespace Victual\Tests\Pgsql;

use PHPUnit\Framework\Attributes\DataProvider;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/** Plan 42 piece 14. Compare a full key and scoped tokens belonging to the same household member. */
class RoleWorkflowTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures {
		setUp as private setUpOAuth;
	}

	protected function setUp(): void
	{
		$this->setUpOAuth();
		self::$db->exec('DELETE FROM user_roles WHERE user_id = ' . self::USER);
	}

	public static function roles(): iterable
	{
		foreach (['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT', 'CHILD', 'GUEST'] as $role)
		{
			yield $role => [$role];
		}
	}

	private static function assumeRole(string $role): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		$assign = self::$db->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ? AND builtin = 1');
		$assign->execute([self::USER, $role]);
		self::assertSame(1, $assign->rowCount());
	}

	private static function key(string $method, string $path, int $expected, ?array $body = null): void
	{
		$result = self::send($method, $path, ['VICTUAL-API-KEY' => self::$apiKey], $body);
		self::assertSame($expected, $result['status'], "$method $path " . $result['body']);
	}

	#[DataProvider('roles')]
	public function testStockShoppingAndCooking(string $role): void
	{
		// Buy the starting stock before replacing the fixture grants with the role under test.
		$location = self::Number("INSERT INTO locations (name) VALUES ('Shelf $role') RETURNING id");
		$unit = self::Number("INSERT INTO quantity_units (name, name_plural) VALUES ('piece $role', 'pieces $role') RETURNING id");
		$product = fn ($name) => self::Number("INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price)
			VALUES ('$name $role', $location, $unit, $unit, $unit, $unit) RETURNING id");
		$milk = $product('Milk');
		$duplicate = $product('Duplicate');
		$recipe = self::Number("INSERT INTO recipes (name, base_servings, desired_servings) VALUES ('Drink $role', 1, 1) RETURNING id");
		self::$db->exec("INSERT INTO recipes_pos (recipe_id, product_id, amount, qu_id) VALUES ($recipe, $milk, 1, $unit)");
		$path = "/api/stock/products/$milk";
		self::key('POST', "$path/add", 200, ['amount' => 8, 'price' => 2, 'transaction_type' => 'purchase']);
		self::assumeRole($role);

		$participant = $role !== 'GUEST';
		$adult = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT'], true);
		$manager = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER'], true);
		self::key('GET', '/api/stock', 200);
		self::key('GET', '/api/objects/meal_plan', 200);
		self::key('POST', '/api/objects/meal_plan', $adult ? 200 : 403, [
			'day' => '2030-01-01', 'type' => 'recipe', 'recipe_id' => $recipe, 'recipe_servings' => 1
		]);
		self::assertSame((int)$adult, self::Number("SELECT count(*) FROM meal_plan WHERE recipe_id = $recipe"));
		self::key('GET', "/api/recipes/$recipe/fulfillment", 200);
		self::key('GET', "$path/price-history", $adult ? 200 : 403);
		$history = self::withToken(self::token(['victual:stock']), path: "$path/price-history");
		self::assertSame(403, $history['status']);
		self::assertSame($adult, str_contains($history['challenge'], 'insufficient_scope'));
		self::key('POST', "$path/add", $adult ? 200 : 403, ['amount' => 1, 'transaction_type' => 'purchase']);
		self::key('POST', "$path/consume", $participant ? 200 : 403, ['amount' => 1]);
		self::key('POST', "/api/recipes/$recipe/consume", $participant ? 204 : 403, ['servings' => 1]);
		$list = '/api/stock/shoppinglist/add-product';
		$item = ['product_id' => $milk, 'product_amount' => 1];
		self::key('POST', $list, $participant ? 204 : 403, $item);
		$shopping = self::withToken(self::token(['victual:shopping']), 'POST', $list, $item);
		self::assertSame($participant ? 204 : 403, $shopping['status'], $shopping['body']);
		self::assertSame($participant ? 2 : 0, self::Number("SELECT coalesce(sum(amount), 0) FROM shopping_list WHERE product_id = $milk"));

		$stock = self::token(['victual:read.base', 'victual:stock']);
		foreach (['add' => $adult, 'consume' => $participant] as $action => $allowed)
		{
			$result = self::withToken($stock, 'POST', "$path/$action", ['amount' => 1]);
			self::assertSame([$allowed ? 200 : 403, ''], [$result['status'], $result['challenge']], $result['body']);
		}
		self::assertSame(8 + ($adult ? 2 : 0) - ($participant ? 3 : 0), self::Number("SELECT sum(amount) FROM stock WHERE product_id = $milk"));

		$token = self::token(self::ALL_SCOPES);
		$create = self::withToken(self::token(['victual:catalog']), 'POST', '/api/objects/locations', ['name' => "Store $role"]);
		self::assertSame($manager ? 200 : 403, $create['status'], $create['body']);
		self::assertSame(403, self::withToken($token, 'POST', "$path/merge/$duplicate")['status']);
		self::assertSame(1, self::Number("SELECT count(*) FROM products WHERE id = $duplicate"));
		self::key('POST', "$path/merge/$duplicate", $manager ? 204 : 403);
		self::assertSame((int)!$manager, self::Number("SELECT count(*) FROM products WHERE id = $duplicate"));
	}

	#[DataProvider('roles')]
	public function testHouseholdJobs(string $role): void
	{
		self::assumeRole($role);
		$participant = $role !== 'GUEST';
		$adult = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT'], true);
		$chore = self::Number("INSERT INTO chores (name, period_type) VALUES ('Clean $role', 'manually') RETURNING id");
		$task = self::Number("INSERT INTO tasks (name) VALUES ('Collect $role') RETURNING id");
		$battery = self::Number("INSERT INTO batteries (name) VALUES ('Charge $role') RETURNING id");
		self::key('POST', "/api/chores/$chore/execute", $participant ? 200 : 403, ['skipped' => false]);
		self::key('POST', "/api/tasks/$task/complete", $participant ? 204 : 403, []);
		self::key('POST', "/api/batteries/$battery/charge", $adult ? 200 : 403, []);
		self::assertSame((int)$participant, self::Number("SELECT count(*) FROM chores_log WHERE chore_id = $chore"));
		self::assertSame((int)$participant, self::Number("SELECT done FROM tasks WHERE id = $task"));
		self::assertSame((int)$adult, self::Number("SELECT count(*) FROM battery_charge_cycles WHERE battery_id = $battery"));
	}

	#[DataProvider('roles')]
	public function testScopeChallengesOnlyOfferReadsTheRoleCanUse(string $role): void
	{
		self::assumeRole($role);
		$shopping = self::token(['victual:shopping']);
		$read = self::token(['victual:shopping', 'victual:read.base']);
		$household = $role !== 'GUEST';
		$adult = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT'], true);
		foreach ([
			'/api/stock' => true,
			'/api/recipes/fulfillment' => true,
			'/api/chores' => $household,
			'/api/tasks' => $household,
			'/api/batteries' => $adult,
			'/api/calendar/ical' => $household,
		] as $path => $allowed)
		{
			$response = self::withToken($shopping, path: $path);
			self::assertSame(403, $response['status'], $path);
			if ($allowed)
			{
				self::assertStringContainsString('scope="victual:read.base victual:shopping"', $response['challenge'], $path);
			}
			else
			{
				self::assertSame('', $response['challenge'], $path);
			}
			$retry = self::withToken($read, path: $path);
			self::assertSame($allowed ? 200 : 403, $retry['status'], "$path " . $retry['body']);
		}
	}

	#[DataProvider('roles')]
	public function testAccountAdministrationStaysOutsideEveryToken(string $role): void
	{
		self::assumeRole($role);
		$admin = $role === 'ADMIN';
		$directory = in_array($role, ['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT'], true);
		$shopping = self::token(['victual:shopping']);
		$all = self::token(self::ALL_SCOPES);
		foreach (['/api/users', '/api/roles', '/api/groups', '/api/service-accounts'] as $path)
		{
			$allowed = $path === '/api/service-accounts' ? $admin : $directory;
			self::key('GET', $path, $allowed ? 200 : 403);
			foreach ([$shopping, $all] as $token)
			{
				$result = self::withToken($token, path: $path);
				self::assertSame([403, ''], [$result['status'], $result['challenge']], $path);
			}
		}
		foreach (['groups' => 'user_groups', 'service-accounts' => 'victual_auth.service_accounts'] as $resource => $table)
		{
			$body = ['name' => "New $resource for $role"];
			self::assertSame(403, self::withToken($all, 'POST', "/api/$resource", $body)['status']);
			self::key('POST', "/api/$resource", $admin ? 200 : 403, $body);
			self::assertSame((int)$admin, self::Number("SELECT count(*) FROM $table WHERE name = 'New $resource for $role'"));
		}

		// Restore direct access to the second fixture account without changing its roles.
		$permission = self::Number("SELECT id FROM permission_hierarchy WHERE name = 'ADMIN'");
		$grant = ['permission_id' => $permission];
		$path = '/api/users/9601/permissions';
		self::assertSame(403, self::withToken($all, 'POST', $path, $grant)['status']);
		self::assertSame(0, self::Number('SELECT count(*) FROM user_permissions WHERE user_id = 9601'));
		self::key('POST', $path, $admin ? 204 : 403, $grant);
		self::assertSame((int)$admin, self::Number("SELECT count(*) FROM user_permissions WHERE user_id = 9601 AND permission_id = $permission"));

		$body = ['code' => "CUSTOM_$role", 'name' => "New role for $role"];
		self::assertSame(403, self::withToken($all, 'POST', '/api/roles', $body)['status']);
		self::key('POST', '/api/roles', $admin ? 200 : 403, $body);
		self::assertSame((int)$admin, self::Number("SELECT count(*) FROM roles WHERE code = 'CUSTOM_$role'"));
	}
}
