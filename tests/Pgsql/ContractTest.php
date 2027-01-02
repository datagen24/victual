<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\Depends;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Victual\Controllers\Api\BatteriesApiController;
use Victual\Controllers\Api\CalendarApiController;
use Victual\Controllers\Api\ChoresApiController;
use Victual\Controllers\Api\ConnectedAppsApiController;
use Victual\Controllers\Api\ConsumptionRecipesApiController;
use Victual\Controllers\Api\ConsumptionRefillsApiController;
use Victual\Controllers\Api\FilesApiController;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Api\IdentitiesApiController;
use Victual\Controllers\Api\LoginRequirementApiController;
use Victual\Controllers\Api\PrintApiController;
use Victual\Controllers\Api\RecipesApiController;
use Victual\Controllers\Api\RolesApiController;
use Victual\Controllers\Api\GroupsApiController;
use Victual\Controllers\Api\ServiceAccountsApiController;
use Victual\Controllers\Api\StockApiController;
use Victual\Controllers\Api\SystemApiController;
use Victual\Controllers\Api\TasksApiController;
use Victual\Controllers\Api\UsersApiController;
use Victual\Middleware\PathParameterMiddleware;
use Victual\Services\OAuth\LinkFlow;
use Victual\Services\OAuth\ProviderHttp;
use Victual\Services\SessionService;
use Victual\Tests\Support\JsonShape;
use Victual\Services\ApplicationService;
use Victual\Services\StockService;
use Victual\Tests\Support\PgsqlSchemaTestCase;
use Victual\Tests\Support\RouteInventory;

/**
 * Plan 14 piece 2 (issue #83): the response-contract snapshot ADR-0025 decision 4 says is
 * written in tier 1 from the start. Piece 2b (growing the read surface before freezing it)
 * is already done - plans 28, 31 and 19 piece 2 all landed - so this is the freeze itself.
 *
 * What this class does, roughly in order:
 *  1. testRouteTableMatchesSpecification(): the live Slim route table against
 *     victual.openapi.json, both directions, over every operation - no fixtures needed.
 *  2. testSystemConfigRetainsFeatureFlagStock(): R1, the one regression check the issue
 *     names by number.
 *  3. A chain of testCreates*()/test*Operations() methods (#[Depends] in the order they
 *     run) builds one fixture graph as Admin (user 9000, ADMIN role) by calling the real
 *     write endpoints - so the writes are exercised too, not only the reads that follow -
 *     and records every call's JSON key set and scalar type into self::$adminSnapshot as
 *     it goes.
 *  4. testGenericEntitySweepAsAdmin(): every readable ExposedEntity's GET /objects/{entity}
 *     (and /{objectId}, /userfields/{entity}/{objectId} for entities the graph populated),
 *     also recorded into self::$adminSnapshot.
 *  5. testAdminSnapshotMatchesGolden(): the finished Admin snapshot compared against
 *     tests/Pgsql/snapshots/contract-admin.json.
 *  6. testRestrictedSweepMatchesGolden(): the exact same read-only sweep run again as the
 *     CHILD role, against tests/Pgsql/snapshots/contract-restricted.json.
 *  7. testRestrictedMatchesAdminMinusRedactedFields(): the two snapshots compared to each
 *     other - restricted equals Admin minus exactly the fields permission_fields redacts
 *     for CHILD, cross-checked against the live permission_fields table rather than a
 *     hand-maintained list, and no reachable route answers CHILD anything other than 200
 *     or 403.
 *  8. testSensitiveFieldVocabularyIsClassified(): every price/cost/value/amount_paid-shaped
 *     key recorded in the Admin snapshot, and every OpenAPI schema property matching the
 *     same vocabulary, carries either an x-visibility annotation or a permission_fields
 *     row - the completeness leg, which step 7 is structurally blind to because an
 *     unclassified field looks identical for both identities.
 *  9b. testRecordedValuesAreMembersOfTheirDocumentedEnums(): every value a recorded Admin
 *     body carries under a documented `enum` is a member of it, and the bodies carry every
 *     StockService transaction type (issue #772).
 *  9c. testTransactionTypeEnumsMatchStockService(): StockTransactionType is exactly the
 *     TRANSACTION_TYPE_* constants, and the add/consume request enums are exactly what
 *     AddProduct()/ConsumeProduct() accept (issue #772).
 *  9d. testRecordedKeysAreDeclaredByTheirDocumentedSchemas(): every key a recorded Admin
 *     2xx body carries is a property its documented schema declares, for every reached
 *     schema, including inline response objects (issues #787 and #893).
 *
 * The consumption recipe routes (ADR-0040) are invoked for the administrator, and only the list and
 * the by-id read are replayed for CHILD. A user with no share on a recipe gets 404 from every by-id
 * route (ADR-0040 rule 7), which the restricted leg's 200-or-403 rule cannot represent; that denial
 * is covered by ConsumptionRecipeServiceTest and ConsumptionRecipeApiTest, and the replay here
 * proves the permission gate and the response shape for the one user who owns the recipe.
 *
 * What is deliberately not called: the operations behind the label pairing/worker/
 * renderer/template-admin routes (LabelWorkerApiController, LabelPrintersApiController,
 * LabelRenderApiController, LabelTemplatesApiController, plus LabelsApiController's own
 * print/context/resolve operations) and the thirteen label-subsystem ExposedEntity rows
 * they back (label_workers, label_drivers, label_worker_capabilities, label_printers,
 * label_printer_status, print_jobs, print_attempts, print_evidence, label_templates,
 * label_template_versions, label_assets, label_media_profiles, label_render_requests).
 * They need real device credentials, paired worker crypto material or a rendered artifact
 * this harness has no way to manufacture - the same reason plan 25/27's physical print
 * verification runs on a real printer rather than in any phase here. Step 1's route/spec
 * parity still covers their wire shape at the path level. StockApiController's external
 * barcode lookup is excluded for a different reason - it calls out to a configured
 * plugin/network endpoint, which is exactly the SSRF-shaped surface sweep finding S14
 * already flags, and a contract test is not the place to give it a target.
 *
 * The "engine vs engine" leg plan 14 originally described is not attempted: ADR-0008
 * retired SQLite as a runtime engine, so there is only one engine left to boot the
 * application on. The differential harness's SQLite side, kept alive by that record's
 * option C precisely until this piece lands, is what used to stand in for it.
 *
 * The restricted identity is the existing CHILD role (db/pgsql/roles-seed.sql) rather
 * than a bespoke fixture: CHILD already holds exactly the shape plan 14 piece 2 asks for
 * - STOCK_VIEW, STOCK_CONSUME, STOCK_OPEN and the other domain *_VIEW leaves, never bare
 * STOCK or STOCK_PURCHASE - so it cannot inherit STOCK_PRICES_VIEW (which hangs under
 * STOCK_PURCHASE) the way a parent-holder would, and the restricted leg would prove
 * nothing. Inventing a second fixture that states the identical grant would only be able
 * to duplicate CHILD's own shape under a different name.
 *
 * Regenerating a golden file: CONTRACT_REGEN=1 .devtools/pgsql/run-tests.sh contract
 * writes tests/Pgsql/snapshots/contract-{admin,restricted}.json from what this run
 * actually produced instead of comparing against them, so a deliberate contract change
 * updates them by running the suite rather than by hand-editing JSON.
 */
class ContractTest extends PgsqlSchemaTestCase
{
	/** ExposedEntity rows the label subsystem owns - excluded from live invocation, see class docblock. */
	private const LABEL_EXCLUDED_ENTITIES = [
		'label_workers', 'label_drivers', 'label_worker_capabilities', 'label_printers',
		'label_printer_status', 'print_jobs', 'print_attempts', 'print_evidence',
		'label_templates', 'label_template_versions', 'label_assets', 'label_media_profiles',
		'label_render_requests',
	];

	/** Field names, matched case-insensitively as whole path segments, that Leg 8 must find classified. */
	private const SENSITIVE_FIELD_PATTERN = '/(^|_)(price|cost|value|amount_paid)($|_|s$)/i';

	/** Sensitive-vocabulary matches that are not a redaction gap - see testSensitiveFieldVocabularyIsClassified(). */
	private const SENSITIVE_FIELD_ALLOWED_EXCEPTIONS = [
		// "value" alone, not price/cost-shaped, on non-monetary settings/config surfaces.
		'system/config' => ['value'],
		'user/settings/{settingKey}' => ['value'],
		'user/settings' => ['value'],
		'userfields/{entity}/{objectId}' => ['value'],
		'objects/userfields' => ['value'],
		'objects/userfields/{objectId}' => ['value'],
	];

	/**
	 * Field names the vocabulary regex matches but that are not themselves a monetary
	 * amount, wherever they appear - verified against services/StockService.php and the
	 * cost-formula migrations (0087 onward) rather than assumed from the name:
	 *  - qu_id_price: the quantity_units foreign key prices are quoted in, an id.
	 *  - default_purchase_price_type: a smallint mode flag (StockService::$product), not
	 *    an amount.
	 *  - quantity_unit_price: the resolved quantity_units row named by qu_id_price
	 *    (StockService.php:1415/1446) - an object (name, plural forms), not a number.
	 *  - qu_conversion_factor_price_to_stock: a unit-conversion ratio.
	 *  - price_factor (recipes_pos): a dimensionless multiplier (REAL, migration 0087)
	 *    a cost formula applies to an actual price elsewhere - not an amount on its own,
	 *    and not gated by db/pgsql/prices-seed.sql, which redacts recipes_pos_resolved's
	 *    computed costs instead.
	 *  - stock_auto_decimal_separator_prices: a display-formatting preference (which
	 *    decimal separator to render prices with), not a value.
	 */
	private const SENSITIVE_FIELD_NAME_EXCEPTIONS = [
		'qu_id_price', 'default_purchase_price_type', 'quantity_unit_price',
		'qu_conversion_factor_price_to_stock', 'price_factor', 'stock_auto_decimal_separator_prices',
		// A userfield's own configured value, of whatever type the field definition
		// says (text, number, date, link, checkbox) - not a monetary amount, and the
		// "_value$" tail of the vocabulary regex is what catches it.
		'default_value',
	];


	private static PDO $db;
	private static \DI\Container $container;
	private static array $ControllerCache = [];

	/** @var array<string, array{status:int, shape:mixed}> */
	private static array $adminSnapshot = [];
	/** @var array<string, array{status:int, shape:mixed}> */
	private static array $restrictedSnapshot = [];
	/** @var array<string, mixed> Decoded Admin response bodies, keyed the same as $adminSnapshot - kept for the redaction/vocabulary legs, which need real values, not just shapes. */
	private static array $adminBodies = [];
	/** @var array<string, mixed> */
	private static array $restrictedBodies = [];

	/** @var array<string, int> Fixture ids created while building the graph. */
	private static array $ids = [];

	/** Connects to the test schema and builds the container the tests share. */
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$db = self::Pdo();
		self::$container = new \DI\Container();
		self::$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		self::$container->set('UrlManager', new \Victual\Helpers\UrlManager(''));

