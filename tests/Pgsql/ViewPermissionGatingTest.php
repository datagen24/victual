<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Slim\Exception\HttpException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\BatteriesApiController;
use Victual\Controllers\Api\CalendarApiController;
use Victual\Controllers\Api\ChoresApiController;
use Victual\Controllers\Api\TasksApiController;
use Victual\Controllers\BatteriesController;
use Victual\Controllers\CalendarController;
use Victual\Controllers\EquipmentController;
use Victual\Controllers\GenericEntityController;
use Victual\Controllers\Users\User;
use Victual\Services\ApiKeyService;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * Issue #521 (M21, part of #487): six controllers served GET routes with no permission
 * check at all - BatteriesController's seven page routes, BatteriesApiController's
 * Current/BatteryDetails, CalendarController::Overview, CalendarApiController's
 * Ical/IcalSharingLink, GenericEntityController's userentities/userfields/userobjects
 * pages, and EquipmentController's Overview/EditForm. Migration 0299 adds three new
 * permission leaves (BATTERIES_VIEW, CALENDAR_VIEW, EQUIPMENT_VIEW), nested under their
 * parent exactly as STOCK_PRICES_VIEW nests under STOCK_PURCHASE (migrations/0281),
 * and the controllers now check them (or, for the two GenericEntityController entities
 * that already had a write policy, the write policy's own permission(s) - see
 * GenericEntityController::CheckViewPermission()'s docblock).
 *
 * This reverses ADR-0018's "no view leaf" clause for batteries, equipment and custom
 * entities; ADR-0035 (docs/adr/0035-batteries-equipment-calendar-and-custom-entities-require-view-permissions.md)
 * records that decision and supersedes the clause, and tests/Pgsql/HouseholdPagesTest.php
 * now pins the new policy.
 */
class ViewPermissionGatingTest extends PgsqlSchemaTestCase
{
	private static PDO $db;
	private static \DI\Container $container;
	private static BatteriesController $batteries;
	private static BatteriesApiController $batteriesApi;
	private static CalendarController $calendar;
	private static CalendarApiController $calendarApi;
	private static EquipmentController $equipment;
	private static GenericEntityController $generic;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();

		$_SERVER['HTTP_HOST'] ??= 'localhost';

		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));

		self::$batteries = new BatteriesController(self::$container);
		self::$batteriesApi = new BatteriesApiController(self::$container);
		self::$calendar = new CalendarController(self::$container);
		self::$calendarApi = new CalendarApiController(self::$container);
		self::$equipment = new EquipmentController(self::$container);
		self::$generic = new GenericEntityController(self::$container);

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'view-gating-caller', 'fixture')");

		self::$db->exec("INSERT INTO batteries (id, name, active) VALUES (501, 'Gating battery', 1)");
		self::$db->exec("INSERT INTO equipment (id, name) VALUES (501, 'Gating equipment')");
		self::$db->exec("INSERT INTO userentities (id, name, caption) VALUES (501, 'gatingentity', 'Gating entity')");
		self::$db->exec("INSERT INTO userfields (id, entity, name, caption, type) VALUES (501, 'batteries', 'gatingfield', 'Gating field', 'text-single-line')");
	}

	private static function request(string $method = 'GET', array $query = [])
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/');
		return $query === [] ? $request : $request->withQueryParams($query);
	}

	private function expectStatus(callable $work, int $expected, string $message)
	{
		try
		{
			$response = $work();
			$actual = $response->getStatusCode();
		}
		catch (HttpException $e)
		{
			$actual = $e->getCode();
			$response = null;
		}
		self::assertSame($expected, $actual, "$message: expected $expected, got $actual " . ($response === null ? '' : (string)$response->getBody()));
		return $response;
	}

	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		$stmt = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');
		foreach ($names as $name)
		{
			$stmt->execute([$name]);
		}
	}

	public function testBatteriesPageRoutesRefuseWithoutGrantAndSucceedWithBatteriesView(): void
	{
		self::grant([]);

		$this->expectStatus(fn () => self::$batteries->BatteriesList(self::request(), new Response(), []), 403, 'BatteriesList refuses no grants');
		$this->expectStatus(fn () => self::$batteries->BatteriesSettings(self::request(), new Response(), []), 403, 'BatteriesSettings refuses no grants');
		$this->expectStatus(fn () => self::$batteries->BatteryEditForm(self::request(), new Response(), ['batteryId' => 'new']), 403, 'BatteryEditForm refuses no grants');
		$this->expectStatus(fn () => self::$batteries->Journal(self::request(), new Response(), []), 403, 'Journal refuses no grants');
		$this->expectStatus(fn () => self::$batteries->Overview(self::request(), new Response(), []), 403, 'Overview refuses no grants');
		$this->expectStatus(fn () => self::$batteries->TrackChargeCycle(self::request(), new Response(), []), 403, 'TrackChargeCycle refuses no grants');

		self::grant(['BATTERIES_VIEW']);

		$this->expectStatus(fn () => self::$batteries->BatteriesList(self::request(), new Response(), []), 200, 'BatteriesList allowed with BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->BatteriesSettings(self::request(), new Response(), []), 200, 'BatteriesSettings allowed with BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->BatteryEditForm(self::request(), new Response(), ['batteryId' => 'new']), 200, 'BatteryEditForm allowed with BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->Journal(self::request(), new Response(), []), 200, 'Journal allowed with BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->Overview(self::request(), new Response(), []), 200, 'Overview allowed with BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->TrackChargeCycle(self::request(), new Response(), []), 200, 'TrackChargeCycle allowed with BATTERIES_VIEW');
	}

	public function testBatteriesApiRefusesWithoutGrantAndSucceedsWithBatteriesRead(): void
	{
		self::grant([]);

		$this->expectStatus(fn () => self::$batteriesApi->Current(self::request(), new Response(), []), 403, 'Current refuses no grants');
		$this->expectStatus(fn () => self::$batteriesApi->BatteryDetails(self::request(), new Response(), ['batteryId' => 501]), 403, 'BatteryDetails refuses no grants');

		self::grant(['BATTERIES_READ']);

		$this->expectStatus(fn () => self::$batteriesApi->Current(self::request(), new Response(), []), 200, 'Current allowed with BATTERIES_READ');
		$this->expectStatus(fn () => self::$batteriesApi->BatteryDetails(self::request(), new Response(), ['batteryId' => 501]), 200, 'BatteryDetails allowed with BATTERIES_READ');
	}

	public function testHouseholdReadsAndChoreActionsAreIndependent(): void
	{
		$chores = new ChoresApiController(self::$container);
		$tasks = new TasksApiController(self::$container);
		$post = self::request('POST')->withParsedBody([])->withHeader('Content-Type', 'application/json');
		$assign = fn () => $chores->CalculateNextExecutionAssignments($post, new Response(), []);
		$merge = fn () => $chores->MergeChores($post, new Response(), ['choreIdToKeep' => 9811, 'choreIdToRemove' => 9812]);
		$current = fn () => $chores->Current(self::request(), new Response(), []);
		$list = fn () => $tasks->Current(self::request(), new Response(), []);

		self::grant(['CHORES_READ', 'TASKS_READ']);
		$this->expectStatus($current, 200, 'A direct chore read lists chores');
		$this->expectStatus($list, 403, 'The task response embeds categories');
		$this->expectStatus($assign, 403, 'Reading chores cannot recalculate assignments');
		self::grant(['CHORES_ASSIGN', 'TASKS_READ', 'TASK_CATEGORIES_READ']);
		$this->expectStatus($list, 200, 'Direct task reads suffice');
		$this->expectStatus($assign, 204, 'The assignment action needs no parent');
		$this->expectStatus($current, 403, 'Assignment cannot list chores');

		self::$db->exec("INSERT INTO chores (id, name, period_type) VALUES (9811, 'Keep', 'daily'), (9812, 'Remove', 'daily')");
		$this->expectStatus($merge, 403, 'Assignment cannot merge chores');
		self::assertSame(2, (int)self::$db->query('SELECT count(*) FROM chores WHERE id IN (9811, 9812)')->fetchColumn());
		self::grant(['CHORES_MERGE']);
		$this->expectStatus($assign, 403, 'Merge cannot recalculate assignments');
		$this->expectStatus($merge, 204, 'Merge works with its own grant');
		self::assertSame(0, (int)self::$db->query('SELECT count(*) FROM chores WHERE id = 9812')->fetchColumn());
	}

	public function testEquipmentPageRoutesRefuseWithoutGrantAndSucceedWithEquipmentView(): void
	{
		self::grant([]);

		$this->expectStatus(fn () => self::$equipment->Overview(self::request(), new Response(), []), 403, 'Overview refuses no grants');
		$this->expectStatus(fn () => self::$equipment->EditForm(self::request(), new Response(), ['equipmentId' => 'new']), 403, 'EditForm refuses no grants');

		self::grant(['EQUIPMENT_VIEW']);

		$this->expectStatus(fn () => self::$equipment->Overview(self::request(), new Response(), []), 200, 'Overview allowed with EQUIPMENT_VIEW');
		$this->expectStatus(fn () => self::$equipment->EditForm(self::request(), new Response(), ['equipmentId' => 'new']), 200, 'EditForm allowed with EQUIPMENT_VIEW');
	}

	public function testCalendarPageRefusesWithoutGrantAndSucceedsWithCalendarView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$calendar->Overview(self::request(), new Response(), []), 403, 'Overview refuses no grants');

		self::grant(['CALENDAR_VIEW']);
		$this->expectStatus(fn () => self::$calendar->Overview(self::request(), new Response(), []), 200, 'Overview allowed with CALENDAR_VIEW');
	}

	public function testIcalSharingLinkRequiresCalendarViewToCreateOrView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$calendarApi->IcalSharingLink(self::request(), new Response(), []), 403, 'IcalSharingLink refuses no grants');

		self::grant(['CALENDAR_VIEW']);
		$this->expectStatus(fn () => self::$calendarApi->IcalSharingLink(self::request(), new Response(), []), 200, 'IcalSharingLink allowed with CALENDAR_VIEW');
	}

	/**
	 * Only a request authenticated by a sharing key may skip the personal
	 * CALENDAR_VIEW check. A secret alongside a different credential grants nothing.
	 */
	public function testOnlyAnAuthenticatedSharingKeyCanReadIcalWithoutCalendarView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$calendarApi->Ical(self::request(), new Response(), []), 403, 'Ical refuses session access with no grants');

		$secret = ApiKeyService::GetInstance()->GetOrCreateApiKey(ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL);

		self::grant([]);
		$feed = fn () => self::$calendarApi->Ical(self::request('GET', ['secret' => $secret]), new Response(), []);
		$this->expectStatus($feed, 403, 'A secret cannot augment a session');
		$keys = ApiKeyService::GetInstance();
		$keys->SetActingApiKey($keys->FindValidApiKey($secret, [ApiKeyService::API_KEY_TYPE_SPECIAL_PURPOSE_CALENDAR_ICAL]));
		try
		{
			$this->expectStatus($feed, 200, 'A calendar sharing key grants access to the feed');
		}
		finally
		{
			$keys->SetActingApiKey(null);
		}

		$this->expectStatus(fn () => self::$calendarApi->Ical(self::request('GET', ['secret' => 'not-a-real-secret']), new Response(), []), 403, 'An invalid secret does not bypass the permission check');

		self::grant(['CALENDAR_VIEW']);
		$this->expectStatus(fn () => self::$calendarApi->Ical(self::request(), new Response(), []), 200, 'Ical allowed via session access with CALENDAR_VIEW');
	}

	public function testGenericEntityPagesCheckTheirOwnOperationAndReads(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$generic->UserentitiesList(self::request(), new Response(), []), 403, 'UserentitiesList refuses no grants');
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 'new']), 403, 'UserentityEditForm refuses no grants');
		$this->expectStatus(fn () => self::$generic->UserfieldsList(self::request(), new Response(), []), 403, 'UserfieldsList refuses no grants');
		$this->expectStatus(fn () => self::$generic->UserfieldEditForm(self::request(), new Response(), ['userfieldId' => 'new']), 403, 'UserfieldEditForm refuses no grants');
		$this->expectStatus(fn () => self::$generic->UserobjectsList(self::request(), new Response(), ['userentityName' => 'gatingentity']), 403, 'UserobjectsList refuses no grants');
		$this->expectStatus(fn () => self::$generic->UserobjectEditForm(self::request(), new Response(), ['userentityName' => 'gatingentity', 'userobjectId' => 'new']), 403, 'UserobjectEditForm refuses no grants');

		self::grant(['USERENTITIES_READ']);
		$this->expectStatus(fn () => self::$generic->UserentitiesList(self::request(), new Response(), []), 200, 'definition reader');
		$this->expectStatus(fn () => self::$generic->UserfieldsList(self::request(), new Response(), []), 403, 'missing field read');
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 'new']), 403, 'missing create');
		self::grant(['USERENTITIES_CREATE']);
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 'new']), 200, 'create only');
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 501]), 403, 'create cannot edit');
		self::grant(['USERENTITIES_UPDATE']);
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 501]), 403, 'edit cannot disclose an unreadable row');

		$reads = ['USERENTITIES_READ', 'USERFIELDS_READ'];
		self::grant([...$reads, 'USERFIELDS_UPDATE']);
		$this->expectStatus(fn () => self::$generic->UserfieldsList(self::request(), new Response(), []), 200, 'field reader');
		$this->expectStatus(fn () => self::$generic->UserfieldEditForm(self::request(), new Response(), ['userfieldId' => 501]), 200, 'field editor');
		$this->expectStatus(fn () => self::$generic->UserfieldEditForm(self::request(), new Response(), ['userfieldId' => 'new']), 403, 'update cannot create');

		$args = ['userentityName' => 'gatingentity', 'userobjectId' => 'new'];
		self::grant([...$reads, 'USEROBJECTS_CREATE']);
		$this->expectStatus(fn () => self::$generic->UserobjectsList(self::request(), new Response(), $args), 403, 'missing row read');
		$this->expectStatus(fn () => self::$generic->UserobjectEditForm(self::request(), new Response(), $args), 403, 'missing field value write');
		self::grant([...$reads, 'USEROBJECTS_CREATE', 'USERFIELD_VALUES_UPDATE']);
		$this->expectStatus(fn () => self::$generic->UserobjectEditForm(self::request(), new Response(), $args), 200, 'can write both parts');

		self::grant(['MASTER_DATA_EDIT', 'ADMIN']);
		$this->expectStatus(fn () => self::$generic->UserentitiesList(self::request(), new Response(), []), 200, 'UserentitiesList allowed with MASTER_DATA_EDIT and ADMIN');
		$this->expectStatus(fn () => self::$generic->UserentityEditForm(self::request(), new Response(), ['userentityId' => 'new']), 200, 'UserentityEditForm allowed with MASTER_DATA_EDIT and ADMIN');
		$this->expectStatus(fn () => self::$generic->UserfieldsList(self::request(), new Response(), []), 200, 'UserfieldsList allowed with MASTER_DATA_EDIT and ADMIN');
		$this->expectStatus(fn () => self::$generic->UserfieldEditForm(self::request(), new Response(), ['userfieldId' => 'new']), 200, 'UserfieldEditForm allowed with MASTER_DATA_EDIT and ADMIN');
		$this->expectStatus(fn () => self::$generic->UserobjectEditForm(self::request(), new Response(), ['userentityName' => 'gatingentity', 'userobjectId' => 'new']), 200, 'UserobjectEditForm allowed with MASTER_DATA_EDIT and ADMIN');

		// ADMIN alone resolves to MASTER_DATA_EDIT through permission_tree, so it is
		// sufficient on its own too.
		self::grant(['ADMIN']);
		$this->expectStatus(fn () => self::$generic->UserentitiesList(self::request(), new Response(), []), 200, 'UserentitiesList allowed with ADMIN alone');
	}

	/** POST /api/batteries/{id}/charge as the fixture caller; returns the response. */
	private function trackCharge(int $expectedStatus, string $message)
	{
		$request = self::request('POST')->withParsedBody([])->withHeader('Content-Type', 'application/json');

		return $this->expectStatus(fn () => self::$batteriesApi->TrackChargeCycle($request, new Response(), ['batteryId' => 501]), $expectedStatus, $message);
	}

	/**
	 * Issue #908 (maintainer decision 2026-10-18): a write-only caller, holding
	 * BATTERIES_TRACK_CHARGE_CYCLE without BATTERIES_READ, may track a charge and gets back only
	 * the new cycle's id. With BATTERIES_READ it gets the full row, and with neither the write
	 * is refused.
	 */
	public function testTrackingAChargeWithoutBatteriesViewReturnsOnlyTheNewCycleId(): void
	{
		self::grant([]);
		$this->trackCharge(403, 'tracking refuses no grants');

		self::grant(['BATTERIES_TRACK_CHARGE_CYCLE']);
		$receipt = json_decode((string)$this->trackCharge(200, 'tracking is allowed without BATTERIES_READ')->getBody(), true);
		$latest = (int)self::$db->query('SELECT max(id) FROM battery_charge_cycles WHERE battery_id = 501')->fetchColumn();
		self::assertSame(['id' => $latest], $receipt, 'a caller without BATTERIES_READ gets the new cycle id and nothing else');

		self::grant(['BATTERIES_TRACK_CHARGE_CYCLE', 'BATTERIES_READ']);
		$row = json_decode((string)$this->trackCharge(200, 'tracking with BATTERIES_READ')->getBody(), true);
		self::assertSame((int)self::$db->query('SELECT max(id) FROM battery_charge_cycles WHERE battery_id = 501')->fetchColumn(), $row['id']);
		self::assertSame(501, $row['battery_id'], 'a caller with BATTERIES_READ gets the full row');
		self::assertArrayHasKey('tracked_time', $row);
	}

	/**
	 * Issue #908: undo keeps its own permission. A caller holding only
	 * BATTERIES_UNDO_CHARGE_CYCLE undoes a cycle by the id a write-only tracker received, and
	 * gets the empty success it always got.
	 */
	public function testAnUndoOnlyCallerUndoesACycleByItsReceiptId(): void
	{
		self::grant(['BATTERIES_TRACK_CHARGE_CYCLE']);
		$id = json_decode((string)$this->trackCharge(200, 'a write-only tracker tracks a charge')->getBody(), true)['id'];

		self::grant(['BATTERIES_UNDO_CHARGE_CYCLE']);
		$this->expectStatus(fn () => self::$batteriesApi->UndoChargeCycle(self::request('POST'), new Response(), ['chargeCycleId' => $id]), 204, 'undo is allowed without BATTERIES_READ');
		self::assertSame(1, (int)self::$db->query("SELECT undone FROM battery_charge_cycles WHERE id = $id")->fetchColumn(), 'and the cycle is undone');

		self::grant([]);
		$this->expectStatus(fn () => self::$batteriesApi->UndoChargeCycle(self::request('POST'), new Response(), ['chargeCycleId' => $id]), 403, 'undo refuses no grants');
	}
}

