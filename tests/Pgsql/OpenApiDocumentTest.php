<?php

namespace Victual\Tests\Pgsql;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Psr7\Response;
use Victual\Controllers\Api\GenericEntityApiController;
use Victual\Controllers\Api\OpenApiController;
use Victual\Tests\Support\PgsqlSchemaTestCase;

/**
 * The document `GET /api/openapi/specification` serves, as opposed to the committed
 * victual.openapi.json it is built from (issue #799).
 *
 * OpenApiController::DocumentationSpec() rewrites the committed document on every request:
 * it stamps the installed version, the instance's server URL and the key-management URL,
 * and derives five `ExposedEntity_*` enums by cloning `StringEnumTemplate`. The template's
 * enum is `[""]` - a placeholder so the committed document is a valid schema on its own -
 * so a derivation that does not empty it advertises "" as an entity the API does not
 * accept. ContractTest compares the served routes and schemas with the committed ones, and
 * WireContractTest even pinned the stray "" as the expected member; nothing asserted that
 * a served enum holds only entities.
 *
 * The controller is called directly (GenericQueryTest's pattern) so the test sees the
 * decoded body exactly as the route writes it. Request handling does not read the served
 * document: GenericEntityApiController decodes victual.openapi.json for itself, which
 * testRequestHandlingReadsTheCommittedVocabulariesNotTheServedOnes() pins.
 */
class OpenApiDocumentTest extends PgsqlSchemaTestCase
{
	private const USER_ENTITY = 'userentity-opendoc_gadgets';

	private static \DI\Container $container;
	private static OpenApiController $controller;

	/** @var array<string,mixed> victual.openapi.json, decoded */
	private static array $committed;

	/** @var array<string,mixed> what the route serves */
	private static array $served;

	/** The route's response body, byte for byte, for the OAS 3.2 gate (see the dump test). */
	private static string $servedBody;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		// Without a user entity ExposedEntity_IncludingUserEntities and its derivation would
		// be the committed list plus 'users', and a derivation that dropped the userentities
		// query altogether would still pass.
		self::Pdo()->exec("INSERT INTO userentities (id, name, caption, description) VALUES (9700, 'opendoc_gadgets', 'Gadgets', 'a user entity for the served enums')");

		self::$container = $container = new \DI\Container();
		$container->set('view', new \Victual\Helpers\SlimBladeView(VICTUAL_ROOT_PATH . '/views', VICTUAL_DATAPATH));
		$container->set('UrlManager', new \Victual\Helpers\UrlManager('https://victual.example'));
		self::$controller = new OpenApiController($container);

		self::$committed = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/victual.openapi.json'), true, flags: JSON_THROW_ON_ERROR);

