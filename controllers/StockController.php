<?php

namespace Victual\Controllers;

use DI\Container;
use Victual\Services\LocalizationService;
use Victual\Services\RecipesService;
use Victual\Services\StockService;
use Victual\Services\UserfieldsService;
use Victual\Services\UsersService;
use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

/**
 * Slim route controller for all stock related views: stock overview and
 * entries, purchase/consume/transfer/inventory pages, the stock journal,
 * the shopping list and the master data (products, quantity units, locations,
 * stores, product groups, barcodes). Stock business logic is delegated to StockService.
 */
class StockController extends BaseController
{
	// Navigation and entry-page selection use the same reads as the pages they open.
	public const PRODUCTS_READS = [
		User::PERMISSION_PRODUCTS_READ, User::PERMISSION_LOCATIONS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_PRODUCT_GROUPS_READ,
		User::PERMISSION_STORES_READ
	];
	public const OVERVIEW_READS = [
		User::PERMISSION_STOCK_ENTRIES_READ, ...self::PRODUCTS_READS,
		User::PERMISSION_PRODUCT_BARCODES_READ
	];
	public const BOOKING_READS = [
		User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_PRODUCTS_READ,
		User::PERMISSION_PRODUCT_BARCODES_READ, User::PERMISSION_LOCATIONS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ,
		User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ
	];
	public const BOOKING_WITH_STORE_READS = [
		...self::BOOKING_READS, User::PERMISSION_STORES_READ
	];
	public const STOCK_SETTINGS_READS = [
		User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_LOCATIONS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_PRODUCT_GROUPS_READ
	];
	public const SHOPPING_LIST_READS = [
		User::PERMISSION_SHOPPING_LISTS_READ, User::PERMISSION_SHOPPING_LIST_ITEMS_READ
	];
	public const PRODUCT_GROUPS_READS = [
		User::PERMISSION_PRODUCT_GROUPS_READ, User::PERMISSION_PRODUCTS_READ
	];
	public const ENTRIES_READS = [
		User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_PRODUCTS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_LOCATIONS_READ,
		User::PERMISSION_STORES_READ
	];
	public const JOURNAL_READS = [
		User::PERMISSION_STOCK_JOURNAL_READ, User::PERMISSION_PRODUCTS_READ,
		User::PERMISSION_QUANTITY_UNITS_READ, User::PERMISSION_LOCATIONS_READ
	];

	private static function CheckReads(Request $request, array $permissions): void
	{
		foreach ($permissions as $permission)
		{
			User::CheckPermission($request, $permission);
		}
	}

	/**
	 * Additionally exposes the configured external barcode lookup plugin name
	 * to all views rendered by this controller (empty string when unavailable).
	 */
	public function __construct(Container $container)
	{
		parent::__construct($container);

		try
		{
			$externalBarcodeLookupPluginName = StockService::GetInstance()->GetExternalBarcodeLookupPluginName();
		}
		catch (\Exception)
		{
			$externalBarcodeLookupPluginName = '';
		}
		finally
		{
			$this->View->set('ExternalBarcodeLookupPluginName', $externalBarcodeLookupPluginName);
		}
	}

