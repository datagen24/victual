<?php

namespace Victual\Tests\Pgsql;

use PDO;
use Slim\Exception\HttpException;
use Slim\Http\Factory\DecoratedResponseFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Victual\Services\ApplicationService;
use Victual\Services\PermissionCatalog;
use Victual\Services\TasksService;
use Victual\Services\Time\Instant;
use Victual\Services\UsersService;
use Victual\Controllers\BatteriesController;
use Victual\Controllers\Api\RolesApiController;
use Victual\Controllers\Api\UsersApiController;
use Victual\Controllers\CalendarController;
use Victual\Controllers\ChoresController;
use Victual\Controllers\ConsumptionInboxController;
use Victual\Controllers\ConsumptionRefillsController;
use Victual\Controllers\EquipmentController;
use Victual\Controllers\GenericEntityController;
use Victual\Controllers\LabelPrintJobsController;
use Victual\Controllers\LabelTemplatesController;
use Victual\Controllers\LoginController;
use Victual\Controllers\SystemController;
use Victual\Controllers\TasksController;
use Victual\Controllers\UsersController;
use Victual\Tests\Support\AssertsPagePermissions;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\Subprocess;

/**
 * The household Blade page controllers - chores, batteries, tasks, equipment, the
 * calendar, the user-defined entity system, user management, the label designer's two
 * pages, the login form and the application-level pages - rendered by calling each
 * controller method directly, the way tests/Pgsql/MealPlanRedactionTest.php and
 * RbacTest::testRoleUiRendersAndEscapesNames() do.
 *
 * What these pages promise is on their routes in routes.php and in
 * docs/manual/using-victual: a list page lists the rows of its entity, an overview page
 * says which of them are due, a journal lists what was tracked, a form carries the row it
 * edits. So every assertion here is "the row the page is about reaches the page, and a row
 * that must not reach it does not" - the rendered id of the table row, never its wording.
 *
 * Which pages check a permission and which do not is not an accident this test should
 * paper over. Until 2026-09-29, docs/plans/19-rbac.md's Executed section said in so many
 * words that "Batteries, equipment and custom entities retain their previous read policy;
 * this wave does not add view leaves for them" - a deliberate choice
 * docs/adr/0018-role-grants-and-domain-reads.md recorded, not an oversight, and this class
 * used to pin it with tests asserting those pages (plus the calendar page, never
 * addressed by that record at all) reachable by a caller holding no permissions.
 *
 * PR #630's derived route sweep (issue #521, part of #487) found that "retains its
 * previous read policy" meant no permission check whatsoever, and
 * docs/adr/0035-batteries-equipment-calendar-and-custom-entities-require-view-permissions.md
 * (2026-09-29) supersedes that clause: batteries, equipment and the calendar page now
 * require BATTERIES_VIEW/EQUIPMENT_VIEW/CALENDAR_VIEW, and the custom-entity pages require
 * the same MASTER_DATA_EDIT/ADMIN their matching write path already required. So the
 * battery, equipment and userentity pages are now asserted refused for a caller holding no
 * permissions and reachable once granted the leaf/permission their controller checks, and
 * the calendar's event list is asserted to keep shrinking with the caller's other view
 * leaves once CALENDAR_VIEW itself is held.
 *
 * Every fixture date is pinned. The three that cannot be (a chore due *today*, a battery
 * due *today*, a task due *today*) are built from date('Y-m-d') at fixture time, which is
 * the only way to express "today" at all.
 */
class HouseholdPagesTest extends PgsqlSchemaTestCase
{
	use AssertsPagePermissions;

	/** Far enough in the past that no "due soon" window and no journal cut-off can reach it. */
	private const LONG_AGO = '2020-01-01 09:00:00';

	private static PDO $db;
	private static \DI\Container $container;
	private static ChoresController $chores;
	private static BatteriesController $batteries;
	private static TasksController $tasks;
	private static SystemController $system;
	private static GenericEntityController $generic;
	private static UsersController $users;
	private static LabelTemplatesController $labelTemplates;
	private static LabelPrintJobsController $labelPrintJobs;
	private static EquipmentController $equipment;
	private static LoginController $login;
	private static CalendarController $calendar;
	private static ConsumptionInboxController $inbox;
	private static ConsumptionRefillsController $refills;

	/** @var array<string, int> Fixture row ids by the name they were inserted under. */
	private static array $ids = [];

	private static string $today;