		$request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', 'https://victual.example/api/openapi/specification');
		$response = self::$controller->DocumentationSpec($request, new Response(), []);
		self::assertSame(200, $response->getStatusCode());
		self::$servedBody = (string)$response->getBody();
		self::$served = json_decode(self::$servedBody, true, flags: JSON_THROW_ON_ERROR);
	}

	private static function committedEnum(string $schema): array
	{
		return self::$committed['components']['schemas'][$schema]['enum'];
	}

	private static function servedEnum(string $schema): array
	{
		return self::$served['components']['schemas'][$schema]['enum'];
	}

	/** The five derived schemas. */
	public static function DerivedEnums(): array
	{
		return [
			'IncludingUserEntities' => ['ExposedEntity_IncludingUserEntities'],
			'NotIncludingNotEditable' => ['ExposedEntity_NotIncludingNotEditable'],
			'IncludingUserEntities_NotIncludingNotEditable' => ['ExposedEntity_IncludingUserEntities_NotIncludingNotEditable'],
			'NotIncludingNotDeletable' => ['ExposedEntity_NotIncludingNotDeletable'],
			'NotIncludingNotListable' => ['ExposedEntity_NotIncludingNotListable']
		];
	}

	#[DataProvider('DerivedEnums')]
	public function testNoServedEntityEnumAdvertisesTheEmptyString(string $schema): void
	{
		self::assertNotContains('', self::servedEnum($schema), "$schema advertises \"\" as an entity the API does not accept");
		self::assertSame('string', self::$served['components']['schemas'][$schema]['type'], "$schema is not the template's shape");
	}

	#[DataProvider('DerivedEnums')]
	public function testNoServedEntityEnumRepeatsAMember(string $schema): void
	{
		$enum = self::servedEnum($schema);
		self::assertSame($enum, array_values(array_unique($enum)), "$schema lists a member twice");
	}

	public function testEachVariantIsExactlyItsDerivedSet(): void
	{
		$exposed = self::committedEnum('ExposedEntity');
		// 'users' is the one special entity UserfieldsService::GetEntities() adds to the
		// exposed list (services/UserfieldsService.php, $specialEntities); the rest is the fixture.
		$withUsers = array_merge($exposed, ['users', self::USER_ENTITY]);
		$minus = fn (array $set, string $excluded) => array_values(array_diff($set, self::committedEnum($excluded)));
		$sorted = function (array $set) {
			sort($set);
			return $set;
		};

		self::assertContains(self::USER_ENTITY, self::servedEnum('ExposedEntity_IncludingUserEntities'), 'the fixture user entity is not served, so the user-entity cases below prove nothing');

		self::assertSame($sorted($withUsers), self::servedEnum('ExposedEntity_IncludingUserEntities'));
		self::assertSame($sorted($minus($exposed, 'ExposedEntityNoEdit')), self::servedEnum('ExposedEntity_NotIncludingNotEditable'));
		self::assertSame($sorted($minus($exposed, 'ExposedEntityNoDelete')), self::servedEnum('ExposedEntity_NotIncludingNotDeletable'));
		self::assertSame($sorted($minus($exposed, 'ExposedEntityNoListing')), self::servedEnum('ExposedEntity_NotIncludingNotListable'));

		// Stock entries are not editable, but their userfields are - the one hard-coded addition.
		self::assertSame(
			$sorted(array_merge($minus($withUsers, 'ExposedEntityNoEdit'), ['stock'])),
			self::servedEnum('ExposedEntity_IncludingUserEntities_NotIncludingNotEditable')
		);
	}

	public function testTheCommittedTemplateAndExclusionListsAreServedUnchanged(): void
	{
		foreach (['StringEnumTemplate', 'ExposedEntity', 'ExposedEntityNoEdit', 'ExposedEntityNoDelete', 'ExposedEntityNoListing', 'ExposedEntityEditRequiresAdmin'] as $schema)
		{
			self::assertSame(self::committedEnum($schema), self::servedEnum($schema), "$schema is not derived, so it must be served as committed");
		}
	}

	public function testServedOperationsHaveSummariesAndDocumentedTags(): void
	{
		$tags = [];
		foreach (self::$served['tags'] as $tag)
		{
			self::assertArrayNotHasKey($tag['name'], $tags);
			self::assertNotSame('', trim($tag['description'] ?? ''), $tag['name']);
			$tags[$tag['name']] = true;
		}

		foreach (self::$served['paths'] as $path => $item)
		{
			foreach ($item as $method => $operation)
			{
				if (!isset($operation['responses']))
				{
					continue;
				}
				self::assertNotSame('', trim($operation['summary'] ?? ''), "$method $path");
				foreach ($operation['tags'] ?? [] as $name)
				{
					self::assertArrayHasKey($name, $tags, "$method $path uses an undeclared tag");
				}
			}
		}
	}

	public function testUserfieldWritesDescribeBothTheGrantAndTheFileRules(): void
	{
		$description = self::$served['paths']['/userfields/{entity}/{objectId}']['put']['description'];
		self::assertStringContainsString('USERFIELD_VALUES_UPDATE', $description);
		self::assertStringContainsString('USERFILE_OWNER_READ', $description);
		self::assertStringContainsString('__downscaledto', $description);
	}

	public function testTheInstallationMetadataIsStamped(): void
	{
		$installed = json_decode(file_get_contents(VICTUAL_ROOT_PATH . '/version.json'), true, flags: JSON_THROW_ON_ERROR);

		self::assertSame($installed['Version'], self::$served['info']['version']);
		self::assertStringEndsWith('/api', self::$served['servers'][0]['url']);
		self::assertStringContainsString('/manageapikeys', self::$served['info']['description']);
		self::assertStringNotContainsString('PlaceHolderManageApiKeysUrl', self::$served['info']['description']);
	}

	public function testRequestHandlingReadsTheCommittedVocabulariesNotTheServedOnes(): void
	{
		// If handling read the served document, emptying the derived enums would be a
		// behaviour change rather than a documentation fix. It reads its own copy of the file.
		$generic = new GenericEntityApiController(self::$container);
		$read = new \ReflectionMethod($generic, 'GetOpenApispec');
		$spec = $read->invoke($generic);

		self::assertSame(self::committedEnum('ExposedEntity'), $spec->components->schemas->ExposedEntity->enum);
		// The committed derived schemas carry no enum at all; only the served copy does.
		self::assertObjectNotHasProperty('enum', $spec->components->schemas->ExposedEntity_IncludingUserEntities);
	}

	/**
	 * Hands the served document to the OAS 3.2 gate, which cannot be run from here.
	 *
	 * The committed document is held to the official OAS 3.2 schema by
	 * .devtools/ci/check_openapi_document.py; the served one only exists once the application
	 * has derived it, so this writes it to $SUITE_SCRATCH/served-openapi.json for the same
	 * script to check (`python3 .devtools/ci/check_openapi_document.py
	 * "$SUITE_SCRATCH/served-openapi.json"`). The `suite` job in tests.yml does so after
	 * run-tests.sh, and fails if the file is absent, so this test failing, skipping or being
	 * renamed cannot pass the gate silently.
	 *
	 * Why not validate here: opis/json-schema 2.6.0, the validator this repository ships,
	 * cannot evaluate the OAS 3.2 schema. Its `parameters` definition combines `contains`
	 * with `minContains: 0` and `maxContains: 1`, and Opis then rejects any operation whose
	 * parameters are not a querystring one - it reports the first item's `in` failing
	 * `const: querystring` - so every document with a path or query parameter is "invalid",
	 * the committed one included, which Python's jsonschema 4.25.1 passes. Patching the
	 * schema until Opis agreed would be validating against a different schema.
	 */
	public function testTheServedDocumentIsWrittenForTheOas32Gate(): void
	{
		// run-tests.sh passes the location explicitly: SUITE_SCRATCH is only a shell variable
		// there unless the caller exported it, so reading it here would depend on the caller.
		$file = getenv('OPENAPI_SERVED_DUMP');
		self::assertTrue($file !== false && $file !== '' && is_dir(dirname($file)), 'OPENAPI_SERVED_DUMP is not set to a path in an existing directory, so there is nowhere to leave the served document for the gate');

		// The body as served, not self::$served re-encoded: decoding to arrays turns every
		// empty object into an empty list, so a re-encoded dump carries `"schema": []` where
		// the route sent `"schema": {}` - the raw-binary responses' empty schemas - and the
		// gate fails on a document nobody served.
		self::assertNotFalse(file_put_contents($file, self::$servedBody), "could not write $file");
		self::assertSame(self::$servedBody, file_get_contents($file), 'the dump is not the served document');
	}
}
