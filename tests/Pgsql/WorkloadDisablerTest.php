<?php

namespace Victual\Tests\Pgsql;

use Victual\Services\OAuth\OAuthSettings;
use Victual\Services\OAuth\ProviderHttp;
use Victual\Services\OAuth\WorkloadDisabler;
use Victual\Tests\Support\PgsqlSchemaTestCase;

class WorkloadDisablerTest extends PgsqlSchemaTestCase
{
	use OAuthFixtures;

	private const WORKER = [
		'client_id' => 'victual-label-worker', 'subject' => 'subject-worker', 'id' => '6bf29472-702f-4e4f-a8c6-d7d63a8720f9'
	];
	private const RENDERER = [
		'client_id' => 'victual-label-renderer', 'subject' => 'subject-renderer', 'id' => '8c62c043-dd0c-4966-bdf6-20699470baa1'
	];
	private const CLIENT = [
		'enabled' => true, 'protocol' => 'openid-connect', 'clientAuthenticatorType' => 'federated-jwt',
		'publicClient' => false, 'serviceAccountsEnabled' => true, 'standardFlowEnabled' => false,
		'directAccessGrantsEnabled' => false, 'implicitFlowEnabled' => false,
		'attributes' => ['jwt.credential.issuer' => 'kubernetes', 'jwt.credential.sub' => 'system:serviceaccount:demo:worker']
	];

	private int $account;
	private WorkloadProvider $http;
	private WorkloadDisabler $worker;

	protected function setUp(): void
	{
		self::Pdo()->beginTransaction();
		self::Pdo()->exec("SELECT victual_auth.add_package_version('sync', 1, ARRAY['TASKS_READ'])");
		$this->account = (int)self::Pdo()->query("INSERT INTO victual_auth.service_accounts (name) VALUES ('sync') RETURNING id")->fetchColumn();
		$this->http = new WorkloadProvider();
		$this->worker = new WorkloadDisabler(self::Pdo(), $this->http, self::$directory . '/assertion');
		file_put_contents(self::$directory . '/assertion', "the-assertion\n");
	}

	protected function tearDown(): void
	{
		self::Pdo()->rollBack();
	}