	/** Builds the container and the page controllers, creates two users and seeds the chore, battery, task, equipment, user entity, label template and full-stack caller fixtures. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$today = date('Y-m-d');

		// UrlManager builds every link from the request host, which a CLI process has not
		// got; without this the pages render "http:/..." and Root()'s redirect cannot be
		// compared against anything.
		$_SERVER['HTTP_HOST'] ??= 'localhost';

		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		// VICTUAL_BASE_URL, not '' - app.php:… builds the container's UrlManager from the
		// setting, and the redirect targets these routes return are what it constructs.
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(VICTUAL_BASE_URL));

		self::$chores = new ChoresController(self::$container);
		self::$batteries = new BatteriesController(self::$container);
		self::$tasks = new TasksController(self::$container);
		self::$system = new SystemController(self::$container);
		self::$generic = new GenericEntityController(self::$container);
		self::$users = new UsersController(self::$container);
		self::$labelTemplates = new LabelTemplatesController(self::$container);
		self::$labelPrintJobs = new LabelPrintJobsController(self::$container);
		self::$equipment = new EquipmentController(self::$container);
		self::$login = new LoginController(self::$container);
		self::$calendar = new CalendarController(self::$container);
		self::$inbox = new ConsumptionInboxController(self::$container);
		self::$refills = new ConsumptionRefillsController(self::$container);

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'household-caller', 'fixture')");
		// A second user, so the user list and the permission page have somebody other than
		// the caller to render - and something to be a negative control against.
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9001, 'household-other', 'fixture')");

		self::seedChores();
		self::seedBatteries();
		self::seedTasks();
		self::seedEquipmentAndUserEntities();
		self::seedLabelTemplates();
		self::seedFullStackCallers();
	}

	/**
	 * The identities and the printer the subprocess scenarios need. A request through the
	 * real stack is authenticated by a session row, and the acting user is whoever that
	 * row names - not the harness process's own 9000.
	 */
	private static function seedFullStackCallers(): void
	{
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9010, 'household-entry-admin', 'fixture'), (9011, 'household-entry-narrow', 'fixture')");
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9010, ' . (int)self::$db->query("SELECT id FROM roles WHERE code = 'ADMIN'")->fetchColumn() . ')');
		// USERS_EDIT_SELF alone: a real identity that holds none of the leaves any entry
		// page is gated on, so every one of them falls back to /about for this caller.
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9011, id FROM permission_hierarchy WHERE name = 'USERS_EDIT_SELF'");
		self::$db->exec("INSERT INTO sessions(session_key, user_id, expires) VALUES ('" . \Victual\Services\SessionService::HashKey('household-entry-admin') . "', 9010, now() + interval '1 day'), ('" . \Victual\Services\SessionService::HashKey('household-entry-narrow') . "', 9011, now() + interval '1 day')");

		// One configured, active, default printer, which is what makes the label print
		// widget render at all.
		self::$db->exec("INSERT INTO label_workers (id, name, configuration_mode, active) VALUES (9100, 'household-worker', 'declared', 1)");
		self::$db->exec("INSERT INTO label_drivers (driver_id, schema_version, contract_version, connection_types, discriminator_properties, combination_binding, settings_schemas, capability_document, registered_by_worker_id)
			VALUES ('household-driver', '1', 1, '[]'::jsonb, '[]'::jsonb, '{}'::jsonb, '{}'::jsonb, '{}'::jsonb, 9100)");
		self::$db->exec("INSERT INTO label_printers (name, active, is_default, worker_id, driver_id, driver_schema_version, connection, connection_type, model, settings, settings_validated_at)
			VALUES ('Household label printer', 1, 1, 9100, 'household-driver', '1', 'usb://household', 'usb', 'HH-1', '{}'::jsonb, now())");
	}

	/**
	 * Chores whose next execution is pinned through `rescheduled_date`, which
	 * chores_current honours ahead of every period calculation, plus one chore that has
	 * never been executed and one that has.
	 */
	private static function seedChores(): void
	{
		$insert = self::$db->prepare('INSERT INTO chores (name, period_type, period_interval, start_date, rescheduled_date, active, track_date_only)
			VALUES (?, ?, 1, ?, ?, ?, 0) RETURNING id');

		$rows = [
			// name, period_type, start_date, rescheduled_date, active
			['Chore overdue', 'daily', self::LONG_AGO, self::LONG_AGO, 1],
			['Chore due today', 'daily', self::LONG_AGO, self::$today . ' 23:59:59', 1],
			['Chore due soon', 'daily', self::LONG_AGO, date('Y-m-d', strtotime('+3 days')) . ' 12:00:00', 1],
			// No rescheduled_date and no log row: chores_current falls back to start_date.
			['Chore never executed', 'daily', self::LONG_AGO, null, 1],
			['Chore executed once', 'daily', self::LONG_AGO, null, 1],
			// The negative control for every page that lists "current" chores.
			['Chore retired', 'daily', self::LONG_AGO, self::LONG_AGO, 0],
		];

		foreach ($rows as $row)
		{
			$insert->execute([$row[0], $row[1], $row[2], $row[3], $row[4]]);
			self::$ids[$row[0]] = (int)$insert->fetchColumn();
		}

		// One execution long ago (outside the journal's 12 month default) and one today
		// (inside it), so the journal's months filter has both sides to distinguish.
		$log = self::$db->prepare('INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id, undone) VALUES (?, ?, 9000, 0) RETURNING id');
		$log->execute([self::$ids['Chore executed once'], self::LONG_AGO]);
		self::$ids['log long ago'] = (int)$log->fetchColumn();
		$log->execute([self::$ids['Chore executed once'], self::$today . ' 12:00:00']);
		self::$ids['log today'] = (int)$log->fetchColumn();

		self::$db->exec("INSERT INTO userfields (entity, name, caption, type, show_as_column_in_tables) VALUES ('chores', 'chorenote', 'Chore note', 'text-single-line', 1)");
	}

	/**
	 * Batteries, whose next charge is MAX(tracked_time) + charge_interval_days, so the
	 * cycle rows below are what pin each one's due state.
	 */
	private static function seedBatteries(): void
	{
		$insert = self::$db->prepare('INSERT INTO batteries (name, charge_interval_days, active) VALUES (?, ?, ?) RETURNING id');

		foreach ([
			['Battery overdue', 30, 1],
			['Battery due today', 1, 1],
			['Battery due soon', 10, 1],
			['Battery never charged', 7, 1],
			// charge_interval_days 0 is the documented "do not track an interval" value.
			['Battery without interval', 0, 1],
			['Battery retired', 30, 0],
		] as $row)
		{
			$insert->execute($row);
			self::$ids[$row[0]] = (int)$insert->fetchColumn();
		}

		$cycle = self::$db->prepare('INSERT INTO battery_charge_cycles (battery_id, tracked_time, undone) VALUES (?, ?, 0) RETURNING id');
		$cycle->execute([self::$ids['Battery overdue'], self::LONG_AGO]);
		self::$ids['cycle long ago'] = (int)$cycle->fetchColumn();
		// Yesterday at the last second of the day plus the one day interval is today at the
		// last second of the day: due today, and not yet overdue at any hour the suite runs.
		$cycle->execute([self::$ids['Battery due today'], date('Y-m-d', strtotime('-1 days')) . ' 23:59:59']);
		self::$ids['cycle yesterday'] = (int)$cycle->fetchColumn();
		// Seven days ago on a ten day interval: three days from now, inside the five day
		// default "due soon" window.
		$cycle->execute([self::$ids['Battery due soon'], date('Y-m-d', strtotime('-7 days')) . ' 12:00:00']);
		self::$ids['cycle a week ago'] = (int)$cycle->fetchColumn();
		$cycle->execute([self::$ids['Battery without interval'], self::$today . ' 08:00:00']);
		self::$ids['cycle today'] = (int)$cycle->fetchColumn();

		self::$db->exec("INSERT INTO userfields (entity, name, caption, type, show_as_column_in_tables) VALUES ('batteries', 'batterynote', 'Battery note', 'text-single-line', 1)");
	}

	/** Seeds an active and a retired task category, five tasks (overdue, due today, due soon, no due date, already done) and a user field on tasks. */
	private static function seedTasks(): void
	{
		self::$db->exec("INSERT INTO task_categories (name, active) VALUES ('Task category active', 1), ('Task category retired', 0)");
		self::$ids['Task category active'] = (int)self::$db->query("SELECT id FROM task_categories WHERE name = 'Task category active'")->fetchColumn();
		self::$ids['Task category retired'] = (int)self::$db->query("SELECT id FROM task_categories WHERE name = 'Task category retired'")->fetchColumn();

		$insert = self::$db->prepare('INSERT INTO tasks (name, due_date, done, category_id) VALUES (?, ?, ?, ?) RETURNING id');
		foreach ([
			['Task overdue', '2020-01-01', 0],
			['Task due today', self::$today, 0],
			['Task due soon', date('Y-m-d', strtotime('+3 days')), 0],
			// A task with no due date at all: the missing optional field.
			['Task without due date', null, 0],
			// The negative control for the default task list.
			['Task already done', '2020-01-01', 1],
		] as $row)
		{
			$insert->execute([$row[0], $row[1], $row[2], self::$ids['Task category active']]);
			self::$ids[$row[0]] = (int)$insert->fetchColumn();
		}

		self::$db->exec("INSERT INTO userfields (entity, name, caption, type, show_as_column_in_tables) VALUES ('tasks', 'tasknote', 'Task note', 'text-single-line', 1)");
	}

	/** Seeds two equipment items, two user entities (one shown in the sidebar, one hidden), one object under each, and user fields on a user entity and on chores. */
	private static function seedEquipmentAndUserEntities(): void
	{
		$insert = self::$db->prepare('INSERT INTO equipment (name, description) VALUES (?, ?) RETURNING id');
		$insert->execute(['Equipment listed', 'The dishwasher']);
		self::$ids['Equipment listed'] = (int)$insert->fetchColumn();
		$insert->execute(['Equipment second', 'The oven']);
		self::$ids['Equipment second'] = (int)$insert->fetchColumn();

		self::$db->exec("INSERT INTO userentities (name, caption, description, show_in_sidebar_menu) VALUES ('householdbook', 'Household book', 'A user defined entity', 1)");
		self::$ids['householdbook'] = (int)self::$db->query("SELECT id FROM userentities WHERE name = 'householdbook'")->fetchColumn();
		self::$db->exec("INSERT INTO userentities (name, caption, description, show_in_sidebar_menu) VALUES ('hiddenbook', 'Hidden book', 'Not in the sidebar', 0)");
		self::$ids['hiddenbook'] = (int)self::$db->query("SELECT id FROM userentities WHERE name = 'hiddenbook'")->fetchColumn();

		$object = self::$db->prepare('INSERT INTO userobjects (userentity_id) VALUES (?) RETURNING id');
		$object->execute([self::$ids['householdbook']]);
		self::$ids['userobject listed'] = (int)$object->fetchColumn();
		// Belongs to the other userentity, so it must not appear under householdbook.
		$object->execute([self::$ids['hiddenbook']]);
		self::$ids['userobject elsewhere'] = (int)$object->fetchColumn();

		self::$db->exec("INSERT INTO userfields (entity, name, caption, type, show_as_column_in_tables) VALUES ('userentity-householdbook', 'bookpage', 'Book page', 'text-single-line', 1)");
		self::$ids['userfield bookpage'] = (int)self::$db->query("SELECT id FROM userfields WHERE name = 'bookpage'")->fetchColumn();
		self::$ids['userfield chorenote'] = (int)self::$db->query("SELECT id FROM userfields WHERE name = 'chorenote'")->fetchColumn();
	}

	/** Seeds two product label templates, the first with one published version that is its default. */
	private static function seedLabelTemplates(): void
	{
		$insert = self::$db->prepare("INSERT INTO label_templates (name, description, entity_kind) VALUES (?, ?, 'product') RETURNING id");
		$insert->execute(['Template listed', 'A fixture template']);
		self::$ids['Template listed'] = (int)$insert->fetchColumn();
		$insert->execute(['Template second', 'Another fixture template']);
		self::$ids['Template second'] = (int)$insert->fetchColumn();

		// A published version, so the editor renders its version list. Without one the
		// list's loop never runs, which is how a loop variable named `$version` overwrote
		// the layout's application version and answered 500 in production on 2026-10-25.
		$version = self::$db->prepare("INSERT INTO label_template_versions (template_id, version, document, document_digest, asset_ids, required_capabilities)
			VALUES (?, 1, '{}', ?, '[]', '[]') RETURNING id");
		$version->execute([self::$ids['Template listed'], str_repeat('0', 64)]);
		self::$ids['Template listed v1'] = (int)$version->fetchColumn();
		self::$db->prepare('UPDATE label_templates SET default_version_id = ? WHERE id = ?')
			->execute([self::$ids['Template listed v1'], self::$ids['Template listed']]);
	}

	// ---------------------------------------------------------------- harness helpers

	/** Resets the caller to the ADMIN role before each test so no test depends on the grants the previous one left. */
	protected function setUp(): void
	{
		parent::setUp();

		// Every test states the grant it needs; starting from ADMIN means no test depends
		// on the order the previous one left the caller in.
		self::grantRole('ADMIN');
	}

	/** Builds a PSR-7 server request, with the query parameters and parsed body when given. */
	private static function request(string $method = 'GET', array $query = [], $body = null)
	{
		$request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/page');

		if ($query !== [])
		{
			$request = $request->withQueryParams($query);
		}

		return $body === null ? $request : $request->withParsedBody($body);
	}

	/**
	 * A response of the kind the application actually hands a controller. AppFactory wraps
	 * the PSR-17 factory in slim/http's DecoratedResponseFactory, and withRedirect() -
	 * which the root and login routes return - lives on that decorator alone, so a bare
	 * Slim\Psr7\Response would make those routes a fatal error the running application
	 * never sees.
	 */
	private static function response(): \Psr\Http\Message\ResponseInterface
	{
		return (new DecoratedResponseFactory(new ResponseFactory(), new StreamFactory()))->createResponse();
	}

	/** RbacTest.php:65-71 - a permission refusal thrown above the route arrives as HttpException. */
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

	/**
	 * Replaces the caller's roles and permissions with exactly the named permissions.
	 *
	 * @param string[] $names
	 */
	private static function grant(array $names): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		$stmt = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9000, id FROM permission_hierarchy WHERE name = ?');
		foreach ($names as $name)
		{
			$stmt->execute([$name]);
		}
	}

	/** Replaces the caller's roles and permissions with the single role of the given code. */
	private static function grantRole(string $code): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		$stmt = self::$db->prepare('SELECT id FROM roles WHERE code = ?');
		$stmt->execute([$code]);
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9000, ' . (int)$stmt->fetchColumn() . ')');
	}

	/** Renders through the given controller call and returns the HTML of a 200 answer. */
	private static function render(callable $work, string $what): string
	{
		$response = $work();
		self::assertSame(200, $response->getStatusCode(), "$what answers 200");
		$html = (string)$response->getBody();
		self::assertNotSame('', $html, "$what renders a body");

		return $html;
	}

	/**
	 * Renders a page, handing back any PHP diagnostics it raised for assertion instead of
	 * letting PHPUnit's handler turn them into a failed run (phpunit.xml sets
	 * failOnWarning="true", correctly - a warning is a defect).
	 *
	 * The default mask is E_ALL rather than the weaker E_WARNING: masking this helper to a
	 * severity does not forward out-of-mask diagnostics to the handler that was installed
	 * before it, so a mask narrower than E_ALL can leave a diagnostic unassert-able and
	 * unnoticed. Asserting the full list under E_ALL is what guarantees nothing is
	 * swallowed. Callers that need to isolate a single severity (e.g. E_DEPRECATED) may
	 * still narrow it explicitly.
	 *
	 * @param int $mask The diagnostics to capture; anything else keeps reaching PHPUnit.
	 * @return array{0: string, 1: string[]}
	 */
	private static function renderCapturingWarnings(callable $work, string $what, int $mask = E_ALL): array
	{
		$warnings = [];
		set_error_handler(function (int $number, string $message) use (&$warnings): bool
		{
			$warnings[] = $message;
			return true;
		}, $mask);

		try
		{
			$html = self::render($work, $what);
		}
		finally
		{
			restore_error_handler();
		}

		return [$html, $warnings];
	}

	/** Asserts the rendered HTML contains a table row with the given id. */
	private static function assertListsRow(string $html, string $rowId, string $message): void
	{
		self::assertStringContainsString('id="' . $rowId . '"', $html, $message);
	}

	/** Asserts the rendered HTML contains no table row with the given id. */
	private static function assertOmitsRow(string $html, string $rowId, string $message): void
	{
		self::assertStringNotContainsString('id="' . $rowId . '"', $html, $message);
	}

	/**
	 * The class attribute of one rendered table row. The overview pages express
	 * "overdue"/"due today"/"due soon" by colouring the row, so that attribute is the
	 * user-visible form of the due_type the controller computes.
	 */
	private static function rowClass(string $html, string $rowId): string
	{
		self::assertSame(1, preg_match('/id="' . preg_quote($rowId, '/') . '"\s*class="([^"]*)"/', $html, $matches), "the page renders a row $rowId carrying a class");

		return $matches[1];
	}

	/**
	 * The state of one permission checkbox on the per-user permission page: whether the
	 * page says this user holds it directly and whether it says a role brings it.
	 *
	 * @return array{direct: string, inherited: string}
	 */
	private static function permissionCheckbox(string $html, string $name): array
	{
		self::assertSame(1, preg_match('/<input type="checkbox"[^>]*data-permission-name="' . $name . '"[^>]*>/s', $html, $matches), "the page renders a checkbox for $name");
		self::assertSame(1, preg_match('/data-direct="(\\d)"/', $matches[0], $direct));
		self::assertSame(1, preg_match('/data-inherited="(\\d)"/', $matches[0], $inherited));

		return ['direct' => $direct[1], 'inherited' => $inherited[1]];
	}

	/**
	 * Row counts of everything these pages could conceivably write to. A page is a read;
	 * a refusal is a read that did not happen. Neither may leave a row behind.
	 *
	 * @return array<string, int>
	 */
	private static function stateSnapshot(): array
	{
		$counts = [];
		foreach (['chores', 'chores_log', 'batteries', 'battery_charge_cycles', 'tasks', 'task_categories',
			'equipment', 'users', 'user_permissions', 'user_roles', 'userentities', 'userobjects', 'userfields',
			'userfield_values', 'sessions', 'label_templates'] as $table)
		{
			$counts[$table] = (int)self::$db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
		}

		return $counts;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('seededPageRoles')]
	public function testSeededRoleHouseholdPages(string $role): void
	{
		$admin = $role === 'ADMIN';
		$manager = $admin || $role === 'HOUSEHOLD_MANAGER';
		$adult = $manager || $role === 'ADULT';
		$participant = $adult || $role === 'CHILD';

		self::$db->beginTransaction();
		try
		{
			self::grantRole($role);
			// New users also get the definition reads as direct grants.
			UsersService::GetInstance()->GrantSelfServicePermissions(9000);
			foreach ([
				[self::$users, 'UsersList', $adult, []],
				[self::$users, 'RolesList', $adult, []],
				[self::$users, 'GroupsList', $adult, []],
				[self::$users, 'UserEditForm', $admin, ['userId' => 'new']],
				[self::$users, 'GroupEditForm', $admin, ['groupId' => 'new']],
				[self::$users, 'Services', $admin, []],
				[self::$labelPrintJobs, 'Printers', $admin, []],
				[self::$generic, 'UserfieldsList', true, []],
				[self::$generic, 'UserentitiesList', true, []],
				[self::$generic, 'UserfieldEditForm', $admin, ['userfieldId' => 'new']],
				[self::$generic, 'UserentityEditForm', $admin, ['userentityId' => 'new']],
				[self::$chores, 'ChoreEditForm', $adult, ['choreId' => 'new']],
				[self::$calendar, 'Overview', $participant, []],
				[self::$equipment, 'Overview', $adult, []],
			] as [$controller, $method, $allowed, $args])
			{
				$page = fn () => $controller->$method(self::request(), self::response(), $args);
				$this->expectStatus($page, $allowed ? 200 : 403, $role . ' ' . get_class($controller) . "::$method");
			}

			$about = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'About');
			self::assertSame($admin, str_contains($about, '<code>PostgreSQL '), 'Environment details');
			$editRole = fn () => self::$users->RoleEditForm(self::request(), self::response(), ['roleId' => 'new']);
			$editor = $this->expectStatus($editRole, $adult ? 200 : 403, 'Role editor');
			if ($adult)
			{
				self::assertSame($admin, str_contains((string)$editor->getBody(), 'id="role-save"'), 'Create roles');
			}

			foreach ([
				[self::$tasks, 'Overview', $participant, ['TASKS_MARK_COMPLETED' => true, 'TASKS_CREATE' => $adult]],
				[self::$chores, 'TrackChoreExecution', $participant, ['CHORE_TRACK_EXECUTION' => true]],
				[self::$chores, 'ChoresList', $participant, ['CHORES_UPDATE' => $adult, 'CHORES_DELETE' => $manager]],
				[self::$batteries, 'TrackChargeCycle', $adult, ['BATTERIES_TRACK_CHARGE_CYCLE' => true]],
			] as [$controller, $method, $allowed, $controls])
			{
				$page = fn () => $controller->$method(self::request(), self::response(), []);
				$response = $this->expectStatus($page, $allowed ? 200 : 403, "$role $method");
				if ($allowed)
				{
					$html = (string)$response->getBody();
					self::assertPagePermissions($html, $controls);
					if ($controller === self::$tasks)
					{
						self::assertSame($adult, str_contains($html, 'delete-task-button'), 'Delete tasks');
					}
				}
			}
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	// ---------------------------------------------------------------------- chores

	/** The chores overview marks overdue, due-today and due-soon chores with their row classes, lists never-executed and executed chores, shows the last execution instant, and omits the retired chore. */
	public function testChoresOverviewFlagsEachCurrentChoreByWhenItIsNextDue(): void
	{
		$html = self::render(fn () => self::$chores->Overview(self::request(), self::response(), []), 'GET /choresoverview');

		self::assertStringContainsString('table-danger', self::rowClass($html, 'chore-' . self::$ids['Chore overdue'] . '-row'), 'a chore whose next execution is in 2020 is overdue');
		self::assertStringContainsString('table-info', self::rowClass($html, 'chore-' . self::$ids['Chore due today'] . '-row'), 'a chore due at the end of today is due today');
		self::assertStringContainsString('table-warning', self::rowClass($html, 'chore-' . self::$ids['Chore due soon'] . '-row'), 'a chore due in three days is within the five day default window');

		// Executed and never executed are both current; what differs is the tracked time.
		self::assertListsRow($html, 'chore-' . self::$ids['Chore never executed'] . '-row', 'a chore nobody has done yet is still on the overview');
		self::assertListsRow($html, 'chore-' . self::$ids['Chore executed once'] . '-row', 'a chore that has been done is on the overview too');
		// The page carries the instant; the browser shows it in the viewer's zone (ADR-0027).
		self::assertStringContainsString(Instant::ToWire(Instant::FromWallClock(self::$today . ' 12:00:00', Instant::ServerZone(), false)), $html, 'the overview reports the pinned last execution of the chore that has one');

		self::assertOmitsRow($html, 'chore-' . self::$ids['Chore retired'] . '-row', 'an inactive chore is not something the household still owes');
	}

	/** The chores overview answers 403 without CHORES_VIEW and leaves every table as it was. */
	public function testChoresOverviewRefusesACallerWithoutChoresViewAndWritesNothing(): void
	{
		self::grant(['TASKS_VIEW']);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$chores->Overview(self::request(), self::response(), []), 403, 'GET /choresoverview without CHORES_VIEW');

		self::assertSame($before, self::stateSnapshot(), 'a refused page read leaves every table as it was');
	}

	/** The chores list hides retired chores by default and adds them, keeping the rest, when include_disabled is present. */
	public function testChoresListShowsActiveChoresAndOnlyIncludesRetiredOnesWhenAsked(): void
	{
		$default = self::render(fn () => self::$chores->ChoresList(self::request(), self::response(), []), 'GET /chores');
		self::assertStringContainsString('Chore overdue', $default);
		self::assertStringNotContainsString('Chore retired', $default, 'the master data list hides inactive chores by default');

		$withDisabled = self::render(fn () => self::$chores->ChoresList(self::request('GET', ['include_disabled' => '']), self::response(), []), 'GET /chores?include_disabled');
		self::assertStringContainsString('Chore retired', $withDisabled, 'include_disabled is presence-only, so an empty value still turns it on');
		self::assertStringContainsString('Chore overdue', $withDisabled, 'and it adds to the list rather than replacing it');
	}

	/** The chores list answers 403 for a caller with no grants. */
	public function testChoresListRefusesACallerWithoutChoresView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$chores->ChoresList(self::request(), self::response(), []), 403, 'GET /chores without CHORES_VIEW');
	}

	/** The chore edit form is populated from its chore and no other, renders with no PHP diagnostics for a chore without assignment, and the create form carries no chore. */
	public function testChoreEditFormCarriesTheChoreItEditsAndTheCreateFormCarriesNone(): void
	{
		// views/choreform.blade.php explode(',', $chore->assignment_config) on the edit
		// form used to raise a deprecation once per user in the household for a chore
		// whose assignment type is the default "no assignment" (assignment_config is
		// nullable and null in that case), and would be a TypeError once PHP removes the
		// null coercion. The chore's assignment_config is coalesced to '' before the
		// explode(), so a chore with no assignment renders clean under E_ALL.
		[$edit, $editDiagnostics] = self::renderCapturingWarnings(
			fn () => self::$chores->ChoreEditForm(self::request(), self::response(), ['choreId' => self::$ids['Chore overdue']]),
			'GET /chore/{id}',
			E_ALL
		);
		self::assertStringContainsString('Chore overdue', $edit, 'the edit form is populated from the row it edits');
		self::assertStringNotContainsString('Chore due today', $edit, 'and carries no other chore');
		self::assertSame([], $editDiagnostics, 'the edit form for a chore with no assignment renders with no PHP diagnostics');

		// Issue #249: the chore form used to carry a Grocycode block (a barcode image and a
		// download link to /chore/{id}/grocycode). ADR-0011 says the fork parses grcy: and
		// emits it never, so the block and the route are gone; neither mode links to one.
		[$create, $createDiagnostics] = self::renderCapturingWarnings(fn () => self::$chores->ChoreEditForm(self::request(), self::response(), ['choreId' => 'new']), 'GET /chore/new', E_ALL);
		self::assertStringNotContainsString('Chore overdue', $create, 'the create form starts empty');
		self::assertSame([], $createDiagnostics, 'the chore create form renders with no PHP diagnostics');
		self::assertStringNotContainsString('/grocycode', $create, 'the create form links to no Grocycode');
		self::assertStringNotContainsString('/grocycode', $edit, 'and neither does the edit form');
	}

	/** The chore create and edit forms answer 403 for a caller with no grants. */
	public function testChoreEditFormRefusesACallerWithoutChoresView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$chores->ChoreEditForm(self::request(), self::response(), ['choreId' => 'new']), 403, 'GET /chore/new without CHORES_VIEW');
		$this->expectStatus(fn () => self::$chores->ChoreEditForm(self::request(), self::response(), ['choreId' => self::$ids['Chore overdue']]), 403, 'GET /chore/{id} without CHORES_VIEW');
	}

	/** The chores journal lists executions within the months window (default twelve), and a larger, zero or invalid months value moves or resets the cut-off accordingly. */
	public function testChoresJournalListsRecentExecutionsAndTheMonthsWindowMovesTheCutOff(): void
	{
		$default = self::render(fn () => self::$chores->Journal(self::request(), self::response(), []), 'GET /choresjournal');
		self::assertListsRow($default, 'chore-execution-' . self::$ids['log today'] . '-row', 'the default window is twelve months, which reaches today');
		self::assertOmitsRow($default, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'and does not reach 2020');

		$wide = self::render(fn () => self::$chores->Journal(self::request('GET', ['months' => '120']), self::response(), []), 'GET /choresjournal?months=120');
		self::assertListsRow($wide, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'ten years reaches the 2020 execution');

		// Zero is the boundary: the cut-off becomes today's date, so only what was tracked
		// after midnight survives it.
		$zero = self::render(fn () => self::$chores->Journal(self::request('GET', ['months' => '0']), self::response(), []), 'GET /choresjournal?months=0');
		self::assertListsRow($zero, 'chore-execution-' . self::$ids['log today'] . '-row', 'months=0 still reaches what was tracked today');
		self::assertOmitsRow($zero, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'months=0 does not reach 2020');

		// A months value that is not an integer is not an error page; the route falls back
		// to its documented default rather than refusing a bookmarked URL.
		$invalid = self::render(fn () => self::$chores->Journal(self::request('GET', ['months' => 'twelve']), self::response(), []), 'GET /choresjournal?months=twelve');
		self::assertListsRow($invalid, 'chore-execution-' . self::$ids['log today'] . '-row', 'an unparseable months falls back to the twelve month default');
		self::assertOmitsRow($invalid, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'and the default still does not reach 2020');
	}

	/** The chores journal filtered by chore lists only that chore's executions. */
	public function testChoresJournalFiltersByChore(): void
	{
		$other = self::$ids['Chore overdue'];
		$filtered = self::render(fn () => self::$chores->Journal(self::request('GET', ['months' => '120', 'chore' => (string)$other]), self::response(), []), 'GET /choresjournal?chore=');
		self::assertOmitsRow($filtered, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'filtering by a chore with no executions lists none of another chore\'s');

		$mine = self::render(fn () => self::$chores->Journal(self::request('GET', ['months' => '120', 'chore' => (string)self::$ids['Chore executed once']]), self::response(), []), 'GET /choresjournal?chore=');
		self::assertListsRow($mine, 'chore-execution-' . self::$ids['log long ago'] . '-row', 'filtering by the chore that was executed lists its executions');
	}

	/** The chores journal answers 403 for a caller with no grants. */
	public function testChoresJournalRefusesACallerWithoutChoresView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$chores->Journal(self::request(), self::response(), []), 403, 'GET /choresjournal without CHORES_VIEW');
	}

	/** The chore tracking page offers active chores and the users an execution can be attributed to, and not retired chores. */
	public function testChoreTrackingOffersActiveChoresOnly(): void
	{
		$html = self::render(fn () => self::$chores->TrackChoreExecution(self::request(), self::response(), []), 'GET /choretracking');
		self::assertStringContainsString('Chore overdue', $html, 'the tracking page offers the chores that can be tracked');
		self::assertStringNotContainsString('Chore retired', $html, 'a retired chore cannot be tracked, so it is not offered');
		self::assertStringContainsString('household-caller', $html, 'and it offers the users an execution can be attributed to');
	}

	/** The chore tracking page answers 403 for a caller with no grants. */
	public function testChoreTrackingRefusesACallerWithoutChoresView(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$chores->TrackChoreExecution(self::request(), self::response(), []), 403, 'GET /choretracking without CHORES_VIEW');
	}

	/** The chores settings page renders for an administrator and answers 403 for a caller with no grants. */
	public function testChoresSettingsRendersAndIsGated(): void
	{
		self::render(fn () => self::$chores->ChoresSettings(self::request(), self::response(), []), 'GET /choressettings');

		self::grant([]);
		$this->expectStatus(fn () => self::$chores->ChoresSettings(self::request(), self::response(), []), 403, 'GET /choressettings without CHORES_VIEW');
	}

	// ------------------------------------------------------------------ grocycode

	/**
	 * Issue #249: ADR-0011 says this fork parses grcy: Grocycodes indefinitely and emits
	 * them never. Five printable-barcode routes and the stock entry label page that embedded
	 * one still minted grcy: codes after plan 32 moved every printed label onto the vctl:
	 * subsystem. They are removed; the router has no match for any of them.
	 */
	public function testNoPageRouteEmitsAGrocycode(): void
	{
		$id = (string)self::$ids['Chore overdue'];
		foreach (['/product/', '/stockentry/', '/recipe/', '/chore/', '/battery/'] as $prefix)
		{
			$answer = self::sendThroughTheStack('GET', $prefix . $id . '/grocycode', [], 'household-entry-admin');
			self::assertSame(404, $answer['status'], "GET {$prefix}{id}/grocycode is not a route");
		}

		$answer = self::sendThroughTheStack('GET', '/stockentry/' . $id . '/label', [], 'household-entry-admin');
		self::assertSame(404, $answer['status'], 'GET /stockentry/{id}/label is not a route');
	}

	// ----------------------------------------------------------- consumption inbox

	/**
	 * The consumption inbox is a shell (issue 700, ADR-0041 rule 11): the server renders no event
	 * data and the rows come from /api/consumption/events with the caller's session, so the owner-only
	 * rule is enforced in one place. A page that quietly started to embed a row would bypass it.
	 *
	 * The positive control comes first: both rows exist, one of them is the caller's and carries
	 * hostile text in the two free-text columns an event can hold, so a missing marker in the page
	 * means the page left it out and not that the fixture never stored it.
	 */
	public function testConsumptionInboxRendersAShellThatEmbedsNoEventData(): void
	{
		$hostile = '<script>alert("inbox-xss")</script>';
		$insert = self::$db->prepare("INSERT INTO consumption_events (user_id, source_system, source_event_id, state, reason, occurred_at, medication_ref, unit_label, stock_error_message)
			VALUES (?, 'inbox-shell', ?, 'needs_review', 'stock_error', now(), ?, ?, ?)");
		$insert->execute([9000, 'own-event', 'inbox-own-medication', $hostile, $hostile . ' own refusal text']);
		$insert->execute([9001, 'other-event', 'inbox-other-medication', 'other-unit-label', 'other refusal text']);

		$stored = self::$db->query("SELECT string_agg(medication_ref || '|' || unit_label || '|' || stock_error_message, ';' ORDER BY id) FROM consumption_events WHERE source_system = 'inbox-shell'")->fetchColumn();
		self::assertStringContainsString($hostile, $stored, 'the fixture stored the hostile text, so its absence below is the page leaving it out');
		self::assertStringContainsString('other refusal text', $stored, 'and stored the other user\'s row');

		self::grant(['STOCK_VIEW']);
		$before = self::stateSnapshot();
		$eventsBefore = (int)self::$db->query('SELECT COUNT(*) FROM consumption_events')->fetchColumn();

		$html = self::render(fn () => self::$inbox->Overview(self::request(), self::response(), []), 'GET /consumptioninbox');

		self::assertStringContainsString('id="inbox-table"', $html, 'the page renders the table the script fills in');
		self::assertStringContainsString('<tbody id="inbox-rows"></tbody>', $html, 'and the body of it is empty: every row is fetched later');
		self::assertStringContainsString('id="inbox-empty"', $html, 'with the empty-state paragraph');
		foreach (['inbox-own-medication', 'inbox-other-medication', 'inbox-shell', 'own-event', 'other-event', 'other-unit-label', 'refusal text', 'inbox-xss'] as $marker)
		{
			self::assertStringNotContainsString($marker, $html, "the shell does not embed '$marker' from a stored event");
		}

		self::assertSame($before, self::stateSnapshot(), 'rendering the inbox writes nothing the other pages write');
		self::assertSame($eventsBefore, (int)self::$db->query('SELECT COUNT(*) FROM consumption_events')->fetchColumn(), 'and no event');
	}

	/** The consumption inbox page answers 403 without CONSUMPTION_EVENTS_READ and renders its shell with CONSUMPTION_EVENTS_READ alone. */
	public function testConsumptionInboxRefusesACallerWithoutEventReadAndRendersForOneWhoHoldsIt(): void
	{
		self::grant([]);
		$this->expectStatus(fn () => self::$inbox->Overview(self::request(), self::response(), []), 403, 'GET /consumptioninbox without CONSUMPTION_EVENTS_READ');

		self::grant(['CONSUMPTION_EVENTS_READ']);
		$response = $this->expectStatus(fn () => self::$inbox->Overview(self::request(), self::response(), []), 200, 'GET /consumptioninbox with CONSUMPTION_EVENTS_READ alone');
		self::assertStringContainsString('inbox-rows', (string)$response->getBody(), 'CONSUMPTION_EVENTS_READ alone reaches the shell; resolving is gated by the API');
	}

	/**
	 * The prescription refills page is a shell too (ADR-0042): the recipe's own access rules apply to the API it
	 * reads, so the server renders no recipe name, fill note, date or notice, not even the caller's. Positive
	 * control first: the strings are stored, so their absence from the page is the page leaving them out.
	 */
	public function testConsumptionRefillsRendersAShellThatEmbedsNoRefillData(): void
	{
		$name = 'Refill page recipe ' . bin2hex(random_bytes(8));
		$note = '<script>alert("refill-xss")</script> refill note ' . bin2hex(random_bytes(8));
		$unit = (int)self::$db->query("INSERT INTO quantity_units (name) VALUES ('refill page tablet') RETURNING id")->fetchColumn();
		$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('refill page cabinet') RETURNING id")->fetchColumn();
		$product = (int)self::$db->query("INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES ('refill page pills', $location, $unit, $unit, $unit, $unit) RETURNING id")->fetchColumn();
		$recipe = \Victual\Services\ConsumptionRecipeService::GetInstance()->CreateRecipe($name, null, [['product_id' => $product, 'amount' => 1, 'qu_id' => $unit]], 9000);
		\Victual\Services\ConsumptionRefillService::GetInstance()->RecordFill($recipe, ['filled_on' => '2026-01-01', 'supplied_days' => 90, 'note' => $note], '2026-03-01', 9000);

		$stored = (string)self::$db->query("SELECT string_agg(f.note, '') FROM consumption_refill_fills f WHERE f.recipe_id = $recipe")->fetchColumn() . (string)self::$db->query("SELECT name FROM consumption_recipes WHERE id = $recipe")->fetchColumn();
		self::assertStringContainsString($note, $stored, 'the fixture stored the hostile note, so its absence below is the page leaving it out');
		self::assertStringContainsString($name, $stored);

		self::grant(['STOCK_VIEW']);
		$html = self::render(fn () => self::$refills->Overview(self::request(), self::response(), []), 'GET /consumptionrefills');

		self::assertStringContainsString('id="refill-table"', $html, 'the page renders the table the script fills in');
		self::assertStringContainsString('<tbody id="refill-rows"></tbody>', $html, 'and its body is empty: every row is fetched later');
		self::assertStringContainsString('id="refill-notices"', $html);
		foreach ([$name, 'refill-xss', 'refill note', '2026-01-01', '2026-03-18'] as $marker)
		{
			self::assertStringNotContainsString($marker, $html, "the shell does not embed '$marker' from a stored recipe or fill");
		}
		self::assertStringContainsString('does not say that a pharmacy or an insurer will allow a refill', $html, 'the page says what an estimate is not');
	}

	/** The refill page loads both the preset list and the refill ledger. */
	public function testConsumptionRefillsNeedsBothReads(): void
	{
		$reads = ['CONSUMPTION_PRESETS_READ', 'CONSUMPTION_REFILLS_READ'];
		foreach ($reads as $only)
		{
			self::grant([$only]);
			$this->expectStatus(fn () => self::$refills->Overview(self::request(), self::response(), []), 403, $only);
		}
		self::grant($reads);
		$this->expectStatus(fn () => self::$refills->Overview(self::request(), self::response(), []), 200, 'Both reads suffice');
	}

	// -------------------------------------------------------------------- batteries

	/** The batteries overview marks overdue, never-charged, due-today and due-soon batteries with their row classes, leaves a battery without a charge interval unmarked, omits the retired battery, and shows the last charge instant. */
	public function testBatteriesOverviewFlagsEachBatteryByWhenItIsNextDue(): void
	{
		$html = self::render(fn () => self::$batteries->Overview(self::request(), self::response(), []), 'GET /batteriesoverview');

		self::assertStringContainsString('table-danger', self::rowClass($html, 'battery-' . self::$ids['Battery overdue'] . '-row'), 'charged in 2020 on a 30 day interval is overdue');
		self::assertStringContainsString('table-info', self::rowClass($html, 'battery-' . self::$ids['Battery due today'] . '-row'), 'charged yesterday on a one day interval is due today');
		self::assertStringContainsString('table-warning', self::rowClass($html, 'battery-' . self::$ids['Battery due soon'] . '-row'), 'charged seven days ago on a ten day interval is within the five day window');
		self::assertStringContainsString('table-danger', self::rowClass($html, 'battery-' . self::$ids['Battery never charged'] . '-row'), 'a battery with an interval that has never been charged is due now');

		// charge_interval_days 0 means "no interval tracked", so the row carries no due
		// colouring at all - the zero boundary.
		self::assertSame('', trim(self::rowClass($html, 'battery-' . self::$ids['Battery without interval'] . '-row')), 'a battery without a charge interval is never reported due');

		self::assertOmitsRow($html, 'battery-' . self::$ids['Battery retired'] . '-row', 'an inactive battery is not tracked');
		self::assertStringContainsString(Instant::ToWire(Instant::FromWallClock(self::LONG_AGO, Instant::ServerZone(), false)), $html, 'the overview reports the pinned last charge of the battery that has one');
	}

	/**
	 * docs/adr/0035-batteries-equipment-calendar-and-custom-entities-require-view-permissions.md
	 * (2026-09-29) supersedes the policy this test used to pin ("Batteries, equipment and
	 * custom entities retain their previous read policy; this wave does not add view leaves
	 * for them", docs/plans/19-rbac.md's Executed section) - PR #630's derived route sweep
	 * (issue #521) found that policy meant no permission check at all. Every one of these
	 * pages now requires BATTERIES_VIEW: a caller holding nothing is refused and writes
	 * nothing, and the same caller granted only BATTERIES_VIEW reaches every one of them.
	 */
	public function testBatteryPagesRequireBatteriesView(): void
	{
		self::grant([]);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$batteries->Overview(self::request(), self::response(), []), 403, 'GET /batteriesoverview without BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->BatteriesList(self::request(), self::response(), []), 403, 'GET /batteries without BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->Journal(self::request(), self::response(), []), 403, 'GET /batteriesjournal without BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->TrackChargeCycle(self::request(), self::response(), []), 403, 'GET /batterytracking without BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->BatteriesSettings(self::request(), self::response(), []), 403, 'GET /batteriessettings without BATTERIES_VIEW');
		$this->expectStatus(fn () => self::$batteries->BatteryEditForm(self::request(), self::response(), ['batteryId' => 'new']), 403, 'GET /battery/new without BATTERIES_VIEW');

		self::assertSame($before, self::stateSnapshot(), 'and none of the refusals writes anything');

		self::grant(['BATTERIES_VIEW']);

		self::render(fn () => self::$batteries->Overview(self::request(), self::response(), []), 'GET /batteriesoverview with BATTERIES_VIEW');
		self::render(fn () => self::$batteries->BatteriesList(self::request(), self::response(), []), 'GET /batteries with BATTERIES_VIEW');
		self::render(fn () => self::$batteries->Journal(self::request(), self::response(), []), 'GET /batteriesjournal with BATTERIES_VIEW');
		self::render(fn () => self::$batteries->TrackChargeCycle(self::request(), self::response(), []), 'GET /batterytracking with BATTERIES_VIEW');
		self::render(fn () => self::$batteries->BatteriesSettings(self::request(), self::response(), []), 'GET /batteriessettings with BATTERIES_VIEW');
		self::render(fn () => self::$batteries->BatteryEditForm(self::request(), self::response(), ['batteryId' => 'new']), 'GET /battery/new with BATTERIES_VIEW');
	}

	/** The batteries list hides retired batteries by default and adds them, keeping the rest, when include_disabled is present. */
	public function testBatteriesListShowsActiveBatteriesAndOnlyIncludesRetiredOnesWhenAsked(): void
	{
		$default = self::render(fn () => self::$batteries->BatteriesList(self::request(), self::response(), []), 'GET /batteries');
		self::assertStringContainsString('Battery overdue', $default);
		self::assertStringNotContainsString('Battery retired', $default, 'the master data list hides inactive batteries by default');

		$withDisabled = self::render(fn () => self::$batteries->BatteriesList(self::request('GET', ['include_disabled' => '']), self::response(), []), 'GET /batteries?include_disabled');
		self::assertStringContainsString('Battery retired', $withDisabled);
		self::assertStringContainsString('Battery overdue', $withDisabled);
	}

	/** The battery edit form carries only the battery it edits, and the create form carries none. */
	public function testBatteryEditFormCarriesTheBatteryItEditsAndTheCreateFormCarriesNone(): void
	{
		$edit = self::render(fn () => self::$batteries->BatteryEditForm(self::request(), self::response(), ['batteryId' => self::$ids['Battery overdue']]), 'GET /battery/{id}');
		self::assertStringContainsString('Battery overdue', $edit);
		self::assertStringNotContainsString('Battery due today', $edit, 'the form carries only the battery it edits');

		$create = self::render(fn () => self::$batteries->BatteryEditForm(self::request(), self::response(), ['batteryId' => 'new']), 'GET /battery/new');
		self::assertStringNotContainsString('Battery overdue', $create);
	}

	/** The batteries journal lists charge cycles within the months window (default twenty-four), a larger months value reaches older cycles, the battery filter keeps only that battery's cycles, and an invalid months value falls back to the default. */
	public function testBatteriesJournalListsChargeCyclesAndTheMonthsWindowMovesTheCutOff(): void
	{
		// The default is twenty-four months, which does not reach 2020 either.
		$default = self::render(fn () => self::$batteries->Journal(self::request(), self::response(), []), 'GET /batteriesjournal');
		self::assertListsRow($default, 'charge-cycle-' . self::$ids['cycle today'] . '-row', 'the default window reaches today');
		self::assertOmitsRow($default, 'charge-cycle-' . self::$ids['cycle long ago'] . '-row', 'and does not reach 2020');

		$wide = self::render(fn () => self::$batteries->Journal(self::request('GET', ['months' => '120']), self::response(), []), 'GET /batteriesjournal?months=120');
		self::assertListsRow($wide, 'charge-cycle-' . self::$ids['cycle long ago'] . '-row', 'ten years reaches the 2020 cycle');

		$filtered = self::render(fn () => self::$batteries->Journal(self::request('GET', ['months' => '120', 'battery' => (string)self::$ids['Battery due today']]), self::response(), []), 'GET /batteriesjournal?battery=');
		self::assertListsRow($filtered, 'charge-cycle-' . self::$ids['cycle yesterday'] . '-row', 'the filter keeps the chosen battery\'s cycles');
		self::assertOmitsRow($filtered, 'charge-cycle-' . self::$ids['cycle long ago'] . '-row', 'and drops every other battery\'s');

		$invalid = self::render(fn () => self::$batteries->Journal(self::request('GET', ['months' => 'lots', 'battery' => 'all']), self::response(), []), 'GET /batteriesjournal with unparseable filters');
		self::assertListsRow($invalid, 'charge-cycle-' . self::$ids['cycle today'] . '-row', 'unparseable filters fall back to the defaults rather than refusing');
		self::assertOmitsRow($invalid, 'charge-cycle-' . self::$ids['cycle long ago'] . '-row', 'and the defaults still do not reach 2020');
	}

	/** The battery tracking page offers active batteries and not retired ones. */
	public function testBatteryTrackingOffersActiveBatteriesOnly(): void
	{
		$html = self::render(fn () => self::$batteries->TrackChargeCycle(self::request(), self::response(), []), 'GET /batterytracking');
		self::assertStringContainsString('Battery overdue', $html, 'the tracking page offers the batteries that can be charged');
		self::assertStringNotContainsString('Battery retired', $html, 'a retired battery cannot be charged, so it is not offered');
	}

	/** The batteries settings page renders with a 200 answer. */
	public function testBatteriesSettingsRender(): void
	{
		self::render(fn () => self::$batteries->BatteriesSettings(self::request(), self::response(), []), 'GET /batteriessettings');
	}

	// ------------------------------------------------------------------------ tasks

	/** Current tasks retain their association shapes, including unresolved IDs and query parameter behavior. */
	public function testCurrentTaskReadAssociationsAndOrder(): void
	{
		self::$db->exec(<<<'SQL'
			INSERT INTO users (id, username, password, first_name, last_name, row_created_timestamp) VALUES
				(19000, 'task-assignee', 'fixture', 'Jo', 'López', '2026-03-07 20:30:00.123456-05'),
				(0, 'task-zero-assignee', 'fixture', NULL, NULL, '2026-03-07 20:30:00-05');
			INSERT INTO task_categories (id, name, description, active, row_created_timestamp) VALUES
				(19000, 'Task read category', NULL, 1, '2026-03-08 20:30:00.654321-04'),
				(19001, 'Task read inactive category', NULL, 0, NULL),
				(0, 'Task read zero category', NULL, 1, NULL);
			INSERT INTO tasks (id, name, due_date, done, category_id, assigned_to_user_id) VALUES
				(19000, 'Z assigned task', '2026-03-08', 0, 19000, 19000),
				(19001, 'Task with null IDs', NULL, 0, NULL, NULL),
				(19002, 'Task with missing IDs', NULL, 0, 19999, 19999),
				(19003, 'A task with inactive category', NULL, 0, 19001, 19000),
				(19004, 'Task with zero IDs', NULL, 0, 0, 0),
				(19005, 'Completed task with associations', NULL, 1, 19000, 19000);
			SQL);

		try
		{
			$result = self::sendThroughTheStack('GET', '/api/tasks', ['VICTUAL_TEST_TIMEZONE' => 'America/New_York'], 'household-entry-admin');
			self::assertSame(200, $result['status'], $result['body']);
			$rows = json_decode($result['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame(self::$db->query('SELECT id FROM tasks_current')->fetchAll(PDO::FETCH_COLUMN), array_column($rows, 'id'));
			$byId = array_column($rows, null, 'id');

			self::assertSame([
				'id' => 19000,
				'username' => 'task-assignee',
				'first_name' => 'Jo',
				'last_name' => 'López',
				'row_created_timestamp' => '2026-03-08T01:30:00.123456Z',
				'display_name' => 'Jo López',
				'picture_file_name' => null,
			], $byId[19000]['assigned_to_user']);
			self::assertSame([
				'id' => 19000,
				'name' => 'Task read category',
				'description' => null,
				'row_created_timestamp' => '2026-03-09T00:30:00.654321Z',
				'active' => 1,
			], $byId[19000]['category']);
			self::assertSame('2026-03-08', $byId[19000]['due_date']);
			self::assertSame(0, $byId[19000]['done']);
			self::assertNull($byId[19001]['due_date']);
			foreach ([19001 => null, 19002 => 19999, 19004 => 0] as $taskId => $relationId)
			{
				self::assertSame($relationId, $byId[$taskId]['assigned_to_user_id']);
				self::assertSame($relationId, $byId[$taskId]['category_id']);
				self::assertNull($byId[$taskId]['assigned_to_user']);
				self::assertNull($byId[$taskId]['category']);
			}
			self::assertSame(19001, $byId[19003]['category_id']);
			self::assertSame($byId[19000]['assigned_to_user'], $byId[19003]['assigned_to_user']);
			self::assertNull($byId[19003]['category']);
			self::assertArrayNotHasKey(19005, $byId);

			$page = self::sendThroughTheStack('GET', '/api/tasks?query%5B%5D=id%3E%3D19000&order=id:desc&limit=3&offset=1', [], 'household-entry-admin');
			self::assertSame(200, $page['status'], $page['body']);
			$pageRows = json_decode($page['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertSame([19003, 19002, 19001], array_column($pageRows, 'id'));
			foreach ($pageRows as $row)
			{
				self::assertArrayNotHasKey('assigned_to_user', $row);
				self::assertArrayNotHasKey('category', $row);
			}

			$current = TasksService::GetInstance()->GetCurrent();
			self::assertSame('tasks_current', $current->getTable());
			$assignedTask = $current->fetchAll()[array_search(19000, array_column($rows, 'id'), true)];
			self::assertSame('users_dto', $assignedTask->assigned_to_user->getTable());
			self::assertSame('task_categories', $assignedTask->category->getTable());
		}
		finally
		{
			self::$db->exec('DELETE FROM tasks WHERE id BETWEEN 19000 AND 19005; DELETE FROM task_categories WHERE id IN (0, 19000, 19001); DELETE FROM users WHERE id IN (0, 19000)');
		}
	}

	/** The task API retains its view leaf and applies field policy for the current-task entity. */
	public function testCurrentTaskReadPermissionAndRedaction(): void
	{
		$refused = self::sendThroughTheStack('GET', '/api/tasks', [], 'household-entry-narrow');
		self::assertSame(403, $refused['status'], $refused['body']);

		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9011, id FROM permission_hierarchy WHERE name = 'TASKS_VIEW'");
		self::$db->exec("INSERT INTO permission_fields (permission_name, entity, field) VALUES ('ADMIN', 'tasks_current', 'assigned_to_user')");
		try
		{
			$allowed = self::sendThroughTheStack('GET', '/api/tasks', [], 'household-entry-narrow');
			self::assertSame(200, $allowed['status'], $allowed['body']);
			$rows = json_decode($allowed['body'], true, flags: JSON_THROW_ON_ERROR);
			self::assertNotEmpty($rows);
			foreach ($rows as $row)
			{
				self::assertArrayNotHasKey('assigned_to_user', $row);
				self::assertArrayHasKey('category', $row);
			}
		}
		finally
		{
			self::$db->exec("DELETE FROM permission_fields WHERE permission_name = 'ADMIN' AND entity = 'tasks_current' AND field = 'assigned_to_user'");
			self::$db->exec("DELETE FROM user_permissions WHERE user_id = 9011 AND permission_id = (SELECT id FROM permission_hierarchy WHERE name = 'TASKS_VIEW')");
		}
	}

	/** The task list marks overdue, due-today and due-soon tasks with their row classes, leaves a task without a due date unmarked, and omits done tasks. */
	public function testTaskListFlagsEachTaskByItsDueDateAndHidesDoneOnes(): void
	{
		$html = self::render(fn () => self::$tasks->Overview(self::request(), self::response(), []), 'GET /tasks');

		self::assertStringContainsString('table-danger', self::rowClass($html, 'task-' . self::$ids['Task overdue'] . '-row'), 'a task due in 2020 is overdue');
		self::assertStringContainsString('table-info', self::rowClass($html, 'task-' . self::$ids['Task due today'] . '-row'), 'a task due today is due today');
		self::assertStringContainsString('table-warning', self::rowClass($html, 'task-' . self::$ids['Task due soon'] . '-row'), 'a task due in three days is within the five day window');
		self::assertSame('', trim(self::rowClass($html, 'task-' . self::$ids['Task without due date'] . '-row')), 'a task with no due date is never due');

		self::assertOmitsRow($html, 'task-' . self::$ids['Task already done'] . '-row', 'a completed task is off the list');
	}

	public function testTaskDeleteControlFollowsTheTaskDeleteLeaf(): void
	{
		$tasks = fn () => self::$tasks->Overview(self::request(), self::response(), []);
		self::grant(['TASKS_VIEW', 'MASTER_DATA_EDIT']);
		$without = self::render($tasks, 'master data editor without task delete');
		self::assertListsRow($without, 'task-' . self::$ids['Task overdue'] . '-row', 'the task is visible');
		self::assertStringNotContainsString('delete-task-button', $without);
		self::grant(['TASKS_VIEW', 'TASKS_DELETE']);
		self::assertStringContainsString('delete-task-button', self::render($tasks, 'task delete leaf'));
		self::grantRole('ADULT');
		self::assertStringContainsString('delete-task-button', self::render($tasks, 'adult'));
	}

	/** The task list adds done tasks, and keeps open ones, when include_done is present. */
	public function testTaskListIncludesDoneTasksWhenAsked(): void
	{
		$html = self::render(fn () => self::$tasks->Overview(self::request('GET', ['include_done' => '']), self::response(), []), 'GET /tasks?include_done');
		self::assertListsRow($html, 'task-' . self::$ids['Task already done'] . '-row', 'include_done adds the completed tasks');
		self::assertListsRow($html, 'task-' . self::$ids['Task overdue'] . '-row', 'and keeps the open ones');
	}

	/** The task list, task form, category list, category form and tasks settings pages answer 403 without TASKS_VIEW and leave every table as it was. */
	public function testTaskPagesRefuseACallerWithoutTasksViewAndWriteNothing(): void
	{
		self::grant(['CHORES_VIEW']);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$tasks->Overview(self::request(), self::response(), []), 403, 'GET /tasks without TASKS_VIEW');
		$this->expectStatus(fn () => self::$tasks->TaskEditForm(self::request(), self::response(), ['taskId' => 'new']), 403, 'GET /task/new without TASKS_VIEW');
		$this->expectStatus(fn () => self::$tasks->TaskCategoriesList(self::request(), self::response(), []), 403, 'GET /taskcategories without TASKS_VIEW');
		$this->expectStatus(fn () => self::$tasks->TaskCategoryEditForm(self::request(), self::response(), ['categoryId' => 'new']), 403, 'GET /taskcategory/new without TASKS_VIEW');
		$this->expectStatus(fn () => self::$tasks->TasksSettings(self::request(), self::response(), []), 403, 'GET /taskssettings without TASKS_VIEW');

		self::assertSame($before, self::stateSnapshot(), 'five refusals leave every table as it was');
	}

	/** The task edit form carries only its task and offers active categories but not retired ones; the create form carries no task and offers the same categories. */
	public function testTaskEditFormCarriesTheTaskItEditsAndTheCreateFormCarriesNone(): void
	{
		$edit = self::render(fn () => self::$tasks->TaskEditForm(self::request(), self::response(), ['taskId' => self::$ids['Task overdue']]), 'GET /task/{id}');
		self::assertStringContainsString('Task overdue', $edit);
		self::assertStringNotContainsString('Task due soon', $edit, 'the form carries only the task it edits');
		self::assertStringContainsString('Task category active', $edit, 'and offers the categories a task can be filed under');
		self::assertStringNotContainsString('Task category retired', $edit, 'but not the retired ones');

		$create = self::render(fn () => self::$tasks->TaskEditForm(self::request(), self::response(), ['taskId' => 'new']), 'GET /task/new');
		self::assertStringNotContainsString('Task overdue', $create);
		self::assertStringContainsString('Task category active', $create, 'the create form offers the same categories');
	}

	/** The task categories list hides retired categories by default and adds them when include_disabled is present. */
	public function testTaskCategoriesListShowsActiveCategoriesAndOnlyIncludesRetiredOnesWhenAsked(): void
	{
		$default = self::render(fn () => self::$tasks->TaskCategoriesList(self::request(), self::response(), []), 'GET /taskcategories');
		self::assertStringContainsString('Task category active', $default);
		self::assertStringNotContainsString('Task category retired', $default);

		$withDisabled = self::render(fn () => self::$tasks->TaskCategoriesList(self::request('GET', ['include_disabled' => '']), self::response(), []), 'GET /taskcategories?include_disabled');
		self::assertStringContainsString('Task category retired', $withDisabled);
	}

	/** The task category edit form carries only its category, the create form carries none, and the tasks settings page renders. */
	public function testTaskCategoryEditFormCarriesTheCategoryItEditsAndTasksSettingsRenders(): void
	{
		$edit = self::render(fn () => self::$tasks->TaskCategoryEditForm(self::request(), self::response(), ['categoryId' => self::$ids['Task category active']]), 'GET /taskcategory/{id}');
		self::assertStringContainsString('Task category active', $edit);

		$create = self::render(fn () => self::$tasks->TaskCategoryEditForm(self::request(), self::response(), ['categoryId' => 'new']), 'GET /taskcategory/new');
		self::assertStringNotContainsString('Task category active', $create);

		self::render(fn () => self::$tasks->TasksSettings(self::request(), self::response(), []), 'GET /taskssettings');
	}

	// -------------------------------------------------------------------- equipment

	/** The equipment overview lists every item, and the edit form carries only the item it edits. */
	public function testEquipmentPagesListTheEquipmentAndCarryTheItemTheyEdit(): void
	{
		$overview = self::render(fn () => self::$equipment->Overview(self::request(), self::response(), []), 'GET /equipment');
		self::assertStringContainsString('Equipment listed', $overview);
		self::assertStringContainsString('Equipment second', $overview, 'the overview lists every item');

		$edit = self::render(fn () => self::$equipment->EditForm(self::request(), self::response(), ['equipmentId' => self::$ids['Equipment listed']]), 'GET /equipment/{id}');
		self::assertStringContainsString('The dishwasher', $edit, 'the form carries the item it edits');
		self::assertStringNotContainsString('The oven', $edit, 'and no other item');

		// views/equipmentform.blade.php used to print
		// $equipment->instruction_manual_file_name unguarded, while the three sites around
		// it test it with empty()/!empty() - which tolerate a missing variable. The bare
		// read is now null-coalesced the same way, rather than removed: the instruction
		// manual label is toggled visible by public/viewjs/equipmentform.js's file input
		// "change" handler independent of mode, so it has to stay in the create-mode DOM.
		[$create, $diagnostics] = self::renderCapturingWarnings(fn () => self::$equipment->EditForm(self::request(), self::response(), ['equipmentId' => 'new']), 'GET /equipment/new', E_ALL);
		self::assertStringNotContainsString('The dishwasher', $create);
		self::assertSame([], $diagnostics, 'the equipment create form renders with no PHP diagnostics');
	}

	/** ADR-0035, same as the battery pages - see testBatteryPagesRequireBatteriesView's comment. */
	public function testEquipmentPagesRequireEquipmentView(): void
	{
		self::grant([]);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$equipment->Overview(self::request(), self::response(), []), 403, 'GET /equipment without EQUIPMENT_VIEW');
		$this->expectStatus(fn () => self::$equipment->EditForm(self::request(), self::response(), ['equipmentId' => 'new']), 403, 'GET /equipment/new without EQUIPMENT_VIEW');

		self::assertSame($before, self::stateSnapshot());

		self::grant(['EQUIPMENT_VIEW']);

		self::render(fn () => self::$equipment->Overview(self::request(), self::response(), []), 'GET /equipment with EQUIPMENT_VIEW');
		self::renderCapturingWarnings(fn () => self::$equipment->EditForm(self::request(), self::response(), ['equipmentId' => 'new']), 'GET /equipment/new with EQUIPMENT_VIEW');
	}

	// --------------------------------------------------------------------- calendar

	/**
	 * docs/plans/19-rbac.md: "Calendar aggregation filters those domains by the caller's
	 * view leaves." That is CalendarService::GetEvents()'s own content filtering, separate
	 * from the page's own permission check - CALENDAR_VIEW gates whether the page is
	 * reached at all (ADR-0035), tested in testCalendarPageRequiresCalendarView(); this
	 * test is about what a caller who does reach it is shown.
	 */
	public function testCalendarEventListShrinksWithTheCallersViewLeaves(): void
	{
		$asAdmin = self::calendarEventTitles();
		self::assertNotEmpty($asAdmin, 'an administrator sees the household\'s due dates');
		self::assertTrue(self::titlesContain($asAdmin, 'Chore overdue'), 'a due chore is a calendar event');
		self::assertTrue(self::titlesContain($asAdmin, 'Task overdue'), 'a due task is a calendar event');

		// GUEST's own permissions (STOCK_VIEW, RECIPES_VIEW, MEALPLAN_VIEW - neither
		// CHORES_VIEW nor TASKS_VIEW) plus CALENDAR_VIEW, which GUEST itself does not hold
		// (db/pgsql/roles-seed.sql) and which the page itself now requires (ADR-0035) to be
		// reached at all. Granted directly rather than via grantRole('GUEST') so the chore
		// and task filtering this test is about is still observable through a page that
		// renders.
		self::grant(['CALENDAR_VIEW', 'STOCK_VIEW', 'RECIPES_VIEW', 'MEALPLAN_VIEW']);
		$asGuest = self::calendarEventTitles();
		self::assertFalse(self::titlesContain($asGuest, 'Chore overdue'), 'a caller without CHORES_VIEW is not shown the chores');
		self::assertFalse(self::titlesContain($asGuest, 'Task overdue'), 'a caller without TASKS_VIEW is not shown the tasks');
		// Maintainer decision on #847 (2026-10-12): calendar battery events require
		// BATTERIES_VIEW, like the stock, chore, task and meal plan blocks require theirs.
		self::assertFalse(self::titlesContain($asGuest, 'Battery overdue'), 'a caller without BATTERIES_VIEW is not shown the battery events (#847)');

		self::grant(['CALENDAR_VIEW', 'BATTERIES_VIEW']);
		self::assertTrue(self::titlesContain(self::calendarEventTitles(), 'Battery overdue'), 'a caller with BATTERIES_VIEW is shown the battery events');
	}

	/**
	 * ADR-0035 (2026-09-29, superseding part of ADR-0018/plan 19's Executed section):
	 * the calendar page itself now requires CALENDAR_VIEW, not only the STOCK_VIEW-style
	 * leaves its aggregated content is separately filtered by (the test above).
	 */
	public function testCalendarPageRequiresCalendarView(): void
	{
		self::grant([]);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$calendar->Overview(self::request(), self::response(), []), 403, 'GET /calendar without CALENDAR_VIEW');

		self::assertSame($before, self::stateSnapshot());

		self::grant(['CALENDAR_VIEW']);
		self::render(fn () => self::$calendar->Overview(self::request(), self::response(), []), 'GET /calendar with CALENDAR_VIEW');
	}

	/** @return string[] The event titles the calendar page hands fullcalendar. */
	private static function calendarEventTitles(): array
	{
		$html = self::render(fn () => self::$calendar->Overview(self::request(), self::response(), []), 'GET /calendar');
		self::assertSame(1, preg_match('/Victual\.FullcalendarEventSources = (.*)\R/', $html, $matches), 'the page embeds the event sources');
		$sources = json_decode(rtrim($matches[1]), true, 512, JSON_THROW_ON_ERROR);

		$titles = [];
		foreach ($sources[0] ?? [] as $event)
		{
			$titles[] = $event['title'];
		}

		return $titles;
	}

	/** @param string[] $titles */
	private static function titlesContain(array $titles, string $needle): bool
	{
		foreach ($titles as $title)
		{
			if (str_contains($title, $needle))
			{
				return true;
			}
		}

		return false;
	}

	// ------------------------------------------------------- user defined entities

	/** The user entities list shows every entity including those hidden from the sidebar, the edit form is populated from its entity only, and the create form starts empty. */
	public function testUserentityPagesListTheEntitiesAndCarryTheOneTheyEdit(): void
	{
		$list = self::render(fn () => self::$generic->UserentitiesList(self::request(), self::response(), []), 'GET /userentities');
		self::assertStringContainsString('Household book', $list);
		self::assertStringContainsString('Hidden book', $list, 'the list is the master data list, so it shows entities the sidebar hides');

		// Asserted on the form field rather than on the page text: every userentity whose
		// show_in_sidebar_menu is set is in the sidebar of every page, so "the name appears
		// somewhere" would be true of the create form too.
		$edit = self::render(fn () => self::$generic->UserentityEditForm(self::request(), self::response(), ['userentityId' => self::$ids['householdbook']]), 'GET /userentity/{id}');
		self::assertStringContainsString('value="householdbook"', $edit, 'the edit form is populated from the entity it edits');
		self::assertStringNotContainsString('value="hiddenbook"', $edit, 'and carries no other entity');

		$create = self::render(fn () => self::$generic->UserentityEditForm(self::request(), self::response(), ['userentityId' => 'new']), 'GET /userentity/new');
		self::assertStringNotContainsString('value="householdbook"', $create, 'the create form starts empty');
	}

	/** The user fields list covers every entity's fields, the edit form carries only its field, and the create form starts empty. */
	public function testUserfieldPagesListTheFieldsAndCarryTheOneTheyEdit(): void
	{
		$list = self::render(fn () => self::$generic->UserfieldsList(self::request(), self::response(), []), 'GET /userfields');
		self::assertStringContainsString('Chore note', $list, 'the list covers every entity\'s fields');
		self::assertStringContainsString('Book page', $list);

		$edit = self::render(fn () => self::$generic->UserfieldEditForm(self::request(), self::response(), ['userfieldId' => self::$ids['userfield bookpage']]), 'GET /userfield/{id}');
		self::assertStringContainsString('Book page', $edit);
		self::assertStringNotContainsString('Chore note', $edit, 'the form carries only the field it edits');

		$create = self::render(fn () => self::$generic->UserfieldEditForm(self::request(), self::response(), ['userfieldId' => 'new']), 'GET /userfield/new');
		self::assertStringNotContainsString('Book page', $create);
	}

	/** The user objects list is titled by its entity and lists only that entity's objects, and the object forms offer the entity's user fields. */
	public function testUserobjectPagesListOnlyTheChosenEntitysObjects(): void
	{
		$list = self::render(fn () => self::$generic->UserobjectsList(self::request(), self::response(), ['userentityName' => 'householdbook']), 'GET /userobjects/{name}');
		self::assertStringContainsString('Household book', $list, 'the list is titled by the entity it lists');
		self::assertStringContainsString('data-userobject-id="' . self::$ids['userobject listed'] . '"', $list, 'and lists that entity\'s object');
		self::assertStringNotContainsString('data-userobject-id="' . self::$ids['userobject elsewhere'] . '"', $list, 'and not another entity\'s');

		$edit = self::render(fn () => self::$generic->UserobjectEditForm(self::request(), self::response(), ['userentityName' => 'householdbook', 'userobjectId' => self::$ids['userobject listed']]), 'GET /userobject/{name}/{id}');
		self::assertStringContainsString('Book page', $edit, 'the form offers the entity\'s userfields');

		$create = self::render(fn () => self::$generic->UserobjectEditForm(self::request(), self::response(), ['userentityName' => 'householdbook', 'userobjectId' => 'new']), 'GET /userobject/{name}/new');
		self::assertStringContainsString('Book page', $create);
	}

	public function testCustomListsHideActionsThatTheReaderCannotUse(): void
	{
		self::grant([]);
		$before = self::stateSnapshot();
		$objects = fn () => self::$generic->UserobjectsList(self::request(), self::response(), ['userentityName' => 'householdbook']);
		$entities = fn () => self::$generic->UserentitiesList(self::request(), self::response(), []);
		$fields = fn () => self::$generic->UserfieldsList(self::request(), self::response(), []);
		foreach ([$objects, $entities, $fields] as $list)
		{
			$this->expectStatus($list, 403, 'no read grant');
		}
		self::assertSame($before, self::stateSnapshot());

		$reads = ['USERENTITIES_READ', 'USERFIELDS_READ', 'USEROBJECTS_READ'];
		self::grant($reads);
		foreach (['userobject' => $objects, 'userentity' => $entities, 'userfield' => $fields] as $kind => $list)
		{
			$html = self::render($list, $kind);
			self::assertStringNotContainsString('/' . $kind . '/', $html, 'no edit or create link');
			self::assertStringNotContainsString($kind . '-delete-button', $html);
		}

		self::grant([...$reads, 'USERENTITIES_CREATE', 'USERFIELDS_DELETE', 'USEROBJECTS_UPDATE']);
		self::assertStringContainsString('/userentity/new?embedded', self::render($entities, 'create definition'));
		self::assertStringContainsString('userfield-delete-button', self::render($fields, 'delete field'));
		self::assertStringNotContainsString('/userobject/householdbook/', self::render($objects, 'cannot save values'));
		self::grant([...$reads, 'USEROBJECTS_UPDATE', 'USERFIELD_VALUES_UPDATE']);
		$html = self::render($objects, 'update object and values');
		self::assertStringContainsString('/userobject/householdbook/' . self::$ids['userobject listed'], $html);
		self::assertStringNotContainsString('/userobject/householdbook/new', $html);
		self::assertStringNotContainsString('userobject-delete-button', $html);
	}

	/**
	 * CodeRabbit review of PR #633: the sidebar (views/layout/default.blade.php) still
	 * rendered the battery, master-data-list and custom-entity links unconditionally, even
	 * though ADR-0035 now gates their target pages - a caller without the permission would
	 * see a link that leads to a 403. Every layout render embeds the sidebar (RenderPage()
	 * sets userentitiesForSidebar and Render() sets the permissions template variable), so
	 * SystemController::About() - a page gated on nothing itself - is used here as a neutral
	 * host to inspect the sidebar under each grant.
	 */
	public function testSidebarNavLinksAreGatedOnTheSamePermissionAsTheirPage(): void
	{
		self::grant([]);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about with no grants');
		self::assertStringNotContainsString('/batteriesoverview"', $html, 'no BATTERIES_VIEW: batteries overview link is hidden');
		self::assertStringNotContainsString('/batteries"', $html, 'no BATTERIES_VIEW: batteries master-data-list link is hidden');
		self::assertStringNotContainsString('/equipment"', $html, 'no EQUIPMENT_VIEW: equipment link is hidden');
		self::assertStringNotContainsString('/calendar"', $html, 'no CALENDAR_VIEW: calendar link is hidden');
		self::assertStringNotContainsString('/userobjects/householdbook"', $html, 'no object read: the sidebar userobjects link is hidden');
		self::assertStringNotContainsString('/userfields"', $html, 'no definition reads: userfields link is hidden');
		self::assertStringNotContainsString('/userentities"', $html, 'no definition reads: userentities link is hidden');

		self::grant(['BATTERIES_VIEW', 'EQUIPMENT_VIEW', 'CALENDAR_VIEW']);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about with BATTERIES_VIEW, EQUIPMENT_VIEW, CALENDAR_VIEW');
		self::assertStringContainsString('/batteriesoverview"', $html, 'BATTERIES_VIEW: batteries overview link shows');
		self::assertStringContainsString('/batteries"', $html, 'BATTERIES_VIEW: batteries master-data-list link shows');
		self::assertStringContainsString('/equipment"', $html, 'EQUIPMENT_VIEW: equipment link shows');
		self::assertStringContainsString('/calendar"', $html, 'CALENDAR_VIEW: calendar link shows');
		self::assertStringNotContainsString('/userobjects/householdbook"', $html, 'still no object read: userobjects link stays hidden');
		self::assertStringNotContainsString('/userfields"', $html, 'still no definition reads: userfields link stays hidden');
		self::assertStringNotContainsString('/userentities"', $html, 'still no definition reads: userentities link stays hidden');

		self::grant(['USERENTITIES_READ']);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'entity definitions only');
		self::assertStringContainsString('/userentities"', $html);
		self::assertStringNotContainsString('/userfields"', $html);
		self::assertStringNotContainsString('/userobjects/householdbook"', $html);

		self::grant(['USERENTITIES_READ', 'USERFIELDS_READ']);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'both definitions');
		self::assertStringContainsString('/userfields"', $html);
		self::assertStringNotContainsString('/userobjects/householdbook"', $html);

		self::grant(['USERENTITIES_READ', 'USERFIELDS_READ', 'USEROBJECTS_READ']);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'all custom reads');
		self::assertStringContainsString('/userobjects/householdbook"', $html);
	}

	// ------------------------------------------------------------------------ users

	/** The users list shows every user and answers 403 without USER_ACCOUNTS_READ, writing nothing. */
	public function testUsersListShowsEveryUserAndIsGatedOnAccountRead(): void
	{
		$html = self::render(fn () => self::$users->UsersList(self::request(), self::response(), []), 'GET /users');
		self::assertStringContainsString('household-caller', $html);
		self::assertStringContainsString('household-other', $html, 'the management list is every user, not just the caller');

		self::grant(['CHORES_VIEW']);
		$before = self::stateSnapshot();
		$this->expectStatus(fn () => self::$users->UsersList(self::request(), self::response(), []), 403, 'GET /users without USER_ACCOUNTS_READ');
		self::assertSame($before, self::stateSnapshot(), 'the refusal wrote nothing');
	}

	public function testOfferedReadsOpenTheHouseholdFormAndEachIsRequired(): void
	{
		$catalog = PermissionCatalog::Entries();
		$forms = [
			'CHORES_CREATE' => [self::$chores, 'ChoreEditForm', ['choreId' => 'new']],
			'CHORES_UPDATE' => [self::$chores, 'ChoreEditForm', ['choreId' => self::$ids['Chore overdue']]],
			'TASKS_CREATE' => [self::$tasks, 'TaskEditForm', ['taskId' => 'new']],
			'TASKS_UPDATE' => [self::$tasks, 'TaskEditForm', ['taskId' => self::$ids['Task overdue']]],
			'TASK_CATEGORIES_CREATE' => [self::$tasks, 'TaskCategoryEditForm', ['categoryId' => 'new']],
			'TASK_CATEGORIES_UPDATE' => [self::$tasks, 'TaskCategoryEditForm', ['categoryId' => self::$ids['Task category active']]],
			'BATTERIES_CREATE' => [self::$batteries, 'BatteryEditForm', ['batteryId' => 'new']],
			'BATTERIES_UPDATE' => [self::$batteries, 'BatteryEditForm', ['batteryId' => self::$ids['Battery overdue']]],
			'USER_ACCOUNTS_UPDATE' => [self::$users, 'UserEditForm', ['userId' => 9001]],
			'USER_PERMISSIONS_UPDATE' => [self::$users, 'PermissionList', ['userId' => 9001]],
			'USER_ROLES_UPDATE' => [self::$users, 'PermissionList', ['userId' => 9001]],
			'ROLES_CREATE' => [self::$users, 'RoleEditForm', ['roleId' => 'new']],
			'GROUPS_CREATE' => [self::$users, 'GroupEditForm', ['groupId' => 'new']],
			'CONSUMPTION_REFILLS_UPDATE' => [self::$refills, 'Overview', []],
			'LABEL_TEMPLATES_UPDATE' => [self::$labelTemplates, 'TemplateEditor', ['templateId' => (string)self::$ids['Template listed']]],
			'LABEL_WORKERS_UPDATE' => [self::$labelPrintJobs, 'Printers', []],
		];
		foreach ($forms as $write => [$controller, $method, $args])
		{
			$open = fn () => $controller->$method(self::request(), self::response(), $args);
			$reads = $catalog[$write]['requires'];
			self::grant([$write, ...$reads]);
			$this->expectStatus($open, 200, $write);
			foreach ($reads as $missing)
			{
				self::grant([$write, ...array_diff($reads, [$missing])]);
				$this->expectStatus($open, 403, "$write without $missing");
			}
		}
	}

	public function testAccountAndRoleEditorsExposeOnlyDelegatedControls(): void
	{
		self::grant(['USER_ACCOUNTS_READ']);
		$list = self::render(fn () => self::$users->UsersList(self::request(), self::response(), []), 'GET /users');
		self::assertStringContainsString('household-other', $list);
		self::assertStringNotContainsString('user-delete-button', $list);
		self::assertStringNotContainsString('/user/9001/permissions', $list);
		$this->expectStatus(fn () => self::$users->RolesList(self::request(), self::response(), []), 403, 'Account read cannot list roles');
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 403, 'Account read cannot create');

		$role = fn () => self::$users->RoleEditForm(self::request(), self::response(), ['roleId' => (string)self::$db->query("SELECT id FROM roles WHERE code = 'GUEST'")->fetchColumn()]);
		self::grant(['ROLES_READ', 'ROLES_UPDATE']);
		$details = self::render($role, 'GET role details only');
		self::assertStringContainsString('id="role-save"', $details);
		self::assertStringNotContainsString('class="permission-cb"', $details);
		self::grant(['ROLES_READ', 'ROLE_PERMISSIONS_READ', 'PERMISSIONS_READ', 'ROLE_PERMISSIONS_UPDATE']);
		$grants = self::render($role, 'GET role grants');
		self::assertStringContainsString('class="permission-cb"', $grants);
		self::assertStringContainsString('id="permission-editor"', $grants);
		self::assertStringContainsString('id="permission-filter"', $grants);
		self::assertStringContainsString('class="permission-feature ', $grants);
		self::assertStringContainsString('class="permission-resource ', $grants);
		self::assertStringContainsString('All of these', $grants);
		self::assertStringContainsString('class="permission-add-reads ', $grants);
		self::assertSame(1, preg_match('/data-permission-name="PRODUCTS_CREATE"(.*?)<\/section>/s', $grants, $matches));
		self::assertStringContainsString('Create products', $matches[1]);
		self::assertStringContainsString('data-read="QUANTITY_UNITS_READ"', $matches[1]);
		self::assertStringContainsString('data-read="LOCATIONS_READ"', $matches[1]);
		self::assertStringContainsString('Victual.CanEditRole = false', $grants);
		self::assertStringContainsString('Victual.CanEditPermissions = true', $grants);
		self::assertStringContainsString('Victual.CanPreviewPermissions = false', $grants);

		self::grant(['ROLES_READ', 'ROLE_PERMISSIONS_READ', 'PERMISSIONS_READ', 'ROLE_PERMISSIONS_UPDATE', 'USER_ACCOUNTS_READ']);
		$preview = self::render($role, 'GET role grants with account read');
		self::assertStringContainsString('Victual.CanPreviewPermissions = true', $preview);
	}

	/** The user form carries the user it edits, the create form renders without PHP diagnostics, and a USERS_EDIT_SELF-only caller reaches its own form but gets 403 for another user's form and for create. */
	public function testUserEditFormAsksForTheRightLeafForCreateSelfAndOthers(): void
	{
		$self = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9000]), 'GET /user/9000');
		self::assertStringContainsString('household-caller', $self, 'the form carries the user it edits');
		self::assertStringNotContainsString('household-other', $self, 'and nobody else');

		$other = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9001]), 'GET /user/9001');
		self::assertStringContainsString('household-other', $other);

		// views/userform.blade.php used to print $user->picture_file_name unguarded, where
		// the lines around it use empty()/!empty(). The bare read is now null-coalesced
		// the same way, rather than removed: public/viewjs/userform.js's file input
		// "change" handler toggles the picture label visible independent of mode, so it
		// has to stay in the create-mode DOM.
		[, $diagnostics] = self::renderCapturingWarnings(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 'GET /user/new', E_ALL);
		self::assertSame([], $diagnostics, 'the user create form renders with no PHP diagnostics');

		// USERS_EDIT_SELF alone: own form yes, somebody else's no, creating no.
		self::grant(['USERS_EDIT_SELF']);
		self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9000]), 'GET /user/9000 with USERS_EDIT_SELF');
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9001]), 403, 'GET /user/9001 with USERS_EDIT_SELF only');
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 403, 'GET /user/new with USERS_EDIT_SELF only');
	}

	public function testCreatingAnAccountWithoutListAccessSkipsTheRoleLookupAndListRedirect(): void
	{
		$grants = ['USER_ACCOUNTS_CREATE', 'USER_ROLES_UPDATE', 'ROLES_READ'];
		$form = fn () => self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 'GET /user/new');
		foreach ([['USER_ACCOUNTS_CREATE'], $grants] as $withoutList)
		{
			self::grant($withoutList);
			$html = $form();
			self::assertStringNotContainsString('id="user-roles"', $html);
			self::assertStringContainsString('Victual.CanReadUsers = false;', $html);
			$this->expectStatus(fn () => self::$users->UserSettings(self::request(), self::response(), []), 200, 'GET /usersettings');
		}

		self::grant([...$grants, 'USER_ACCOUNTS_READ']);
		$html = $form();
		self::assertStringContainsString('id="user-roles"', $html);
		self::assertStringContainsString('Victual.CanReadUsers = true;', $html);
		self::assertStringContainsString('Victual.CanReadUserGrants = false;', $html);
	}

	/** The create form offers a labelled Roles picker with the default roles pre-selected, and the edit form does not carry it. */
	public function testUserCreateFormOffersRolesPickerWithDefaultsPreselected(): void
	{
		$html = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 'GET /user/new');
		self::assertMatchesRegularExpression('/<label for="user-roles">\s*Roles\s*<\/label>/', $html, 'the picker has an associated label');
		self::assertMatchesRegularExpression('/<select id="user-roles"\s+multiple/', $html, 'the picker is a multi-select');
		self::assertStringContainsString('role="alert"', $html, 'the partial-failure message is an alert region');

		// VICTUAL_DEFAULT_ROLES is a process-fixed constant and is [] here (the shipped
		// default), so nothing is pre-selected; the non-empty case runs in the rbac
		// phase's CHILD subprocess scenario (rbac-subprocess-helper.php).
		$defaults = \Victual\Services\RolesService::GetInstance()->GetDefaultRoleIds();
		$all = array_map('intval', self::$db->query('SELECT id FROM roles')->fetchAll(PDO::FETCH_COLUMN));
		self::assertNotSame([], $all, 'the fixture has roles to offer');
		foreach ($all as $id)
		{
			self::assertStringContainsString('<option value="' . $id . '"', $html, "role $id is offered to an ADMIN caller");
			$selected = (bool)preg_match('/<option value="' . $id . '"\s+selected\s*>/', $html);
			self::assertSame(in_array($id, $defaults, true), $selected, "role $id is pre-selected exactly when it is a default role");
		}

		$edit = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9001]), 'GET /user/9001');
		self::assertStringNotContainsString('id="user-roles"', $edit, 'edit mode keeps roles on the permissions page');
	}

	/** A caller holding only USERS_CREATE (which confers USERS_EDIT) is offered only the roles it may assign; a caller with no USERS_CREATE gets 403 and so never sees the picker. */
	public function testUserCreateFormOffersOnlyTheRolesTheCallerMayAssign(): void
	{
		self::grant(['USERS_CREATE']);
		self::assertTrue(\Victual\Controllers\Users\User::HasPermissions(\Victual\Controllers\Users\User::PERMISSION_USERS_EDIT), 'USERS_CREATE confers USERS_EDIT, which is what the picker is gated on');
		$adminRole = (int)self::$db->query("SELECT id FROM roles WHERE code = 'ADMIN'")->fetchColumn();
		$html = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 'GET /user/new with USERS_CREATE');
		self::assertStringContainsString('id="user-roles"', $html);
		self::assertStringNotContainsString('<option value="' . $adminRole . '"', $html, 'a role the caller could not assign is not offered');

		self::grant(['USERS_EDIT']);
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 403, 'GET /user/new with USERS_EDIT only');
	}

	/** The create flow the form performs: POST /users gives the defaults, PUT /users/{id}/roles then replaces them; a caller without USERS_EDIT is refused the second call and the user keeps its roles. */
	public function testCreateThenSetRolesReplacesTheDefaultsAndIsRefusedWithoutUsersEdit(): void
	{
		$users = new UsersApiController(self::$container);
		$roles = new RolesApiController(self::$container);
		$created = [];
		try
		{
			$response = $users->CreateUser(self::request('POST', [], ['username' => 'household-roles-new', 'password' => 'fixture password only'])->withHeader('Content-Type', 'application/json'), self::response(), []);
			self::assertSame(204, $response->getStatusCode(), 'the create call succeeds with no body: ' . (string)$response->getBody());
			// POST /users answers 204, so the form finds the new id by username, as this does.
			$id = (int)self::$db->query("SELECT id FROM users WHERE username = 'household-roles-new'")->fetchColumn();
			self::assertGreaterThan(0, $id, 'the user exists');
			$created[] = $id;
			$defaults = \Victual\Services\RolesService::GetInstance()->GetDefaultRoleIds();
			$held = fn () => array_map('intval', self::$db->query("SELECT role_id FROM user_roles WHERE user_id = $id ORDER BY role_id")->fetchAll(PDO::FETCH_COLUMN));
			$sorted = $defaults;
			sort($sorted);
			self::assertSame($sorted, $held(), 'CreateUser assigns exactly the default roles');

			$guest = (int)self::$db->query("SELECT id FROM roles WHERE code = 'GUEST'")->fetchColumn();
			$this->expectStatus(fn () => $roles->SetUserRoles(self::request('PUT', [], ['roles' => [$guest]]), self::response(), ['userId' => (string)$id]), 204, 'PUT roles with USERS_EDIT');
			self::assertSame([$guest], $held(), 'the chosen roles replace the defaults');

			// An empty selection is sent as roles: [] and leaves the user with no roles.
			$this->expectStatus(fn () => $roles->SetUserRoles(self::request('PUT', [], ['roles' => []]), self::response(), ['userId' => (string)$id]), 204, 'PUT empty roles with USERS_EDIT');
			self::assertSame([], $held(), 'an empty selection leaves the user with no roles');
			$this->expectStatus(fn () => $roles->SetUserRoles(self::request('PUT', [], ['roles' => [$guest]]), self::response(), ['userId' => (string)$id]), 204, 'PUT roles again');

			// Denied: a caller without USERS_EDIT is refused, and the user keeps its roles.
			self::grant(['USERS_EDIT_SELF', 'USERS_READ']);
			$this->expectStatus(fn () => $roles->SetUserRoles(self::request('PUT', [], ['roles' => []]), self::response(), ['userId' => (string)$id]), 403, 'PUT roles without USERS_EDIT');
			self::assertSame([$guest], $held(), 'the refusal changed nothing');
		}
		finally
		{
			foreach ($created as $id)
			{
				self::$db->exec("DELETE FROM user_roles WHERE user_id = $id; DELETE FROM user_permissions WHERE user_id = $id; DELETE FROM users WHERE id = $id");
			}
		}
	}

	/** The user form answers 403 with no grants for the create form, the caller's own record and another user's record, and leaves every table as it was. */
	public function testUserEditFormRefusalsWriteNothing(): void
	{
		self::grant([]);
		$before = self::stateSnapshot();

		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 'new']), 403, 'GET /user/new with no grants');
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9000]), 403, 'GET /user/9000 with no grants');
		$this->expectStatus(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9001]), 403, 'GET /user/9001 with no grants');

		self::assertSame($before, self::stateSnapshot());
	}

	/** The permission page shows for each permission whether the target holds it directly, through a role, or both; a USERS_READ caller gets disabled controls, and a caller without USERS_READ gets 403. */
	public function testPermissionSourcesRequireGroupReadsAndEscapeEachSource(): void
	{
		$editor = fn () => self::$users->PermissionList(self::request(), self::response(), ['userId' => 9001]);
		$report = fn ($id) => self::$users->PermissionSources(self::request(), self::response(), ['kind' => 'user', 'id' => $id]);
		self::$db->beginTransaction();
		try
		{
			$group = (int)self::$db->query("INSERT INTO user_groups(name) VALUES ('Staff <cooks>') RETURNING id")->fetchColumn();
			self::$db->exec("INSERT INTO group_members(group_id, user_id) VALUES ($group, 9001);
				INSERT INTO group_roles(group_id, role_id) SELECT $group, id FROM roles WHERE code = 'CHILD';
				INSERT INTO user_permissions(user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'PRODUCTS_READ'");
			$key = (int)self::$db->query("INSERT INTO api_keys (user_id, api_key, expires)
				VALUES (9001, 'source-key-secret', now() + interval '1 day') RETURNING id")->fetchColumn();
			$reads = [...\Victual\Controllers\Users\User::GRANT_READS, 'USER_ACCOUNTS_READ'];
			self::grant($reads);
			$this->expectStatus(fn () => $report('9001'), 403, 'A role read cannot reveal group membership');
			self::assertStringNotContainsString('/permission-sources/', self::render($editor, 'Editor without group read'));
			self::grant([...$reads, 'GROUPS_READ']);
			$html = self::render($editor, 'Editor without key read');
			self::assertStringContainsString('/permission-sources/user/9001', $html);
			self::assertStringNotContainsString('/permission-sources/key/', $html);
			self::grant(['ADMIN']);
			self::assertStringContainsString('/permission-sources/key/' . $key, self::render($editor, 'Editor with key read'));
			$html = self::render(fn () => $report('9001'), 'User permission sources');
			self::assertStringContainsString('Staff &lt;cooks&gt;', $html);
			self::assertStringNotContainsString('Staff <cooks>', $html);
			self::assertStringContainsString('through role CHILD', $html);
			self::assertStringContainsString('Direct grant', $html);
			self::assertStringNotContainsString('source-key-secret', $html);
			$this->expectStatus(fn () => $report('9001tail'), 404, 'Do not coerce an invalid ID to an existing user');
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testPermissionListRendersTheTargetsGrantsAndSaysWhetherTheCallerMayEdit(): void
	{
		// Give the target a grant of its own, so the page has something true to report.
		// EQUIPMENT is not in the CHILD role and TASKS_VIEW is, so granting both directly
		// gives the page one leaf held only directly and one held both ways.
		self::$db->exec("INSERT INTO user_permissions (user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name IN ('EQUIPMENT', 'TASKS_VIEW')");
		// And a role, so the page has both kinds of grant to report - the direct one and
		// the one held through a role, which are separate lists on that page.
		$childRole = (int)self::$db->query("SELECT id FROM roles WHERE code = 'CHILD'")->fetchColumn();
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9001, ' . $childRole . ')');

		try
		{
			$html = self::render(fn () => self::$users->PermissionList(self::request(), self::response(), ['userId' => 9001]), 'GET /user/9001/permissions');
			self::assertStringContainsString('household-other', $html, 'the page names the user whose permissions it shows');

			// The page's whole job: saying, per permission, whether this user holds it
			// directly or through a role. Both are true of 9001 and of different leaves.
			self::assertSame(['direct' => '1', 'inherited' => '0'], self::permissionCheckbox($html, 'EQUIPMENT'), 'EQUIPMENT was granted to 9001 directly and by no role');
			self::assertSame(['direct' => '0', 'inherited' => '1'], self::permissionCheckbox($html, 'CHORES_VIEW'), 'CHORES_VIEW reaches 9001 through the CHILD role only');
			self::assertSame(['direct' => '1', 'inherited' => '1'], self::permissionCheckbox($html, 'TASKS_VIEW'), 'TASKS_VIEW reaches 9001 both ways, and the page says so - that overlap is what survives removing the role');
			self::assertSame(['direct' => '0', 'inherited' => '0'], self::permissionCheckbox($html, 'ADMIN'), 'and 9001 holds ADMIN neither way');

			// USERS_READ alone opens the page; it does not make the boxes editable, which is
			// the ADMIN-versus-USERS_READ mismatch docs/plans/19-rbac.md question 9 closed.
			self::grant(['USERS_READ']);
			$readOnly = self::render(fn () => self::$users->PermissionList(self::request(), self::response(), ['userId' => 9001]), 'GET /user/9001/permissions with USERS_READ');
			self::assertStringContainsString('household-other', $readOnly);
			self::assertStringContainsString('id="permission-editor"', $readOnly);
			self::assertStringContainsString('data-read="LOCATIONS_READ"', $readOnly);
			self::assertStringNotContainsString('class="permission-add-reads ', $readOnly);
			self::assertStringContainsString('disabled', explode('<h3', $readOnly)[0], 'a caller who may read but not edit gets the controls disabled');

			self::grant(['CHORES_VIEW']);
			$this->expectStatus(fn () => self::$users->PermissionList(self::request(), self::response(), ['userId' => 9001]), 403, 'GET /user/9001/permissions without USERS_READ');
		}
		finally
		{
			self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9001; DELETE FROM user_roles WHERE user_id = 9001');
		}
	}

	/** The roles list links to the seeded ADMIN, ADULT, CHILD and GUEST roles, and the role form is populated from the role it edits. */
	public function testRolePagesListTheSeededRolesAndCarryTheOneTheyEdit(): void
	{
		// Asserted on the per-role link the list builds, not on the role code as text:
		// every page embeds the caller's own resolved permissions, so "ADMIN appears
		// somewhere" is true of all of them.
		$list = self::render(fn () => self::$users->RolesList(self::request(), self::response(), []), 'GET /roles');
		foreach (['ADMIN', 'ADULT', 'CHILD', 'GUEST'] as $code)
		{
			$id = (int)self::$db->query("SELECT id FROM roles WHERE code = '$code'")->fetchColumn();
			self::assertStringContainsString('/role/' . $id . '"', $list, "the list links to the $code role, which a fresh household has");
		}

		$roleId = (int)self::$db->query("SELECT id FROM roles WHERE code = 'CHILD'")->fetchColumn();
		$edit = self::render(fn () => self::$users->RoleEditForm(self::request(), self::response(), ['roleId' => (string)$roleId]), 'GET /role/{id}');
		self::assertStringContainsString('value="CHILD"', $edit, 'the role form is populated from the role it edits');

		$create = self::render(fn () => self::$users->RoleEditForm(self::request(), self::response(), ['roleId' => 'new']), 'GET /role/new');
		self::assertStringNotContainsString('value="CHILD"', $create, 'and the create form starts empty');

		self::grant(['CHORES_VIEW']);
		$this->expectStatus(fn () => self::$users->RolesList(self::request(), self::response(), []), 403, 'GET /roles without USERS_READ');
		$this->expectStatus(fn () => self::$users->RoleEditForm(self::request(), self::response(), ['roleId' => 'new']), 403, 'GET /role/new without USERS_READ');
	}

	public function testServicesPageRequiresManagementAndNeverShowsSecretMaterial(): void
	{
		$page = fn () => self::$users->Services(self::request(), self::response(), []);
		self::$db->beginTransaction();
		try
		{
			self::grant([]);
			$this->expectStatus($page, 403, 'The service page requires the management leaf');
			$about = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about');
			self::assertStringNotContainsString('/services"', $about);

			self::grant(['SERVICE_ACCOUNTS_MANAGE']);
			self::$db->exec("INSERT INTO victual_auth.service_accounts (name) VALUES ('Kitchen <staff>');
				INSERT INTO api_keys (user_id, api_key, key_type, expires)
				VALUES (9000, 'calendar-browser-secret', 'special-purpose-calendar-ical', now() + interval '1 day')");
			$html = self::render($page, 'GET /services');
			self::assertStringContainsString('/services"', $html);
			self::assertStringNotContainsString('id="workload-reads"', $html);
			self::grant(['SERVICE_ACCOUNTS_MANAGE', 'PERMISSIONS_READ']);
			$withReads = self::render($page, 'GET /services with permission catalog read');
			self::assertStringContainsString('id="workload-reads"', $withReads);
			self::assertStringContainsString('value="LOCATIONS_READ"', $withReads);
			self::assertStringNotContainsString('value="PRODUCTS_CREATE"', $withReads);
			self::assertStringContainsString('Kitchen &lt;staff&gt;', $html);
			self::assertStringContainsString('special-key/calendar-sharing', $html);
			self::assertStringContainsString('Publish version', $html);
			self::assertStringContainsString('Preview changes', $html);
			self::assertStringContainsString('Revoke credential', $html);
			self::assertSame(1, substr_count($html, 'revoke-account'), 'Only a custom account can be revoked');
			self::assertStringNotContainsString('calendar-browser-secret', $html);
			self::assertStringNotContainsString('id="service-bind"', $html);
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testGroupPagesShowManualAndProviderManagedGroups(): void
	{
		$manual = (int)self::$db->query("INSERT INTO user_groups(name, description) VALUES ('Weekend <cooks>', 'Cooking group') RETURNING id")->fetchColumn();
		$managed = (int)self::$db->query("INSERT INTO user_groups(name, provider_mapping) VALUES ('Outside cooks', 'private-mapping-key') RETURNING id")->fetchColumn();
		try
		{
			self::$db->exec("INSERT INTO group_members(group_id, user_id) VALUES ($manual, 9001), ($managed, 9001)");
			self::$db->exec("INSERT INTO group_roles(group_id, role_id) SELECT $manual, id FROM roles WHERE code = 'GUEST'");
			$list = fn () => self::$users->GroupsList(self::request(), self::response(), []);
			$edit = fn (int $id) => self::$users->GroupEditForm(self::request(), self::response(), ['groupId' => (string)$id]);
			$create = fn () => self::$users->GroupEditForm(self::request(), self::response(), ['groupId' => 'new']);

			$html = self::render($list, 'GET /groups');
			self::assertStringContainsString('Weekend &lt;cooks&gt;', $html);
			self::assertStringContainsString('/group/' . $manual . '"', $html);
			self::assertStringContainsString('/group/new"', $html);
			self::assertStringContainsString('Provider-managed', $html);
			self::assertStringNotContainsString('private-mapping-key', $html);

			$html = self::render(fn () => $edit($manual), 'GET manual group');
			self::assertStringContainsString('Cooking group', $html);
			self::assertMatchesRegularExpression('/value="9001"\s+selected\s*>household-other<\/option>/', $html);
			$role = (int)self::$db->query("SELECT id FROM roles WHERE code = 'GUEST'")->fetchColumn();
			self::assertMatchesRegularExpression('/value="' . $role . '"\s+selected\s*>/', $html);
			self::assertStringContainsString('Preview membership changes', $html);
			self::assertStringContainsString('Preview role changes', $html);
			self::assertStringContainsString('id="group-delete"', $html);

			$html = self::render(fn () => $edit($managed), 'GET provider-managed group');
			self::assertStringContainsString('The identity provider manages this group’s membership.', $html);
			self::assertStringContainsString('household-other', $html);
			self::assertStringNotContainsString('private-mapping-key', $html);
			self::assertStringNotContainsString('Preview membership changes', $html);
			self::assertStringNotContainsString('id="group-delete"', $html);
			self::assertStringContainsString('Preview role changes', $html);

			self::grant([]);
			$this->expectStatus($list, 403, 'Group list without group read');
			$this->expectStatus(fn () => $edit($manual), 403, 'Group detail without group read');
			$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about with no grants');
			self::assertStringNotContainsString('/groups"', $html);

			self::grant(['GROUPS_READ']);
			$html = self::render($list, 'GET /groups with group read only');
			self::assertStringContainsString('Weekend &lt;cooks&gt;', $html);
			self::assertStringNotContainsString('/group/' . $manual . '"', $html);
			self::assertStringNotContainsString('/group/new"', $html);
			self::assertStringContainsString('/groups"', $html);
			$this->expectStatus(fn () => $edit($manual), 403, 'Group detail without account read');
			$this->expectStatus($create, 403, 'Group creation without group create');

			self::grant(['GROUPS_READ', 'USER_ACCOUNTS_READ']);
			$this->expectStatus(fn () => $edit($manual), 403, 'Group detail without role read');

			self::grant(['GROUPS_READ', 'GROUPS_CREATE']);
			[$html, $diagnostics] = self::renderCapturingWarnings($create, 'GET /group/new with group create');
			self::assertSame([], $diagnostics);
			self::assertStringContainsString('Save group details', $html);
			self::assertStringNotContainsString('id="group-members-form"', $html);

			self::grant(['GROUPS_READ', 'USER_ACCOUNTS_READ', 'ROLES_READ']);
			$html = self::render(fn () => $edit($manual), 'GET manual group with read permissions');
			self::assertStringContainsString('household-other', $html);
			self::assertStringNotContainsString('Save group details', $html);
			self::assertStringNotContainsString('Preview membership changes', $html);
			self::assertStringNotContainsString('Preview role changes', $html);
			self::assertStringNotContainsString('id="group-delete"', $html);
		}
		finally
		{
			self::$db->exec("DELETE FROM user_groups WHERE id IN ($manual, $managed)");
		}
	}

	/**
	 * /usersettings is every user's own page: plan 19 gates the management views, not this
	 * one, so a caller holding nothing still reaches their own settings.
	 */
	public function testUserSettingsIsReachableByAnyCallerAndOffersTheInstalledLanguages(): void
	{
		self::grant([]);
		$html = self::render(fn () => self::$users->UserSettings(self::request(), self::response(), []), 'GET /usersettings with no grants');
		// The list is scandir() over localization/, so what it offers is what is installed.
		$installed = array_values(array_filter(scandir(VICTUAL_ROOT_PATH . '/localization'), fn ($item) => $item !== '.' && $item !== '..' && is_dir(VICTUAL_ROOT_PATH . '/localization/' . $item)));
		self::assertContains('en', $installed, 'the repository ships en, or this asserts nothing');
		foreach ($installed as $language)
		{
			self::assertStringContainsString('<option value="' . $language . '"', $html, "the settings page offers the installed language $language");
		}
		self::assertStringNotContainsString('<option value="kl_GL"', $html, 'and offers nothing that is not installed');
	}

	// ------------------------------------------------------------- label designer

	/** The label template list and editor render for an administrator and answer 403 for a USERS_READ caller, writing nothing. */
	public function testLabelTemplatePagesRequireTheirResourceReads(): void
	{
		$list = self::render(fn () => self::$labelTemplates->TemplatesList(self::request(), self::response(), []), 'GET /labeltemplates');
		self::assertStringContainsString('Template listed', $list);
		self::assertStringContainsString('Template second', $list, 'the list is every template');

		$editor = self::render(fn () => self::$labelTemplates->TemplateEditor(self::request(), self::response(), ['templateId' => (string)self::$ids['Template listed']]), 'GET /labeltemplate/{id}');
		self::assertStringContainsString('Template listed', $editor, 'the editor carries the template it opens');
		self::assertStringNotContainsString('Template second', $editor, 'and no other');
		// The version list renders, and the layout's asset URLs still carry the application
		// version rather than the list's last row.
		self::assertMatchesRegularExpression('/<option value="' . self::$ids['Template listed v1'] . '"\s+selected\s*>/', $editor,
			'the published version is offered and selected as the one that prints');
		self::assertStringContainsString('bootstrap.min.css?v=' . ApplicationService::GetInstance()->GetAssetVersion() . '"', $editor,
			'the layout still versions its assets with the application version');
		// Issue #1034: each printer carries the printable width centring uses. The fixture
		// printer's driver has no settings schema, so it does not resolve and carries null,
		// and the page still renders.
		self::assertMatchesRegularExpression('/"name":"Household label printer",[^}]*"printable_width_um":null\}/', $editor,
			'a printer that does not resolve has no printable width');

		self::grant(['USERS_READ']);
		$before = self::stateSnapshot();
		$this->expectStatus(fn () => self::$labelTemplates->TemplatesList(self::request(), self::response(), []), 403, 'GET /labeltemplates without label reads');
		$this->expectStatus(fn () => self::$labelTemplates->TemplateEditor(self::request(), self::response(), ['templateId' => (string)self::$ids['Template listed']]), 403, 'GET /labeltemplate/{id} without label reads');
		self::assertSame($before, self::stateSnapshot(), 'the refusals wrote nothing');
	}

	/**
	 * Opening a template id that does not exist answers 404, as
	 * LabelTemplatesController::TemplateEditor() throws a Slim HttpNotFoundException for
	 * it - the idiom the other page controllers extending BaseController use - rather than
	 * calling GenericErrorResponse(), which is defined on BaseApiController and not on
	 * BaseController.
	 */
	public function testTemplateEditorForAnUnknownTemplateAnswers404(): void
	{
		$this->expectStatus(
			fn () => self::$labelTemplates->TemplateEditor(self::request(), self::response(), ['templateId' => '999999']),
			404,
			'GET /labeltemplate/{id} for an id that does not exist'
		);
	}

	/** The label print jobs and printers pages render for an administrator and answer 403 for a USERS_READ caller, writing nothing. */
	public function testLabelPrintJobPagesRequireTheirResourceReads(): void
	{
		self::render(fn () => self::$labelPrintJobs->Index(self::request(), self::response(), []), 'GET /labelprintjobs');
		$printers = self::render(fn () => self::$labelPrintJobs->Printers(self::request(), self::response(), []), 'GET /labelprinters');
		// Both credentials a label deployment needs are issued from this page (issue 1056).
		self::assertStringContainsString('id="label-worker-credential"', $printers);
		self::assertStringContainsString('id="label-renderer-credential"', $printers);
		self::assertStringContainsString('id="label-worker-registered"', $printers);

		self::grant(['USERS_READ']);
		$before = self::stateSnapshot();
		$this->expectStatus(fn () => self::$labelPrintJobs->Index(self::request(), self::response(), []), 403, 'GET /labelprintjobs without label reads');
		$this->expectStatus(fn () => self::$labelPrintJobs->Printers(self::request(), self::response(), []), 403, 'GET /labelprinters without label reads');
		self::assertSame($before, self::stateSnapshot());
	}

	public function testDelegatedLabelPagesRequireTheReadsTheyDisplay(): void
	{
		self::grant(['LABEL_TEMPLATES_READ', 'LABEL_TEMPLATE_VERSIONS_READ']);
		$list = self::render(fn () => self::$labelTemplates->TemplatesList(self::request(), self::response(), []), 'GET /labeltemplates');
		self::assertStringContainsString('Template listed', $list);
		$editor = fn () => self::$labelTemplates->TemplateEditor(self::request(), self::response(), ['templateId' => (string)self::$ids['Template listed']]);
		$this->expectStatus($editor, 403, 'editor without configuration reads');
		self::grant(['LABEL_TEMPLATES_READ', 'LABEL_TEMPLATE_VERSIONS_READ', 'LABEL_MEDIA_PROFILES_READ', 'LABEL_DRIVERS_READ', 'LABEL_ASSETS_READ', 'LABEL_PRINTERS_READ']);
		self::render($editor, 'GET /labeltemplate/{id}');
		self::grant(['LABEL_PRINTERS_READ', 'LABEL_WORKERS_READ', 'LABEL_DRIVERS_READ']);
		self::render(fn () => self::$labelPrintJobs->Printers(self::request(), self::response(), []), 'GET /labelprinters');
		$monitor = fn () => self::$labelPrintJobs->Index(self::request(), self::response(), []);
		$this->expectStatus($monitor, 403, 'printer reads alone cannot open the monitor');
		self::grant(['PRINT_JOBS_READ', 'PRINT_ATTEMPTS_READ', 'LABEL_PRINTERS_READ', 'LABEL_PRINTER_STATUS_READ', 'LABEL_RENDER_REQUESTS_READ']);
		self::render($monitor, 'GET /labelprintjobs');
	}

	// ------------------------------------------------------------------------ login

	/** The login page renders a form with a username field for an authenticated caller. */
	public function testLoginPageRendersForAnAuthenticatedCaller(): void
	{
		$html = self::render(fn () => self::$login->LoginPage(self::request(), self::response(), []), 'GET /login');
		self::assertStringContainsString('name="username"', $html, 'the login page is a credential form whatever the caller is');
	}

	/**
	 * The login form for a caller who has not authenticated. It has to be a process of its
	 * own: VICTUAL_AUTHENTICATED is a constant the harness fixes at true, and whether the
	 * page renders for somebody who is not authenticated is exactly the question.
	 */
	public function testLoginPageRendersForAnUnauthenticatedCaller(): void
	{
		$answer = self::sendThroughTheStack('GET', '/login');

		self::assertSame(200, $answer['status'], 'the login page is reachable without a session, or nobody could ever log in');
		self::assertStringContainsString('name="username"', $answer['body']);
	}

	/** A login with valid credentials answers 302 to the root page and adds one session row for the user. */
	public function testProcessLoginWithValidCredentialsCreatesASessionAndRedirectsHome(): void
	{
		$password = 'household-login-password';
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9002, 'household-login', '" . password_hash($password, PASSWORD_ARGON2ID) . "')");

		try
		{
			$before = (int)self::$db->query('SELECT COUNT(*) FROM sessions WHERE user_id = 9002')->fetchColumn();

			$response = self::$login->ProcessLogin(self::request('POST', [], ['username' => 'household-login', 'password' => $password]), self::response(), []);

			self::assertSame(302, $response->getStatusCode(), 'a valid login is a redirect');
			self::assertSame('http://localhost/', $response->getHeaderLine('Location'), 'and it lands on the root page');
			self::assertSame($before + 1, (int)self::$db->query('SELECT COUNT(*) FROM sessions WHERE user_id = 9002')->fetchColumn(), 'a successful login leaves a session row behind');
		}
		finally
		{
			self::$db->exec('DELETE FROM sessions WHERE user_id = 9002');
			self::$db->exec('DELETE FROM users WHERE id = 9002');
		}
	}

	/** A login with a base64-encoded password field is decoded, redirects to the root page and creates one session. */
	public function testProcessLoginAcceptsABase64EncodedPassword(): void
	{
		$password = 'household-login-password';
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9003, 'household-login-b64', '" . password_hash($password, PASSWORD_ARGON2ID) . "')");

		try
		{
			$response = self::$login->ProcessLogin(self::request('POST', [], ['username' => 'household-login-b64', 'password_base64' => base64_encode($password)]), self::response(), []);

			self::assertSame('http://localhost/', $response->getHeaderLine('Location'), 'password_base64 is decoded and accepted like a plain password');
			self::assertSame(1, (int)self::$db->query('SELECT COUNT(*) FROM sessions WHERE user_id = 9003')->fetchColumn());
		}
		finally
		{
			self::$db->exec('DELETE FROM sessions WHERE user_id = 9003');
			self::$db->exec('DELETE FROM users WHERE id = 9003');
		}
	}

	/** Logins with a wrong password, an unknown user, an empty password or no fields are sent back and create no session. */
	public function testProcessLoginWithABadCredentialSendsTheCallerBackAndCreatesNoSession(): void
	{
		$password = 'household-login-password';
		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9004, 'household-login-bad', '" . password_hash($password, PASSWORD_ARGON2ID) . "')");

		try
		{
			foreach ([
				'wrong password' => ['username' => 'household-login-bad', 'password' => 'not the password'],
				'unknown username' => ['username' => 'nobody-by-that-name', 'password' => $password],
				'empty password' => ['username' => 'household-login-bad', 'password' => ''],
				'nothing at all' => [],
			] as $what => $body)
			{
				$response = self::$login->ProcessLogin(self::request('POST', [], $body), self::response(), []);

				self::assertSame(302, $response->getStatusCode(), "$what is answered with a redirect");
				self::assertSame('http://localhost/login?invalid=true', $response->getHeaderLine('Location'), "$what sends the caller back to the form, flagged invalid");
				self::assertSame(0, (int)self::$db->query('SELECT COUNT(*) FROM sessions WHERE user_id = 9004')->fetchColumn(), "$what creates no session");
			}
		}
		finally
		{
			self::$db->exec('DELETE FROM users WHERE id = 9004');
		}
	}

	/** Logging out redirects to the root page and deletes the session row, and logging out again with no cookie also redirects without error. */
	public function testLogoutDeletesTheSessionRowAndIsHarmlessWhenThereIsNoCookie(): void
	{
		self::$db->exec("INSERT INTO sessions(session_key, user_id, expires) VALUES ('" . \Victual\Services\SessionService::HashKey('household-logout-key') . "', 9000, now() + interval '1 day')");

		$response = self::$login->Logout(
			self::request('POST')->withCookieParams([\Victual\Services\SessionService::SESSION_COOKIE_NAME => 'household-logout-key']),
			self::response(),
			[]
		);

		self::assertSame(302, $response->getStatusCode());
		self::assertSame('http://localhost/', $response->getHeaderLine('Location'), 'logging out lands on the root page');
		self::assertSame(0, (int)self::$db->query("SELECT COUNT(*) FROM sessions WHERE session_key = '" . \Victual\Services\SessionService::HashKey('household-logout-key') . "'")->fetchColumn(), 'the session row is gone');

		// Logging out twice is a thing people do; the second one carries no cookie.
		$again = self::$login->Logout(self::request('POST'), self::response(), []);
		self::assertSame(302, $again->getStatusCode(), 'a logout without a cookie is not an error');
	}

	// ----------------------------------------------------------------------- system

	/**
	 * The about page is where an operator reads what they are running, so the values it
	 * reports have to be the live ones: the version from version.json and the highest
	 * migration this schema has actually applied.
	 */
	public function testAboutPageReportsTheRealVersionAndTheRealMigrationLevel(): void
	{
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about');

		$version = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/version.json'));
		self::assertStringContainsString('<code>' . $version->Version . '</code>', $html, 'the reported version is the installed one');
		self::assertStringContainsString('<code>' . $version->ReleaseDate . '</code>', $html);

		$migration = (int)self::$db->query('SELECT MAX(migration) FROM migrations')->fetchColumn();
		self::assertGreaterThan(0, $migration, 'the schema this class migrated has migrations in it');
		self::assertStringContainsString('<code>' . $migration . '</code>', $html, 'the reported database version is the schema\'s own highest migration');

		self::assertStringContainsString('<code>PostgreSQL ', $html, 'and the engine it reports is the one actually serving it (ADR-0008)');
		self::assertStringContainsString('<code>' . phpversion() . '</code>', $html);
	}

	/**
	 * Plan 42 piece 10: a caller without SYSTEM_INFO_READ sees the About page without the PHP,
	 * database engine and OS rows - the rows are not rendered at all, rather than rendered
	 * empty - and still sees the version, release date, schema version and client.
	 */
	public function testAboutPageRequiresSystemInfoReadForTheEnvironmentRows(): void
	{
		self::grantRole('CHILD');
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about as CHILD');

		foreach (['PHP Version', 'Database Engine', '>OS<'] as $label)
		{
			self::assertStringNotContainsString($label, $html, "no $label row without SYSTEM_INFO_READ");
		}
		self::assertStringNotContainsString('<code>' . phpversion() . '</code>', $html, 'the PHP version is not on the page');
		self::assertStringNotContainsString('<code>PostgreSQL ', $html, 'the engine version is not on the page');
		self::assertStringNotContainsString('<code></code>', $html, 'no row is left behind with an empty value');

		$version = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/version.json'));
		self::assertStringContainsString('<code>' . $version->Version . '</code>', $html, 'the version row stays');
		$migration = (int)self::$db->query('SELECT MAX(migration) FROM migrations')->fetchColumn();
		self::assertStringContainsString('<code>' . $migration . '</code>', $html, 'the database version row stays');
		self::assertStringContainsString('>Client<', $html, 'the client row stays');

		self::grant(['SYSTEM_INFO_READ']);
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about with SYSTEM_INFO_READ alone');
		self::assertStringContainsString('<code>' . phpversion() . '</code>', $html);
		self::assertStringContainsString('<code>PostgreSQL ', $html);
		self::assertStringContainsString('>OS<', $html);

		self::grantRole('ADMIN');
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about as ADMIN');
		foreach (['PHP Version', 'Database Engine', '>OS<'] as $label)
		{
			self::assertStringContainsString($label, $html, "an administrator still sees the $label row");
		}
	}

	/** The about page shows the newest changelog release version and renders one entry for every changelog file. */
	public function testAboutPageCarriesTheChangelogNewestFirst(): void
	{
		$html = self::render(fn () => self::$system->About(self::request(), self::response(), []), 'GET /about');

		$files = array_values(array_filter(glob(VICTUAL_ROOT_PATH . '/changelog/*.md'), fn ($f) => basename($f) !== '__TEMPLATE.md'));
		self::assertNotEmpty($files, 'the repository ships a changelog, or this asserts nothing');

		$numbers = array_map(fn ($f) => intval(explode('_', basename($f))[0]), $files);
		$newest = explode('_', basename($files[array_search(max($numbers), $numbers, true)]));

		self::assertStringContainsString($newest[1], $html, 'the newest release version is on the page');
		self::assertSame(count($files), substr_count($html, 'Released on <span'), 'every changelog entry is rendered');
	}

	/** The barcode scanner testing page renders with a 200 answer. */
	public function testBarcodeScannerTestingPageRenders(): void
	{
		self::render(fn () => self::$system->BarcodeScannerTesting(self::request(), self::response(), []), 'GET /barcodescannertesting');
	}

	/**
	 * The manifest is the PWA descriptor a browser installs from; its start_url and name
	 * come from the base64 "data" parameter the page that links to it built.
	 */
	public function testManifestIsJsonBuiltFromTheEncodedParameter(): void
	{
		$response = self::$system->Manifest(self::request('GET', ['data' => base64_encode('Household#/choresoverview')]), self::response(), []);

		self::assertSame(200, $response->getStatusCode());
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));

		$manifest = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame('Victual Household', $manifest['name'], 'the suffix comes from the first half of the encoded pair');
		self::assertSame('/choresoverview', $manifest['start_url'], 'and the start URL from the second');
		self::assertSame('standalone', $manifest['display'], 'a PWA descriptor, not a browser tab');
		self::assertNotEmpty($manifest['icons'][0]['src']);
	}

	/**
	 * Issue #1047: the "data" pair is the caller's own bytes, so it can be invalid UTF-8.
	 * That is the standard JSON 500 body, not an empty 200 - and JSON rather than the HTML
	 * error page, which is what a throw from this non-API route would have rendered.
	 */
	public function testManifestWithAnUnencodableNameIsTheStandardJson500(): void
	{
		$response = self::$system->Manifest(self::request('GET', ['data' => base64_encode("bad \xFF name#/choresoverview")]), self::response(), []);

		self::assertSame(500, $response->getStatusCode());
		self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
		self::assertSame(['error_message' => 'The response could not be encoded as JSON'], json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR));
	}

	/**
	 * GET / chooses where a caller lands. VICTUAL_ENTRY_PAGE is 'stock' here, so an
	 * administrator goes to the stock overview and somebody who may not see stock is sent
	 * to /about rather than to a page that would refuse them.
	 */
	public function testRootRedirectsToTheEntryPageTheCallerMayActuallyView(): void
	{
		$response = self::$system->Root(self::request(), self::response(), []);
		self::assertSame(302, $response->getStatusCode(), 'the root route is a redirect');
		self::assertSame('http://localhost/stockoverview', $response->getHeaderLine('Location'));

		$reads = ['STOCK_ENTRIES_READ', 'PRODUCTS_READ', 'PRODUCT_GROUPS_READ', 'QUANTITY_UNITS_READ', 'STORES_READ', 'LOCATIONS_READ'];
		self::grant($reads);
		$fallback = self::$system->Root(self::request(), self::response(), []);
		self::assertSame('http://localhost/about', $fallback->getHeaderLine('Location'), 'The overview would refuse a caller missing barcode access');

		self::grant([...$reads, 'PRODUCT_BARCODES_READ']);
		$direct = self::$system->Root(self::request(), self::response(), []);
		self::assertSame('http://localhost/stockoverview', $direct->getHeaderLine('Location'), 'Direct reads suffice without STOCK_VIEW');
	}

	/** In production mode the root route leaves every table and the migration level unchanged. */
	public function testRootWritesNothingInProductionMode(): void
	{
		// VICTUAL_MODE is 'production' here, as a real installation's is: opening the root page
		// must not generate demo data and must not migrate.
		$before = self::stateSnapshot();
		$migrationBefore = (int)self::$db->query('SELECT MAX(migration) FROM migrations')->fetchColumn();

		self::$system->Root(self::request(), self::response(), []);

		self::assertSame($before, self::stateSnapshot(), 'the root page is a redirect, not a seeder');
		self::assertSame($migrationBefore, (int)self::$db->query('SELECT MAX(migration) FROM migrations')->fetchColumn(), 'and it does not migrate');
	}

	// ------------------------------------------------------------------ subprocess

	/**
	 * One request through the real middleware stack, for the cases that need a caller
	 * identity the harness process cannot have. Shape from WireContractTest.php:190-233.
	 *
	 * @return array{status: int, body: string}
	 */
	private static function sendThroughTheStack(string $method, string $path, array $extraEnv = [], ?string $cookie = null): array
	{
		$spec = ['method' => $method, 'path' => $path];

		if ($cookie !== null)
		{
			$spec['cookie'] = $cookie;
		}

		// $_SERVER carries non-scalar entries (argv among them) that proc_open's env
		// conversion cannot stringify.
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		], $extraEnv);

		$finished = Subprocess::Completed(Subprocess::run([PHP_BINARY, __DIR__ . '/request-subprocess-helper.php', base64_encode(json_encode($spec))], $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$result = json_decode((string)$output, true);
		self::assertIsArray($result, "the request helper printed no JSON for $method $path. stdout: $output\nstderr: $errors");

		return $result;
	}

	/**
	 * GET / through the whole stack, with the entry page and any other setting the
	 * scenario needs supplied as environment variables - which is how Setting() takes an
	 * override (helpers/extensions.php:400). tests/Pgsql/root-subprocess-helper.php is the
	 * existing helper for exactly this and prints the Location header this asserts on.
	 *
	 * @return array{status: int, location: string}
	 */
	private static function getRootThroughTheStack(?string $sessionKey, array $extraEnv = []): array
	{
		$inherited = array_filter(array_merge($_SERVER, $_ENV), 'is_scalar');
		$env = array_merge($inherited, [
			'RBAC_TEST_SCHEMA' => self::Schema(),
			'PHPUNIT_DB_NAME' => getenv('PHPUNIT_DB_NAME'),
			'VICTUAL_DATAPATH' => getenv('VICTUAL_DATAPATH'),
			'PGHOST' => getenv('PGHOST'),
			'PGPORT' => getenv('PGPORT'),
			'PGUSER' => getenv('PGUSER'),
			'PGPASSWORD' => getenv('PGPASSWORD'),
			'VICTUAL_ROOT' => VICTUAL_ROOT_PATH,
		], $extraEnv);

		$finished = Subprocess::Completed(Subprocess::run(array_merge([PHP_BINARY, __DIR__ . '/root-subprocess-helper.php'], $sessionKey === null ? [] : [$sessionKey]), $env));
		$output = $finished['stdout'];
		$errors = $finished['stderr'];

		$result = json_decode((string)$output, true);
		self::assertIsArray($result, "the root helper printed no JSON. stdout: $output\nstderr: $errors");

		return $result;
	}

	/**
	 * Every entry page a household can configure. Each branch of GetEntryPageRelative()
	 * is gated on its own leaf as well as on its feature flag, so a household that
	 * configures one gets it, and a caller who may not see it is sent to /about rather
	 * than to a page that would refuse them.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function gatedEntryPages(): array
	{
		return [
			'stock' => ['stock', '/stockoverview', 'STOCK_VIEW'],
			'shoppinglist' => ['shoppinglist', '/shoppinglist', 'SHOPPINGLIST_VIEW'],
			'recipes' => ['recipes', '/recipes', 'RECIPES_VIEW'],
			'chores' => ['chores', '/choresoverview', 'CHORES_VIEW'],
			'tasks' => ['tasks', '/tasks', 'TASKS_VIEW'],
			'batteries' => ['batteries', '/batteriesoverview', 'BATTERIES_VIEW'],
			'equipment' => ['equipment', '/equipment', 'EQUIPMENT_VIEW'],
			'calendar' => ['calendar', '/calendar', 'CALENDAR_VIEW'],
			'mealplan' => ['mealplan', '/mealplan', 'MEALPLAN_VIEW'],
		];
	}

	/** With the entry page setting, a caller holding the page's view permission is redirected to it and a caller without it is redirected to /about. */
	#[\PHPUnit\Framework\Attributes\DataProvider('gatedEntryPages')]
	public function testConfiguredEntryPageIsHonouredForACallerWhoMayViewItAndNotForOneWhoMayNot(string $entryPage, string $target, string $leaf): void
	{
		$granted = self::getRootThroughTheStack('household-entry-admin', ['VICTUAL_ENTRY_PAGE' => $entryPage]);
		self::assertSame(302, $granted['status']);
		self::assertSame('http://localhost' . $target, $granted['location'], "$entryPage: a caller holding $leaf lands on it");

		$refused = self::getRootThroughTheStack('household-entry-narrow', ['VICTUAL_ENTRY_PAGE' => $entryPage]);
		self::assertSame(302, $refused['status']);
		self::assertSame('http://localhost/about', $refused['location'], "$entryPage: a caller without $leaf is sent to /about instead");
	}

	/**
	 * Plan 32 moved chores and batteries onto the label subsystem, so with
	 * FEATURE_FLAG_LABELS on and a printer configured their pages offer a print action,
	 * and with it off they do not. The flag is a constant, so the "on" half is a process
	 * of its own.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function labelPrintingPages(): array
	{
		return [
			'chores overview' => ['/choresoverview', 'chore-label-print'],
			'batteries overview' => ['/batteriesoverview', 'battery-label-print'],
			'chore form' => ['/chore/%chore%', 'chore-form-printer'],
			'battery form' => ['/battery/%battery%', 'battery-form-printer'],
		];
	}

	private static function labelPrintingPath(string $path): string
	{
		return str_replace(['%chore%', '%battery%'], [(string)self::$ids['Chore overdue'], (string)self::$ids['Battery overdue']], $path);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('labelPrintingPages')]
	public function testHouseholdPrintControlsRequireThePrintGrant(string $path, string $marker): void
	{
		$reads = match ($path) {
			'/chore/%chore%' => ['CHORES_READ', 'PRODUCTS_READ', 'USER_ACCOUNTS_READ'],
			'/choresoverview' => ['CHORES_READ'],
			default => ['BATTERIES_READ'],
		};
		$path = self::labelPrintingPath($path);
		$page = fn () => self::sendThroughTheStack('GET', $path, ['VICTUAL_FEATURE_FLAG_LABELS' => '1'], 'household-entry-narrow');
		$grant = self::$db->prepare('INSERT INTO user_permissions (user_id, permission_id) SELECT 9011, id FROM permission_hierarchy WHERE name = ?');
		try
		{
			foreach ($reads as $read)
			{
				$grant->execute([$read]);
			}
			$reader = $page();
			self::assertSame(200, $reader['status'], $path);
			self::assertStringNotContainsString($marker, $reader['body']);
			self::assertStringNotContainsString('Household label printer', $reader['body']);
			$grant->execute(['LABELS_PRINT']);
			$operator = $page();
			self::assertSame(200, $operator['status'], $path);
			self::assertStringContainsString($marker, $operator['body']);
			self::assertStringContainsString('Household label printer', $operator['body']);
		}
		finally
		{
			$revoke = self::$db->prepare('DELETE FROM user_permissions WHERE user_id = 9011 AND permission_id = (SELECT id FROM permission_hierarchy WHERE name = ?)');
			foreach ([...$reads, 'LABELS_PRINT'] as $name)
			{
				$revoke->execute([$name]);
			}
		}
	}

	/** The chore and battery pages render without a print action while the labels feature flag is off, and with it on offer the print action and name the configured printer. */
	#[\PHPUnit\Framework\Attributes\DataProvider('labelPrintingPages')]
	public function testChoreAndBatteryPagesOfferPrintingOnlyWhenLabelsAreEnabled(string $path, string $marker): void
	{
		$path = self::labelPrintingPath($path);

		$off = self::sendThroughTheStack('GET', $path, [], 'household-entry-admin');
		self::assertSame(200, $off['status'], "GET $path renders with labels off");
		self::assertStringNotContainsString($marker, $off['body'], "$path offers no print action while FEATURE_FLAG_LABELS is off");

		$on = self::sendThroughTheStack('GET', $path, ['VICTUAL_FEATURE_FLAG_LABELS' => '1'], 'household-entry-admin');
		self::assertSame(200, $on['status'], "GET $path renders with labels on");
		self::assertStringContainsString($marker, $on['body'], "$path offers the configured printer once FEATURE_FLAG_LABELS is on");
		self::assertStringContainsString('Household label printer', $on['body'], 'and names the printer it would print to');
	}

	/**
	 * In demo, dev or prerelease mode the root route seeds the demo household on the way
	 * through - and ?nodemodata is the documented way to say "not on this instance", which
	 * marks the database so nothing seeds it later either (migration -1). The refusal has
	 * to leave the household empty, which is the whole point of the parameter.
	 */
	public function testRootInDemoModeHonoursNodemodataAndSeedsNothing(): void
	{
		$products = (int)self::$db->query('SELECT COUNT(*) FROM products')->fetchColumn();
		$locations = (int)self::$db->query('SELECT COUNT(*) FROM locations')->fetchColumn();

		$answer = self::sendThroughTheStack('GET', '/?nodemodata', ['VICTUAL_MODE' => 'demo']);

		self::assertSame(302, $answer['status'], 'the root route still redirects in demo mode');
		self::assertSame($products, (int)self::$db->query('SELECT COUNT(*) FROM products')->fetchColumn(), 'nodemodata means no demo products');
		self::assertSame($locations, (int)self::$db->query('SELECT COUNT(*) FROM locations')->fetchColumn(), 'and no demo locations');
		self::assertSame(1, (int)self::$db->query('SELECT COUNT(*) FROM migrations WHERE migration = -1')->fetchColumn(), 'the decision is recorded as migration -1, so a later request does not seed either');
	}

	public function testDirectHouseholdReadsSeparateListsFromJournalsAndLookups(): void
	{
		foreach ([
			[self::$chores, 'CHORES_READ', 'CHORE_LOG_READ'],
			[self::$batteries, 'BATTERIES_READ', 'BATTERY_CHARGE_CYCLES_READ']
		] as [$controller, $read, $journal])
		{
			self::grant([$read]);
			$this->expectStatus(fn () => $controller->Overview(self::request(), self::response(), []), 200, $read);
			$this->expectStatus(fn () => $controller->Journal(self::request(), self::response(), []), 403, "Missing $journal");
			self::grant([$read, $journal]);
			$this->expectStatus(fn () => $controller->Journal(self::request(), self::response(), []), 200, $journal);
		}

		self::grant(['TASKS_READ']);
		$tasks = fn () => self::$tasks->Overview(self::request(), self::response(), []);
		$this->expectStatus($tasks, 403, 'Missing category read');
		self::grant(['TASKS_READ', 'TASK_CATEGORIES_READ']);
		$this->expectStatus($tasks, 200, 'Task list with category names');
		$this->expectStatus(fn () => self::$tasks->TaskEditForm(self::request(), self::response(), []), 403, 'Missing assignee read');

		self::grant(['CHORES_READ', 'PRODUCTS_READ']);
		$this->expectStatus(fn () => self::$chores->ChoreEditForm(self::request(), self::response(), []), 403, 'Missing assignee read');
		self::grant(['EQUIPMENT_READ']);
		$this->expectStatus(fn () => self::$equipment->Overview(self::request(), self::response(), []), 200, 'Equipment read');
	}

	public function testManualAndUserfileControlsFollowDistinctPermissions(): void
	{
		$id = self::$ids['Equipment listed'];
		$overview = fn () => self::render(fn () => self::$equipment->Overview(self::request(), self::response(), []), 'Equipment overview');
		$render = fn () => self::render(fn () => self::$equipment->EditForm(self::request(), self::response(), ['equipmentId' => $id]), 'Equipment form');
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE equipment SET instruction_manual_file_name = 'manual.pdf' WHERE id = $id");
			self::$db->exec("INSERT INTO userfields(entity, name, caption, type) VALUES ('equipment', 'document', 'Document', 'file'), ('equipment', 'photo', 'Photo', 'image')");
			self::grant(['EQUIPMENT_READ', 'EQUIPMENT_MANUALS_READ', 'USERFILES_CREATE', 'USERFILES_DELETE']);
			$html = $render();
			self::assertStringContainsString('id="current-equipment-instruction-manual"', $html);
			self::assertStringContainsString('id="instruction-manual-tab"', $overview());
			self::assertStringNotContainsString('id="delete-current-instruction-manual-button"', $html);
			self::assertMatchesRegularExpression('/<input[^>]*disabled[^>]*id="instruction-manual"/', $html);
			self::assertSame(2, preg_match_all('/<input[^>]*class="custom-file-input userfield-input"[^>]*disabled/', $html));
			self::assertStringNotContainsString('userfield-file-delete', $html, 'File grants alone cannot set the userfield');

			self::grant(['EQUIPMENT_READ', 'EQUIPMENT_MANUALS_DELETE', 'USERFIELD_VALUES_UPDATE', 'USERFILES_CREATE']);
			$html = $render();
			self::assertStringNotContainsString('id="current-equipment-instruction-manual"', $html);
			self::assertStringNotContainsString('id="instruction-manual-tab"', $overview());
			self::assertStringContainsString('id="delete-current-instruction-manual-button"', $html);
			self::assertDoesNotMatchRegularExpression('/<input[^>]*class="custom-file-input userfield-input"[^>]*disabled/', $html);
			self::assertStringNotContainsString('userfield-file-delete', $html);

			self::grant(['EQUIPMENT_READ', 'EQUIPMENT_MANUALS_CREATE', 'USERFIELD_VALUES_UPDATE', 'USERFILES_DELETE']);
			$html = $render();
			self::assertDoesNotMatchRegularExpression('/<input[^>]*disabled[^>]*id="instruction-manual"/', $html);
			self::assertSame(2, substr_count($html, 'userfield-file-delete'));
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testUserPictureWritesRespectTheOwnersPermissions(): void
	{
		self::$db->beginTransaction();
		try
		{
			self::$db->exec("UPDATE users SET picture_file_name = 'owner.png' WHERE id = 9001");
			self::$db->exec("INSERT INTO user_permissions(user_id, permission_id) SELECT 9001, id FROM permission_hierarchy WHERE name = 'ADMIN'");
			self::grant(['USERS_EDIT', 'USERS_EDIT_SELF']);
			$html = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9001]), 'Another profile');
			self::assertStringContainsString('id="current-user-picture"', $html);
			self::assertMatchesRegularExpression('/<input[^>]*disabled[^>]*id="user-picture"/', $html);
			self::assertStringNotContainsString('id="delete-current-user-picture-button"', $html);
		}
		finally
		{
			self::$db->rollBack();
		}
	}

	public function testSelfEditorMayStillChooseAnAvatar(): void
	{
		self::grant(['USERS_EDIT_SELF']);
		$html = self::render(fn () => self::$users->UserEditForm(self::request(), self::response(), ['userId' => 9000]), 'Own profile');
		self::assertStringContainsString('id="user-picture"', $html);
		self::assertDoesNotMatchRegularExpression('/<input[^>]*disabled[^>]*id="user-picture"/', $html);
	}
}
