<?php

namespace Victual\Tests\Pgsql;

use Victual\Tests\Support\PgsqlSchemaTestCase;

class RefillAccessTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures {
		setUp as private setUpOAuth;
	}

	private const OWNER = 9601; // The other user in OAuthFixtures.
	private const REFILLS = '/api/refills?as_of=2026-03-18';
	private const NOTICES = '/api/refills/notices?as_of=2026-03-18';
	private const READ_GRANTS = ['slot-02' => 'victual:read.base', 'slot-03' => 'victual:read.medications', 'slot-04' => 'victual:read.all'];
	private int $shared;

	protected function setUp(): void
	{
		$this->setUpOAuth();
		foreach (self::READ_GRANTS as $slot => $scope)
		{
			self::client($slot, [$scope]);
		}
		self::$db->prepare('DELETE FROM consumption_recipes WHERE owner_user_id = ?')->execute([self::OWNER]);
		$this->shared = self::refill('Current refill', '2026-03-17');
		self::share($this->shared);
	}

	private static function refill(string $name, string $filledOn): int
	{
		$recipe = self::$db->prepare('INSERT INTO consumption_recipes (owner_user_id, name) VALUES (?, ?) RETURNING id');
		$recipe->execute([self::OWNER, $name]);
		$id = (int)$recipe->fetchColumn();
		self::$db->prepare('INSERT INTO consumption_refill_fills (recipe_id, filled_on, supplied_days) VALUES (?, ?, 15)')
			->execute([$id, $filledOn]);
		return $id;
	}

	private static function share(int $recipe): void
	{
		self::$db->prepare('INSERT INTO consumption_recipe_shares (recipe_id, user_id, granted_by_user_id) VALUES (?, ?, ?)')
			->execute([$recipe, self::USER, self::OWNER]);
	}

	private static function read(string $token, string $path): array
	{
		$response = self::withToken($token, path: $path);
		self::assertSame(200, $response['status'], $path . ' ' . $response['body']);
		return $response['json'];
	}

	private static function clientToken(string $slot, string $scope = 'victual:read.all'): string
	{
		return self::token(claims: ['victual_client' => $slot, 'scope' => "$scope victual-grant:$slot"]);
	}

	public function testRefillReadsUseTheClientGrantAndTheUsersCurrentShares(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		self::grant('STOCK_VIEW');
		$legacy = self::refill('Legacy refill', '0001-01-01');
		// Calculating this private recipe's reorder date would exceed the calendar range.
		self::refill('Unshared refill', '9999-12-31');

		// The three tokens name the same user and read.all. Only the client grant differs.
		$base = self::clientToken('slot-02');
		$medications = self::clientToken('slot-03');
		$all = self::clientToken('slot-04');

		self::assertSame(401, self::send('GET', self::REFILLS)['status']);
		foreach ([self::REFILLS, self::NOTICES, '/api/consumption/recipes', "/api/consumption/recipes/$this->shared/refill"] as $path)
		{
			self::assertSame(403, self::withToken($base, path: $path)['status'], $path);
		}
		self::read($base, '/api/stock');
		self::assertSame(403, self::withToken($medications, path: '/api/stock')['status']);
		self::read($all, '/api/stock');
		$narrowToken = self::clientToken('slot-04', 'victual:read.medications');
		self::assertSame(403, self::withToken($narrowToken, path: '/api/stock')['status']);
		self::assertSame([$this->shared], array_column(self::read($narrowToken, self::REFILLS)['refills'], 'recipe_id'));

		foreach ([$medications, $all] as $token)
		{
			self::assertSame([$this->shared], array_column(self::read($token, self::REFILLS)['refills'], 'recipe_id'));
			self::assertSame([$this->shared], array_column(self::read($token, self::NOTICES)['notices'], 'recipe_id'));
			self::assertSame([$this->shared], array_column(self::read($token, '/api/consumption/recipes'), 'id'));
			self::assertSame(404, self::withToken($token, path: "/api/consumption/recipes/$legacy/refill")['status']);
		}

		self::share($legacy);
		$states = array_column(self::read($medications, self::REFILLS)['refills'], null, 'recipe_id');
		$notices = array_column(self::read($all, self::NOTICES)['notices'], null, 'recipe_id');
		self::assertSame('0000-12-26', $states[$legacy]['estimate']['warning_date']);
		self::assertSame('0000-12-26', $notices[$legacy]['warning_date']);

		self::$db->prepare('DELETE FROM consumption_recipe_shares WHERE user_id = ?')->execute([self::USER]);
		foreach ([$medications, $all] as $token)
		{
			self::assertSame([], self::read($token, self::REFILLS)['refills']);
			self::assertSame([], self::read($token, self::NOTICES)['notices']);
		}

		self::share($this->shared);
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = ' . self::USER);
		// Even without STOCK_VIEW, the route checks a missing token scope first.
		$baseOnly = self::clientToken('slot-04', 'victual:read.base');
		foreach ([self::REFILLS, self::NOTICES] as $path)
		{
			$missingScope = self::withToken($baseOnly, path: $path);
			self::assertSame(403, $missingScope['status']);
			self::assertStringContainsString('scope="victual:read.base victual:read.medications"', $missingScope['challenge']);

			$missingPermission = self::withToken($medications, path: $path);
			self::assertSame([403, ''], [$missingPermission['status'], $missingPermission['challenge']]);
		}
	}

	public function testAcknowledgingWithTheReadersApiKeyHidesOnlyTheirNotice(): void
	{
		$token = self::token(self::ALL_SCOPES);
		$key = $this->shared . ':due:2026-03-18';
		$body = ['notice_key' => $key];
		foreach (self::READ_GRANTS as $slot => $scope)
		{
			$scoped = self::clientToken($slot, $scope);
			self::assertSame(403, self::withToken($scoped, 'POST', '/api/refills/notices/ack', $body)['status'], $scope);
		}
		self::assertSame(403, self::withToken($token, 'POST', '/api/refills/notices/ack', $body)['status']);
		self::assertSame([$key], array_column(self::read($token, self::NOTICES)['notices'], 'key'));

		$ack = self::send('POST', '/api/refills/notices/ack', ['VICTUAL-API-KEY' => self::$apiKey], $body);
		self::assertSame(200, $ack['status'], $ack['body']);
		self::assertSame($key, $ack['json']['notice_key']);
		self::assertSame([], self::read($token, self::NOTICES)['notices']);

		self::link('refill-owner', self::OWNER);
		self::$db->prepare("INSERT INTO user_permissions (user_id, permission_id) SELECT ?, id FROM permission_hierarchy WHERE name = 'STOCK_VIEW'")
			->execute([self::OWNER]);
		$owner = self::token(['victual:read.medications'], ['sub' => 'refill-owner']);
		self::assertSame([$key], array_column(self::read($owner, self::NOTICES)['notices'], 'key'));
	}
}