	private function Bind(array $target, bool $revoked = true, string $issuer = self::ISSUER): void
	{
		$insert = self::Pdo()->prepare("INSERT INTO victual_auth.service_credentials
			(service_account_id, issuer, client_id, subject, package, version)
			VALUES (?, ?, ?, ?, 'sync', 1) RETURNING id");
		$insert->execute([$this->account, $issuer, $target['client_id'], $target['subject']]);
		if ($revoked)
		{
			self::Pdo()->prepare('UPDATE victual_auth.service_credentials SET revoked_at = now() WHERE id = ?')
				->execute([$insert->fetchColumn()]);
		}
	}

	private static function Representation(array $target): array
	{
		return ['id' => $target['id'], 'clientId' => $target['client_id']] + self::CLIENT;
	}

	private function Failure(array $targets): void
	{
		try
		{
			$this->worker->Reconcile($targets);
			self::fail('The worker did not signal a failed revocation');
		}
		catch (\RuntimeException $error)
		{
			self::assertSame('Could not confirm every revoked workload is disabled', $error->getMessage());
			self::assertNull($error->getPrevious());
		}
	}

	public function testOnlyExactRevokedBindingsReachKeycloak(): void
	{
		$this->Bind(self::WORKER, false);
		$this->Bind(self::RENDERER, true, 'https://other.example/realms/victual');
		$this->worker->Reconcile([self::WORKER, self::RENDERER]);
		self::Pdo()->exec('UPDATE victual_auth.service_accounts SET revoked_at = now() WHERE id = ' . $this->account);
		$this->worker->Reconcile([['subject' => 'other'] + self::WORKER, self::RENDERER]);
		$this->worker->Reconcile([['client_id' => 'other'] + self::WORKER]);
		self::assertSame([], $this->http->calls);

		$client = self::Representation(self::WORKER);
		$subject = ['id' => self::WORKER['subject']];
		$disabled = ['enabled' => false] + $client;
		$this->http->replies = [$client, $subject, [], $disabled, $disabled, $subject];
		$this->worker->Reconcile([self::WORKER, self::RENDERER]);
		file_put_contents(self::$directory . '/assertion', "replacement\n");
		$this->worker->Reconcile([self::WORKER]);

		$origin = substr(OAuthSettings::DiscoveryUrl(), 0, -strlen(self::DISCOVERY_PATH));
		$url = $origin . '/admin/realms/victual/clients/' . self::WORKER['id'];
		$post = static fn (string $assertion) => ['POST', $origin . '/realms/victual/protocol/openid-connect/token', [
			'grant_type' => 'client_credentials', 'client_id' => 'victual-workload-disabler',
			'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $assertion
		]];
		$get = ['GET', $url, 'operator-token', 200, null];
		$user = ['GET', $url . '/service-account-user', 'operator-token', 200, null];
		self::assertSame([
			$post('the-assertion'), $get, $user, ['PUT', $url, 'operator-token', 204, ['enabled' => false]], $get,
			$post('replacement'), $get, $user
		], $this->http->calls);
	}

	public function testAServiceCredentialRevocationIsRetriedAndDoesNotBlockOtherWorkloads(): void
	{
		$this->Bind(self::WORKER);
		$this->Bind(self::RENDERER);
		$worker = self::Representation(self::WORKER);
		$user = ['id' => self::WORKER['subject']];
		$renderer = self::Representation(self::RENDERER);
		$this->http->replies = [
			$worker, $user, new \RuntimeException('provider error containing a secret'),
			$renderer, ['id' => self::RENDERER['subject']], [], ['enabled' => false] + $renderer
		];
		$this->Failure([self::WORKER, self::RENDERER]);
		self::assertSame([], $this->http->replies);
		$this->http->replies = [$worker, $user, [], $worker];
		$this->Failure([self::WORKER]);
		$this->http->replies = [$worker, $user, [], ['enabled' => false] + $worker];
		$this->worker->Reconcile([self::WORKER]);
		self::assertSame([], $this->http->replies);
	}

	public function testAChangedIdentityOrInteractiveClientIsNeverDisabled(): void
	{
		$this->Bind(self::WORKER);
		$client = self::Representation(self::WORKER);
		foreach ([
			['id' => self::RENDERER['id']], ['clientId' => 'renamed'], ['standardFlowEnabled' => true],
			['serviceAccountsEnabled' => false], ['clientAuthenticatorType' => 'client-secret'],
			['enabled' => 'false'], ['attributes' => []],
			['attributes' => ['oauth2.device.authorization.grant.enabled' => 'true'] + $client['attributes']]
		] as $changes)
		{
			$this->http->replies = [$changes + $client];
			$this->Failure([self::WORKER]);
		}
		$this->http->replies = [$client, ['id' => 'different-subject']];
		$this->Failure([self::WORKER]);
		self::assertNotContains('PUT', array_column($this->http->calls, 0));
	}

	public function testMissingCredentialsFailWithoutSendingAnAdminRequest(): void
	{
		$this->Bind(self::WORKER);
		$this->http->token = [];
		$this->Failure([self::WORKER]);
		file_put_contents(self::$directory . '/assertion', '');
		$this->Failure([self::WORKER]);
		self::assertSame(['POST'], array_column($this->http->calls, 0));
	}

	public function testAllConfigurationIsCheckedBeforeSendingAnyRequest(): void
	{
		$this->Bind(self::WORKER);
		foreach ([
			[], ['key' => self::WORKER], [self::WORKER, self::WORKER], [null],
			[self::WORKER, ['id' => '../admin'] + self::RENDERER],
			[['url' => 'https://other.example'] + self::WORKER],
			[['client_id' => WorkloadDisabler::CLIENT_ID] + self::WORKER],
			[['client_id' => 'victual-registration-adapter'] + self::WORKER],
			[['subject' => ''] + self::WORKER], [['subject' => 123] + self::WORKER]
		] as $targets)
		{
			try
			{
				$this->worker->Reconcile($targets);
				self::fail('Accepted an invalid deployment');
			}
			catch (\InvalidArgumentException)
			{
				self::assertSame([], $this->http->calls);
			}
		}
	}
}

final class WorkloadProvider extends ProviderHttp
{
	public array $calls = [];
	public array $replies = [];
	public array $token = ['access_token' => 'operator-token'];

	public function Post(string $url, array $fields): array
	{
		$this->calls[] = ['POST', $url, $fields];
		return $this->token;
	}

	public function Send(string $method, string $url, string $token, int $expectedStatus, ?array $body = null): array
	{
		$this->calls[] = [$method, $url, $token, $expectedStatus, $body];
		$answer = array_shift($this->replies);
		return $answer instanceof \Throwable ? throw $answer : $answer;
	}
}