		self::$db->exec("INSERT INTO users(id, username, password) VALUES (9000, 'contract-caller', 'fixture')");
	}

	// ------------------------------------------------------------------------------
	// Small helpers shared by every section below.
	// ------------------------------------------------------------------------------

	/** A controller of the given class, built over the shared container. */
	private static function controller(string $class)
	{
		return self::$ControllerCache[$class] ??= new $class(self::$container);
	}

	/** A PSR-7 request with the given method, body and query. */
	private static function request(string $method = 'GET', $body = null, array $query = [])
	{
		$uri = 'http://localhost/api' . (empty($query) ? '' : ('?' . http_build_query($query)));
		$request = (new ServerRequestFactory())->createServerRequest($method, $uri);
		if ($body !== null)
		{
			$request = $request->withParsedBody($body)->withHeader('Content-Type', 'application/json');
		}
		return $request;
	}

	/** A PSR-7 request whose body is the given raw bytes under the given Content-Type. */
	private static function requestWithRawBody(string $method, string $bytes, string $contentType)
	{
		$stream = (new StreamFactory())->createStream($bytes);
		return (new ServerRequestFactory())->createServerRequest($method, 'http://localhost/api')
			->withBody($stream)
			->withHeader('Content-Type', $contentType);
	}

	/** The id of the role with the given code. */
	private static function roleId(string $code): int
	{
		$stmt = self::$db->prepare('SELECT id FROM roles WHERE code = ?');
		$stmt->execute([$code]);
		return (int)$stmt->fetchColumn();
	}

	/** Replaces the calling user's roles and permissions with the ADMIN role. */
	private static function grantAdmin(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9000, ' . self::roleId('ADMIN') . ')');
	}

	/** Replaces the calling user's roles and permissions with the restricted child role. */
	private static function grantChild(): void
	{
		self::$db->exec('DELETE FROM user_permissions WHERE user_id = 9000; DELETE FROM user_roles WHERE user_id = 9000');
		self::$db->exec('INSERT INTO user_roles(user_id, role_id) VALUES (9000, ' . self::roleId('CHILD') . ')');
	}

	/**
	 * Calls a controller method, decodes the JSON response body (if any), records its
	 * status and JsonShape into $snapshot/$bodies under $key, and returns the decoded
	 * body so the caller can pull a created_object_id etc. out of it. Non-JSON bodies
	 * (the thermal print route) are recorded with a content-type marker instead of a
	 * failed json_decode.
	 */
	private static function invoke(array &$snapshot, array &$bodies, string $key, callable $call)
	{
		// Calling controller methods directly (RbacTest's own pattern) skips Slim's
		// error middleware, so a permission refusal thrown above a controller's own
		// HandleApiCall() - User::CheckPermission() called before it, the usual shape -
		// reaches here as a real PHP exception rather than a response. Recovered into a
		// response the same way RbacTest::expectStatus() does, so a route CHILD may not
		// call becomes a recorded 403 instead of an uncaught exception failing the run.
		try
		{
			$response = $call();
		}
		catch (\Slim\Exception\HttpException $ex)
		{
			$response = (new Response())->withStatus($ex->getCode());
			$response->getBody()->write(json_encode(['error_message' => $ex->getMessage()]));
		}

		$status = $response->getStatusCode();
		$rawBody = (string)$response->getBody();
		$contentType = $response->getHeaderLine('Content-Type');

		if ($rawBody === '')
		{
			$decoded = null;
			$shape = 'empty';
		}
		else
		{
			$wire = json_decode($rawBody);
			if (json_last_error() !== JSON_ERROR_NONE)
			{
				$shape = ['__non_json__' => true, 'content_type' => $contentType];
				$decoded = null;
			}
			else
			{
				// Associative decoding loses the distinction between {} and [].
				// Keep the associative view for fixture lookups and redaction checks.
				$shape = JsonShape::Of($wire);
				$decoded = json_decode($rawBody, true);
			}
		}

		$snapshot[$key] = ['status' => $status, 'shape' => $shape];
		$bodies[$key] = $decoded;

		return $decoded;
	}

	/** Invokes the call as Admin, recording its response under the route key in the Admin snapshot. */
	private static function invokeAdmin(string $key, callable $call)
	{
		return self::invoke(self::$adminSnapshot, self::$adminBodies, $key, $call);
	}

	public function testSnapshotPreservesObjectAndListShapes(): void
	{
		$shape = static function (string $json): string
		{
			$response = new Response();
			$response->getBody()->write($json);
			$snapshot = $bodies = [];
			self::invoke($snapshot, $bodies, 'fixture', fn () => $response);
			self::assertSame(json_decode($json, true), $bodies['fixture']);
			return JsonShape::Encode($snapshot['fixture']['shape']);
		};

		self::assertSame("{}\n", $shape('{}'));
		self::assertNotSame($shape('{}'), $shape('[]'));
		self::assertNotSame($shape('{"0":1}'), $shape('[1]'));
		self::assertNotSame($shape('[{"userfields":{}}]'), $shape('[{"userfields":[]}]'));
		self::assertNotSame($shape('[{"lines":[{}]}]'), $shape('[{"lines":[[]]}]'));
		self::assertNotSame($shape('[{},{}]'), $shape('[{},[]]'));
		self::assertNotSame($shape('[{"lines":[{}]},{}]'), $shape('[{"lines":[{}]}]'));
		self::assertNotSame($shape('[{"lines":[{}]},{}]'), $shape('[{"lines":[[]]},{}]'));
		self::assertNotSame($shape('[{"lines":{}},{"__optional__":[]}]'), $shape('[{"lines":{}},{}]'));
		self::assertSame($shape('[[{"lines":[]},{}]]'), $shape('[[{"lines":[]},{}],[{"lines":[]}]]'));
		self::assertSame($shape('[[{"a":1,"b":true}]]'), $shape('[[],[{"b":false,"a":2}]]'));
	}

	// ------------------------------------------------------------------------------
	// 1. Route table <-> OpenAPI specification parity (issue #83's own gap, plus the
	//    two-way assertion plan 14 piece 2 asks for so the next one in either direction
	//    cannot survive - the run-tests.sh README's "a route silently dropped ... is
	//    exactly what happened here by hand").
	// ------------------------------------------------------------------------------

	/** Every operation the specification names is a registered route, and the reverse. */
	public function testRouteTableMatchesSpecification(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$specOperations = [];
		foreach ($spec['paths'] as $path => $methods)
		{
			foreach (array_keys($methods) as $method)
			{
				$specOperations[] = strtoupper($method) . ' /api' . $path;
			}
		}

		// Operation::Key() reports the route pattern exactly as Slim registered it, which
		// is right for a general-purpose inventory but not directly comparable to the
		// spec here: a Slim/FastRoute pattern can carry a regex constraint -
		// {kind:location|product} - that is not legal OpenAPI path templating, so
		// victual.openapi.json spells the same parameter unconstrained ({kind}), with the
		// constraint moved into the parameter's schema instead. Normalize the route side
		// with the same method PathParameterMiddleware and
		// .devtools/check-path-id-validation.php use for this exact comparison, rather
		// than a third copy of the same regex.
		$routeOperations = array_map(
			fn($o) => strtoupper($o->Method) . ' ' . PathParameterMiddleware::StripFastRouteConstraints($o->Path),
			RouteInventory::Api()
		);

		sort($specOperations);
		sort($routeOperations);

		$onlyInRoutes = array_values(array_diff($routeOperations, $specOperations));
		$onlyInSpec = array_values(array_diff($specOperations, $routeOperations));

		self::assertSame([], $onlyInRoutes, 'Routes registered in routes.php but missing from victual.openapi.json: ' . implode(', ', $onlyInRoutes));
		self::assertSame([], $onlyInSpec, 'Paths documented in victual.openapi.json with no route behind them: ' . implode(', ', $onlyInSpec));

		// The extractor is a thing that can be wrong (plan 14's own lesson from the one
		// capitalised $group->Post() route): assert the count too, so a route silently
		// dropped by RouteInventory doesn't produce an empty, vacuously-passing diff.
		self::assertGreaterThan(100, count($routeOperations), 'Sanity: the /api route table looks implausibly small - RouteInventory likely failed to see most of routes.php');
	}

	// ------------------------------------------------------------------------------
	// 2. R1 - the regression check the issue names by number.
	// ------------------------------------------------------------------------------

	/** The system config response still reports the stock feature flag. */
	public function testSystemConfigRetainsFeatureFlagStock(): void
	{
		self::grantAdmin();
		$response = self::controller(SystemApiController::class)->GetConfig(self::request(), new Response(), []);
		$body = json_decode((string)$response->getBody(), true);
		self::assertSame(200, $response->getStatusCode());
		self::assertArrayHasKey('FEATURE_FLAG_STOCK', $body, '/system/config must keep reporting FEATURE_FLAG_STOCK - a client (and the "the flag is not the permission" S31 rule) depends on this key existing');
	}

	/**
	 * Issue #486: /system/config reports the installation country, normalized, and reports it
	 * as an empty string when none is configured - the suite's configuration - so a client can
	 * tell "no country" from an older server that does not know the setting.
	 */
	public function testSystemConfigReportsTheInstallationCountry(): void
	{
		self::grantAdmin();
		$response = self::controller(SystemApiController::class)->GetConfig(self::request(), new Response(), []);
		$body = json_decode((string)$response->getBody(), true);
		self::assertSame(200, $response->getStatusCode());
		self::assertArrayHasKey('COUNTRY', $body);
		self::assertSame('', $body['COUNTRY'], 'unset is the empty string, not null and not omitted');
	}

	/**
	 * Issue #218: an entity that does not exist is the documented 400 on every generic read,
	 * not a 500. EntityReadPolicy::Check() used to run first and throw for an entity it did
	 * not know, outside HandleApiCall - so called directly, as here, the old code does not
	 * return a response at all, and this test fails on the exception.
	 */
	public function testUnknownEntityIsA400OnEveryGenericRead(): void
	{
		self::grantAdmin();
		$generic = self::controller(GenericEntityApiController::class);
		$calls = [
			'GET /api/objects/{entity}' => fn() => $generic->GetObjects(self::request(), new Response(), ['entity' => 'not_an_entity']),
			'GET /api/objects/{entity}/{objectId}' => fn() => $generic->GetObject(self::request(), new Response(), ['entity' => 'not_an_entity', 'objectId' => 1]),
			'GET /api/userfields/{entity}/{objectId}' => fn() => $generic->GetUserfields(self::request(), new Response(), ['entity' => 'not_an_entity', 'objectId' => 1]),
		];

		foreach ($calls as $route => $call)
		{
			$response = $call();
			self::assertSame(400, $response->getStatusCode(), $route);
			self::assertSame('Entity does not exist or is not exposed', json_decode((string)$response->getBody(), true)['error_message'] ?? null, $route);
		}
	}

	// ------------------------------------------------------------------------------
	// 3. Building the fixture graph as Admin. Each method both writes real data through
	//    the real endpoints (so the write itself is recorded) and stashes the ids the
	//    later read sweep needs.
	// ------------------------------------------------------------------------------

	/** Creates the master data the later operations read and edit. */
	#[Depends('testSystemConfigRetainsFeatureFlagStock')]
	public function testCreatesMasterData(): void
	{
		self::grantAdmin();
		$generic = self::controller(GenericEntityApiController::class);

		$createId = function (string $entity, array $body) use ($generic): int
		{
			$response = self::invokeAdmin('POST /api/objects/{entity} (' . $entity . ')', fn() => $generic->AddObject(self::request('POST', $body), new Response(), ['entity' => $entity]));
			return (int)$response['created_object_id'];
		};

		self::$ids['location'] = $createId('locations', ['name' => 'Contract Pantry']);
		self::$ids['location_2'] = $createId('locations', ['name' => 'Contract Freezer']);
		self::$ids['shopping_location'] = $createId('shopping_locations', ['name' => 'Contract Grocer']);
		self::$ids['product_group'] = $createId('product_groups', ['name' => 'Contract Group']);

		// Piece (id 2) is part of the default quantity units seed (migrations/0006.sql).
		self::$ids['product'] = $createId('products', [
			'name' => 'Contract Product',
			'location_id' => self::$ids['location'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
			'product_group_id' => self::$ids['product_group'],
		]);
		self::$ids['product_spare'] = $createId('products', [
			'name' => 'Contract Product Spare',
			'location_id' => self::$ids['location'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
		]);

		// Issue #772: GET /api/stock/volatile answered four empty lists, so the snapshot
		// never saw a missing_products entry or a due_products row. One product sits below
		// its minimum stock amount with no stock at all (the case the embedded `product` of
		// a missing_products entry exists for), and one is stocked in testStockOperations()
		// with a due date inside the route's default five days. testStockOperations() then
		// opens, edits and measures the second one, and testRecipesOperations() produces it,
		// so the ledger holds every transaction type StockService declares.
		self::$ids['product_missing'] = $createId('products', [
			'name' => 'Contract Product Below Minimum',
			'description' => 'Below its minimum stock amount and never stocked',
			'location_id' => self::$ids['location'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
			'product_group_id' => self::$ids['product_group'],
			'min_stock_amount' => 5,
		]);
		self::$ids['product_due'] = $createId('products', [
			'name' => 'Contract Product Due Soon',
			'description' => 'Due within the volatile route\'s default five days',
			'location_id' => self::$ids['location'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
			'product_group_id' => self::$ids['product_group'],
			// The self-production in testRecipesOperations() books with no due date, so the
			// entry takes today + this. With 0 it would be due today, and a run crossing local
			// midnight before the restricted replay would move the product to overdue_products.
			'default_best_before_days' => 3,
		]);

		self::invokeAdmin('PUT /api/objects/{entity}/{objectId} (products)', fn() => $generic->EditObject(self::request('PUT', ['description' => 'Edited by the contract snapshot']), new Response(), ['entity' => 'products', 'objectId' => self::$ids['product']]));

		// A real last_price, not null, so the Admin-vs-restricted leg can actually observe
		// whether it survives redaction on every route that embeds a barcode row - not only
		// the ones that read product_barcodes as its own entity.
		self::$ids['barcode'] = $createId('product_barcodes', ['product_id' => self::$ids['product'], 'barcode' => '4006381333931', 'last_price' => 2.5]);

		self::$ids['substitution_target'] = $createId('products', [
			'name' => 'Contract Substitute',
			'location_id' => self::$ids['location'],
			'qu_id_purchase' => 2,
			'qu_id_stock' => 2,
		]);
		$createId('product_substitutions', ['from_product_id' => self::$ids['product'], 'to_product_id' => self::$ids['substitution_target']]);

		self::assertGreaterThan(0, self::$ids['product'], 'Fixture product created');
	}

	/** The stock endpoints answer the recorded contract, for unpriced and mixed products as well as priced ones. */
	#[Depends('testCreatesMasterData')]
	public function testStockOperations(): void
	{
		$stock = self::controller(StockApiController::class);
		$productId = self::$ids['product'];

		// Both dates are pinned. average_shelf_life_days is AVG(best_before - purchased) over the
		// product's origin entries, and every other booking here takes both defaults (today, and
		// today because the fixture products carry no default_best_before_days), so each contributes
		// exactly 0. Left to default, this entry contributes (2030-01-01 - today), and whether that
		// over the entry count is a whole number - JSON `integer` - or a fraction - JSON `number` -
		// changed with the calendar day, which failed the golden files from 00:00 UTC on 2026-09-19.
		// 1460 days (not 1461) because the mean is then fractional, which is the `number` the
		// golden files record and the truthful type for an average.
		self::invokeAdmin('POST /api/stock/products/{productId}/add', fn() => $stock->AddProduct(self::request('POST', ['amount' => 10, 'price' => 2.5, 'best_before_date' => '2030-01-01', 'purchased_date' => '2026-01-02']), new Response(), ['productId' => $productId]));
		// ADR-0045 (issue #774): an unpriced and a mixed product, so GET /api/stock records the
		// shape of an unknown and a partial value as well as a known one. Booked directly, so no
		// route of their own is recorded.
		foreach (['Contract Product Unpriced' => [null], 'Contract Product Mixed' => [3.0, null]] as $name => $prices)
		{
			$statement = self::Pdo()->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock) VALUES (?, ?, 2, 2) RETURNING id');
			$statement->execute([$name, self::$ids['location']]);
			$extraProduct = (int)$statement->fetchColumn();
			foreach ($prices as $price)
			{
				StockService::GetInstance()->AddProduct($extraProduct, 1, '2030-01-01', StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-02', $price, self::$ids['location']);
			}
		}
		self::invokeAdmin('GET /api/stock', fn() => $stock->CurrentStock(self::request(), new Response(), []));
		// One unit due in two days, so GET /api/stock/volatile has a due_products row; see
		// testCreatesMasterData(). Booked after GET /api/stock is recorded so that route's
		// own recording is unchanged.
		self::invokeAdmin('POST /api/stock/products/{productId}/add (due soon)', fn() => $stock->AddProduct(self::request('POST', ['amount' => 1, 'price' => 1.5, 'best_before_date' => date('Y-m-d', strtotime('+2 days')), 'purchased_date' => '2026-01-02']), new Response(), ['productId' => self::$ids['product_due']]));
		self::invokeAdmin('GET /api/stock/volatile', fn() => $stock->CurrentVolatileStock(self::request(), new Response(), []));
		$entries = self::invokeAdmin('GET /api/stock/products/{productId}/entries', fn() => $stock->ProductStockEntries(self::request(), new Response(), ['productId' => $productId]));
		self::$ids['stock_entry'] = (int)$entries[0]['id'];
		self::invokeAdmin('GET /api/stock/entry/{entryId}', fn() => $stock->StockEntry(self::request(), new Response(), ['entryId' => self::$ids['stock_entry']]));
		self::invokeAdmin('PUT /api/stock/entry/{entryId}', fn() => $stock->EditStockEntry(self::request('PUT', ['note' => 'contract note']), new Response(), ['entryId' => self::$ids['stock_entry']]));
		self::invokeAdmin('GET /api/stock/products/{productId}', fn() => $stock->ProductDetails(self::request(), new Response(), ['productId' => $productId]));
		self::invokeAdmin('GET /api/stock/products/{productId}/locations', fn() => $stock->ProductStockLocations(self::request(), new Response(), ['productId' => $productId]));
		self::invokeAdmin('GET /api/stock/products/{productId}/price-history', fn() => $stock->ProductPriceHistory(self::request(), new Response(), ['productId' => $productId]));
		self::invokeAdmin('GET /api/stock/locations/{locationId}/entries', fn() => $stock->LocationStockEntries(self::request(), new Response(), ['locationId' => self::$ids['location']]));

		self::invokeAdmin('POST /api/stock/products/{productId}/open', fn() => $stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $productId]));
		self::invokeAdmin('POST /api/stock/products/{productId}/transfer', fn() => $stock->TransferProduct(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['location'], 'location_id_to' => self::$ids['location_2']]), new Response(), ['productId' => $productId]));
		self::invokeAdmin('POST /api/stock/products/{productId}/inventory', fn() => $stock->InventoryProduct(self::request('POST', ['new_amount' => 8, 'location_id' => self::$ids['location']]), new Response(), ['productId' => $productId]));
		self::invokeAdmin('POST /api/stock/products/{productId}/consume', fn() => $stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $productId]));

		self::invokeAdmin('POST /api/stock/products/{productIdToKeep}/merge/{productIdToRemove}', fn() => $stock->MergeProducts(self::request('POST'), new Response(), ['productIdToKeep' => $productId, 'productIdToRemove' => self::$ids['product_spare']]));

		// by-barcode variants, reusing the barcode created in testCreatesMasterData().
		self::invokeAdmin('GET /api/stock/products/by-barcode/{barcode}', fn() => $stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => '4006381333931']));
		self::invokeAdmin('POST /api/stock/products/by-barcode/{barcode}/add', fn() => $stock->AddProductByBarcode(self::request('POST', ['amount' => 2]), new Response(), ['barcode' => '4006381333931']));
		self::invokeAdmin('POST /api/stock/products/by-barcode/{barcode}/consume', fn() => $stock->ConsumeProductByBarcode(self::request('POST', ['amount' => 1]), new Response(), ['barcode' => '4006381333931']));
		self::invokeAdmin('POST /api/stock/products/by-barcode/{barcode}/inventory', fn() => $stock->InventoryProductByBarcode(self::request('POST', ['new_amount' => 5]), new Response(), ['barcode' => '4006381333931']));
		self::invokeAdmin('POST /api/stock/products/by-barcode/{barcode}/open', fn() => $stock->OpenProductByBarcode(self::request('POST', ['amount' => 1]), new Response(), ['barcode' => '4006381333931']));
		self::invokeAdmin('POST /api/stock/products/by-barcode/{barcode}/transfer', fn() => $stock->TransferProductByBarcode(self::request('POST', ['amount' => 1, 'location_id_from' => self::$ids['location'], 'location_id_to' => self::$ids['location_2']]), new Response(), ['barcode' => '4006381333931']));

		// A second, throwaway booking/transaction pair purely so the undo endpoints have
		// something to undo without disturbing the ids the rest of this class reads.
		// AddProduct answers with the stock_log rows of the transaction it just booked
		// (it delegates to StockTransactions()), not a single object.
		$undoBooking = self::invokeAdmin('POST /api/stock/products/{productId}/add (for undo)', fn() => $stock->AddProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $productId]));
		self::$ids['booking'] = (int)($undoBooking[0]['id'] ?? 0);
		self::invokeAdmin('GET /api/stock/bookings/{bookingId}', fn() => $stock->StockBooking(self::request(), new Response(), ['bookingId' => self::$ids['booking']]));
		self::invokeAdmin('POST /api/stock/bookings/{bookingId}/undo', fn() => $stock->UndoBooking(self::request('POST'), new Response(), ['bookingId' => self::$ids['booking']]));

		$undoConsume = self::invokeAdmin('POST /api/stock/products/{productId}/consume (for undo)', fn() => $stock->ConsumeProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $productId]));
		self::$ids['transaction'] = $undoConsume[0]['transaction_id'] ?? null;
		if (self::$ids['transaction'] !== null)
		{
			self::invokeAdmin('GET /api/stock/transactions/{transactionId}', fn() => $stock->StockTransactions(self::request(), new Response(), ['transactionId' => self::$ids['transaction']]));
			self::invokeAdmin('POST /api/stock/transactions/{transactionId}/undo', fn() => $stock->UndoTransaction(self::request('POST'), new Response(), ['transactionId' => self::$ids['transaction']]));
		}

		// Shopping list actions.
		self::invokeAdmin('POST /api/stock/shoppinglist/add-product', fn() => $stock->AddProductToShoppingList(self::request('POST', ['product_id' => $productId, 'product_amount' => 3]), new Response(), []));
		self::invokeAdmin('GET /api/objects/{entity} (shopping_list)', fn() => self::controller(GenericEntityApiController::class)->GetObjects(self::request(), new Response(), ['entity' => 'shopping_list']));
		self::invokeAdmin('POST /api/stock/shoppinglist/add-missing-products', fn() => $stock->AddMissingProductsToShoppingList(self::request('POST', []), new Response(), []));
		self::invokeAdmin('POST /api/stock/shoppinglist/add-overdue-products', fn() => $stock->AddOverdueProductsToShoppingList(self::request('POST', []), new Response(), []));
		self::invokeAdmin('POST /api/stock/shoppinglist/add-expired-products', fn() => $stock->AddExpiredProductsToShoppingList(self::request('POST', []), new Response(), []));
		self::invokeAdmin('POST /api/stock/shoppinglist/remove-product', fn() => $stock->RemoveProductFromShoppingList(self::request('POST', ['product_id' => $productId, 'product_amount' => 1]), new Response(), []));
		self::invokeAdmin('POST /api/stock/shoppinglist/clear', fn() => $stock->ClearShoppingList(self::request('POST', []), new Response(), []));
		// One row stays on the list for the rest of the run: the generic sweep reads shopping_list and
		// uihelper_shopping_list after this method, and an empty list records no row shape for them (issue #888).
		self::invokeAdmin('POST /api/stock/shoppinglist/add-product (kept for the sweep)', fn() => $stock->AddProductToShoppingList(self::request('POST', ['product_id' => $productId, 'product_amount' => 2]), new Response(), []));

		// Issue #772: a price change (the stock-edit-old/-new pair) and a measurement (the
		// stock-measured-old/-new pair) on the due-soon product's single unit, so the ledger
		// the generic sweep reads carries both pairs. Last in this method, so every Admin read
		// recorded above sees the graph it saw before. The restricted replay runs after the
		// whole graph is built and does see the changed graph, which is why some fields widen
		// in contract-restricted.json and not in contract-admin.json. A measurement needs one opened
		// container (open = 1, amount = 1), which the open booking makes of that unit.
		$dueProductId = self::$ids['product_due'];
		self::invokeAdmin('POST /api/stock/products/{productId}/open (for measure)', fn() => $stock->OpenProduct(self::request('POST', ['amount' => 1]), new Response(), ['productId' => $dueProductId]));
		$dueEntryId = (int)self::$db->query('SELECT MIN(id) FROM stock WHERE product_id = ' . $dueProductId)->fetchColumn();
		$edited = self::invokeAdmin('PUT /api/stock/entry/{entryId} (price change)', fn() => $stock->EditStockEntry(self::request('PUT', ['amount' => 1, 'price' => 2]), new Response(), ['entryId' => $dueEntryId]));
		$dueEntryId = (int)self::$db->query('SELECT MIN(id) FROM stock WHERE product_id = ' . $dueProductId)->fetchColumn();
		$measured = self::invokeAdmin('POST /api/stock/entry/{entryId}/measure', fn() => $stock->MeasureStockEntry(self::request('POST', ['amount' => 0.5, 'qu_id' => 2]), new Response(), ['entryId' => $dueEntryId]));

		$editTypes = array_column($edited ?? [], 'transaction_type');
		sort($editTypes);
		self::assertSame(['stock-edit-new', 'stock-edit-old'], $editTypes, 'The price change booked the stock-edit pair: ' . json_encode($edited));
		$measureTypes = array_column($measured ?? [], 'transaction_type');
		sort($measureTypes);
		self::assertSame(['stock-measured-new', 'stock-measured-old'], $measureTypes, 'The measurement booked the stock-measured pair: ' . json_encode($measured));

		self::assertArrayHasKey('stock_entry', self::$ids, 'At least one stock entry exists for the rest of the suite to read');
	}

	/** Calls the recipe operations and records their responses. */
	#[Depends('testStockOperations')]
	public function testRecipesOperations(): void
	{
		$generic = self::controller(GenericEntityApiController::class);
		$recipes = self::controller(RecipesApiController::class);

		$recipeResponse = self::invokeAdmin('POST /api/objects/{entity} (recipes)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Recipe', 'desired_servings' => 1]), new Response(), ['entity' => 'recipes']));
		self::$ids['recipe'] = (int)$recipeResponse['created_object_id'];

		$posResponse = self::invokeAdmin('POST /api/objects/{entity} (recipes_pos)', fn() => $generic->AddObject(self::request('POST', [
			'recipe_id' => self::$ids['recipe'],
			'product_id' => self::$ids['product'],
			'amount' => 1,
			// Consumption below should not depend on exactly how much stock remains
			// after the stock section's own arithmetic.
			'not_check_stock_fulfillment' => 1,
		]), new Response(), ['entity' => 'recipes_pos']));
		self::$ids['recipe_pos'] = (int)$posResponse['created_object_id'];

		self::invokeAdmin('GET /api/recipes/{recipeId}/fulfillment', fn() => $recipes->GetRecipeFulfillment(self::request(), new Response(), ['recipeId' => self::$ids['recipe']]));
		self::invokeAdmin('GET /api/recipes/fulfillment', fn() => $recipes->GetRecipeFulfillment(self::request(), new Response(), []));
		self::invokeAdmin('POST /api/recipes/{recipeId}/add-not-fulfilled-products-to-shoppinglist', fn() => $recipes->AddNotFulfilledProductsToShoppingList(self::request('POST', []), new Response(), ['recipeId' => self::$ids['recipe']]));
		self::invokeAdmin('POST /api/recipes/{recipeId}/copy', fn() => $recipes->CopyRecipe(self::request('POST'), new Response(), ['recipeId' => self::$ids['recipe']]));
		self::invokeAdmin('POST /api/recipes/{recipeId}/consume', fn() => $recipes->ConsumeRecipe(self::request('POST'), new Response(), ['recipeId' => self::$ids['recipe']]));

		// Issue #772: a recipe that produces a product books one serving of it back in as
		// self-production when consumed (RecipesService::ConsumeRecipe()). The consume
		// answers 204, so the booking is read back by id to put it in a recorded body.
		$producingResponse = self::invokeAdmin('POST /api/objects/{entity} (recipes, self-production)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Producing Recipe', 'desired_servings' => 1, 'product_id' => self::$ids['product_due']]), new Response(), ['entity' => 'recipes']));
		$producingRecipeId = (int)$producingResponse['created_object_id'];
		self::invokeAdmin('POST /api/recipes/{recipeId}/consume (self-production)', fn() => $recipes->ConsumeRecipe(self::request('POST'), new Response(), ['recipeId' => $producingRecipeId]));
		$selfProductionBookingId = (int)self::$db->query("SELECT MAX(id) FROM stock_log WHERE transaction_type = 'self-production'")->fetchColumn();
		self::assertGreaterThan(0, $selfProductionBookingId, 'Consuming the producing recipe booked self-production');
		self::invokeAdmin('GET /api/stock/bookings/{bookingId} (self-production)', fn() => self::controller(StockApiController::class)->StockBooking(self::request(), new Response(), ['bookingId' => $selfProductionBookingId]));

		self::assertGreaterThan(0, self::$ids['recipe'], 'Fixture recipe created');
	}

	/** Calls the recipe consumption operations and records their responses. */
	#[Depends('testRecipesOperations')]
	public function testConsumptionRecipeOperations(): void
	{
		$consumption = self::controller(ConsumptionRecipesApiController::class);
		$stock = \Victual\Services\StockService::GetInstance();

		$unit = (int)self::$db->query('SELECT min(id) FROM quantity_units')->fetchColumn();
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['Contract consumption product', self::$ids['location'], $unit, $unit, $unit, $unit]);
		$product = (int)$statement->fetchColumn();
		$stock->AddProduct($product, 20, '2999-12-31', \Victual\Services\StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, self::$ids['location']);
		self::$db->exec("INSERT INTO users (username, password) VALUES ('contract-consumption-member', 'fixture')");
		$member = (int)self::$db->query("SELECT id FROM users WHERE username = 'contract-consumption-member'")->fetchColumn();
		$lines = [['product_id' => $product, 'amount' => 2, 'qu_id' => $unit]];

		$created = self::invokeAdmin('POST /api/consumption/recipes', fn() => $consumption->CreateRecipe(self::request('POST', ['name' => 'Contract consumption recipe', 'note' => 'fixture', 'lines' => $lines]), new Response(), []));
		$recipeId = (int)$created['created_object_id'];
		self::$ids['consumption_recipe'] = $recipeId;
		$doomed = self::invokeAdmin('POST /api/consumption/recipes (second)', fn() => $consumption->CreateRecipe(self::request('POST', ['name' => 'Contract consumption doomed', 'lines' => $lines]), new Response(), []));

		self::invokeAdmin('GET /api/consumption/recipes', fn() => $consumption->ListRecipes(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/consumption/recipes/{recipeId}', fn() => $consumption->GetRecipe(self::request(), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('PUT /api/consumption/recipes/{recipeId}', fn() => $consumption->UpdateRecipe(self::request('PUT', ['note' => 'changed']), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('DELETE /api/consumption/recipes/{recipeId}', fn() => $consumption->DeleteRecipe(self::request('DELETE'), new Response(), ['recipeId' => (int)$doomed['created_object_id']]));

		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/shares', fn() => $consumption->AddShare(self::request('POST', ['user_id' => $member, 'consume' => true]), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('GET /api/consumption/recipes/{recipeId}/shares', fn() => $consumption->ListShares(self::request(), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('PUT /api/consumption/recipes/{recipeId}/shares/{userId}', fn() => $consumption->SetShareRights(self::request('PUT', ['consume' => true, 'edit' => true]), new Response(), ['recipeId' => $recipeId, 'userId' => $member]));

		$event = self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/consume', fn() => $consumption->ConsumeRecipe(self::request('POST', ['request_id' => 'contract-consume-1']), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('GET /api/consumption/recipes/{recipeId}/events', fn() => $consumption->ListEvents(self::request(), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/events/{eventId}/undo', fn() => $consumption->UndoEvent(self::request('POST'), new Response(), ['recipeId' => $recipeId, 'eventId' => (int)$event['id']]));

		self::$db->exec("INSERT INTO users (username, password) VALUES ('contract-consumption-third', 'fixture')");
		$third = (int)self::$db->query("SELECT id FROM users WHERE username = 'contract-consumption-third'")->fetchColumn();
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/shares (by username)', fn() => $consumption->AddShare(self::request('POST', ['username' => 'contract-consumption-third']), new Response(), ['recipeId' => $recipeId]));
		self::invokeAdmin('DELETE /api/consumption/recipes/{recipeId}/shares/{userId}', fn() => $consumption->RemoveShare(self::request('DELETE'), new Response(), ['recipeId' => $recipeId, 'userId' => $third]));

		// After the transfer the administrator is a share holder with every right; the restricted
		// replay reads the recipe through that share.
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/transfer', fn() => $consumption->TransferOwnership(self::request('POST', ['user_id' => $member]), new Response(), ['recipeId' => $recipeId]));

		self::assertGreaterThan(0, $recipeId, 'Fixture consumption recipe created');
	}

	/** Calls the consumption event operations and records their responses. */
	#[Depends('testConsumptionRecipeOperations')]
	public function testConsumptionEventOperations(): void
	{
		$events = self::controller(\Victual\Controllers\Api\ConsumptionEventsApiController::class);
		$stock = \Victual\Services\StockService::GetInstance();

		$unit = (int)self::$db->query('SELECT min(id) FROM quantity_units')->fetchColumn();
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['Contract event product', self::$ids['location'], $unit, $unit, $unit, $unit]);
		$product = (int)$statement->fetchColumn();
		$stock->AddProduct($product, 20, '2999-12-31', \Victual\Services\StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, self::$ids['location']);
		$mapping = ['product_id' => $product, 'unit_labels' => ['tablet'], 'location' => ['mode' => 'fixed', 'location_id' => self::$ids['location']], 'effective_from' => '2026-01-01T00:00:00Z'];
		$taken = fn(string $ref, array $extra = []) => $extra + ['status' => 'taken', 'medication_ref' => $ref, 'quantity' => 1, 'unit_label' => 'tablet', 'occurred_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)];

		self::invokeAdmin('GET /api/consumption/capabilities', fn() => $events->Capabilities(self::request(), new Response(), []));
		self::invokeAdmin('PUT /api/consumption/mappings/{source_system}/{medication_ref}', fn() => $events->PutMapping(self::request('PUT', $mapping), new Response(), ['source_system' => 'contract', 'medication_ref' => 'med-a']));
		self::invokeAdmin('GET /api/consumption/mappings', fn() => $events->ListMappings(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/consumption/mappings/{source_system}/{medication_ref}', fn() => $events->GetMapping(self::request(), new Response(), ['source_system' => 'contract', 'medication_ref' => 'med-a']));

		self::invokeAdmin('PUT /api/consumption/events/{source_system}/{source_event_id}', fn() => $events->PutEvent(self::request('PUT', $taken('med-a')), new Response(), ['source_system' => 'contract', 'source_event_id' => 'event-1']));
		self::invokeAdmin('PUT /api/consumption/events/{source_system}/{source_event_id} (unmapped)', fn() => $events->PutEvent(self::request('PUT', $taken('med-unmapped')), new Response(), ['source_system' => 'contract', 'source_event_id' => 'event-2']));
		self::invokeAdmin('GET /api/consumption/events/{source_system}/{source_event_id}', fn() => $events->GetEvent(self::request(), new Response(), ['source_system' => 'contract', 'source_event_id' => 'event-1']));
		self::invokeAdmin('GET /api/consumption/events', fn() => $events->ListEvents(self::request('GET', null, ['state' => 'booked,needs_mapping']), new Response(), []));
		self::invokeAdmin('POST /api/consumption/events/{source_system}/{source_event_id}/resolve', fn() => $events->ResolveEvent(self::request('POST', ['action' => 'dismiss']), new Response(), ['source_system' => 'contract', 'source_event_id' => 'event-2']));
		self::invokeAdmin('POST /api/consumption/events/batch', fn() => $events->BatchEvents(self::request('POST', ['events' => [
			['source_system' => 'contract', 'source_event_id' => 'event-3'] + $taken('med-a'),
			['source_system' => 'contract', 'source_event_id' => 'event-4', 'status' => 'skipped'],
		]]), new Response(), []));
		self::invokeAdmin('POST /api/consumption/events/resolve', fn() => $events->BulkResolve(self::request('POST', ['action' => 'void', 'filter' => ['source_system' => 'contract', 'medication_ref' => 'med-a', 'state' => 'needs_review']]), new Response(), []));
		self::invokeAdmin('DELETE /api/consumption/events/{source_system}/{source_event_id}', fn() => $events->DeleteEvent(self::request('DELETE', null, ['reason' => 'history_cleared']), new Response(), ['source_system' => 'contract', 'source_event_id' => 'event-3']));
		self::invokeAdmin('DELETE /api/consumption/mappings/{source_system}/{medication_ref}', fn() => $events->DeleteMapping(self::request('DELETE'), new Response(), ['source_system' => 'contract', 'medication_ref' => 'med-a']));

		self::assertSame(1, (int)self::$db->query("SELECT count(*) FROM consumption_events WHERE source_event_id = 'event-1'")->fetchColumn(), 'Fixture event recorded');
	}

	/**
	 * ADR-0042: the refill routes, called as the administrator on the recipe the earlier test made. The administrator
	 * holds a share with every right after the transfer, so every write is allowed. as_of is sent on each read so the
	 * snapshot records an approaching notice and a filled-in state, not the empty shapes.
	 */
	#[Depends('testConsumptionEventOperations')]
	public function testConsumptionRefillOperations(): void
	{
		$refill = self::controller(ConsumptionRefillsApiController::class);
		$recipeId = self::$ids['consumption_recipe'];
		$args = ['recipeId' => $recipeId];
		$asOf = ['as_of' => '2026-03-12'];

		$fill = self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/fills', fn() => $refill->RecordFill(self::request('POST', ['filled_on' => '2026-01-01', 'supplied_days' => 90, 'note' => 'contract fill'], $asOf), new Response(), $args));
		$fillId = (int)$fill['current_fill']['id'];
		self::invokeAdmin('GET /api/consumption/recipes/{recipeId}/refill', fn() => $refill->GetRefill(self::request('GET', null, $asOf), new Response(), $args));
		self::invokeAdmin('PUT /api/consumption/recipes/{recipeId}/refill', fn() => $refill->SetSettings(self::request('PUT', ['rule' => ['kind' => 'fixed_interval', 'parameter' => 70], 'warning_lead_days' => 5, 'explicit_reorder_date' => '2026-03-15'], $asOf), new Response(), $args));
		self::invokeAdmin('GET /api/refills', fn() => $refill->ListRefills(self::request('GET', null, $asOf), new Response(), []));
		$notices = self::invokeAdmin('GET /api/refills/notices', fn() => $refill->ListNotices(self::request('GET', null, $asOf), new Response(), []));
		self::invokeAdmin('POST /api/refills/notices/ack', fn() => $refill->AcknowledgeNotice(self::request('POST', ['notice_key' => $notices['notices'][0]['key']]), new Response(), []));

		$order = self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/orders', fn() => $refill->RecordOrder(self::request('POST', ['ordered_on' => '2026-03-12'], $asOf), new Response(), $args));
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/orders/{orderId}/receive', fn() => $refill->ReceiveOrder(self::request('POST', ['filled_on' => '2026-03-13', 'supplied_days' => 30], $asOf), new Response(), $args + ['orderId' => (int)$order['open_order']['id']]));
		$second = self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/orders (second)', fn() => $refill->RecordOrder(self::request('POST', ['ordered_on' => '2026-03-14'], $asOf), new Response(), $args));
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/orders/{orderId}/cancel', fn() => $refill->CancelOrder(self::request('POST', null, $asOf), new Response(), $args + ['orderId' => (int)$second['open_order']['id']]));
		self::invokeAdmin('POST /api/consumption/recipes/{recipeId}/refill/fills/{fillId}/void', fn() => $refill->VoidFill(self::request('POST', ['reason' => 'contract void'], $asOf), new Response(), $args + ['fillId' => $fillId]));

		self::assertSame(2, (int)self::$db->query("SELECT count(*) FROM consumption_refill_fills WHERE recipe_id = $recipeId")->fetchColumn(), 'Fixture fills recorded');
	}

	/** Calls the chore operations and records their responses. */
	#[Depends('testConsumptionRefillOperations')]
	public function testChoresOperations(): void
	{
		$generic = self::controller(GenericEntityApiController::class);
		$chores = self::controller(ChoresApiController::class);

		$choreResponse = self::invokeAdmin('POST /api/objects/{entity} (chores)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Chore', 'period_type' => 'manually']), new Response(), ['entity' => 'chores']));
		self::$ids['chore'] = (int)$choreResponse['created_object_id'];
		$choreSpareResponse = self::invokeAdmin('POST /api/objects/{entity} (chores, spare)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Chore Spare', 'period_type' => 'manually']), new Response(), ['entity' => 'chores']));
		self::$ids['chore_spare'] = (int)$choreSpareResponse['created_object_id'];

		self::invokeAdmin('GET /api/chores', fn() => $chores->Current(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/chores/{choreId}', fn() => $chores->ChoreDetails(self::request(), new Response(), ['choreId' => self::$ids['chore']]));

		// Two completed gaps of 24 and 25 hours make the documented average a
		// fractional JSON number. The standing chore above retains its original snapshot.
		$fractional = self::invokeAdmin('POST /api/objects/{entity} (chores, fractional average)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Fractional Chore', 'period_type' => 'manually']), new Response(), ['entity' => 'chores']));
		$fractionalId = (int)$fractional['created_object_id'];
		$insertExecution = self::$db->prepare('INSERT INTO chores_log (chore_id, tracked_time, done_by_user_id) VALUES (?, ?, 9000)');
		foreach (['2026-01-01 12:00:00', '2026-01-02 12:00:00', '2026-01-03 13:00:00'] as $trackedTime)
		{
			$insertExecution->execute([$fractionalId, $trackedTime]);
		}
		$details = self::invokeAdmin('GET /api/chores/{choreId} (fractional average)', fn() => $chores->ChoreDetails(self::request(), new Response(), ['choreId' => $fractionalId]));
		self::assertSame(24.5, $details['average_execution_frequency_hours']);

		$execution = self::invokeAdmin('POST /api/chores/{choreId}/execute', fn() => $chores->TrackChoreExecution(self::request('POST', []), new Response(), ['choreId' => self::$ids['chore']]));
		self::$ids['chore_execution'] = (int)($execution['id'] ?? 0);

		self::invokeAdmin('POST /api/chores/executions/calculate-next-assignments', fn() => $chores->CalculateNextExecutionAssignments(self::request('POST', ['chore_id' => self::$ids['chore']]), new Response(), []));

		$secondExecution = self::invokeAdmin('POST /api/chores/{choreId}/execute (for undo)', fn() => $chores->TrackChoreExecution(self::request('POST', []), new Response(), ['choreId' => self::$ids['chore']]));
		self::invokeAdmin('POST /api/chores/executions/{executionId}/undo', fn() => $chores->UndoChoreExecution(self::request('POST'), new Response(), ['executionId' => (int)($secondExecution['id'] ?? 0)]));

		self::invokeAdmin('POST /api/chores/{choreIdToKeep}/merge/{choreIdToRemove}', fn() => $chores->MergeChores(self::request('POST'), new Response(), ['choreIdToKeep' => self::$ids['chore'], 'choreIdToRemove' => self::$ids['chore_spare']]));

		self::assertGreaterThan(0, self::$ids['chore'], 'Fixture chore created');
	}

	/** Calls the battery operations and records their responses. */
	#[Depends('testChoresOperations')]
	public function testBatteriesOperations(): void
	{
		$generic = self::controller(GenericEntityApiController::class);
		$batteries = self::controller(BatteriesApiController::class);

		$batteryResponse = self::invokeAdmin('POST /api/objects/{entity} (batteries)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Battery']), new Response(), ['entity' => 'batteries']));
		self::$ids['battery'] = (int)$batteryResponse['created_object_id'];

		self::invokeAdmin('GET /api/batteries', fn() => $batteries->Current(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/batteries/{batteryId}', fn() => $batteries->BatteryDetails(self::request(), new Response(), ['batteryId' => self::$ids['battery']]));

		$cycle = self::invokeAdmin('POST /api/batteries/{batteryId}/charge', fn() => $batteries->TrackChargeCycle(self::request('POST', []), new Response(), ['batteryId' => self::$ids['battery']]));
		$secondCycle = self::invokeAdmin('POST /api/batteries/{batteryId}/charge (for undo)', fn() => $batteries->TrackChargeCycle(self::request('POST', []), new Response(), ['batteryId' => self::$ids['battery']]));
		self::invokeAdmin('POST /api/batteries/charge-cycles/{chargeCycleId}/undo', fn() => $batteries->UndoChargeCycle(self::request('POST'), new Response(), ['chargeCycleId' => (int)($secondCycle['id'] ?? 0)]));

		self::assertGreaterThan(0, self::$ids['battery'], 'Fixture battery created');
	}

	/** Calls the task operations and records their responses. */
	#[Depends('testBatteriesOperations')]
	public function testTasksOperations(): void
	{
		$generic = self::controller(GenericEntityApiController::class);
		$tasks = self::controller(TasksApiController::class);

		$categoryResponse = self::invokeAdmin('POST /api/objects/{entity} (task_categories)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Task Category']), new Response(), ['entity' => 'task_categories']));
		self::$ids['task_category'] = (int)$categoryResponse['created_object_id'];

		$taskResponse = self::invokeAdmin('POST /api/objects/{entity} (tasks)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Task', 'category_id' => self::$ids['task_category']]), new Response(), ['entity' => 'tasks']));
		self::$ids['task'] = (int)$taskResponse['created_object_id'];
		$taskSpareResponse = self::invokeAdmin('POST /api/objects/{entity} (tasks, spare)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Task Spare']), new Response(), ['entity' => 'tasks']));
		self::$ids['task_spare'] = (int)$taskSpareResponse['created_object_id'];

		self::invokeAdmin('GET /api/tasks', fn() => $tasks->Current(self::request(), new Response(), []));
		self::invokeAdmin('POST /api/tasks/{taskId}/complete', fn() => $tasks->MarkTaskAsCompleted(self::request('POST', []), new Response(), ['taskId' => self::$ids['task_spare']]));
		self::invokeAdmin('POST /api/tasks/{taskId}/undo', fn() => $tasks->UndoTask(self::request('POST'), new Response(), ['taskId' => self::$ids['task_spare']]));

		$equipmentResponse = self::invokeAdmin('POST /api/objects/{entity} (equipment)', fn() => $generic->AddObject(self::request('POST', ['name' => 'Contract Equipment']), new Response(), ['entity' => 'equipment']));
		self::$ids['equipment'] = (int)$equipmentResponse['created_object_id'];

		self::assertGreaterThan(0, self::$ids['task'], 'Fixture task created');
	}

	/** Calls the user and role operations and records their responses. */
	#[Depends('testTasksOperations')]
	public function testUsersAndRolesOperations(): void
	{
		$users = self::controller(UsersApiController::class);
		$roles = self::controller(RolesApiController::class);
		$groups = self::controller(GroupsApiController::class);

		// CreateUser answers 204 with no body (unlike the generic entity controller's
		// created_object_id shape), so the new row's id is read back by the one thing
		// that is guaranteed unique - the username just written.
		self::invokeAdmin('POST /api/users', fn() => $users->CreateUser(self::request('POST', ['username' => 'contract-fixture-user', 'password' => 'fixture password']), new Response(), []));
		$stmt = self::$db->prepare('SELECT id FROM users WHERE username = ?');
		$stmt->execute(['contract-fixture-user']);
		self::$ids['user'] = (int)$stmt->fetchColumn();

		self::invokeAdmin('GET /api/users', fn() => $users->GetUsers(self::request(), new Response(), []));
		self::invokeAdmin('PUT /api/users/{userId}', fn() => $users->EditUser(self::request('PUT', ['first_name' => 'Contract']), new Response(), ['userId' => self::$ids['user']]));
		self::invokeAdmin('GET /api/permission-sources/{kind}/{id}', fn() => $users->PermissionSources(self::request(), new Response(), ['kind' => 'user', 'id' => self::$ids['user']]));
		self::invokeAdmin('GET /api/users/{userId}/permissions', fn() => $users->ListPermissions(self::request(), new Response(), ['userId' => self::$ids['user']]));
		self::invokeAdmin('POST /api/users/{userId}/permissions', fn() => $users->AddPermission(self::request('POST', ['permission_id' => 1]), new Response(), ['userId' => self::$ids['user']]));

		self::invokeAdmin('POST /api/users/{userId}/disable', fn() => $users->DisableUser(self::request('POST'), new Response(), ['userId' => self::$ids['user']]));
		self::invokeAdmin('POST /api/users/{userId}/enable', fn() => $users->EnableUser(self::request('POST'), new Response(), ['userId' => self::$ids['user']]));

		self::Pdo()->exec("INSERT INTO victual_auth.auth_audit (event, user_id, issuer, subject, exchanger, attribution_source, token_id)
			VALUES ('token_exchange_used', 9000, 'https://id.example.test', 'subject', 'victual-mcp', 'azp', 'contract-token')");
		self::invokeAdmin('GET /api/auth-audit', fn() => $users->ListAuthAudit(self::request(), new Response(), []));

		$identities = new IdentitiesApiController(self::$container);
		self::invokeAdmin('POST /api/users/{userId}/identities', fn() => $identities->LinkIdentity(self::request('POST', ['subject' => 'contract-subject']), new Response(), ['userId' => self::$ids['user']]));
		$links = self::invokeAdmin('GET /api/users/{userId}/identities', fn() => $identities->ListIdentities(self::request(), new Response(), ['userId' => self::$ids['user']]));
		self::invokeAdmin('POST /api/users/{userId}/identities/{identityId}/unlink', fn() => $identities->UnlinkIdentity(self::request('POST'), new Response(), ['userId' => self::$ids['user'], 'identityId' => $links[0]['id']]));

		self::Pdo()->prepare('UPDATE users SET password = ? WHERE id = 9000')->execute([password_hash('contract', PASSWORD_DEFAULT)]);
		LinkFlow::GetInstance()->Http = new class extends ProviderHttp
		{
			public function Discover(): array
			{
				return ['authorization_endpoint' => 'https://id.example.test/auth'];
			}
		};
		self::invokeAdmin('POST /api/user/identities/start-link', fn() => $identities->StartLink(
			self::request('POST', ['current_password' => 'contract'])->withCookieParams([SessionService::SESSION_COOKIE_NAME => SessionService::GetInstance()->CreateSession(9000)]), new Response(), []));

		self::Pdo()->exec("WITH c AS (INSERT INTO oauth_clients (client_id, slot, name, redirect_uris, scopes) VALUES ('contract-client', 'slot-01', 'Contract', '{http://localhost/cb}', '{victual:read.base}') RETURNING id)
			INSERT INTO oauth_grants (oauth_client_id, user_id, scope_ceiling, used_scopes) SELECT id, 9000, '{victual:read.base}', '{victual:read.base}' FROM c");
		$apps = new ConnectedAppsApiController(self::$container);
		$connected = self::invokeAdmin('GET /api/user/connected-apps', fn() => $apps->ListConnectedApps(self::request(), new Response(), []));
		self::invokeAdmin('POST /api/user/connected-apps/{grantId}/revoke', fn() => $apps->RevokeConnectedApp(self::request('POST'), new Response(), ['grantId' => $connected[0]['id']]));

		$requirement = new LoginRequirementApiController(self::$container);
		self::invokeAdmin('PUT /api/oauth/login-requirement', fn() => $requirement->SetRequirement(self::request('PUT', ['required' => true, 'confirmed' => true]), new Response(), []));
		self::invokeAdmin('GET /api/oauth/login-requirement', fn() => $requirement->GetRequirement(self::request(), new Response(), []));

		$services = self::controller(ServiceAccountsApiController::class);
		$operation = function (string $path, string $method, array $body) use ($services)
		{
			$key = 'POST /api/service-accounts' . $path;
			$result = self::invokeAdmin($key, fn() => $services->$method(self::request('POST', $body), new Response(), []));
			self::assertContains(self::$adminSnapshot[$key]['status'], [200, 204], $key . ' ' . json_encode($result));
			return $result;
		};
		$account = $operation('', 'CreateAccount', ['name' => 'Contract service'])['created_object_id'];
		$version = ['package' => 'inventory'];
		$packages = '/packages';
		$operation($packages, 'CreateVersion', $version + ['permissions' => ['LOCATIONS_READ', 'PRODUCTS_READ']]);
		$credential = $operation('/credentials', 'IssueCredential', $version + [
			'service_account_id' => $account, 'client_id' => 'contract-reader', 'subject' => 'contract-service', 'version' => 1
		])['created_object_id'];
		$operation($packages, 'CreateVersion', $version + ['permissions' => ['LOCATIONS_READ']]);
		$move = $version + ['credential_id' => $credential, 'version' => 2];
		$preview = $operation('/credentials/move/preview', 'PreviewMove', $move);
		$operation('/credentials/move', 'MoveCredential', $move + ['confirmation' => $preview['confirmation']]);
		$operation('/credentials', 'IssueCredential', $version + [
			'service_account_id' => $account, 'client_id' => 'contract-second', 'subject' => 'contract-other', 'version' => 1
		]);
		$reduce = $version + ['from_version' => 1, 'to_version' => 2];
		$preview = $operation($packages . '/narrow/preview', 'PreviewReduction', $reduce);
		$operation($packages . '/narrow', 'NarrowVersion', $reduce + ['confirmation' => $preview['confirmation']]);
		$operation($packages . '/retire', 'RetireVersion', $version + ['version' => 1]);
		self::invokeAdmin('GET /api/service-accounts', fn() => $services->Inventory(self::request(), new Response(), []));
		$operation('/credentials/revoke', 'RevokeCredential', ['credential_id' => $credential]);
		$operation('/revoke', 'RevokeAccount', ['service_account_id' => $account]);

		$created = self::invokeAdmin('POST /api/groups', fn() => $groups->CreateGroup(self::request('POST', ['name' => 'Contract group']), new Response(), []));
		self::$ids['group'] = $created['created_object_id'];
		$args = ['groupId' => self::$ids['group']];
		self::invokeAdmin('PUT /api/groups/{groupId}', fn() => $groups->EditGroup(self::request('PUT', ['name' => 'Kitchen', 'description' => 'Group fixture']), new Response(), $args));
		$memberId = (int)self::$db->query("INSERT INTO users (username, password) VALUES ('group-member', 'fixture') RETURNING id")->fetchColumn();
		$roleId = (int)self::$db->query("INSERT INTO roles (code, name) VALUES ('LOCATIONS', 'Locations') RETURNING id")->fetchColumn();
		self::$db->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT $roleId, id FROM permission_hierarchy WHERE name = 'LOCATIONS_READ'");
		$members = ['members' => [$memberId]];
		$assigned = ['roles' => [$roleId]];
		self::invokeAdmin('POST /api/groups/{groupId}/roles/preview', fn() => $groups->PreviewRoles(self::request('POST', $assigned), new Response(), $args));
		self::invokeAdmin('PUT /api/groups/{groupId}/roles', fn() => $groups->SetRoles(self::request('PUT', $assigned), new Response(), $args));
		self::invokeAdmin('POST /api/groups/{groupId}/members/preview', fn() => $groups->PreviewMembers(self::request('POST', $members), new Response(), $args));
		self::invokeAdmin('PUT /api/groups/{groupId}/members', fn() => $groups->SetMembers(self::request('PUT', $members), new Response(), $args));
		self::invokeAdmin('GET /api/groups', fn() => $groups->ListGroups(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/groups/{groupId}', fn() => $groups->GetGroup(self::request(), new Response(), $args));
		$preview = self::invokeAdmin('POST /api/roles/{roleId}/permissions/preview', fn() => $roles->PreviewPermissions(self::request('POST', ['permissions' => []]), new Response(), ['roleId' => $roleId]));
		self::assertSame(['LOCATIONS_READ'], $preview['users'][0]['removed'] ?? null, json_encode($preview));
		$deletion = self::invokeAdmin('POST /api/roles/{roleId}/delete/preview', fn() => $roles->PreviewDelete(self::request('POST'), new Response(), ['roleId' => $roleId]));
		self::assertSame($preview, $deletion);
		self::invokeAdmin('POST /api/groups/{groupId}/delete/preview', fn() => $groups->PreviewDelete(self::request('POST'), new Response(), $args));
		// Keep the populated group for the restricted GET replay.
		$other = (int)self::$db->query("INSERT INTO user_groups (name) VALUES ('Disposable') RETURNING id")->fetchColumn();
		self::invokeAdmin('DELETE /api/groups/{groupId}', fn() => $groups->DeleteGroup(self::request('DELETE'), new Response(), ['groupId' => $other]));

		self::invokeAdmin('GET /api/roles', fn() => $roles->ListRoles(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/roles/{roleId}/permissions', fn() => $roles->ListPermissions(self::request(), new Response(), ['roleId' => self::roleId('CHILD')]));
		self::invokeAdmin('GET /api/users/{userId}/roles', fn() => $roles->ListUserRoles(self::request(), new Response(), ['userId' => self::$ids['user']]));
		self::invokeAdmin('PUT /api/users/{userId}/roles', fn() => $roles->SetUserRoles(self::request('PUT', ['roles' => [self::roleId('GUEST')]]), new Response(), ['userId' => self::$ids['user']]));

		self::invokeAdmin('GET /api/user', fn() => $users->CurrentUser(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/user/capabilities', fn() => $users->CurrentUserCapabilities(self::request(), new Response(), []));
		self::invokeAdmin('PUT /api/user/settings/{settingKey}', fn() => $users->SetUserSetting(self::request('PUT', ['value' => 'dark']), new Response(), ['settingKey' => 'contract_test_setting']));
		self::invokeAdmin('GET /api/user/settings', fn() => $users->GetUserSettings(self::request(), new Response(), []));
		self::invokeAdmin('DELETE /api/user/settings/{settingKey}', fn() => $users->DeleteUserSetting(self::request('DELETE'), new Response(), ['settingKey' => 'contract_test_setting']));

		// A second, undeleted setting: the restricted sweep replays every GET route
		// recorded here (self::routeCallForKey()), so a setting this call deleted would
		// have nothing left to read back for CHILD.
		self::invokeAdmin('PUT /api/user/settings/{settingKey} (for the CHILD replay)', fn() => $users->SetUserSetting(self::request('PUT', ['value' => 'dark']), new Response(), ['settingKey' => 'contract_test_setting_persist']));
		self::invokeAdmin('GET /api/user/settings/{settingKey}', fn() => $users->GetUserSetting(self::request(), new Response(), ['settingKey' => 'contract_test_setting_persist']));

		self::assertGreaterThan(0, self::$ids['user'], 'Fixture user created');
	}

	/** Calls the file, system, calendar and print operations and records their responses. The upload names the one type it accepts, application/octet-stream. */
	#[Depends('testUsersAndRolesOperations')]
	public function testFilesAndSystemAndCalendarOperations(): void
	{
		$files = self::controller(FilesApiController::class);
		$system = self::controller(SystemApiController::class);
		$calendar = self::controller(CalendarApiController::class);
		$print = self::controller(PrintApiController::class);

		// equipmentmanuals accepts pdf and reads under EQUIPMENT_VIEW (ADR-0035), so this
		// needs no extra grant beyond what Admin holds.
		$pdfBytes = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF";
		$fileName = base64_encode('contract-manual.pdf');
		self::invokeAdmin('PUT /api/files/{group}/{fileName}', fn() => $files->UploadFile(self::requestWithRawBody('PUT', $pdfBytes, 'application/pdf'), new Response(), ['group' => 'equipmentmanuals', 'fileName' => $fileName]));
		self::invokeAdmin('GET /api/files/{group}/{fileName}', fn() => $files->ServeFile(self::request(), new Response(), ['group' => 'equipmentmanuals', 'fileName' => $fileName]));
		self::invokeAdmin('DELETE /api/files/{group}/{fileName}', fn() => $files->DeleteFile(self::request('DELETE'), new Response(), ['group' => 'equipmentmanuals', 'fileName' => $fileName]));

		self::invokeAdmin('GET /api/system/info', fn() => $system->GetSystemInfo(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/system/time', fn() => $system->GetSystemTime(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/system/db-changed-time', fn() => $system->GetDbChangedTime(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/system/localization-strings', fn() => $system->GetLocalizationStrings(self::request(), new Response(), []));
		self::invokeAdmin('POST /api/system/log-missing-localization', fn() => $system->LogMissingLocalization(self::request('POST', ['key' => 'contract.missing.key']), new Response(), []));

		self::invokeAdmin('GET /api/calendar/ical', fn() => $calendar->Ical(self::request(), new Response(), []));
		self::invokeAdmin('GET /api/calendar/ical/sharing-link', fn() => $calendar->IcalSharingLink(self::request(), new Response(), []));

		self::invokeAdmin('GET /api/print/shoppinglist/thermal', fn() => $print->PrintShoppingListThermal(self::request(), new Response(), []));

		self::assertSame(200, self::$adminSnapshot['GET /api/system/info']['status'], 'System info route answers while building the fixture graph');
	}

	// ------------------------------------------------------------------------------
	// 4. The generic-entity sweep: every ExposedEntity except the label subsystem,
	//    listed and (where the fixture graph made a real row) fetched by id.
	// ------------------------------------------------------------------------------

	#[Depends('testFilesAndSystemAndCalendarOperations')]
	public function testGenericEntitySweepAsAdmin(): void
	{
		$generic = self::controller(GenericEntityApiController::class);
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$entities = array_diff($spec['components']['schemas']['ExposedEntity']['enum'], self::LABEL_EXCLUDED_ENTITIES);

		// Maps an entity name to a known-good row id from the fixture graph, where one exists.
		$knownIds = [
			'products' => self::$ids['product'] ?? null,
			'locations' => self::$ids['location'] ?? null,
			'locations_resolved' => self::$ids['location'] ?? null,
			'product_groups' => self::$ids['product_group'] ?? null,
			'product_groups_resolved' => self::$ids['product_group'] ?? null,
			'shopping_locations' => self::$ids['shopping_location'] ?? null,
			'product_barcodes' => self::$ids['barcode'] ?? null,
			'recipes' => self::$ids['recipe'] ?? null,
			'recipes_pos' => self::$ids['recipe_pos'] ?? null,
			'recipes_pos_resolved' => self::$ids['recipe_pos'] ?? null,
			'chores' => self::$ids['chore'] ?? null,
			'batteries' => self::$ids['battery'] ?? null,
			'tasks' => self::$ids['task'] ?? null,
			'task_categories' => self::$ids['task_category'] ?? null,
			'equipment' => self::$ids['equipment'] ?? null,
			'roles' => self::roleId('CHILD'),
			// Not self::$ids['stock_entry'] - see lowestStockEntryIdForProduct()'s own docblock.
			'stock' => self::lowestStockEntryIdForProduct(self::$ids['product'] ?? null),
			'stock_log' => null,
		];

		foreach ($entities as $entity)
		{
			self::invokeAdmin('GET /api/objects/{entity} (' . $entity . ')', fn() => $generic->GetObjects(self::request(), new Response(), ['entity' => $entity]));

			if (!empty($knownIds[$entity]))
			{
				self::invokeAdmin('GET /api/objects/{entity}/{objectId} (' . $entity . ')', fn() => $generic->GetObject(self::request(), new Response(), ['entity' => $entity, 'objectId' => $knownIds[$entity]]));
			}
		}

		self::invokeAdmin('GET /api/userfields/{entity}/{objectId}', fn() => $generic->GetUserfields(self::request(), new Response(), ['entity' => 'products', 'objectId' => self::$ids['product']]));

		self::assertGreaterThan(40, count($entities), 'Sanity: most of ExposedEntity should still be swept once the label subsystem is excluded');
	}

	// ------------------------------------------------------------------------------
	// 5/6. Compare the finished snapshots against their committed golden files.
	// ------------------------------------------------------------------------------

	private static function snapshotPath(string $name): string
	{
		return VICTUAL_ROOT_PATH . '/tests/Pgsql/snapshots/' . $name;
	}

	/** @param array<string, array{status:int, shape:mixed}> $snapshot */
	private function assertMatchesGolden(array $snapshot, string $goldenFileName): void
	{
		ksort($snapshot);
		$actual = JsonShape::Encode($snapshot);
		$path = self::snapshotPath($goldenFileName);

		if (getenv('CONTRACT_REGEN') === '1')
		{
			file_put_contents($path, $actual);
			self::assertTrue(true);
			return;
		}

		self::assertFileExists($path, "No golden file at $path yet - run CONTRACT_REGEN=1 .devtools/pgsql/run-tests.sh contract once to create it, then review the diff before committing it.");
		$expected = file_get_contents($path);
		self::assertSame($expected, $actual, "$goldenFileName no longer matches what the application returns. If this is a deliberate contract change, regenerate it with CONTRACT_REGEN=1 .devtools/pgsql/run-tests.sh contract and review the diff before committing.");
	}

	#[Depends('testGenericEntitySweepAsAdmin')]
	public function testAdminSnapshotMatchesGolden(): void
	{
		$this->assertMatchesGolden(self::$adminSnapshot, 'contract-admin.json');
	}

	#[Depends('testAdminSnapshotMatchesGolden')]
	public function testRestrictedSweepMatchesGolden(): void
	{
		self::grantChild();

		foreach (self::$adminSnapshot as $key => $adminResult)
		{
			if (!str_starts_with($key, 'GET '))
			{
				// Only reads are safe to repeat under a second identity without disturbing
				// the fixture graph every later assertion in this class depends on.
				continue;
			}

			[$method, $path] = explode(' ', $key, 2);
			$call = self::routeCallForKey($key);
			if ($call === null)
			{
				continue;
			}

			self::invoke(self::$restrictedSnapshot, self::$restrictedBodies, $key, $call);
		}

		$this->assertMatchesGolden(self::$restrictedSnapshot, 'contract-restricted.json');
	}

	/**
	 * Re-dispatches a GET operation this class already ran as Admin, from its recorded
	 * key, for the restricted sweep. Kept as one place rather than threading a second
	 * "$call" closure through every invokeAdmin() call above.
	 */
	private static function routeCallForKey(string $key): ?callable
	{
		$generic = self::controller(GenericEntityApiController::class);
		$stock = self::controller(StockApiController::class);
		$recipes = self::controller(RecipesApiController::class);
		$chores = self::controller(ChoresApiController::class);
		$batteries = self::controller(BatteriesApiController::class);
		$tasks = self::controller(TasksApiController::class);
		$users = self::controller(UsersApiController::class);
		$roles = self::controller(RolesApiController::class);
		$groups = self::controller(GroupsApiController::class);
		$system = self::controller(SystemApiController::class);
		$calendar = self::controller(CalendarApiController::class);
		$print = self::controller(PrintApiController::class);
		$files = self::controller(FilesApiController::class);
		$consumption = self::controller(ConsumptionRecipesApiController::class);
		$refill = self::controller(ConsumptionRefillsApiController::class);

		$productId = self::$ids['product'];

		return match (true)
		{
			str_starts_with($key, 'GET /api/objects/{entity} (') => (function () use ($generic, $key)
			{
				$entity = rtrim(substr($key, strpos($key, '(') + 1), ')');
				return fn() => $generic->GetObjects(self::request(), new Response(), ['entity' => $entity]);
			})(),
			str_starts_with($key, 'GET /api/objects/{entity}/{objectId} (') => (function () use ($generic, $key)
			{
				$entity = rtrim(substr($key, strpos($key, '(') + 1), ')');
				$id = self::genericSweepKnownId($entity);
				return $id === null ? null : fn() => $generic->GetObject(self::request(), new Response(), ['entity' => $entity, 'objectId' => $id]);
			})(),
			$key === 'GET /api/userfields/{entity}/{objectId}' => fn() => $generic->GetUserfields(self::request(), new Response(), ['entity' => 'products', 'objectId' => $productId]),
			$key === 'GET /api/stock' => fn() => $stock->CurrentStock(self::request(), new Response(), []),
			$key === 'GET /api/stock/volatile' => fn() => $stock->CurrentVolatileStock(self::request(), new Response(), []),
			// Not self::$ids['stock_entry'] - see lowestStockEntryIdForProduct()'s own
			// docblock for why, and why replaying against a real surviving row (rather than
			// skipping this route) matters: a null/404 body has no price field for FieldPolicy
			// to redact, so comparing against one never exercised that redaction for CHILD.
			$key === 'GET /api/stock/entry/{entryId}' => (function () use ($stock, $productId)
			{
				$id = self::lowestStockEntryIdForProduct($productId);
				return $id === null ? null : fn() => $stock->StockEntry(self::request(), new Response(), ['entryId' => $id]);
			})(),
			$key === 'GET /api/stock/products/{productId}' => fn() => $stock->ProductDetails(self::request(), new Response(), ['productId' => $productId]),
			$key === 'GET /api/stock/products/{productId}/entries' => fn() => $stock->ProductStockEntries(self::request(), new Response(), ['productId' => $productId]),
			$key === 'GET /api/stock/products/{productId}/locations' => fn() => $stock->ProductStockLocations(self::request(), new Response(), ['productId' => $productId]),
			$key === 'GET /api/stock/products/{productId}/price-history' => fn() => $stock->ProductPriceHistory(self::request(), new Response(), ['productId' => $productId]),
			$key === 'GET /api/stock/locations/{locationId}/entries' => fn() => $stock->LocationStockEntries(self::request(), new Response(), ['locationId' => self::$ids['location']]),
			$key === 'GET /api/stock/products/by-barcode/{barcode}' => fn() => $stock->ProductDetailsByBarcode(self::request(), new Response(), ['barcode' => '4006381333931']),
			$key === 'GET /api/stock/bookings/{bookingId}' => fn() => $stock->StockBooking(self::request(), new Response(), ['bookingId' => self::$ids['booking']]),
			$key === 'GET /api/stock/transactions/{transactionId}' => fn() => $stock->StockTransactions(self::request(), new Response(), ['transactionId' => self::$ids['transaction']]),
			$key === 'GET /api/recipes/{recipeId}/fulfillment' => fn() => $recipes->GetRecipeFulfillment(self::request(), new Response(), ['recipeId' => self::$ids['recipe']]),
			$key === 'GET /api/recipes/fulfillment' => fn() => $recipes->GetRecipeFulfillment(self::request(), new Response(), []),
			$key === 'GET /api/chores' => fn() => $chores->Current(self::request(), new Response(), []),
			$key === 'GET /api/chores/{choreId}' => fn() => $chores->ChoreDetails(self::request(), new Response(), ['choreId' => self::$ids['chore']]),
			$key === 'GET /api/batteries' => fn() => $batteries->Current(self::request(), new Response(), []),
			$key === 'GET /api/batteries/{batteryId}' => fn() => $batteries->BatteryDetails(self::request(), new Response(), ['batteryId' => self::$ids['battery']]),
			$key === 'GET /api/tasks' => fn() => $tasks->Current(self::request(), new Response(), []),
			$key === 'GET /api/users' => fn() => $users->GetUsers(self::request(), new Response(), []),
			$key === 'GET /api/permission-sources/{kind}/{id}' => fn() => $users->PermissionSources(self::request(), new Response(), ['kind' => 'user', 'id' => self::$ids['user']]),
			$key === 'GET /api/users/{userId}/permissions' => fn() => $users->ListPermissions(self::request(), new Response(), ['userId' => self::$ids['user']]),
			$key === 'GET /api/auth-audit' => fn() => $users->ListAuthAudit(self::request(), new Response(), []),
			$key === 'GET /api/users/{userId}/identities' => fn() => (new IdentitiesApiController(self::$container))->ListIdentities(self::request(), new Response(), ['userId' => self::$ids['user']]),
			$key === 'GET /api/user/connected-apps' => fn() => (new ConnectedAppsApiController(self::$container))->ListConnectedApps(self::request(), new Response(), []),
			$key === 'GET /api/oauth/login-requirement' => fn() => (new LoginRequirementApiController(self::$container))->GetRequirement(self::request(), new Response(), []),
			$key === 'GET /api/service-accounts' => fn() => self::controller(ServiceAccountsApiController::class)->Inventory(self::request(), new Response(), []),
			$key === 'GET /api/groups' => fn() => $groups->ListGroups(self::request(), new Response(), []),
			$key === 'GET /api/groups/{groupId}' => fn() => $groups->GetGroup(self::request(), new Response(), ['groupId' => self::$ids['group']]),
			$key === 'GET /api/roles' => fn() => $roles->ListRoles(self::request(), new Response(), []),
			$key === 'GET /api/roles/{roleId}/permissions' => fn() => $roles->ListPermissions(self::request(), new Response(), ['roleId' => self::roleId('CHILD')]),
			$key === 'GET /api/users/{userId}/roles' => fn() => $roles->ListUserRoles(self::request(), new Response(), ['userId' => self::$ids['user']]),
			$key === 'GET /api/user' => fn() => $users->CurrentUser(self::request(), new Response(), []),
			$key === 'GET /api/user/capabilities' => fn() => $users->CurrentUserCapabilities(self::request(), new Response(), []),
			$key === 'GET /api/user/settings' => fn() => $users->GetUserSettings(self::request(), new Response(), []),
			$key === 'GET /api/user/settings/{settingKey}' => fn() => $users->GetUserSetting(self::request(), new Response(), ['settingKey' => 'contract_test_setting_persist']),
			$key === 'GET /api/files/{group}/{fileName}' => null, // deleted by the Admin sweep; nothing left to serve
			$key === 'GET /api/system/info' => fn() => $system->GetSystemInfo(self::request(), new Response(), []),
			$key === 'GET /api/system/time' => fn() => $system->GetSystemTime(self::request(), new Response(), []),
			$key === 'GET /api/system/db-changed-time' => fn() => $system->GetDbChangedTime(self::request(), new Response(), []),
			$key === 'GET /api/system/config' => fn() => $system->GetConfig(self::request(), new Response(), []),
			$key === 'GET /api/system/localization-strings' => fn() => $system->GetLocalizationStrings(self::request(), new Response(), []),
			$key === 'GET /api/calendar/ical' => fn() => $calendar->Ical(self::request(), new Response(), []),
			$key === 'GET /api/calendar/ical/sharing-link' => fn() => $calendar->IcalSharingLink(self::request(), new Response(), []),
			// The replay is the same user, now holding a share with every right after the transfer, so it
			// proves the permission gate (CHILD holds STOCK_VIEW) and the response shape. The denial
			// cases, 404 for a user with no share, cannot be a 200 or a 403 and are covered by
			// ConsumptionRecipeServiceTest and ConsumptionRecipeApiTest (ADR-0040 rule 7).
			$key === 'GET /api/consumption/recipes' => fn() => $consumption->ListRecipes(self::request(), new Response(), []),
			$key === 'GET /api/consumption/recipes/{recipeId}' => fn() => $consumption->GetRecipe(self::request(), new Response(), ['recipeId' => self::$ids['consumption_recipe']]),
			// ADR-0042: the same administrator-with-a-share replay as the recipe reads above.
			$key === 'GET /api/consumption/recipes/{recipeId}/refill' => fn() => $refill->GetRefill(self::request('GET', null, ['as_of' => '2026-03-12']), new Response(), ['recipeId' => self::$ids['consumption_recipe']]),
			$key === 'GET /api/refills' => fn() => $refill->ListRefills(self::request('GET', null, ['as_of' => '2026-03-12']), new Response(), []),
			$key === 'GET /api/refills/notices' => fn() => $refill->ListNotices(self::request('GET', null, ['as_of' => '2026-03-12']), new Response(), []),
			$key === 'GET /api/print/shoppinglist/thermal' => fn() => $print->PrintShoppingListThermal(self::request(), new Response(), []),
			default => null,
		};
	}

	private static function genericSweepKnownId(string $entity): ?int
	{
		$map = [
			'products' => self::$ids['product'] ?? null,
			'locations' => self::$ids['location'] ?? null,
			'locations_resolved' => self::$ids['location'] ?? null,
			'product_groups' => self::$ids['product_group'] ?? null,
			'product_groups_resolved' => self::$ids['product_group'] ?? null,
			'shopping_locations' => self::$ids['shopping_location'] ?? null,
			'product_barcodes' => self::$ids['barcode'] ?? null,
			'recipes' => self::$ids['recipe'] ?? null,
			'recipes_pos' => self::$ids['recipe_pos'] ?? null,
			'recipes_pos_resolved' => self::$ids['recipe_pos'] ?? null,
			'chores' => self::$ids['chore'] ?? null,
			'batteries' => self::$ids['battery'] ?? null,
			'tasks' => self::$ids['task'] ?? null,
			'task_categories' => self::$ids['task_category'] ?? null,
			'equipment' => self::$ids['equipment'] ?? null,
			'roles' => self::roleId('CHILD'),
			'stock' => self::lowestStockEntryIdForProduct(self::$ids['product'] ?? null),
		];

		return $map[$entity] ?? null;
	}

	/**
	 * The lowest surviving `stock` row id for $productId, or null if none remain.
	 *
	 * Not self::$ids['stock_entry']: that id is the row testStockOperations() first creates,
	 * and it is fully consumed by that same method's own POST .../inventory case before
	 * either sweep below runs - see the 'GET /api/stock/entry/{entryId}' case in
	 * routeCallForKey() for the full sequence. testGenericEntitySweepAsAdmin()'s $knownIds and
	 * genericSweepKnownId() both used the same stale id for the 'stock' entity, which made
	 * GET /api/objects/{entity}/{objectId} (stock) answer the ordinary (and here, correct)
	 * 404 on both the Admin and restricted golden - true, but not what either sweep meant to
	 * exercise, and not a check of the price redaction FieldPolicy applies to this route for
	 * CHILD.
	 */
	private static function lowestStockEntryIdForProduct(?int $productId): ?int
	{
		if ($productId === null)
		{
			return null;
		}

		$statement = self::$db->prepare('SELECT MIN(id) FROM stock WHERE product_id = ?');
		$statement->execute([$productId]);
		$id = $statement->fetchColumn();

		return $id === false || $id === null ? null : (int)$id;
	}

	// ------------------------------------------------------------------------------
	// 7. Admin vs restricted: restricted must equal Admin minus exactly the fields
	//    permission_fields redacts for CHILD, cross-checked against the live table
	//    rather than a hand-maintained list of what "should" be gated.
	// ------------------------------------------------------------------------------

	/**
	 * Which entity governs which part of a hand-built response's JSON tree, keyed by the
	 * dotted path prefix JsonShape::MissingKeys()/fieldsAtPathPrefix() use (see their own
	 * docblocks): '' is the response's own top-level object, '[]' is a top-level list,
	 * 'x[]' is a list nested under key x. Read off each controller method's own
	 * FieldPolicy::RedactRow()/RedactRows() calls, not guessed from field names - a field
	 * name alone is not proof of which policy row governs it (issue found by review: two
	 * routes can carry a same-named field under different entities, and a redaction
	 * correctly observed under one must never be credited to the other). The generic
	 * `/objects/{entity}` sweep needs no entry here - entityPathMapForRoute() reads its
	 * entity straight out of the route key, which already names it.
	 */
	private const HAND_BUILT_ROUTE_ENTITIES = [
		'GET /api/stock' => ['[]' => 'stock_current'],
		'GET /api/stock/entry/{entryId}' => ['' => 'stock'],
		'GET /api/stock/volatile' => ['due_products[]' => 'stock_current', 'overdue_products[]' => 'stock_current', 'expired_products[]' => 'stock_current'],
		'GET /api/stock/products/{productId}' => ['' => 'product_details', 'product_barcodes[]' => 'product_barcodes'],
		'GET /api/stock/products/{productId}/entries' => ['[]' => 'stock_next_use'],
		'GET /api/stock/locations/{locationId}/entries' => ['[]' => 'stock'],
		'GET /api/stock/products/by-barcode/{barcode}' => ['' => 'product_details', 'product_barcodes[]' => 'product_barcodes'],
		'GET /api/stock/bookings/{bookingId}' => ['' => 'stock_log'],
		'GET /api/stock/transactions/{transactionId}' => ['[]' => 'stock_log'],
		'GET /api/recipes/{recipeId}/fulfillment' => ['' => 'recipes_resolved'],
		'GET /api/recipes/fulfillment' => ['[]' => 'recipes_resolved'],
	];

	/** @return array<string, string> path prefix => entity, for the routes this leg can check with entity precision. */
	private static function entityPathMapForRoute(string $key): array
	{
		if (preg_match('/^GET \/api\/objects\/\{entity\}\/\{objectId\} \(([a-z_]+)\)$/', $key, $m))
		{
			return ['' => $m[1]];
		}
		if (preg_match('/^GET \/api\/objects\/\{entity\} \(([a-z_]+)\)$/', $key, $m))
		{
			return ['[]' => $m[1]];
		}

		return self::HAND_BUILT_ROUTE_ENTITIES[$key] ?? [];
	}

	/** Object keys present in $value at the given dotted path prefix - the admin-side counterpart to JsonShape::MissingKeys()'s paths. */
	private static function fieldsAtPathPrefix($value, string $targetPrefix, string $currentPrefix = ''): array
	{
		if (is_array($value) && array_is_list($value))
		{
			$childPrefix = $currentPrefix === '' ? '[]' : $currentPrefix . '[]';
			$out = [];
			foreach ($value as $item)
			{
				$out += self::fieldsAtPathPrefix($item, $targetPrefix, $childPrefix);
			}
			return $out;
		}

		if (is_array($value))
		{
			if ($currentPrefix === $targetPrefix)
			{
				return array_fill_keys(array_keys($value), true);
			}

			$out = [];
			foreach ($value as $k => $v)
			{
				$childPrefix = $currentPrefix === '' ? (string)$k : $currentPrefix . '.' . $k;
				$out += self::fieldsAtPathPrefix($v, $targetPrefix, $childPrefix);
			}
			return $out;
		}

		return [];
	}

	#[Depends('testRestrictedSweepMatchesGolden')]
	public function testRestrictedMatchesAdminMinusRedactedFields(): void
	{
		$childPermissions = array_column(self::$db->query('SELECT permission_name FROM user_permissions_resolved WHERE user_id = 9000')->fetchAll(PDO::FETCH_ASSOC), 'permission_name');
		$policyRows = self::$db->query("SELECT entity, field, permission_name FROM permission_fields WHERE field != '*'")->fetchAll(PDO::FETCH_ASSOC);

		// entity => set of fields CHILD's resolved permissions do not cover.
		$requiredByEntity = [];
		foreach ($policyRows as $row)
		{
			if (in_array($row['permission_name'], $childPermissions, true))
			{
				continue;
			}
			$requiredByEntity[$row['entity']][$row['field']] = true;
		}

		$unexpectedStatuses = [];
		$missingCoverage = [];

		foreach (self::$restrictedSnapshot as $key => $restrictedResult)
		{
			$adminResult = self::$adminSnapshot[$key];

			if ($adminResult['status'] !== 200)
			{
				continue; // Admin itself didn't succeed - nothing to compare.
			}

			if (!in_array($restrictedResult['status'], [200, 403], true))
			{
				$unexpectedStatuses[] = "$key: restricted got {$restrictedResult['status']}";
				continue;
			}

			if ($restrictedResult['status'] !== 200)
			{
				continue; // A legitimate whole-object gate - nothing field-level to diff.
			}

			$entityPaths = self::entityPathMapForRoute($key);
			if ($entityPaths === [])
			{
				continue; // No entry in HAND_BUILT_ROUTE_ENTITIES and not a generic /objects/{entity} route - not one this leg can attribute an entity to.
			}

			$adminBody = self::$adminBodies[$key];
			$missing = JsonShape::MissingKeys($adminBody, self::$restrictedBodies[$key]);
			$missingByPrefix = [];
			foreach ($missing as $path)
			{
				$lastDot = strrpos($path, '.');
				$prefix = $lastDot === false ? '' : substr($path, 0, $lastDot);
				$field = $lastDot === false ? $path : substr($path, $lastDot + 1);
				$missingByPrefix[$prefix][$field] = true;
			}

			foreach ($entityPaths as $prefix => $entity)
			{
				$requiredFields = array_keys($requiredByEntity[$entity] ?? []);
				if ($requiredFields === [])
				{
					continue;
				}

				$presentFields = self::fieldsAtPathPrefix($adminBody, $prefix);

				foreach ($requiredFields as $field)
				{
					if (!array_key_exists($field, $presentFields))
					{
						continue; // This route's shape of $entity doesn't carry the field at all.
					}
					if (!isset($missingByPrefix[$prefix][$field]))
					{
						$missingCoverage[] = "$key ($entity.$field)";
					}
				}
			}
		}

		self::assertSame([], $unexpectedStatuses, "CHILD got a status other than 200/403 on a route Admin could read: " . implode('; ', $unexpectedStatuses));
		self::assertSame([], $missingCoverage, 'permission_fields names these entity.field pairs as CHILD-redacted, and the route reaches them at the mapped path, but CHILD received them anyway: ' . implode(', ', $missingCoverage));
	}

	/**
	 * Plan 42 open question 3: GET /api/system/info sends the PHP, database and kernel
	 * fields to callers with SYSTEM_INFO_READ. Leg 7 above cannot see this, because it compares against
	 * permission_fields and these four keys are not entity fields; so the route is checked
	 * here directly, against the same recorded bodies: CHILD receives none of the four
	 * keys, Admin receives all of them, and both receive the rest.
	 */
	#[Depends('testRestrictedSweepMatchesGolden')]
	public function testSystemInfoEnvironmentFieldsFollowSystemInfoRead(): void
	{
		$key = 'GET /api/system/info';
		self::assertSame(200, self::$adminSnapshot[$key]['status'] ?? null, 'Admin reads system info');
		self::assertSame(200, self::$restrictedSnapshot[$key]['status'] ?? null, 'CHILD reads system info too: only fields are withheld');

		$admin = self::$adminBodies[$key];
		$restricted = self::$restrictedBodies[$key];

		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$schema = $spec['paths']['/system/info']['get']['responses']['200']['content']['application/json']['schema'];
		foreach (ApplicationService::ENVIRONMENT_FIELDS as $field)
		{
			self::assertSame('SYSTEM_INFO_READ', $schema['properties'][$field]['x-visibility'] ?? null, $field);
			self::assertNotContains($field, $schema['required']);
			self::assertArrayHasKey($field, $admin, "Admin receives $field");
			self::assertArrayNotHasKey($field, $restricted, "CHILD does not receive $field, not even as null");
		}

		foreach (['victual_version', 'db_version', 'stock_booking_idempotency', 'client'] as $field)
		{
			self::assertArrayHasKey($field, $restricted, "CHILD still receives $field");
		}

		self::assertSame(ApplicationService::ENVIRONMENT_FIELDS, array_values(array_diff(array_keys($admin), array_keys($restricted))), 'the four environment fields are the whole difference');
	}

	private static function collectFieldNames($value, array &$out): void
	{
		if (is_array($value))
		{
			foreach ($value as $k => $v)
			{
				if (!is_int($k))
				{
					$out[$k] = true;
				}
				self::collectFieldNames($v, $out);
			}
		}
	}

	// ------------------------------------------------------------------------------
	// 8. The completeness leg: every price/cost/value/amount_paid-shaped field, in the
	//    OpenAPI schemas and in the recorded Admin bodies, is classified - x-visibility
	//    or a permission_fields row - so an unclassified leak (which leg 7 cannot see,
	//    since it is identical for both identities) does not pass silently.
	// ------------------------------------------------------------------------------

	#[Depends('testRestrictedMatchesAdminMinusRedactedFields')]
	public function testSensitiveFieldVocabularyIsClassified(): void
	{
		$policedFields = array_column(self::$db->query("SELECT DISTINCT field FROM permission_fields WHERE field != '*'")->fetchAll(PDO::FETCH_ASSOC), 'field');

		$unclassified = [];

		foreach (self::$adminBodies as $key => $body)
		{
			if (self::$adminSnapshot[$key]['status'] !== 200)
			{
				continue;
			}

			$restrictedBody = self::$restrictedBodies[$key] ?? null;
			$fields = [];
			self::collectFieldNames($body, $fields);

			foreach (array_keys($fields) as $field)
			{
				if (!preg_match(self::SENSITIVE_FIELD_PATTERN, $field))
				{
					continue;
				}

				if (in_array($field, $policedFields, true))
				{
					continue; // Classified via permission_fields.
				}

				if (self::isAllowedException($key, $field))
				{
					continue;
				}

				// Still acceptable if CHILD never actually receives this field - i.e. it
				// is gated some other way (a whole-object 403) than permission_fields.
				if ($restrictedBody !== null && !in_array($field, JsonShape::MissingKeys($body, $restrictedBody) === [] ? [] : array_map([JsonShape::class, 'Leaf'], JsonShape::MissingKeys($body, $restrictedBody)), true))
				{
					if (self::fieldReachableAndVisibleToChild($body, $restrictedBody, $field))
					{
						$unclassified[] = "$key: $field";
					}
				}
			}
		}

		$unclassified = array_values(array_unique($unclassified));
		self::assertSame([], $unclassified, 'Price/cost/value-shaped fields with neither an x-visibility annotation, a permission_fields row, nor a CHILD 403 protecting them (an unclassified field: identical for every identity, so it is the leak this leg exists to catch): ' . implode(', ', $unclassified));

		self::assertSensitiveSchemaPropertiesAreClassified();
	}

	private static function isAllowedException(string $key, string $field): bool
	{
		if (in_array($field, self::SENSITIVE_FIELD_NAME_EXCEPTIONS, true))
		{
			return true;
		}

		foreach (self::SENSITIVE_FIELD_ALLOWED_EXCEPTIONS as $keyFragment => $fields)
		{
			if (str_contains($key, $keyFragment) && in_array($field, $fields, true))
			{
				return true;
			}
		}
		return false;
	}

	/** True when $field is present for Admin and CHILD alike received it (restricted body is non-null and still carries it somewhere). */
	private static function fieldReachableAndVisibleToChild($adminBody, $restrictedBody, string $field): bool
	{
		$restrictedFields = [];
		self::collectFieldNames($restrictedBody, $restrictedFields);
		return array_key_exists($field, $restrictedFields);
	}

	/** The schema half of Leg 8: every ExposedEntity schema property matching the vocabulary carries x-visibility. */
	private function assertSensitiveSchemaPropertiesAreClassified(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$unannotated = [];

		foreach ($spec['components']['schemas'] as $schemaName => $schema)
		{
			if (!isset($schema['properties']) || !is_array($schema['properties']))
			{
				continue;
			}

			// A schema-level x-visibility (ProductPriceHistory: "every field here is a
			// price", refused wholesale by AssertWholeObjectReadable rather than
			// filtered field by field) classifies every property under it - there is
			// nothing left for a per-property annotation to add.
			if (isset($schema['x-visibility']))
			{
				continue;
			}

			foreach ($schema['properties'] as $propertyName => $property)
			{
				if (!preg_match(self::SENSITIVE_FIELD_PATTERN, $propertyName))
				{
					continue;
				}

				if (isset($property['x-visibility']))
				{
					continue;
				}

				if (in_array($propertyName, self::SENSITIVE_FIELD_NAME_EXCEPTIONS, true))
				{
					continue;
				}

				foreach (self::SENSITIVE_FIELD_ALLOWED_EXCEPTIONS as $fields)
				{
					if (in_array($propertyName, $fields, true))
					{
						continue 2;
					}
				}

				$unannotated[] = "$schemaName.$propertyName";
			}
		}

		self::assertSame([], $unannotated, 'OpenAPI schema properties matching the price/cost/value vocabulary with no x-visibility annotation: ' . implode(', ', $unannotated));
	}

	// ------------------------------------------------------------------------------
	// 9b. Issue #772: every value a recorded response carries under a documented enum is
	//     a member of it. A generated client refuses a value its enum does not list, so
	//     a stock_log row carrying `transfer_to` made a successful transfer look like a
	//     failure. The snapshot records types, not values, so this reads $adminBodies.
	// ------------------------------------------------------------------------------

	/**
	 * The component schema that documents each entity's rows, for the generic sweep keys.
	 * GET /objects/{entity} documents an undiscriminated union that `stock_log` (and
	 * several others) are not members of, so the union alone would leave the ledger
	 * unchecked. The pairs are WireContractTest::COLUMN_SCHEMAS's, read the other way.
	 */
	private const SWEEP_ENTITY_SCHEMAS = [
		'products' => 'Product',
		'quantity_units' => 'QuantityUnit',
		'locations' => 'Location',
		'storage_classes' => 'StorageClass',
		'shopping_locations' => 'ShoppingLocation',
		'stock' => 'StockEntry',
		'product_barcodes' => 'ProductBarcode',
		'userfields' => 'Userfield',
		'shopping_list' => 'ShoppingListItem',
		'batteries' => 'Battery',
		'battery_charge_cycles' => 'BatteryChargeCycleEntry',
		'chores' => 'Chore',
		'chores_log' => 'ChoreLogEntry',
		'stock_log' => 'StockLogEntry',
		'tasks' => 'Task',
		'task_categories' => 'TaskCategory',
		'roles' => 'Role',
	];

	/** The schema victual.openapi.json documents for a recorded key's response, or null when it documents none. */
	private static function documentedResponseSchema(array $spec, string $key, int $status): ?array
	{
		if (preg_match('/^GET \/api\/objects\/\{entity\}(\/\{objectId\})? \(([a-z_]+)\)$/', $key, $m))
		{
			$path = '/objects/{entity}' . $m[1];
			$documented = $spec['paths'][$path]['get']['responses'][(string)$status]['content']['application/json']['schema'] ?? [];
			$members = $m[1] === '' ? ($documented['items']['x-victual-entity-schemas'] ?? []) : ($documented['x-victual-entity-schemas'] ?? []);
			$name = $members[$m[2]] ?? self::SWEEP_ENTITY_SCHEMAS[$m[2]] ?? null;
			if ($name !== null)
			{
				$row = ['$ref' => '#/components/schemas/' . $name];
				return $m[1] === '' ? ['type' => 'array', 'items' => $row] : $row;
			}
		}

		// A key is "METHOD /api/path", optionally followed by " (what this call is for)".
		if (!preg_match('/^([A-Z]+) \/api(\S+)/', $key, $m))
		{
			return null;
		}

		return $spec['paths'][$m[2]][strtolower($m[1])]['responses'][(string)$status]['content']['application/json']['schema'] ?? null;
	}

	/** Follows $ref until a schema with content of its own; $name is set to the last component followed. */
	private static function resolveSchema(array $spec, array $schema, ?string &$name = null): ?array
	{
		$hops = 0;
		while (isset($schema['$ref']))
		{
			if (++$hops > 16)
			{
				return null;
			}
			$name = substr($schema['$ref'], strlen('#/components/schemas/'));
			$schema = $spec['components']['schemas'][$name] ?? null;
			if (!is_array($schema))
			{
				return null;
			}
		}

		return $schema;
	}

	/**
	 * Walks a decoded body beside its documented schema and records every scalar that
	 * lands on an `enum`: into $observed under the enum's name (the component when the
	 * enum is a component of its own, such as StockTransactionType, otherwise
	 * Schema.property), and into $violations when it is not a member. A oneOf/anyOf is
	 * followed only into the one non-null member the value can be (by its `required`
	 * keys); anything this cannot attribute is skipped rather than guessed at.
	 */
	private static function collectEnumValues(array $spec, array $schema, $value, string $label, string $key, array &$observed, array &$violations, int $depth = 0): void
	{
		if ($value === null || $depth > 24)
		{
			return;
		}

		$schema = self::resolveSchema($spec, $schema, $label);
		if ($schema === null)
		{
			return;
		}

		if (isset($schema['enum']) && !is_array($value))
		{
			$observed[$label][] = $value;
			if (!in_array($value, $schema['enum'], true))
			{
				$violations[] = "$key: $label sent " . json_encode($value) . ', which is not one of ' . json_encode($schema['enum']);
			}
		}

		foreach ($schema['allOf'] ?? [] as $member)
		{
			self::collectEnumValues($spec, $member, $value, $label, $key, $observed, $violations, $depth + 1);
		}

		foreach (['oneOf', 'anyOf'] as $keyword)
		{
			if (!isset($schema[$keyword]))
			{
				continue;
			}

			$candidates = [];
			foreach ($schema[$keyword] as $member)
			{
				$resolved = self::resolveSchema($spec, $member);
				if ($resolved === null || ($resolved['type'] ?? null) === 'null')
				{
					continue;
				}
				if (is_array($value) && !array_is_list($value) && array_diff($resolved['required'] ?? [], array_keys($value)) !== [])
				{
					continue;
				}
				$candidates[] = $member;
			}

			if (count($candidates) === 1)
			{
				self::collectEnumValues($spec, $candidates[0], $value, $label, $key, $observed, $violations, $depth + 1);
			}
		}

		if (is_array($value) && array_is_list($value) && isset($schema['items']) && is_array($schema['items']))
		{
			foreach ($value as $item)
			{
				self::collectEnumValues($spec, $schema['items'], $item, $label . '[]', $key, $observed, $violations, $depth + 1);
			}
		}
		elseif (is_array($value) && isset($schema['properties']))
		{
			foreach ($value as $property => $propertyValue)
			{
				if (isset($schema['properties'][$property]) && is_array($schema['properties'][$property]))
				{
					self::collectEnumValues($spec, $schema['properties'][$property], $propertyValue, "$label.$property", $key, $observed, $violations, $depth + 1);
				}
			}
		}
	}

	/** StockService::TRANSACTION_TYPE_* values, sorted. */
	private static function declaredTransactionTypes(): array
	{
		$types = [];
		foreach ((new \ReflectionClass(\Victual\Services\StockService::class))->getConstants() as $name => $value)
		{
			if (str_starts_with($name, 'TRANSACTION_TYPE_'))
			{
				$types[] = $value;
			}
		}
		sort($types);

		return $types;
	}

	/**
	 * Depends on the sweep that fills $adminBodies, not on the golden comparison, so that
	 * a golden-file difference does not skip it.
	 */
	#[Depends('testGenericEntitySweepAsAdmin')]
	public function testRecordedValuesAreMembersOfTheirDocumentedEnums(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$observed = [];
		$violations = [];
		$walked = 0;

		foreach (self::$adminBodies as $key => $body)
		{
			$status = self::$adminSnapshot[$key]['status'];
			if ($status < 200 || $status >= 300 || $body === null)
			{
				continue;
			}

			$schema = self::documentedResponseSchema($spec, $key, $status);
			if ($schema === null)
			{
				continue;
			}

			$walked++;
			self::collectEnumValues($spec, $schema, $body, $key, $key, $observed, $violations);
		}

		// The key-to-schema mapping is a thing that can be wrong; a mapping that found
		// nothing would pass the membership check vacuously.
		self::assertGreaterThan(120, $walked, 'Sanity: most recorded 2xx bodies should map to a documented response schema');

		$violations = array_values(array_unique($violations));
		self::assertSame([], $violations, "Recorded responses carry values their documented enum does not list:\n" . implode("\n", $violations));

		// And the fixture graph reaches every transaction type the service declares, so the
		// membership check above saw each of them rather than only the common four.
		$seen = array_values(array_unique($observed['StockTransactionType'] ?? []));
		sort($seen);
		self::assertSame(self::declaredTransactionTypes(), $seen, 'The recorded bodies should carry every StockService::TRANSACTION_TYPE_* value under StockTransactionType');
	}

	// ------------------------------------------------------------------------------
	// 9c. Issue #772: the transaction type enums are the service's own vocabulary. The
	//     response enum is every TRANSACTION_TYPE_* constant, in both directions; the add
	//     and consume request enums are what AddProduct()/ConsumeProduct() accept, found
	//     by asking them rather than by a copy of their checks.
	// ------------------------------------------------------------------------------

	/** The request bodies whose transaction_type names each request enum. */
	private const TRANSACTION_TYPE_REQUEST_BODIES = [
		'/stock/products/{productId}/add' => 'StockAddTransactionType',
		'/stock/products/by-barcode/{barcode}/add' => 'StockAddTransactionType',
		'/stock/products/{productId}/consume' => 'StockConsumeTransactionType',
		'/stock/products/by-barcode/{barcode}/consume' => 'StockConsumeTransactionType',
	];

	/**
	 * Books each declared transaction type through AddProduct() and ConsumeProduct() on a
	 * product of its own and sorts them by whether the service refused the type
	 * ("Transaction type X is not valid (StockService.AddProduct)", StockService.php's
	 * else branch of the check at AddProduct()/ConsumeProduct()). Any other exception is a
	 * broken probe, not an answer, and propagates.
	 *
	 * @return array{0: string[], 1: string[]} the accepted add types and consume types, sorted
	 */
	private static function acceptedTransactionTypes(array $declared): array
	{
		$stock = \Victual\Services\StockService::GetInstance();
		$unit = (int)self::$db->query('SELECT min(id) FROM quantity_units')->fetchColumn();
		$location = (int)self::$db->query("INSERT INTO locations (name) VALUES ('Contract transaction type probe') RETURNING id")->fetchColumn();
		$statement = self::$db->prepare('INSERT INTO products (name, location_id, qu_id_purchase, qu_id_stock, qu_id_consume, qu_id_price) VALUES (?, ?, ?, ?, ?, ?) RETURNING id');
		$statement->execute(['Contract transaction type probe', $location, $unit, $unit, $unit, $unit]);
		$product = (int)$statement->fetchColumn();

		try
		{
			$stock->AddProduct($product, 20, '2999-12-31', \Victual\Services\StockService::TRANSACTION_TYPE_PURCHASE, '2026-01-01', null, $location);

			$probe = function (string $method, callable $book) use ($declared): array
			{
				$accepted = [];
				foreach ($declared as $type)
				{
					try
					{
						$book($type);
						$accepted[] = $type;
					}
					catch (\Exception $ex)
					{
						if (preg_match('/^Transaction type .+ is not valid \(StockService\.' . $method . '\)$/', $ex->getMessage()) !== 1)
						{
							throw $ex;
						}
					}
				}
				sort($accepted);
				return $accepted;
			};

			return [
				$probe('AddProduct', fn(string $type) => $stock->AddProduct($product, 1, '2999-12-31', $type, '2026-01-01', null, $location)),
				$probe('ConsumeProduct', fn(string $type) => $stock->ConsumeProduct($product, 1, false, $type)),
			];
		}
		finally
		{
			// Leaves nothing behind, so the probe cannot widen a recorded shape whatever
			// order the tests run in: the probe product has no description and no group.
			foreach (['DELETE FROM stock_log WHERE product_id = ?', 'DELETE FROM stock WHERE product_id = ?', 'DELETE FROM products WHERE id = ?'] as $sql)
			{
				self::$db->prepare($sql)->execute([$product]);
			}
			self::$db->prepare('DELETE FROM locations WHERE id = ?')->execute([$location]);
		}
	}

	/**
	 * Books on a product and location of its own and deletes them afterwards, so it
	 * reaches no recorded snapshot in any test order; independent of the fixture graph,
	 * so it runs on its own too.
	 */
	public function testTransactionTypeEnumsMatchStockService(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$schemas = $spec['components']['schemas'];
		$failures = [];

		$declared = self::declaredTransactionTypes();
		self::assertCount(11, $declared, 'Sanity: StockService declares eleven TRANSACTION_TYPE_* constants (if one was added, this count and the document move together)');

		$documented = $schemas['StockTransactionType']['enum'] ?? [];
		sort($documented);
		if ($documented !== $declared)
		{
			$failures[] = 'StockTransactionType is missing ' . json_encode(array_values(array_diff($declared, $documented)))
				. ' and lists ' . json_encode(array_values(array_diff($documented, $declared))) . ' that StockService does not declare';
		}

		foreach (self::TRANSACTION_TYPE_REQUEST_BODIES as $path => $schemaName)
		{
			$ref = $spec['paths'][$path]['post']['requestBody']['content']['application/json']['schema']['properties']['transaction_type']['$ref'] ?? null;
			if ($ref !== '#/components/schemas/' . $schemaName)
			{
				$failures[] = "POST $path transaction_type names " . json_encode($ref) . ", not $schemaName";
			}
		}

		[$acceptedByAdd, $acceptedByConsume] = self::acceptedTransactionTypes($declared);
		foreach (['StockAddTransactionType' => $acceptedByAdd, 'StockConsumeTransactionType' => $acceptedByConsume] as $schemaName => $accepted)
		{
			$enum = $schemas[$schemaName]['enum'] ?? [];
			sort($enum);
			if ($enum !== $accepted)
			{
				$failures[] = "$schemaName lists " . json_encode($enum) . ' but the service accepts ' . json_encode($accepted);
			}
		}

		self::assertSame([], $failures, implode("\n", $failures));
	}

	// ------------------------------------------------------------------------------
	// 9d. Issues #787 and #893: every key a recorded response carries is declared by its documented
	//     schema. A generated client drops a key its schema does not declare, so a field
	//     the server sends and the document omits is a field no client can read. Scoped
	//     to every reached schema, including inline response objects.
	// ------------------------------------------------------------------------------

	/**
	 * The schemas a value is checked against at one position: $schema itself, its allOf
	 * members (recursively), and the one non-null oneOf/anyOf member the value can be
	 * (for an object, by its `required` keys, as collectEnumValues() chooses). Each entry
	 * is [resolved schema, component name or null]. $ambiguous is set when more than one
	 * member could be chosen, so the caller can refuse to guess about its keys.
	 *
	 * @return array<int, array{0: array, 1: ?string}>
	 */
	private static function schemaMembers(array $spec, array $schema, $value, array &$ambiguous, int $depth = 0): array
	{
		$name = null;
		$resolved = self::resolveSchema($spec, $schema, $name);
		if ($resolved === null || $depth > 16)
		{
			return [];
		}

		$members = [[$resolved, $name]];
		foreach ($resolved['allOf'] ?? [] as $member)
		{
			array_push($members, ...self::schemaMembers($spec, $member, $value, $ambiguous, $depth + 1));
		}

		foreach (['oneOf', 'anyOf'] as $keyword)
		{
			if (!isset($resolved[$keyword]))
			{
				continue;
			}

			$candidates = [];
			foreach ($resolved[$keyword] as $member)
			{
				$memberName = null;
				$memberSchema = self::resolveSchema($spec, $member, $memberName);
				if ($memberSchema === null || ($memberSchema['type'] ?? null) === 'null')
				{
					continue;
				}
				if (!array_is_list($value) && array_diff($memberSchema['required'] ?? [], array_keys($value)) !== [])
				{
					continue;
				}
				$candidates[] = [$member, $memberName];
			}

			if (count($candidates) === 1)
			{
				array_push($members, ...self::schemaMembers($spec, $candidates[0][0], $value, $ambiguous, $depth + 1));
			}
			elseif (count($candidates) > 1)
			{
				$ambiguous = array_merge($ambiguous, array_filter(array_column($candidates, 1)));
			}
		}

		return $members;
	}

	/**
	 * Walks a decoded body beside its documented schema. Every reached object is checked,
	 * including an inline object with no component name. A key absent from its declared
	 * properties is a violation unless the schema allows additionalProperties.
	 * $reached records component schemas matched against recorded values.
	 */
	private static function collectUndeclaredKeys(array $spec, array $schema, $value, ?string $context, string $path, string $key, array &$reached, array &$violations, int $depth = 0): void
	{
		// An empty JSON object and an empty list both decode to [], which has no keys.
		if (!is_array($value) || $value === [] || $depth > 24)
		{
			return;
		}

		$ambiguous = [];
		$members = self::schemaMembers($spec, $schema, $value, $ambiguous);
		$names = array_values(array_unique(array_filter(array_column($members, 1))));
		foreach ($names as $name)
		{
			$reached[$name] = true;
		}
		$owners = $names === [] && $context !== null ? [$context] : $names;
		$owner = $owners === [] ? 'inline response' : implode('/', $owners);
		$context = $names[0] ?? $context;

		if ($ambiguous !== [])
		{
			$violations[] = "$key: $path matches more than one of " . json_encode(array_values(array_unique($ambiguous))) . ', so its keys cannot be attributed';
			return;
		}

		if (array_is_list($value))
		{
			foreach ($members as [$member])
			{
				if (isset($member['items']) && is_array($member['items']))
				{
					foreach ($value as $item)
					{
						self::collectUndeclaredKeys($spec, $member['items'], $item, $context, $path . '[]', $key, $reached, $violations, $depth + 1);
					}
					return;
				}
			}
			return;
		}

		$declared = [];
		$open = false;
		$hasProperties = false;
		foreach ($members as [$member])
		{
			if (isset($member['properties']) && is_array($member['properties']))
			{
				$hasProperties = true;
				$declared += $member['properties'];
			}
			if (($member['additionalProperties'] ?? false) !== false)
			{
				$open = true;
			}
		}

		if (!$hasProperties)
		{
			return;
		}

		foreach ($value as $property => $propertyValue)
		{
			if (isset($declared[$property]) && is_array($declared[$property]))
			{
				self::collectUndeclaredKeys($spec, $declared[$property], $propertyValue, $context, "$path.$property", $key, $reached, $violations, $depth + 1);
			}
			elseif (!$open)
			{
				$violations[] = "$key: $owner.$property is sent (at " . ltrim("$path.$property", '.') . ') but not declared';
			}
		}
	}

	/**
	 * Depends on the sweep that fills $adminBodies, not on the golden comparison, so that
	 * a golden-file difference does not skip it.
	 */
	#[Depends('testGenericEntitySweepAsAdmin')]
	public function testRecordedKeysAreDeclaredByTheirDocumentedSchemas(): void
	{
		// This is a fixture-reachability guard, never a filter on the schemas checked.
		// A vanished route or empty fixture must not quietly reduce the key check's scope.
		$mustReach = [
			'CurrentStockResponse', 'CurrentVolatilStockResponse', 'Location', 'Product',
			'ProductBarcode', 'ProductDetailsResponse', 'ProductPriceHistory',
			'ProductWithoutUserfields', 'QuantityUnit', 'StockEntry', 'StockLocation',
			'StockLogEntry', 'RecipeFulfillmentResponse', 'Battery', 'Chore',
			'ChoreDetailsResponse', 'ChoreLogEntry', 'CurrentBatteryResponse',
			'CurrentChoreResponse', 'Role', 'ShoppingLocation', 'TaskCategory',
			'BatteryChargeCycleEntry', 'BatteryDetailsResponse',
		];
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$violations = [];
		$reachedAnywhere = [];
		$walked = 0;

		foreach (self::$adminBodies as $key => $body)
		{
			$status = self::$adminSnapshot[$key]['status'];
			if ($status < 200 || $status >= 300 || $body === null)
			{
				continue;
			}

			$schema = self::documentedResponseSchema($spec, $key, $status);
			if ($schema === null)
			{
				continue;
			}

			$walked++;
			$reached = [];
			self::collectUndeclaredKeys($spec, $schema, $body, null, '', $key, $reached, $violations);
			$reachedAnywhere += $reached;
		}

		self::assertGreaterThan(120, $walked, 'Sanity: most recorded 2xx bodies should map to a documented response schema');

		$violations = array_values(array_unique($violations));
		sort($violations);
		self::assertSame([], $violations, "Recorded responses carry keys their documented schema does not declare:\n" . implode("\n", $violations));

		$missing = array_values(array_diff($mustReach, array_keys($reachedAnywhere)));
		self::assertSame([], $missing, 'Required component schemas no recorded body reached');
		self::assertNotEmpty(self::$adminBodies['GET /api/system/info'] ?? null, 'The inline system/info response was not recorded');
		self::assertNotEmpty($spec['paths']['/system/info']['get']['responses']['200']['content']['application/json']['schema']['properties'] ?? null, 'The inline system/info response has no declared properties to check');
	}

	/**
	 * The reverse of the check above (issue #922): a schema must not declare a property
	 * no recorded body ever carries, because a generated client then exposes a field
	 * that is always absent. ChoreDetailsResponse declared track_count while the server
	 * only ever sent tracked_count.
	 *
	 * Only the schemas below are checked. A general reverse check would flag every
	 * optional key that is legitimately absent from a particular recorded body; these
	 * are built by one service method that emits every key every time (null when there
	 * is no value), so a declared key that is never recorded is a stale declaration, not
	 * an absent optional.
	 */
	private const SERVER_ALWAYS_SENDS_EVERY_DECLARED_KEY = ['ChoreDetailsResponse'];

	#[Depends('testGenericEntitySweepAsAdmin')]
	public function testSchemasDeclareNoKeyThatIsNeverSent(): void
	{
		$spec = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true);
		$sent = [];

		foreach (self::$adminBodies as $key => $body)
		{
			$status = self::$adminSnapshot[$key]['status'];
			if ($status < 200 || $status >= 300 || !is_array($body) || array_is_list($body))
			{
				continue;
			}

			$schema = self::documentedResponseSchema($spec, $key, $status);
			if ($schema === null)
			{
				continue;
			}

			$ambiguous = [];
			foreach (self::schemaMembers($spec, $schema, $body, $ambiguous) as [, $name])
			{
				if ($name !== null && in_array($name, self::SERVER_ALWAYS_SENDS_EVERY_DECLARED_KEY, true))
				{
					$sent[$name] = ($sent[$name] ?? []) + array_fill_keys(array_keys($body), true);
				}
			}
		}

		$violations = [];
		foreach (self::SERVER_ALWAYS_SENDS_EVERY_DECLARED_KEY as $name)
		{
			self::assertArrayHasKey($name, $sent, "No recorded 2xx body reached $name, so its declared keys cannot be checked");
			foreach (array_keys($spec['components']['schemas'][$name]['properties'] ?? []) as $property)
			{
				if (!isset($sent[$name][$property]))
				{
					$violations[] = "$name.$property is declared but no recorded 2xx body carries it";
				}
			}
		}

		self::assertSame([], $violations, "Schemas declare keys the server never sends:\n" . implode("\n", $violations));
	}
}