	/**
	 * Serves the consume view (route GET /consume); only products currently in stock are offered.
	 */
	public function Consume(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::BOOKING_READS);
		return $this->RenderPage($response, 'consume', [
			'products' => $this->DB->products()->where('active = 1')->where('id IN (SELECT product_id from stock_current WHERE amount_aggregated > 0)')->orderBy('name'),
			'barcodes' => $this->DB->product_barcodes_comma_separated(),
			'recipes' => User::HasPermissions(User::PERMISSION_RECIPES_READ)
				? $this->DB->recipes()->where('type', RecipesService::RECIPE_TYPE_NORMAL)->orderBy('name', 'COLLATE NOCASE') : [],
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(),
			'quantityUnits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
			'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved()
		]);
	}

	/**
	 * Serves the inventory (stocktaking) view (route GET /inventory).
	 */
	public function Inventory(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::BOOKING_WITH_STORE_READS);
		return $this->RenderPage($response, 'inventory', [
			'products' => $this->DB->products()->where('active = 1 AND no_own_stock = 0')->orderBy('name', 'COLLATE NOCASE'),
			'barcodes' => $this->DB->product_barcodes_comma_separated(),
			'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'quantityUnits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
			'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
			'userfields' => UserfieldsService::GetInstance()->GetFields('stock')
		]);
	}

	/**
	 * Serves the stock journal view (route GET /stockjournal).
	 *
	 * Optional query parameters: months (int, how far back to list; default 6)
	 * and product (int, filter by product id).
	 */
	public function Journal(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::JOURNAL_READS);
		// Default 6 months
		$months = 6;
		if (isset($request->getQueryParams()['months']) && filter_var($request->getQueryParams()['months'], FILTER_VALIDATE_INT) !== false)
		{
			$months = intval($request->getQueryParams()['months']);
		}

		// The cut-off date is computed here and bound as a parameter instead of being
		// expressed in SQL: SQLite's DATE(x, '-N months') has no PostgreSQL equivalent,
		// so date arithmetic must not leak into the query (see DatabaseDialect)
		$stockLog = $this->DB->uihelper_stock_journal()->where('row_created_timestamp > :1', date('Y-m-d', strtotime('-' . $months . ' months')));

		if (isset($request->getQueryParams()['product']) && filter_var($request->getQueryParams()['product'], FILTER_VALIDATE_INT) !== false)
		{
			$stockLog = $stockLog->where('product_id', intval($request->getQueryParams()['product']));
		}

		$usersService = UsersService::GetInstance();

		$mayReadEntries = User::HasPermissions(User::PERMISSION_STOCK_ENTRIES_READ);
		return $this->RenderPage($response, 'stockjournal', [
			'stockLog' => $stockLog->orderBy('row_created_timestamp', 'DESC'),
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(),
			'users' => $usersService->GetUsersAsDto(),
			'transactionTypes' => GetClassConstants('\Victual\Services\StockService', 'TRANSACTION_TYPE_'),
			'userfieldsStock' => $mayReadEntries ? UserfieldsService::GetInstance()->GetFields('stock') : [],
			'userfieldValuesStock' => $mayReadEntries ? UserfieldsService::GetInstance()->GetAllValues('stock') : [],
			'labelPrinters' => VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: []
		]);
	}

	/**
	 * Serves the printable location content sheet view (route GET /locationcontentsheet).
	 *
	 * Query parameter include_out_of_stock (presence only) also lists products without stock.
	 */
	public function LocationContentSheet(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		User::CheckPermission($request, User::PERMISSION_LOCATIONS_READ);
		return $this->RenderPage($response, 'locationcontentsheet', [
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityunits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(),
			'currentStockLocationContent' => StockService::GetInstance()->GetCurrentStockLocationContent(isset($request->getQueryParams()['include_out_of_stock']))
		]);
	}

	/**
	 * Serves the location create/edit form (route GET /location/{locationId}).
	 *
	 * @param array $args Route arguments; locationId is either a location id or the literal 'new' for create mode
	 */
	public function LocationEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_LOCATIONS_READ);
		User::CheckPermission($request, User::PERMISSION_STORAGE_CLASSES_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		// Every location, inactive ones included, so that an existing parent is never
		// silently dropped from the select it is the current value of.
		$possibleParents = StockService::GetInstance()->GetLocationsWithPaths();

		$storageClasses = $this->DB->storage_classes()->where('active = 1')->orderBy('sort_order');
		$quantityUnits = $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE');

		if ($args['locationId'] == 'new')
		{
			return $this->RenderPage($response, 'locationform', [
				'mode' => 'create',
				'possibleParents' => $possibleParents,
				'storageClasses' => $storageClasses,
				'quantityUnits' => $quantityUnits,
				'userfields' => UserfieldsService::GetInstance()->GetFields('locations')
			]);
		}
		else
		{
			// A location cannot be its own parent and cannot sit inside its own subtree, so
			// the option list omits itself and everything below it. The database refuses both
			// (migrations/0273.pgsql.sql), but offering an option that is certain to be
			// rejected is not a form, it is a trap. The self row of locations_resolved is why
			// this one filter removes the location itself as well as its descendants.
			$ancestors = StockService::GetInstance()->GetLocationAncestorIds();
			$possibleParents = array_values(array_filter($possibleParents, function ($location) use ($ancestors, $args)
			{
				return !in_array(intval($args['locationId']), $ancestors[$location->id] ?? [], true);
			}));

			// Only the edit form offers a print action: a location that has not been saved
			// has no id to mint a label against, and issuing one for a row that may never
			// exist would leave a uid naming nothing.
			$printers = VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: [];

			return $this->RenderPage($response, 'locationform', [
				'location' => $this->DB->locations($args['locationId']),
				'mode' => 'edit',
				'possibleParents' => $possibleParents,
				'storageClasses' => $storageClasses,
				'quantityUnits' => $quantityUnits,
				'labelPrinters' => $printers,
				'userfields' => UserfieldsService::GetInstance()->GetFields('locations')
			]);
		}
	}

	/** Serves the stateless scanner under the same read grant as the locations list. */
	public function LocationLabels(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_LOCATIONS_READ);
		return $this->RenderPage($response, 'locationlabels');
	}

	/**
	 * Serves the location master data list view (route GET /locations).
	 *
	 * Query parameter include_disabled (presence only) also lists inactive locations.
	 */
	public function LocationsList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_LOCATIONS_READ);
		if (isset($request->getQueryParams()['include_disabled']))
		{
			$locations = StockService::GetInstance()->GetLocationsWithPaths();
		}
		else
		{
			$locations = StockService::GetInstance()->GetLocationsWithPaths(true);
		}

		// The configured printers, so the print action can offer a choice rather than
		// guessing. Read here rather than fetched by the page because a page that has no
		// printer should not render a print button at all - a button that can only ever
		// answer "no printer is configured" is the button plan 25 exists to replace.
		//
		// Materialized rather than passed as a LessQL\Result: a Result is lazy and is not
		// Countable, so `count()` in the view is a TypeError. Every other list this
		// controller hands a view is iterated and never counted, which is why nothing here
		// had needed an array before.
		$printers = VICTUAL_FEATURE_FLAG_LABELS
			? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
			: [];

		return $this->RenderPage($response, 'locations', [
			'locations' => $locations,
			'labelPrinters' => $printers,
			'userfields' => UserfieldsService::GetInstance()->GetFields('locations'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('locations')
		]);
	}

	/**
	 * Serves the stock overview view (route GET /stockoverview); lists products in
	 * stock or below their min stock amount (or all products, depending on the
	 * user's stock_overview_show_all_out_of_stock_products setting), plus the active
	 * products in the subtree of any product group below its own minimum.
	 */
	public function Overview(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::OVERVIEW_READS);
		$usersService = UsersService::GetInstance();
		$userSettings = $usersService->GetUserSettings(VICTUAL_USER_ID);
		$nextXDays = $userSettings['stock_due_soon_days'];

		$where = 'is_in_stock_or_below_min_stock = 1';
		if (boolval($userSettings['stock_overview_show_all_out_of_stock_products']))
		{
			$where = '1=1';
		}
		else
		{
			// Plan 03. A product group's minimum is met by whichever member happens to be in
			// stock, so the members worth showing when a group is short are exactly the ones
			// this filter otherwise removes: at zero stock, with no minimum of their own, and
			// therefore is_in_stock_or_below_min_stock = 0. Without them the short-group list
			// the overview renders is an instruction the page cannot carry out - selecting a
			// group filters a table whose rows for that group were never rendered.
			//
			// Only in this branch. With the setting on, $where is already 1=1 and every
			// product is present, so the union would be a more expensive way to say the same
			// thing.
			$where .= ' OR product_id IN (SELECT p.id FROM products p
				JOIN product_groups_resolved pgr ON pgr.descendant_product_group_id = p.product_group_id
				JOIN product_groups_missing pgm ON pgm.id = pgr.ancestor_product_group_id
				WHERE COALESCE(p.active, 0) = 1)';

			// Plan 29's location minimum widens the same clause the same way, for the same
			// reason: a product whose total stock (backstock elsewhere included) sits above
			// its own minimum is already is_in_stock_or_below_min_stock = 1 and needs nothing
			// here - the row this adds is the one where no backstock exists anywhere, the
			// product has no minimum of its own, and the only thing below minimum is the bin.
			$where .= ' OR product_id IN (SELECT DISTINCT product_id FROM product_location_missing)';
		}

		return $this->RenderPage($response, 'stockoverview', [
			'mayReadListItems' => User::HasPermissions(User::PERMISSION_SHOPPING_LIST_ITEMS_READ),
			'currentStock' => $this->DB->uihelper_stock_current_overview()
				->select('uihelper_stock_current_overview.*')
				->select('(SELECT product_group_id FROM products WHERE products.id = uihelper_stock_current_overview.product_id) AS product_group_id')
				->where($where),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'currentStockLocations' => StockService::GetInstance()->GetCurrentStockLocations(),
			// So that the hidden location cell can name every ancestor of each stocked
			// location as well as the location itself: selecting "Basement" in the filter has
			// to match a product stocked at "Basement / StorageRoom / UprightFreezer / Door"
			// (plan 08 question 4).
			'locationAncestors' => StockService::GetInstance()->GetLocationAncestorIds(),
			'nextXDays' => $nextXDays,
			'productGroups' => StockService::GetInstance()->GetProductGroupsWithPaths(true),
			'productGroupAncestors' => StockService::GetInstance()->GetProductGroupAncestorIds(),
			'userfields' => UserfieldsService::GetInstance()->GetFields('products'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('products'),
			'labelPrinters' => VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: []
		]);
	}

	/**
	 * Serves the product barcode create/edit form (route GET /productbarcodes/{productBarcodeId}).
	 *
	 * Query parameter product (id) preselects the associated product.
	 *
	 * @param array $args Route arguments; productBarcodeId is either a barcode id or the literal 'new' for create mode
	 */
	public function ProductBarcodesEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_PRODUCT_BARCODES_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_STORES_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ);
		$product = null;
		if (isset($request->getQueryParams()['product']))
		{
			$product = $this->DB->products($request->getQueryParams()['product']);
		}

		if ($args['productBarcodeId'] == 'new')
		{
			return $this->RenderPage($response, 'productbarcodeform', [
				'mode' => 'create',
				'barcodes' => $this->DB->product_barcodes()->orderBy('barcode'),
				'product' => $product,
				'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
				'userfields' => UserfieldsService::GetInstance()->GetFields('product_barcodes')
			]);
		}
		else
		{
			return $this->RenderPage($response, 'productbarcodeform', [
				'mode' => 'edit',
				'barcode' => $this->DB->product_barcodes($args['productBarcodeId']),
				'product' => $product,
				'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
				'userfields' => UserfieldsService::GetInstance()->GetFields('product_barcodes')
			]);
		}
	}

	/**
	 * Serves the product substitution create form (route GET /productsubstitutions/new).
	 *
	 * Create only: an edge has nothing to edit beyond which two products and which direction,
	 * both of which are only ever picked once - the product-form table offers delete, not
	 * edit. Query parameter product (id, required) is the product the edge is being created
	 * for; direction (this|other, default this) says which side of the edge that product is on.
	 *
	 * @throws HttpNotFoundException when the required product query parameter is absent or
	 *         names a product that does not exist.
	 */
	public function ProductSubstitutionEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);

		$product = isset($request->getQueryParams()['product']) ? $this->DB->products($request->getQueryParams()['product']) : null;
		if ($product === null)
		{
			throw new HttpNotFoundException($request);
		}

		$direction = $request->getQueryParams()['direction'] ?? 'this';
		$otherProducts = $this->DB->products()->where('id != :1 AND active = 1', $product->id)->orderBy('name', 'COLLATE NOCASE');

		return $this->RenderPage($response, 'productsubstitutionform', [
			'product' => $product,
			'direction' => $direction,
			'otherProducts' => $otherProducts
		]);
	}

	/**
	 * Serves the product create/edit form (route GET /product/{productId}).
	 *
	 * In edit mode the selectable quantity units are restricted to units
	 * reachable through conversions once the product has stock log entries.
	 *
	 * @param array $args Route arguments; productId is either a product id or the literal 'new' for create mode
	 */
	public function ProductEditForm(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::PRODUCTS_READS);
		User::CheckPermission($request, User::PERMISSION_PRODUCT_BARCODES_READ);
		if ($args['productId'] == 'new')
		{
			$quantityunits = $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE');

			return $this->RenderPage($response, 'productform', [
				'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
				'barcodes' => $this->DB->product_barcodes()->orderBy('barcode'),
				// Kept separate from 'barcodes' above: the parent-product picker's
				// productpicker component expects the aggregated 'barcodes' column of
				// product_barcodes_comma_separated (every other page passing it that
				// component uses this view directly), while this form's own barcode
				// table needs the raw product_barcodes rows.
				'productBarcodesCommaSeparated' => $this->DB->product_barcodes_comma_separated(),
				'quantityunitsAll' => $quantityunits,
				'quantityunitsReferenced' => $quantityunits,
				'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'productgroups' => StockService::GetInstance()->GetProductGroupsWithPaths(true),
				'userfields' => UserfieldsService::GetInstance()->GetFields('products'),
				'products' => $this->DB->products()->where('parent_product_id IS NULL and active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'isSubProductOfOthers' => false,
				'mode' => 'create'
			]);
		}
		else
		{
			User::CheckPermission($request, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ);
			User::CheckPermission($request, User::PERMISSION_PRODUCT_SUBSTITUTIONS_READ);
			$product = $this->DB->products($args['productId']);

			// Only the edit form offers a print action, the same rule LocationEditForm
			// follows: a product that has not been saved has no id to mint a label against.
			$printers = VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: [];

			return $this->RenderPage($response, 'productform', [
				'product' => $product,
				'labelPrinters' => $printers,
				'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
				'barcodes' => $this->DB->product_barcodes()->orderBy('barcode'),
				'productBarcodesCommaSeparated' => $this->DB->product_barcodes_comma_separated(),
				'quantityunitsAll' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'quantityunitsReferenced' => $this->DB->quantity_units()->where('id IN (SELECT to_qu_id FROM cache__quantity_unit_conversions_resolved WHERE product_id = :1) OR NOT EXISTS(SELECT 1 FROM stock_log WHERE product_id = :1)', $product->id)->orderBy('name', 'COLLATE NOCASE'),
				'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'productgroups' => StockService::GetInstance()->GetProductGroupsWithPaths(true),
				'userfields' => UserfieldsService::GetInstance()->GetFields('products'),
				'products' => $this->DB->products()->where('id != :1 AND parent_product_id IS NULL and active = 1', $product->id)->orderBy('name', 'COLLATE NOCASE'),
				'isSubProductOfOthers' => $this->DB->products()->where('parent_product_id = :1', $product->id)->count() !== 0,
				'mode' => 'edit',
				'quConversions' => $this->DB->quantity_unit_conversions()->where('product_id', $product->id),
				'productBarcodeUserfields' => UserfieldsService::GetInstance()->GetFields('product_barcodes'),
				'productBarcodeUserfieldValues' => UserfieldsService::GetInstance()->GetAllValues('product_barcodes'),
				'substitutions' => $this->DB->product_substitutions()->where('from_product_id = :1 OR to_product_id = :1', $product->id),
				// Unfiltered by active, unlike the picker's own product list a few lines up
				// (that one is for choosing a new edge's other product, this one is for
				// naming an existing edge's other product in the table below - one that
				// points at a since-deactivated product still has to render its name, not
				// silently come up empty while its delete button stays live).
				'allProducts' => $this->DB->products()
			]);
		}
	}

	/**
	 * Serves the product group create/edit form (route GET /productgroup/{productGroupId}).
	 *
	 * @param array $args Route arguments; productGroupId is either a product group id or the literal 'new' for create mode
	 */
	public function ProductGroupEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_PRODUCT_GROUPS_READ);
		// Every group, inactive ones included, so that an existing parent is never silently
		// dropped from the select it is the current value of.
		$possibleParents = StockService::GetInstance()->GetProductGroupsWithPaths();

		if ($args['productGroupId'] == 'new')
		{
			return $this->RenderPage($response, 'productgroupform', [
				'mode' => 'create',
				'possibleParents' => $possibleParents,
				'userfields' => UserfieldsService::GetInstance()->GetFields('product_groups')
			]);
		}
		else
		{
			// A group cannot be its own parent and cannot sit inside its own subtree, so the
			// option list omits itself and everything below it. The database refuses both
			// (migrations/0278.pgsql.sql), but offering an option that is certain to be
			// rejected is not a form, it is a trap - the same reasoning
			// StockController::LocationEditForm() applies to locations.
			$ancestors = StockService::GetInstance()->GetProductGroupAncestorIds();
			$possibleParents = array_values(array_filter($possibleParents, function ($group) use ($ancestors, $args)
			{
				return !in_array(intval($args['productGroupId']), $ancestors[$group->id] ?? [], true);
			}));

			return $this->RenderPage($response, 'productgroupform', [
				'group' => $this->DB->product_groups($args['productGroupId']),
				'mode' => 'edit',
				'possibleParents' => $possibleParents,
				'userfields' => UserfieldsService::GetInstance()->GetFields('product_groups')
			]);
		}
	}

	/**
	 * Serves the product group master data list view (route GET /productgroups).
	 *
	 * Query parameter include_disabled (presence only) also lists inactive product groups.
	 */
	public function ProductGroupsList(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::PRODUCT_GROUPS_READS);
		$productGroups = StockService::GetInstance()->GetProductGroupsWithPaths(!isset($request->getQueryParams()['include_disabled']));

		return $this->RenderPage($response, 'productgroups', [
			'productGroups' => $productGroups,
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'userfields' => UserfieldsService::GetInstance()->GetFields('product_groups'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('product_groups')
		]);
	}

	/**
	 * Serves the product master data list view (route GET /products).
	 *
	 * Optional query parameters: include_disabled (presence only, also lists
	 * inactive products) and filter ('only_in_stock' or 'only_out_of_stock').
	 */
	public function ProductsList(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::PRODUCTS_READS);
		$products = $this->DB->products();
		if (!isset($request->getQueryParams()['include_disabled']))
		{
			$products = $products->where('active = 1');
		}

		if (isset($request->getQueryParams()['filter']))
		{
			if ($request->getQueryParams()['filter'] == 'only_in_stock')
			{
				$products = $products->where('id IN (SELECT product_id from stock_current WHERE amount_aggregated > 0)');
			}
			elseif ($request->getQueryParams()['filter'] == 'only_out_of_stock')
			{
				$products = $products->where('id NOT IN (SELECT product_id from stock_current WHERE amount_aggregated > 0)');
			}
		}

		$products = $products->orderBy('name', 'COLLATE NOCASE');

		return $this->RenderPage($response, 'products', [
			'products' => $products,
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(),
			'quantityunits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
			'productGroups' => $this->DB->product_groups()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'shoppingLocations' => $this->DB->shopping_locations()->orderBy('name', 'COLLATE NOCASE'),
			'userfields' => UserfieldsService::GetInstance()->GetFields('products'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('products')
		]);
	}

	/**
	 * Serves the purchase view (route GET /purchase).
	 */
	public function Purchase(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::BOOKING_WITH_STORE_READS);
		return $this->RenderPage($response, 'purchase', [
			'products' => $this->DB->products()->where('active = 1 AND no_own_stock = 0')->orderBy('name', 'COLLATE NOCASE'),
			'barcodes' => $this->DB->product_barcodes_comma_separated(),
			'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
			'userfields' => UserfieldsService::GetInstance()->GetFields('stock')
		]);
	}

	/**
	 * Serves the quantity unit conversion create/edit form (route GET /quantityunitconversion/{quConversionId}).
	 *
	 * Optional query parameters: product (id, associates the conversion with a
	 * product) and qu-unit (id, preselects the "from" quantity unit).
	 *
	 * @param array $args Route arguments; quConversionId is either a conversion id or the literal 'new' for create mode
	 */
	public function QuantityUnitConversionEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		$product = null;
		if (isset($request->getQueryParams()['product']))
		{
			$product = $this->DB->products($request->getQueryParams()['product']);
		}

		$defaultQuUnit = null;

		if (isset($request->getQueryParams()['qu-unit']))
		{
			$defaultQuUnit = $this->DB->quantity_units($request->getQueryParams()['qu-unit']);
		}

		if ($args['quConversionId'] == 'new')
		{
			return $this->RenderPage($response, 'quantityunitconversionform', [
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('quantity_unit_conversions'),
				'quantityunits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'product' => $product,
				'defaultQuUnit' => $defaultQuUnit
			]);
		}
		else
		{
			return $this->RenderPage($response, 'quantityunitconversionform', [
				'quConversion' => $this->DB->quantity_unit_conversions($args['quConversionId']),
				'mode' => 'edit',
				'userfields' => UserfieldsService::GetInstance()->GetFields('quantity_unit_conversions'),
				'quantityunits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'product' => $product,
				'defaultQuUnit' => $defaultQuUnit
			]);
		}
	}

	/**
	 * Serves the quantity unit create/edit form (route GET /quantityunit/{quantityunitId}).
	 *
	 * @param array $args Route arguments; quantityunitId is either a quantity unit id or the literal 'new' for create mode
	 */
	public function QuantityUnitEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		if ($args['quantityunitId'] == 'new')
		{
			return $this->RenderPage($response, 'quantityunitform', [
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('quantity_units'),
				'pluralCount' => LocalizationService::GetInstance()->GetPluralCount(),
				'pluralRule' => LocalizationService::GetInstance()->GetPluralDefinition()
			]);
		}
		else
		{
			User::CheckPermission($request, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ);
			$quantityUnit = $this->DB->quantity_units($args['quantityunitId']);

			return $this->RenderPage($response, 'quantityunitform', [
				'quantityUnit' => $quantityUnit,
				'mode' => 'edit',
				'userfields' => UserfieldsService::GetInstance()->GetFields('quantity_units'),
				'pluralCount' => LocalizationService::GetInstance()->GetPluralCount(),
				'pluralRule' => LocalizationService::GetInstance()->GetPluralDefinition(),
				'defaultQuConversions' => $this->DB->quantity_unit_conversions()->where('from_qu_id = :1 AND product_id IS NULL', $quantityUnit->id),
				'quantityUnits' => $this->DB->quantity_units()
			]);
		}
	}

	/**
	 * Serves the quantity unit plural form testing view (route GET /quantityunitpluraltesting).
	 */
	public function QuantityUnitPluralFormTesting(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		return $this->RenderPage($response, 'quantityunitpluraltesting', [
			'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE')
		]);
	}

	/**
	 * Serves the quantity unit master data list view (route GET /quantityunits).
	 *
	 * Query parameter include_disabled (presence only) also lists inactive quantity units.
	 */
	public function QuantityUnitsList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		if (isset($request->getQueryParams()['include_disabled']))
		{
			$quantityUnits = $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE');
		}
		else
		{
			$quantityUnits = $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE');
		}

		return $this->RenderPage($response, 'quantityunits', [
			'quantityunits' => $quantityUnits,
			'userfields' => UserfieldsService::GetInstance()->GetFields('quantity_units'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('quantity_units')
		]);
	}

	/**
	 * Serves the shopping list view (route GET /shoppinglist).
	 *
	 * Query parameter list (shopping list id) selects the displayed list; defaults to list 1.
	 */
	public function ShoppingList(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::SHOPPING_LIST_READS);
		$listId = 1;
		if (isset($request->getQueryParams()['list']))
		{
			$listId = $request->getQueryParams()['list'];
		}

		// LessQL carries a Result's ORDER BY into aggregate queries. PostgreSQL rejects
		// SELECT COUNT(*) ... ORDER BY product_name, while SQLite silently accepts it, so
		// count the unordered result before adding the display order (issue #45).
		$listItems = $this->DB->uihelper_shopping_list()->where('shopping_list_id = :1', $listId);

		// The page renders product and product-group userfields per listed item, but reading
		// those values anywhere else takes the entity's read permission (EntityReadPolicy),
		// and a file or image value is the stored file name, i.e. the way to fetch the file.
		// Without it the page gets neither the definitions nor the values (issue #905).
		$userfieldsService = UserfieldsService::GetInstance();
		$mayReadUserfieldsOf = fn (string $entity): bool => User::HasPermissions(EntityReadPolicy::PERMISSIONS[$entity]);
		$productUserfieldsReadable = $mayReadUserfieldsOf('products');
		$productGroupUserfieldsReadable = $mayReadUserfieldsOf('product_groups');

		// Which products are below their minimum stock amount is a stock fact: a caller
		// without STOCK_ENTRIES_READ gets no shortfall count, no per-row marker and no shortfall
		// filter (issue #933, ADR-0050). Product barcodes stay, as part of the shopping-list
		// workflow itself.
		$shortfallsVisible = User::HasPermissions(User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->RenderPage($response, 'shoppinglist', [
			'listItems' => $listItems->orderBy('product_name', 'COLLATE NOCASE'),
			'listItemsCount' => $listItems->count(),
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityunits' => $this->DB->quantity_units()->orderBy('name', 'COLLATE NOCASE'),
			'missingProducts' => $shortfallsVisible ? StockService::GetInstance()->GetMissingProducts() : [],
			'shortfallsVisible' => $shortfallsVisible,
			'shoppingLists' => $this->DB->shopping_lists_view()->orderBy('name', 'COLLATE NOCASE'),
			'selectedShoppingListId' => $listId,
			'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
			'productUserfields' => $productUserfieldsReadable ? $userfieldsService->GetFields('products') : [],
			'productUserfieldValues' => $productUserfieldsReadable ? $userfieldsService->GetAllValues('products') : [],
			'productGroupUserfields' => $productGroupUserfieldsReadable ? $userfieldsService->GetFields('product_groups') : [],
			'productGroupUserfieldValues' => $productGroupUserfieldsReadable ? $userfieldsService->GetAllValues('product_groups') : [],
			'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_list'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('shopping_list')
		]);
	}

	/**
	 * Serves the shopping list create/edit form (route GET /shoppinglist/{listId}).
	 *
	 * @param array $args Route arguments; listId is either a shopping list id or the literal 'new' for create mode
	 */
	public function ShoppingListEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LISTS_READ);
		if ($args['listId'] == 'new')
		{
			return $this->RenderPage($response, 'shoppinglistform', [
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_lists')
			]);
		}
		else
		{
			return $this->RenderPage($response, 'shoppinglistform', [
				'shoppingList' => $this->DB->shopping_lists($args['listId']),
				'mode' => 'edit',
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_lists')
			]);
		}
	}

	/**
	 * Serves the shopping list item create/edit form (route GET /shoppinglistitem/{itemId}).
	 *
	 * @param array $args Route arguments; itemId is either a list item id or the literal 'new' for create mode
	 */
	public function ShoppingListItemEditForm(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::SHOPPING_LIST_READS);
		if ($args['itemId'] == 'new')
		{
			return $this->RenderPage($response, 'shoppinglistitemform', [
				'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'barcodes' => $this->DB->product_barcodes_comma_separated(),
				'shoppingLists' => $this->DB->shopping_lists()->orderBy('name', 'COLLATE NOCASE'),
				'mode' => 'create',
				'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_list')
			]);
		}
		else
		{
			return $this->RenderPage($response, 'shoppinglistitemform', [
				'listItem' => $this->DB->shopping_list($args['itemId']),
				'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'barcodes' => $this->DB->product_barcodes_comma_separated(),
				'shoppingLists' => $this->DB->shopping_lists()->orderBy('name', 'COLLATE NOCASE'),
				'mode' => 'edit',
				'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
				'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved(),
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_list')
			]);
		}
	}

	/**
	 * Serves the shopping list settings view (route GET /shoppinglistsettings).
	 */
	public function ShoppingListSettings(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LISTS_READ);
		return $this->RenderPage($response, 'shoppinglistsettings', [
			'shoppingLists' => $this->DB->shopping_lists()->orderBy('name', 'COLLATE NOCASE')
		]);
	}

	/**
	 * Serves the store (shopping location) create/edit form (route GET /shoppinglocation/{shoppingLocationId}).
	 *
	 * @param array $args Route arguments; shoppingLocationId is either a store id or the literal 'new' for create mode
	 */
	public function ShoppingLocationEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STORES_READ);
		if ($args['shoppingLocationId'] == 'new')
		{
			return $this->RenderPage($response, 'shoppinglocationform', [
				'mode' => 'create',
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_locations')
			]);
		}
		else
		{
			return $this->RenderPage($response, 'shoppinglocationform', [
				'shoppingLocation' => $this->DB->shopping_locations($args['shoppingLocationId']),
				'mode' => 'edit',
				'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_locations')
			]);
		}
	}

	/**
	 * Serves the store (shopping location) master data list view (route GET /shoppinglocations).
	 *
	 * Query parameter include_disabled (presence only) also lists inactive stores.
	 */
	public function ShoppingLocationsList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STORES_READ);
		if (isset($request->getQueryParams()['include_disabled']))
		{
			$shoppingLocations = $this->DB->shopping_locations()->orderBy('name', 'COLLATE NOCASE');
		}
		else
		{
			$shoppingLocations = $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE');
		}

		return $this->RenderPage($response, 'shoppinglocations', [
			'shoppinglocations' => $shoppingLocations,
			'userfields' => UserfieldsService::GetInstance()->GetFields('shopping_locations'),
			'userfieldValues' => UserfieldsService::GetInstance()->GetAllValues('shopping_locations')
		]);
	}

	/**
	 * Serves the stock entry edit form (route GET /stockentry/{entryId}).
	 */
	public function StockEntryEditForm(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_LOCATIONS_READ);
		User::CheckPermission($request, User::PERMISSION_STORES_READ);
		return $this->RenderPage($response, 'stockentryform', [
			'stockEntry' => $this->DB->stock()->where('id', $args['entryId'])->fetch(),
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'userfields' => UserfieldsService::GetInstance()->GetFields('stock'),
			'labelPrinters' => VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: []
		]);
	}

	/**
	 * Serves the stock settings view (route GET /stocksettings).
	 */
	public function StockSettings(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::STOCK_SETTINGS_READS);
		return $this->RenderPage($response, 'stocksettings', [
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'quantityunits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'productGroups' => $this->DB->product_groups()->where('active = 1')->orderBy('name', 'COLLATE NOCASE')
		]);
	}

	/**
	 * Serves the stock entries view listing every single stock entry (route GET /stockentries).
	 */
	public function Stockentries(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::ENTRIES_READS);
		$usersService = UsersService::GetInstance();
		$nextXDays = $usersService->GetUserSettings(VICTUAL_USER_ID)['stock_due_soon_days'];

		return $this->RenderPage($response, 'stockentries', [
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityunits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'shoppinglocations' => $this->DB->shopping_locations()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'stockEntries' => $this->DB->uihelper_stock_entries()->orderBy('product_id'),
			'currentStockLocations' => StockService::GetInstance()->GetCurrentStockLocations(),
			// The same roll-up the overview does, through data-location-ancestors here.
			'locationAncestors' => StockService::GetInstance()->GetLocationAncestorIds(),
			'nextXDays' => $nextXDays,
			'userfieldsProducts' => UserfieldsService::GetInstance()->GetFields('products'),
			'userfieldValuesProducts' => UserfieldsService::GetInstance()->GetAllValues('products'),
			'userfieldsStock' => UserfieldsService::GetInstance()->GetFields('stock'),
			'userfieldValuesStock' => UserfieldsService::GetInstance()->GetAllValues('stock'),
			'labelPrinters' => VICTUAL_FEATURE_FLAG_LABELS
				? iterator_to_array($this->DB->label_printers()->where('active = 1')->orderBy('is_default', 'DESC')->orderBy('name'))
				: []
		]);
	}

	/**
	 * Serves the transfer view (route GET /transfer); only products currently
	 * in stock (with own stock) are offered.
	 */
	public function Transfer(Request $request, Response $response, array $args)
	{
		self::CheckReads($request, self::BOOKING_READS);
		return $this->RenderPage($response, 'transfer', [
			'products' => $this->DB->products()->where('active = 1')->where('no_own_stock = 0 AND id IN (SELECT product_id from stock_current WHERE amount_aggregated > 0)')->orderBy('name', 'COLLATE NOCASE'),
			'barcodes' => $this->DB->product_barcodes_comma_separated(),
			'locations' => StockService::GetInstance()->GetLocationsWithPaths(true),
			'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityUnitConversionsResolved' => $this->DB->cache__quantity_unit_conversions_resolved()
		]);
	}

	/**
	 * Serves the stock journal summary view (route GET /stockjournal/summary).
	 *
	 * Optional query parameters product_id, user_id and transaction_type filter the summary.
	 */
	public function JournalSummary(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_JOURNAL_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		$entries = $this->DB->uihelper_stock_journal_summary();
		if (isset($request->getQueryParams()['product_id']))
		{
			$entries = $entries->where('product_id', $request->getQueryParams()['product_id']);
		}
		if (isset($request->getQueryParams()['user_id']))
		{
			$entries = $entries->where('user_id', $request->getQueryParams()['user_id']);
		}
		if (isset($request->getQueryParams()['transaction_type']))
		{
			$entries = $entries->where('transaction_type', $request->getQueryParams()['transaction_type']);
		}

		$usersService = UsersService::GetInstance();
		return $this->RenderPage($response, 'stockjournalsummary', [
			'entries' => $entries,
			'products' => $this->DB->products()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'users' => $usersService->GetUsersAsDto(),
			'transactionTypes' => GetClassConstants('\Victual\Services\StockService', 'TRANSACTION_TYPE_')
		]);
	}

	/**
	 * Serves the resolved quantity unit conversions view (route GET /quantityunitconversionsresolved).
	 *
	 * Query parameter product (id) shows the conversions for that product;
	 * otherwise only product independent conversions are shown.
	 */
	public function QuantityUnitConversionsResolved(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNIT_CONVERSIONS_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		User::CheckPermission($request, User::PERMISSION_QUANTITY_UNITS_READ);
		$product = null;
		if (isset($request->getQueryParams()['product']))
		{
			$product = $this->DB->products($request->getQueryParams()['product']);
			$quantityUnitConversionsResolved = $this->DB->cache__quantity_unit_conversions_resolved()->where('product_id', $product->id);
		}
		else
		{
			$quantityUnitConversionsResolved = $this->DB->cache__quantity_unit_conversions_resolved()->where('product_id IS NULL');
		}

		return $this->RenderPage($response, 'quantityunitconversionsresolved', [
			'product' => $product,
			'quantityUnits' => $this->DB->quantity_units()->where('active = 1')->orderBy('name', 'COLLATE NOCASE'),
			'quantityUnitConversionsResolved' => $quantityUnitConversionsResolved
		]);
	}
}
