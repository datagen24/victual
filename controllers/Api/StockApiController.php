<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\EntityReadPolicy;
use Victual\Controllers\Users\User;
use Victual\Controllers\Users\UserfileOwnerPolicy;
use Victual\Helpers\Grocycode;
use Victual\Services\DatabaseService;
use Victual\Services\FieldPolicy;
use Victual\Services\WireBooleans;
use Victual\Services\Labels\LabelIdentityService;
use Victual\Services\LocalizationService;
use Victual\Services\OAuth\AccessTokenGrants;
use Victual\Services\StockService;
use Victual\Services\StockBookingIdempotencyService;
use Victual\Services\StockBookingIdempotencyException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpForbiddenException;

/**
 * Serves the /api/stock endpoints: current/volatile stock, stock entries,
 * bookings/transactions with undo, product details and price history, the
 * purchase/consume/transfer/inventory/open flows (also by barcode via
 * /api/stock/products/by-barcode/...), shopping list operations
 * (/api/stock/shoppinglist/...) and label printing.
 */
class StockApiController extends BaseApiController
{
	protected const NUMERIC_BODY_FIELDS = ['amount', 'price', 'new_amount', 'gross_amount', 'product_amount', 'product_id', 'recipe_id', 'location_id', 'location_id_from', 'location_id_to', 'qu_id', 'list_id', 'shopping_location_id', 'stock_label_type'];

	/** Permissions are checked by each base handler before this helper sees a key. */
	private function HandleBookingCall(Request $request, Response $response, array $args, string $operation, callable $book): Response
	{
		return $this->HandleApiCall($response, function () use ($request, $response, $args, $operation, $book)
		{
			if (!$request->hasHeader('Idempotency-Key'))
			{
				$args['transactionId'] = $book();
				return $this->TransactionResponse($response, $args);
			}

			try
			{
				$service = new StockBookingIdempotencyService(DatabaseService::GetInstance()->GetDbConnectionRaw());
				$userId = (int)VICTUAL_USER_ID;
				$key = $request->getHeaderLine('Idempotency-Key');
				$payload = ['operation' => $operation, 'product_id' => (int)$args['productId'],
					'body' => $this->GetParsedAndFilteredRequestBody($request)];
				// Keys nobody retries expire without ever being looked up again; a bounded
				// purge here keeps the table at the retention window (#980 review)
				DatabaseService::GetInstance()->InTransaction(fn () => $service->PurgeExpired());
				$result = DatabaseService::GetInstance()->InTransaction(function () use ($service, $userId, $operation, $key, $payload, $book)
				{
					$result = $service->Begin($userId, $operation, $key, $payload);
					if (!$result['replay'])
					{
						$result['transaction_id'] = $book();
						$service->Record($userId, $operation, $key, $result['transaction_id']);
					}
					return $result;
				});
			}
			catch (StockBookingIdempotencyException $error)
			{
				return $this->ApiResponse($response->withStatus($error->Status), ['error_message' => $error->getMessage(), 'code' => $error->ErrorCode]);
			}

			$args['transactionId'] = $result['transaction_id'];
			if ($result['replay'])
			{
				$args['replayUserId'] = $userId;
			}
			$resultResponse = $this->TransactionResponse($response, $args);
			return $resultResponse->getStatusCode() < 300
				? $resultResponse->withHeader('Idempotent-Replayed', $result['replay'] ? 'true' : 'false')
				: $resultResponse;
		});
	}

	/**
	 * Refuses a non-numeric body field before it reaches a service method's float/int
	 * parameter: passing it through unchecked would raise a TypeError there, and
	 * HandleApiCall() deliberately leaves \Error uncaught, which would be a 500.
	 *
	 * @throws \Exception When $requestBody[$field] is not numeric
	 */
	private function RequireNumericAmount(array $requestBody, string $field): void
	{
		if (!is_numeric($requestBody[$field]))
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be a number');
		}
	}

	/** Refuses invalid supplied shopping amounts and product ids before any mutation. */
	private function RequirePositiveNumericField(array $requestBody, string $field): void
	{
		$this->RequireNumericAmount($requestBody, $field);
		if (!is_finite((float)$requestBody[$field]) || (float)$requestBody[$field] <= 0)
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be finite and positive');
		}
	}

	/**
	 * Validates a body field is an integer (or integer-valued numeric string) before it
	 * reaches a service method's int parameter: passing unchecked values like large
	 * integer strings or floats would raise a TypeError there, and HandleApiCall()
	 * deliberately leaves \Error uncaught, which would be a 500.
	 *
	 * Refuses booleans, arrays and null first, because filter_var() reads true as 1.
	 * Then uses FILTER_VALIDATE_INT to reject floats with a fraction, scientific
	 * notation ("1e5"), leading zeros ("05"), and integers outside PHP_INT_MIN..PHP_INT_MAX.
	 * Strings with leading or trailing whitespace are refused separately, because
	 * filter_var() would trim them and accept "5\n". Accepts integers (123, -1), JSON
	 * numbers with no fractional part (2.0), and plain integer strings ("123", "-1",
	 * and "+5", which filter_var() reads as 5).
	 *
	 * @return int The validated integer from $requestBody[$field]
	 * @throws \Exception When $requestBody[$field] is not a valid integer value
	 */
	private function RequireIntegerId(array $requestBody, string $field): int
	{
		$value = $requestBody[$field];

		// Reject booleans, arrays, and null before filter_var
		if (is_bool($value) || is_array($value) || $value === null)
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be an integer');
		}

		// For strings, reject if trimming changes the value (detects leading/trailing whitespace)
		if (is_string($value) && trim($value) !== $value)
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be an integer');
		}

		// filter_var() validates and converts in one step; it rejects floats, scientific
		// notation, leading zeros and out-of-range values
		$validated = filter_var($value, FILTER_VALIDATE_INT);
		if ($validated === false)
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be an integer');
		}

		return $validated;
	}

	/**
	 * Validates a body field is the id of an existing, active row of $table - an id that
	 * parses fine but names nothing is exactly as unreadable as one that does not parse at
	 * all (issue #519), so both are refused rather than one silently falling through to a
	 * default. Mirrors StockService::LocationExists()'s own "id = :1 AND active = 1" check,
	 * which is private to that class and cannot be called from here.
	 *
	 * @return int The validated id from $requestBody[$field]
	 * @throws \Exception When $requestBody[$field] is not an integer, or names no active row
	 */
	private function RequireExistingId(array $requestBody, string $field, string $table, string $label): int
	{
		$id = $this->RequireIntegerId($requestBody, $field);

		if ($this->DB->$table()->where('id = :1', $id)->where('active = 1')->fetch() === null)
		{
			throw new \Exception(ucfirst($label) . ' does not exist');
		}

		return $id;
	}

	/**
	 * Validates a body field is a positive integer id (an id, unlike RequireIntegerId()'s
	 * other callers, is never zero or negative) - used for the shopping-list routes'
	 * list_id, where a caller-supplied 0 or a negative number is exactly as unreadable as
	 * "abc" or an array, but RequireIntegerId() alone would accept it (issue #582/#487).
	 *
	 * @return int The validated id from $requestBody[$field]
	 * @throws \Exception When $requestBody[$field] is not a positive integer
	 */
	private function RequirePositiveIntegerId(array $requestBody, string $field): int
	{
		$id = $this->RequireIntegerId($requestBody, $field);

		if ($id < 1)
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be a positive integer');
		}

		return $id;
	}

	/**
	 * Validates a body field is a string before it reaches a service method that compares
	 * it against string constants: a JSON true is loosely equal to any non-empty string in
	 * PHP, so passing it through could select a branch meant for one specific value and
	 * then write the raw value to the database (issue #786).
	 *
	 * @return string The validated string from $requestBody[$field]
	 * @throws \Exception When $requestBody[$field] is not a string
	 */
	private function RequireString(array $requestBody, string $field): string
	{
		if (!is_string($requestBody[$field]))
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be a string');
		}

		return $requestBody[$field];
	}

	/**
	 * Validates a body field is a valid ISO 8601 date (Y-m-d) before it reaches a service
	 * method: falling through to a default on an unreadable value would silently overwrite
	 * whatever the column already stored (issue #519) instead of refusing the request.
	 *
	 * @return string The validated Y-m-d date string from $requestBody[$field]
	 * @throws \Exception When $requestBody[$field] is not a valid ISO date
	 */
	private function RequireIsoDate(array $requestBody, string $field): string
	{
		if (!is_string($requestBody[$field]) || !IsIsoDate($requestBody[$field]))
		{
			throw new \Exception('The ' . str_replace('_', ' ', $field) . ' must be a valid date (YYYY-MM-DD)');
		}

		return $requestBody[$field];
	}

	/**
	 * POST /api/stock/shoppinglist/add-missing-products - adds all products below their
	 * minimum stock amount to the shopping list given by the numeric body field list_id
	 * (default 1). Requires the SHOPPING_LIST_ITEMS_CREATE permission, and STOCK_ENTRIES_READ: the items
	 * it adds are exactly which products are below their minimum, a stock fact a caller
	 * without STOCK_ENTRIES_READ may not learn (issue #933, ADR-0050). 403 otherwise.
	 * Returns 204 on success or a 400 error response.
	 */
	public function AddMissingProductsToShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// requestBody.required is false for this route (victual.openapi.json): an
			// absent body defaults to [], applying list_id's own documented default
			// rather than a 400 - issue #498/#487 H9. Without this, array_key_exists()
			// below raised a TypeError on the null GetParsedAndFilteredRequestBody()
			// returns for an empty body, escaping HandleApiCall() uncaught as a 500.
			$requestBody = $this->GetParsedAndFilteredRequestBody($request) ?? [];

			$listId = 1;

			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			DatabaseService::GetInstance()->InTransaction(fn () => StockService::GetInstance()->AddMissingProductsToShoppingList(
				$listId, fn () => User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_UPDATE)
			));
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/stock/shoppinglist/add-overdue-products - adds all overdue products to
	 * the shopping list given by the numeric body field list_id (default 1).
	 * Requires the SHOPPING_LIST_ITEMS_CREATE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function AddOverdueProductsToShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// See AddMissingProductsToShoppingList() above: requestBody.required is false
			// for this route too, so an absent body defaults to [] rather than 500ing on
			// the null array_key_exists() below cannot accept (issue #498/#487 H9).
			$requestBody = $this->GetParsedAndFilteredRequestBody($request) ?? [];

			$listId = 1;
			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			DatabaseService::GetInstance()->InTransaction(fn () => StockService::GetInstance()->AddOverdueProductsToShoppingList($listId));
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/stock/shoppinglist/add-expired-products - adds all expired products to
	 * the shopping list given by the numeric body field list_id (default 1).
	 * Requires the SHOPPING_LIST_ITEMS_CREATE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function AddExpiredProductsToShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// See AddMissingProductsToShoppingList() above: requestBody.required is false
			// for this route too, so an absent body defaults to [] rather than 500ing on
			// the null array_key_exists() below cannot accept (issue #498/#487 H9).
			$requestBody = $this->GetParsedAndFilteredRequestBody($request) ?? [];

			$listId = 1;
			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			DatabaseService::GetInstance()->InTransaction(fn () => StockService::GetInstance()->AddExpiredProductsToShoppingList($listId));
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/stock/products/{productId}/add - adds the given amount of a product to
	 * stock (a purchase). Requires the STOCK_PURCHASE and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: amount (required), best_before_date (ISO date), purchased_date
	 * (ISO date, default today), price, location_id, shopping_location_id,
	 * transaction_type (default "purchase"), stock_label_type (default 0) and note.
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function AddProduct(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_PURCHASE);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		$this->CheckStockLabelRequest($request, $requestBody);
		return $this->HandleBookingCall($request, $response, $args, 'purchase', function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'amount');

			// Absent, null and "" all keep the derived default (AddProduct() resolves the
			// product's own default due date); a present value that cannot be read as an
			// ISO date - including an array, which used to reach IsIsoDate() as a 500
			// rather than a 400 - is refused instead of silently falling back to that
			// default (issues #544/#487). "" is treated the same as absent/null rather
			// than refused: is_string("") is true but IsIsoDate("") is false, and neither
			// the purchase form nor any other caller has a reason to distinguish "no due
			// date entered" from "no due date field sent" here.
			$bestBeforeDate = null;
			if (array_key_exists('best_before_date', $requestBody) && $requestBody['best_before_date'] !== null && $requestBody['best_before_date'] !== '')
			{
				$bestBeforeDate = $this->RequireIsoDate($requestBody, 'best_before_date');
			}

			// Same contract as best_before_date above, but the default is today rather
			// than null (issues #544/#487).
			$purchasedDate = date('Y-m-d');
			if (array_key_exists('purchased_date', $requestBody) && $requestBody['purchased_date'] !== null && $requestBody['purchased_date'] !== '')
			{
				$purchasedDate = $this->RequireIsoDate($requestBody, 'purchased_date');
			}

			// "" is left alone rather than refused: public/viewjs/purchase.js sends
			// jsonData.price = 0 when price tracking is on with nothing entered, but
			// public/viewjs/inventory.js's own price field (shared markup) still defaults
			// to "" wherever a price isn't computed, so treating "" as malformed here
			// would refuse an unremarkable request from the shipped UI. A value that is
			// present, non-null, non-"" and still not numeric is refused (issue #544/#487).
			$price = null;
			if (array_key_exists('price', $requestBody) && $requestBody['price'] !== null && $requestBody['price'] !== '')
			{
				$this->RequireNumericAmount($requestBody, 'price');
				$price = $requestBody['price'];
			}

			// Existence, not merely format, matching RequireExistingId()'s use on
			// EditStockEntry() (issue #544/#487): a malformed or dangling location_id used
			// to fall straight through to is_numeric()'s false branch and silently keep
			// the product's default location instead of refusing the request. null or ""
			// both mean "use the product's default location" - unlike EditStockEntry(),
			// this route's own LocationPicker is not always required
			// (views/purchase.blade.php's isRequired=false) and sends "" for its blank
			// option (public/viewjs/purchase.js:95), so refusing "" here would break an
			// unremarkable request from the shipped UI, exactly the regression #544's own
			// shopping_location_id handling already guards against (round 2 finding).
			$locationId = null;
			if (array_key_exists('location_id', $requestBody) && $requestBody['location_id'] !== null && $requestBody['location_id'] !== '')
			{
				$locationId = $this->RequireExistingId($requestBody, 'location_id', 'locations', 'location');
			}

			// null or "" means "no store" - matching EditStockEntry()'s own shopping_location_id
			// handling and the ShoppingLocationPicker widget, which sends "" for its blank
			// option (public/viewjs/components/shoppinglocationpicker.js). Anything else
			// present must name an existing, active shopping location or the request is
			// refused with 400 and nothing is booked - the dangling stock/stock_log
			// reference issue #535 reports, and the same malformed-value default issue #544
			// reports for the other fields in this method.
			$shoppingLocationId = null;
			if (array_key_exists('shopping_location_id', $requestBody))
			{
				if ($requestBody['shopping_location_id'] === null || $requestBody['shopping_location_id'] === '')
				{
					$shoppingLocationId = null;
				}
				else
				{
					$shoppingLocationId = $this->RequireExistingId($requestBody, 'shopping_location_id', 'shopping_locations', 'shopping location');
				}
			}

			$transactionType = StockService::TRANSACTION_TYPE_PURCHASE;
			if (array_key_exists('transaction_type', $requestBody) && !empty($requestBody['transaction_type']))
			{
				$transactionType = $this->RequireString($requestBody, 'transaction_type');
			}

			$stockLabelType = 0;
			if (array_key_exists('stock_label_type', $requestBody) && is_numeric($requestBody['stock_label_type']))
			{
				$stockLabelType = $requestBody['stock_label_type'];
			}

			$note = null;
			if (array_key_exists('note', $requestBody))
			{
				$note = $requestBody['note'];
			}

			$transactionId = StockService::GetInstance()->AddProduct($args['productId'], $requestBody['amount'], $bestBeforeDate, $transactionType, $purchasedDate, $price, $locationId, $shoppingLocationId, $unusedTransactionId, $stockLabelType, $note);

			return $transactionId;
		});
	}

	/**
	 * POST /api/stock/products/by-barcode/{barcode}/add - resolves the barcode to a
	 * product id and delegates to AddProduct (same body fields/responses);
	 * Requires the delegate's permission and STOCK_ENTRIES_READ, checked before the barcode is
	 * resolved (403 otherwise); a 400 error response when the barcode is unknown.
	 */
	public function AddProductByBarcode(Request $request, Response $response, array $args)
	{
		// Both checked before the barcode is resolved (issue #785): an unknown barcode answers
		// 400, so resolving it first told any caller which barcodes exist. The delegate checks
		// both again.
		User::CheckPermission($request, User::PERMISSION_STOCK_PURCHASE);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$args['productId'] = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);
			return $this->AddProduct($request, $response, $args);
		});
	}

	/**
	 * POST /api/stock/shoppinglist/add-product - adds a product to a shopping list.
	 * Body fields: product_id (required, numeric), product_amount (default 1),
	 * qu_id (quantity unit id, default -1), note and list_id (default 1).
	 * Requires the SHOPPING_LIST_ITEMS_CREATE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response (e.g. missing product id).
	 */
	public function AddProductToShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// requestBody.required is true for this route (victual.openapi.json):
			// product_id has no sensible default, so an absent body is refused with 400
			// here rather than reaching array_key_exists() below as null and 500ing
			// (issue #498/#487 H9).
			$requestBody = $this->RequireRequestBody($this->GetParsedAndFilteredRequestBody($request));

			$listId = 1;
			$amount = 1;
			$quId = -1;
			$productId = null;
			$note = null;

			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			if (array_key_exists('product_amount', $requestBody))
			{
				$this->RequirePositiveNumericField($requestBody, 'product_amount');
				$amount = $requestBody['product_amount'];
			}

			if (array_key_exists('product_id', $requestBody))
			{
				$this->RequirePositiveNumericField($requestBody, 'product_id');
				$productId = $requestBody['product_id'];
			}

			if (array_key_exists('note', $requestBody) && !empty($requestBody['note']))
			{
				$note = $requestBody['note'];
			}

			if (array_key_exists('qu_id', $requestBody) && !empty($requestBody['qu_id']))
			{
				$quId = $requestBody['qu_id'];
			}

			if ($productId == null)
			{
				throw new \Exception('No product id was supplied');
			}

			StockService::GetInstance()->AddProductToShoppingList(
				$productId, $amount, $quId, $note, $listId, fn () => User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_UPDATE)
			);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/stock/shoppinglist/clear - removes all items (or only the done ones,
	 * when the boolean body field done_only is true) from the shopping list given by
	 * the numeric body field list_id (default 1).
	 * Requires the SHOPPING_LIST_ITEMS_DELETE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function ClearShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_DELETE);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// requestBody.required is false for this route (victual.openapi.json): an
			// absent body defaults to [], applying list_id's and done_only's own
			// documented defaults rather than a 500 (issue #498/#487 H9).
			$requestBody = $this->GetParsedAndFilteredRequestBody($request) ?? [];

			$listId = 1;
			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			// WireBooleans::RequireBoolean() rather than filter_var(...FILTER_VALIDATE_BOOLEAN):
			// the UI always sends a real boolean (public/viewjs/shoppinglist.js), and
			// done_only:false means "clear the whole list" - filter_var() reads null,
			// "garbage" or "no" as false too, so a malformed value here was not merely
			// misread, it was destructive (issue #498/#487 H9 round 2).
			$doneOnly = false;
			if (array_key_exists('done_only', $requestBody))
			{
				$doneOnly = WireBooleans::RequireBoolean($requestBody['done_only'], 'done_only');
			}

			StockService::GetInstance()->ClearShoppingList($listId, $doneOnly);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/stock/products/{productId}/consume - consumes the given amount of a
	 * product from stock. Requires the STOCK_CONSUME and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: amount (required), spoiled, stock_entry_id (consume a specific
	 * entry), location_id, recipe_id, exact_amount and allow_subproduct_substitution;
	 * transaction_type defaults to "consume".
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function ConsumeProduct(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_CONSUME);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleBookingCall($request, $response, $args, 'consume', function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'amount');

			// WireBooleans::RequireBoolean() (#530) rather than the raw value: spoiled is a
			// StockService::ConsumeProduct() parameter typed `bool`, so a raw null (a JSON
			// "spoiled": null) reached it as a TypeError and 500ed, and the word string
			// "false" reached it as a truthy PHP value and booked a *spoiled* consumption
			// while answering success (issue #498/#487 H9). RequireBoolean() refuses both
			// with 400 instead - see its own docblock for why the word strings are not
			// accepted as a third spelling of true/false.
			$spoiled = false;
			if (array_key_exists('spoiled', $requestBody))
			{
				$spoiled = WireBooleans::RequireBoolean($requestBody['spoiled'], 'spoiled');
			}

			$transactionType = StockService::TRANSACTION_TYPE_CONSUME;
			if (array_key_exists('transaction_type', $requestBody) && !empty($requestBody['transaction_type']))
			{
				$transactionType = $this->RequireString($requestBody, 'transaction_type');
			}

			$specificStockEntryId = 'default';
			if (array_key_exists('stock_entry_id', $requestBody) && !empty($requestBody['stock_entry_id']))
			{
				$specificStockEntryId = $requestBody['stock_entry_id'];
			}

			// Issue #699: a location_id that names no usable location is refused, as the add and
			// edit routes do (issues #519/#544), instead of being dropped. Dropped, it turned
			// "take from organizer B" into "take from any location", so a typo or a 0 consumed
			// from whichever organizer the product default or due date picked. null and ""
			// stay "not sent": the consume form's empty option posts "".
			$locationId = null;
			if (array_key_exists('location_id', $requestBody) && $requestBody['location_id'] !== null && $requestBody['location_id'] !== '')
			{
				$locationId = $this->RequireExistingId($requestBody, 'location_id', 'locations', 'location');
			}

			$recipeId = null;
			if (array_key_exists('recipe_id', $requestBody))
			{
				$this->RequireNumericAmount($requestBody, 'recipe_id');
				if (!is_finite((float)$requestBody['recipe_id']))
				{
					throw new \Exception('The recipe id must be finite');
				}
				$recipeId = $requestBody['recipe_id'];

				// Issue #987: an id that names no recipe was stored as sent, so zero, a negative
				// number or a deleted recipe's id became stock_log.recipe_id, which has no
				// foreign key. The raw value is looked up rather than a cast of it, so
				// PostgreSQL's integer parser decides what is readable, exactly as it does for
				// the stock_log insert. The accepted spellings stay unchanged, and an
				// unreadable one still fails here, before anything is booked.
				if ($this->DB->recipes()->where('id = :1', $recipeId)->fetch() === null)
				{
					throw new \Exception('Recipe does not exist');
				}
			}

			$consumeExact = false;
			if (array_key_exists('exact_amount', $requestBody))
			{
				$consumeExact = $requestBody['exact_amount'];
			}

			// Same defect and same fix as "spoiled" above: the UI always sends a real
			// boolean (public/viewjs/consume.js, stockoverview.js), so WireBooleans::RequireBoolean()
			// costs it nothing and stops a string "false" from being read as truthy and
			// silently allowing substitution the caller meant to refuse (issue #498/#487 H9
			// round 2).
			$allowSubproductSubstitution = false;
			if (array_key_exists('allow_subproduct_substitution', $requestBody))
			{
				$allowSubproductSubstitution = WireBooleans::RequireBoolean($requestBody['allow_subproduct_substitution'], 'allow_subproduct_substitution');
			}

			$transactionId = null;
			$transactionId = StockService::GetInstance()->ConsumeProduct($args['productId'], $requestBody['amount'], $spoiled, $transactionType, $specificStockEntryId, $recipeId, $locationId, $transactionId, $allowSubproductSubstitution, $consumeExact);
			return $transactionId;
		});
	}

	/**
	 * POST /api/stock/products/by-barcode/{barcode}/consume - resolves the barcode to a
	 * product id and delegates to ConsumeProduct; when the barcode is a Grocycode
	 * carrying a stock entry id, that id is injected as the stock_entry_id body field.
	 * Requires the delegate's permission and STOCK_ENTRIES_READ, checked before the barcode is
	 * resolved (403 otherwise); a 400 error response when the barcode is unknown.
	 */
	public function ConsumeProductByBarcode(Request $request, Response $response, array $args)
	{
		// Both checked before the barcode is resolved (issue #785): an unknown barcode answers
		// 400, so resolving it first told any caller which barcodes exist. The delegate checks
		// both again.
		User::CheckPermission($request, User::PERMISSION_STOCK_CONSUME);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$args['productId'] = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);

			if (Grocycode::Validate($args['barcode']))
			{
				$gc = new Grocycode($args['barcode']);
				if ($gc->GetExtraData())
				{
					$requestBody = $request->getParsedBody();
					$requestBody['stock_entry_id'] = $gc->GetExtraData()[0];
					$request = $request->withParsedBody($requestBody);
				}
			}

			return $this->ConsumeProduct($request, $response, $args);
		});
	}

	/**
	 * GET /api/stock - returns all products currently in stock with their amounts (200).
	 */
	public function CurrentStock(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		// GetCurrentStock() reads stock_current via raw SQL (PDO::FETCH_OBJ), not a LessQL
		// Result, so it never passes through FilteredApiResponse's redaction - it is hand
		// built and redacted here, by the same 'stock_current' entity name permission_fields
		// carries the price-visibility row under.
		$currentStock = FieldPolicy::GetInstance()->RedactRows('stock_current', StockService::GetInstance()->GetCurrentStock());
		$currentStock = WireBooleans::CoerceRows('stock_current', $currentStock);
		return $this->ApiResponse($response, $currentStock);
	}

	/**
	 * GET /api/stock/volatile - returns { "due_products": [], "overdue_products": [],
	 * "expired_products": [], "missing_products": [] }; the numeric query parameter
	 * due_soon_days (default 5) controls the "due soon" horizon.
	 */
	public function CurrentVolatileStock(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		$nextXDays = 5;

		if (isset($request->getQueryParams()['due_soon_days']) && !empty($request->getQueryParams()['due_soon_days']) && is_numeric($request->getQueryParams()['due_soon_days']))
		{
			$nextXDays = $request->getQueryParams()['due_soon_days'];
		}

		// GetDueProducts()/GetExpiredProducts() are GetCurrentStock() with an extra WHERE -
		// the same stock_current rows CurrentStock() (GET /api/stock) redacts, carrying the
		// same 'value' field. GetMissingProducts() reads stock_missing_products, which has
		// no price-bearing column, so it is returned as-is.
		$fieldPolicy = FieldPolicy::GetInstance();
		$dueProducts = WireBooleans::CoerceRows('stock_current', $fieldPolicy->RedactRows('stock_current', StockService::GetInstance()->GetDueProducts($nextXDays, true)));
		$overdueProducts = WireBooleans::CoerceRows('stock_current', $fieldPolicy->RedactRows('stock_current', StockService::GetInstance()->GetDueProducts(-1)));
		$expiredProducts = WireBooleans::CoerceRows('stock_current', $fieldPolicy->RedactRows('stock_current', StockService::GetInstance()->GetExpiredProducts()));
		$missingProducts = StockService::GetInstance()->GetMissingProducts();
		return $this->ApiResponse($response, [
			'due_products' => $dueProducts,
			'overdue_products' => $overdueProducts,
			'expired_products' => $expiredProducts,
			'missing_products' => $missingProducts
		]);
	}

	/**
	 * PUT /api/stock/entry/{entryId} - edits a single stock entry.
	 * An OAuth token can set only best_before_date and must echo the current amount.
	 * Requires the STOCK_ENTRIES_UPDATE and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: amount (required; a negative amount is refused). best_before_date,
	 * price, location_id, shopping_location_id, open, purchased_date and note are all
	 * optional - a key absent from the body keeps the entry's current value, resolved by
	 * StockService::EditStockEntry() itself under its own lock (issue #524's partial-update
	 * contract; resolving it here instead, against an unlocked read, lost a concurrent
	 * booking's change to the same entry - found in review of #519/#524).
	 * A key that IS present must be readable as its documented type (a valid date, a
	 * number, an id naming an existing active location/shopping location, a boolean in one
	 * of the forms WireBooleans::RequireBoolean() accepts, a string) or the request is
	 * refused with 400 and nothing about the entry changes (audit findings M19/M24, issues
	 * #519/#524). price, shopping_location_id and note additionally accept an explicit null
	 * to clear the field - the one supported way to remove a price, detach a store or blank
	 * a note, since PATCH semantics mean omitting the key keeps it instead - and price and
	 * shopping_location_id also accept "" for the same reason as null (matching, for
	 * shopping_location_id, the form's own "no store" option); note does not, since "" is a
	 * real note rather than the absence of one. best_before_date, location_id,
	 * purchased_date and open are not nullable: every stock entry has a due date, a
	 * location and a purchased date, and open is a NOT NULL column.
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function EditStockEntry(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_UPDATE);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'amount');

			$authorizeAmountChange = null;
			if (AccessTokenGrants::GetInstance()->GetActing() !== null)
			{
				// ADR-0055 decision 5. The amount that set_due_date echoes can already be stale.
				$authorizeAmountChange = static fn () => throw new HttpForbiddenException($request, 'An access token can only change the due date of a stock entry');
				if (!array_key_exists('best_before_date', $requestBody) || array_diff(array_keys($requestBody), ['amount', 'best_before_date']) !== [])
				{
					$authorizeAmountChange();
				}
			}

			$bestBeforeDate = StockService::KeepStoredValue();
			if (array_key_exists('best_before_date', $requestBody))
			{
				$bestBeforeDate = $this->RequireIsoDate($requestBody, 'best_before_date');
			}

			// null or "" clears the price - the only way to remove one, since omitting the
			// key keeps it (#487 correction 6; BaseApiController::GetParsedAndFilteredRequestBody()
			// records the same null idiom for the generic entity routes, and "" is what
			// master itself already treated as a clear here).
			$price = StockService::KeepStoredValue();
			if (array_key_exists('price', $requestBody))
			{
				if ($requestBody['price'] === null || $requestBody['price'] === '')
				{
					$price = null;
				}
				elseif (!is_numeric($requestBody['price']))
				{
					throw new \Exception('The price must be a number');
				}
				else
				{
					$price = $requestBody['price'];
				}
			}

			$locationId = StockService::KeepStoredValue();
			if (array_key_exists('location_id', $requestBody))
			{
				$locationId = $this->RequireExistingId($requestBody, 'location_id', 'locations', 'location');
			}

			// null or "" clears the store: "" is what the form's own "no store" combobox
			// option sends (public/viewjs/stockentryform.js), and it means the same thing
			// null does everywhere else in this method.
			$shoppingLocationId = StockService::KeepStoredValue();
			if (array_key_exists('shopping_location_id', $requestBody))
			{
				if ($requestBody['shopping_location_id'] === null || $requestBody['shopping_location_id'] === '')
				{
					$shoppingLocationId = null;
				}
				else
				{
					$shoppingLocationId = $this->RequireExistingId($requestBody, 'shopping_location_id', 'shopping_locations', 'shopping location');
				}
			}

			$open = StockService::KeepStoredValue();
			if (array_key_exists('open', $requestBody))
			{
				$open = WireBooleans::RequireBoolean($requestBody['open'], 'open flag');
			}

			$purchasedDate = StockService::KeepStoredValue();
			if (array_key_exists('purchased_date', $requestBody))
			{
				$purchasedDate = $this->RequireIsoDate($requestBody, 'purchased_date');
			}

			// null clears the note; "" is left alone rather than mapped to null, matching
			// how every other text column in this tree is handled (#487 correction 6) -
			// nothing here or downstream distinguishes an empty note from no note.
			$note = StockService::KeepStoredValue();
			if (array_key_exists('note', $requestBody))
			{
				if ($requestBody['note'] === null)
				{
					$note = null;
				}
				elseif (!is_string($requestBody['note']))
				{
					throw new \Exception('The note must be a string');
				}
				else
				{
					$note = $requestBody['note'];
				}
			}

			$transactionId = StockService::GetInstance()->EditStockEntry($args['entryId'], $requestBody['amount'], $bestBeforeDate, $locationId, $shoppingLocationId, $price, $open, $purchasedDate, $note, $authorizeAmountChange);
			$args['transactionId'] = $transactionId;
			return $this->TransactionResponse($response, $args);
		});
	}

	/**
	 * POST /api/stock/entry/{entryId}/measure - records a new measurement of an
	 * already-open, single-unit stock entry (ADR-0022, docs/plans/landed/28-open-container-measurement.md).
	 * Requires the STOCK_ENTRIES_UPDATE and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: amount and qu_id (both required, the reading and the unit it was taken
	 * in), gross (bool, default false) and tare (required, same unit, when gross is true -
	 * the contract names the reading gross explicitly so a client cannot subtract tare
	 * twice; ADR-0022 decision 4).
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response
	 * (entry not found, not a coherent single opened container, or the unit does not convert
	 * to the product's stock unit).
	 */
	public function MeasureStockEntry(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_UPDATE);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			if (!array_key_exists('qu_id', $requestBody))
			{
				throw new \Exception('A qu_id is required');
			}

			// WireBooleans::RequireBoolean() rather than boolval(): boolval("false") is
			// true, so a client sending the word string "false" had its reading treated as
			// gross and its tare subtracted regardless - the exact mismeasurement ADR-0022
			// names "gross" explicitly to rule out (issue #583/#487).
			$measurement = [
				'amount' => $requestBody['amount'],
				'qu_id' => $requestBody['qu_id'],
				'is_gross' => array_key_exists('gross', $requestBody) ? WireBooleans::RequireBoolean($requestBody['gross'], 'gross') : false,
				'tare' => array_key_exists('tare', $requestBody) ? $requestBody['tare'] : null,
			];

			$transactionId = StockService::GetInstance()->MeasureStockEntry($args['entryId'], $measurement);
			$args['transactionId'] = $transactionId;
			return $this->TransactionResponse($response, $args);
		});
	}

	/**
	 * GET /api/stock/barcodes/external-lookup/{barcode} - looks up the barcode via the
	 * configured external barcode lookup plugin; with query parameter add=true the
	 * found product is also created (with its barcode and, when the plugin's purchase
	 * and stock units differ, its purchase to stock conversion).
	 * Requires the PRODUCTS_READ permission, and additionally PRODUCTS_CREATE when add=true
	 * (403 otherwise; plan 42). A picture the plugin names is stored only when no file
	 * of that name exists; otherwise the product is created without one.
	 * Returns the lookup result (200) or a 400 error response.
	 */
	public function ExternalBarcodeLookup(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$addFoundProduct = false;
			if (isset($request->getQueryParams()['add']) && ($request->getQueryParams()['add'] === 'true' || $request->getQueryParams()['add'] === 1))
			{
				$addFoundProduct = true;
			}

			if ($addFoundProduct)
			{
				User::CheckPermission($request, User::PERMISSION_PRODUCTS_CREATE);
			}

			return $this->ApiResponse($response, StockService::GetInstance()->ExternalBarcodeLookup($args['barcode'], $addFoundProduct));
		});
	}

	/**
	 * POST /api/stock/products/{productId}/inventory - sets the stock amount of a
	 * product to a new absolute value (inventory correction booking).
	 * Requires the STOCK_INVENTORY and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: new_amount (required), best_before_date (ISO date), purchased_date
	 * (ISO date), location_id, price, shopping_location_id, stock_label_type (default 0)
	 * and note.
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function InventoryProduct(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_INVENTORY);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		$this->CheckStockLabelRequest($request, $requestBody);
		return $this->HandleBookingCall($request, $response, $args, 'inventory', function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('new_amount', $requestBody))
			{
				throw new \Exception('An new amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'new_amount');

			// See AddProduct() above for the reasoning behind each of these blocks
			// (issues #535/#544/#487): absent, null and "" all keep this method's own
			// default (resolved by StockService::InventoryProduct() itself for an upward
			// correction); a present value that cannot be read as its documented type is
			// refused with 400 instead of silently keeping that default.
			$bestBeforeDate = null;
			if (array_key_exists('best_before_date', $requestBody) && $requestBody['best_before_date'] !== null && $requestBody['best_before_date'] !== '')
			{
				$bestBeforeDate = $this->RequireIsoDate($requestBody, 'best_before_date');
			}

			$purchasedDate = null;
			if (array_key_exists('purchased_date', $requestBody) && $requestBody['purchased_date'] !== null && $requestBody['purchased_date'] !== '')
			{
				$purchasedDate = $this->RequireIsoDate($requestBody, 'purchased_date');
			}

			// null or "" both mean "use the product's default location" - see AddProduct()
			// above: inventory.js:477 drops the picker's `required` attribute for a
			// downward correction, and inventory.js:50 sends its value ("") unchanged.
			$locationId = null;
			if (array_key_exists('location_id', $requestBody) && $requestBody['location_id'] !== null && $requestBody['location_id'] !== '')
			{
				$locationId = $this->RequireExistingId($requestBody, 'location_id', 'locations', 'location');
			}

			// public/viewjs/inventory.js sends price:"" whenever it has not computed one
			// (no price entered) - see AddProduct() above.
			$price = null;
			if (array_key_exists('price', $requestBody) && $requestBody['price'] !== null && $requestBody['price'] !== '')
			{
				$this->RequireNumericAmount($requestBody, 'price');
				$price = $requestBody['price'];
			}

			// null or "" means "no store", matching AddProduct()/EditStockEntry() (issue
			// #535/#487): a supplied value that names no active shopping location is
			// refused rather than persisted as a dangling stock/stock_log reference.
			$shoppingLocationId = null;
			if (array_key_exists('shopping_location_id', $requestBody))
			{
				if ($requestBody['shopping_location_id'] === null || $requestBody['shopping_location_id'] === '')
				{
					$shoppingLocationId = null;
				}
				else
				{
					$shoppingLocationId = $this->RequireExistingId($requestBody, 'shopping_location_id', 'shopping_locations', 'shopping location');
				}
			}

			$stockLabelType = 0;
			if (array_key_exists('stock_label_type', $requestBody) && is_numeric($requestBody['stock_label_type']))
			{
				$stockLabelType = $requestBody['stock_label_type'];
			}

			$note = null;
			if (array_key_exists('note', $requestBody))
			{
				$note = $requestBody['note'];
			}

			$transactionId = StockService::GetInstance()->InventoryProduct($args['productId'], $requestBody['new_amount'], $bestBeforeDate, $locationId, $price, $shoppingLocationId, $purchasedDate, $stockLabelType, $note);
			return $transactionId;
		});
	}

	/**
	 * POST /api/stock/products/by-barcode/{barcode}/inventory - resolves the barcode to
	 * a product id and delegates to InventoryProduct (same body fields/responses);
	 * Requires the delegate's permission and STOCK_ENTRIES_READ, checked before the barcode is
	 * resolved (403 otherwise); a 400 error response when the barcode is unknown.
	 */
	public function InventoryProductByBarcode(Request $request, Response $response, array $args)
	{
		// Both checked before the barcode is resolved (issue #785): an unknown barcode answers
		// 400, so resolving it first told any caller which barcodes exist. The delegate checks
		// both again.
		User::CheckPermission($request, User::PERMISSION_STOCK_INVENTORY);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$args['productId'] = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);
			return $this->InventoryProduct($request, $response, $args);
		});
	}

	/**
	 * POST /api/stock/products/{productId}/open - marks the given amount of a product
	 * as opened. Requires the STOCK_OPEN and STOCK_ENTRIES_READ permissions (403 otherwise).
	 * Body fields: amount (required), stock_entry_id (open a specific entry) and
	 * allow_subproduct_substitution. Optionally, a measurement object records the
	 * container's contents as it is opened (ADR-0022, docs/plans/landed/28-open-container-measurement.md):
	 * measurement.amount and measurement.qu_id (both required within it), measurement.gross
	 * (bool, default false) and measurement.tare (required, same unit, when gross is true).
	 * A measurement requires stock_entry_id (a specific entry) and amount = 1.
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function OpenProduct(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_OPEN);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleBookingCall($request, $response, $args, 'open', function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'amount');

			$specificStockEntryId = 'default';
			if (array_key_exists('stock_entry_id', $requestBody) && !empty($requestBody['stock_entry_id']))
			{
				$specificStockEntryId = $requestBody['stock_entry_id'];
			}

			// Same defect and same fix as ConsumeProduct() above (issue #498/#487 H9 round 2).
			$allowSubproductSubstitution = false;
			if (array_key_exists('allow_subproduct_substitution', $requestBody))
			{
				$allowSubproductSubstitution = WireBooleans::RequireBoolean($requestBody['allow_subproduct_substitution'], 'allow_subproduct_substitution');
			}

			$measurement = null;
			if (array_key_exists('measurement', $requestBody) && is_array($requestBody['measurement']))
			{
				// array_key_exists() rather than the "?? false" this replaced: "??" treats
				// an explicit null the same as an absent key, which would have let a null
				// gross through to boolval() as false rather than refusing it. See
				// MeasureStockEntry() above for why boolval() itself is wrong here (issue
				// #583/#487).
				$isGross = false;
				if (array_key_exists('gross', $requestBody['measurement']))
				{
					$isGross = WireBooleans::RequireBoolean($requestBody['measurement']['gross'], 'measurement.gross');
				}

				$measurement = [
					'amount' => $requestBody['measurement']['amount'] ?? null,
					'qu_id' => $requestBody['measurement']['qu_id'] ?? null,
					'is_gross' => $isGross,
					'tare' => $requestBody['measurement']['tare'] ?? null,
				];
			}

			$transactionId = null;
			$transactionId = StockService::GetInstance()->OpenProduct($args['productId'], $requestBody['amount'], $specificStockEntryId, $transactionId, $allowSubproductSubstitution, $measurement);
			return $transactionId;
		});
	}

	/**
	 * POST /api/stock/products/by-barcode/{barcode}/open - resolves the barcode to a
	 * product id and delegates to OpenProduct; when the barcode is a Grocycode carrying
	 * a stock entry id, that id is injected as the stock_entry_id body field.
	 * Requires the delegate's permission and STOCK_ENTRIES_READ, checked before the barcode is
	 * resolved (403 otherwise); a 400 error response when the barcode is unknown.
	 */
	public function OpenProductByBarcode(Request $request, Response $response, array $args)
	{
		// Both checked before the barcode is resolved (issue #785): an unknown barcode answers
		// 400, so resolving it first told any caller which barcodes exist. The delegate checks
		// both again.
		User::CheckPermission($request, User::PERMISSION_STOCK_OPEN);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$args['productId'] = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);

			if (Grocycode::Validate($args['barcode']))
			{
				$gc = new Grocycode($args['barcode']);
				if ($gc->GetExtraData())
				{
					$requestBody = $request->getParsedBody();
					$requestBody['stock_entry_id'] = $gc->GetExtraData()[0];
					$request = $request->withParsedBody($requestBody);
				}
			}

			return $this->OpenProduct($request, $response, $args);
		});
	}

	/** The details response embeds the product, its stock, barcodes, units, locations and substitutions. */
	private static function CheckProductDetailsRead(Request $request): void
	{
		foreach (EntityReadPolicy::PRODUCT_DETAILS_READS as $permission)
		{
			User::CheckPermission($request, $permission);
		}
	}

	/**
	 * GET /api/stock/products/{productId} - returns aggregated stock details for a
	 * product (product master data, current stock amount/value, best before/next due
	 * date, average price/shelf life etc.). Returns 200 or a 400 error response.
	 */
	public function ProductDetails(Request $request, Response $response, array $args)
	{
		self::CheckProductDetailsRead($request);
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$details = FieldPolicy::GetInstance()->RedactRow('product_details', StockService::GetInstance()->GetProductDetails($args['productId']));
			$details = WireBooleans::Coerce('product_details', $details);
			$details['product_barcodes'] = FieldPolicy::GetInstance()->RedactRows('product_barcodes', $details['product_barcodes']);
			return $this->ApiResponse($response, $details);
		});
	}

	/**
	 * GET /api/stock/products/by-barcode/{barcode} - resolves the barcode to a
	 * product id and delegates to ProductDetails; 400 error response when the
	 * barcode is unknown.
	 */
	public function ProductDetailsByBarcode(Request $request, Response $response, array $args)
	{
		self::CheckProductDetailsRead($request);
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$productId = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);
			$details = FieldPolicy::GetInstance()->RedactRow('product_details', StockService::GetInstance()->GetProductDetails($productId));
			$details = WireBooleans::Coerce('product_details', $details);
			$details['product_barcodes'] = FieldPolicy::GetInstance()->RedactRows('product_barcodes', $details['product_barcodes']);
			return $this->ApiResponse($response, $details);
		});
	}

	/**
	 * GET /api/stock/products/{productId}/price-history - returns the price history
	 * of a product (one row per stock_log entry that carries a price), oldest first.
	 * Returns 200 or a 400 error response.
	 */
	public function ProductPriceHistory(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_JOURNAL_READ);
		User::CheckPermission($request, User::PERMISSION_STORES_READ);
		// The whole response is prices - "date"/"price"/"shopping_location" per stock_log
		// entry - so this is refusal (403), not per-field redaction of a body that would
		// otherwise be an empty array. See docs/plans/19-rbac.md piece 2's "the whole
		// endpoint is the field", and the products_price_history row in permission_fields.
		User::CheckPermission($request, User::PERMISSION_STOCK_PRICES_VIEW);
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			return $this->ApiResponse($response, StockService::GetInstance()->GetProductPriceHistory($args['productId']));
		});
	}

	/**
	 * GET /api/stock/products/{productId}/entries - returns the individual (non-opened)
	 * stock entries of a product; the boolean query parameter include_sub_products
	 * (default false) also includes stock entries of sub products. Supports the
	 * generic list filtering/sorting/pagination query parameters. Returns 200.
	 */
	public function ProductStockEntries(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		$allowSubproductSubstitution = false;
		if (isset($request->getQueryParams()['include_sub_products']) && filter_var($request->getQueryParams()['include_sub_products'], FILTER_VALIDATE_BOOLEAN) !== false)
		{
			$allowSubproductSubstitution = true;
		}

		return $this->FilteredApiResponse($request, $response, StockService::GetInstance()->GetProductStockEntries($args['productId'], false, $allowSubproductSubstitution), $request->getQueryParams());
	}

	/**
	 * GET /api/stock/locations/{locationId}/entries - returns the individual stock
	 * entries currently held at a given location. Supports the generic list
	 * filtering/sorting/pagination query parameters. Returns 200.
	 */
	public function LocationStockEntries(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		return $this->HandleApiCall($response, function () use ($request, $response, $args)
		{
			return $this->FilteredApiResponse($request, $response, StockService::GetInstance()->GetLocationStockEntries($args['locationId']), $request->getQueryParams());
		});
	}

	/**
	 * GET /api/stock/products/{productId}/locations - returns the locations a product
	 * is stocked at with the amount at each; the boolean query parameter
	 * include_sub_products (default false) also includes locations of sub products.
	 * Supports the generic list filtering/sorting/pagination query parameters.
	 * Returns 200.
	 */
	public function ProductStockLocations(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);
		$allowSubproductSubstitution = false;
		if (isset($request->getQueryParams()['include_sub_products']) && filter_var($request->getQueryParams()['include_sub_products'], FILTER_VALIDATE_BOOLEAN) !== false)
		{
			$allowSubproductSubstitution = true;
		}

		return $this->FilteredApiResponse($request, $response, StockService::GetInstance()->GetProductStockLocations($args['productId'], $allowSubproductSubstitution), $request->getQueryParams());
	}

	/**
	 * POST /api/stock/shoppinglist/remove-product - removes a product from a
	 * shopping list. Body fields: product_id (required, numeric), product_amount
	 * (default 1) and list_id (default 1).
	 * Requires the SHOPPING_LIST_ITEMS_DELETE permission (403 otherwise).
	 * Returns 204 on success or a 400 error response (e.g. missing product id).
	 */
	public function RemoveProductFromShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_DELETE);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// requestBody.required is true for this route (victual.openapi.json):
			// product_id has no sensible default, so an absent body is refused with 400
			// here rather than reaching array_key_exists() below as null and 500ing
			// (issue #498/#487 H9).
			$requestBody = $this->RequireRequestBody($this->GetParsedAndFilteredRequestBody($request));

			$listId = 1;
			$amount = 1;
			$productId = null;

			// A present list_id is refused with 400 unless it is a positive integer -
			// "abc", an array, 0 and a negative number are exactly as unreadable as each
			// other, and used to fall through to this same default silently (issue
			// #582/#487). An explicit null is left as absent/default, unchanged from
			// today's behaviour: RequirePositiveIntegerId() is not even reached for it.
			if (array_key_exists('list_id', $requestBody) && $requestBody['list_id'] !== null)
			{
				$listId = $this->RequirePositiveIntegerId($requestBody, 'list_id');
			}

			if (array_key_exists('product_amount', $requestBody))
			{
				$this->RequirePositiveNumericField($requestBody, 'product_amount');
				$amount = $requestBody['product_amount'];
			}

			if (array_key_exists('product_id', $requestBody))
			{
				$this->RequirePositiveNumericField($requestBody, 'product_id');
				$productId = $requestBody['product_id'];
			}

			if ($productId == null)
			{
				throw new \Exception('No product id was supplied');
			}

			StockService::GetInstance()->RemoveProductFromShoppingList($productId, $amount, $listId);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * GET /api/stock/bookings/{bookingId} - returns a single stock_log row by its id.
	 * Returns 200 or a 400 error response when the booking does not exist.
	 */
	public function StockBooking(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_JOURNAL_READ);
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$stockLogRow = $this->DB->stock_log($args['bookingId']);

			if ($stockLogRow === null)
			{
				throw new \Exception('Stock booking does not exist');
			}

			// The same redaction TransactionResponse() applies to the same rows, under the
			// same entity name: this endpoint returns one stock_log row where that one
			// returns a transaction's worth of them, and a caller who may not see
			// stock_log.price may not see it one row at a time either. Issue #176 item 2.
			$stockLogRow = FieldPolicy::GetInstance()->RedactRow('stock_log', $stockLogRow);
			$stockLogRow = WireBooleans::Coerce('stock_log', $stockLogRow);

			return $this->ApiResponse($response, $stockLogRow);
		});
	}

	/**
	 * GET /api/stock/entry/{entryId} - returns a single stock entry by its id.
	 * Returns 200 or a 400 error response when the entry does not exist (audit finding H10 /
	 * issue #499: this used to answer 200 with a null body, and no 404 is documented here -
	 * unlike the generic object endpoints - so a 400 is the documented shape, not a 404).
	 */
	public function StockEntry(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$entry = StockService::GetInstance()->GetStockEntry($args['entryId']);

			if ($entry === null)
			{
				// public/viewjs/stockentries.js matches this message verbatim to tell a gone
				// entry apart from any other 400 this endpoint can answer (e.g. a database
				// failure). Do not change this message without changing that check too.
				throw new \Exception('Stock does not exist');
			}

			$entry = FieldPolicy::GetInstance()->RedactRow('stock', $entry);
			return $this->ApiResponse($response, $entry);
		});
	}

	/** Reading an arbitrary transaction requires journal access. */
	public function StockTransactions(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_JOURNAL_READ);
		return $this->TransactionResponse($response, $args);
	}

	/** Booking handlers already checked STOCK_ENTRIES_READ before committing (#785). */
	private function TransactionResponse(Response $response, array $args)
	{
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$query = $this->DB->stock_log()->where('transaction_id = :1', $args['transactionId']);
			if (isset($args['replayUserId']))
			{
				// The column-value form: a second ':1' placeholder would bind the transaction id again
				$query = $query->where('user_id', (int)$args['replayUserId']);
			}
			$transactionRows = $query->fetchAll();
			if (count($transactionRows) === 0)
			{
				throw new \Exception('No transaction was found by the given transaction id');
			}

			$transactionRows = FieldPolicy::GetInstance()->RedactRows('stock_log', $transactionRows);
			$transactionRows = WireBooleans::CoerceRows('stock_log', $transactionRows);

			return $this->ApiResponse($response, $transactionRows);
		});
	}

	/**
	 * POST /api/stock/products/{productId}/transfer - moves the given amount of a
	 * product from one location to another. Requires the STOCK_TRANSFER and STOCK_ENTRIES_READ
	 * permissions (403 otherwise). Body fields: amount, location_id_from and location_id_to
	 * (all required), and stock_entry_id to transfer a specific entry.
	 * Returns the stock_log rows of the resulting transaction (200) or a 400 error response.
	 */
	public function TransferProduct(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_TRANSFER);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleBookingCall($request, $response, $args, 'transfer', function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('amount', $requestBody))
			{
				throw new \Exception('An amount is required');
			}

			$this->RequireNumericAmount($requestBody, 'amount');

			if (!array_key_exists('location_id_from', $requestBody))
			{
				throw new \Exception('A transfer from location is required');
			}

			$locationIdFrom = $this->RequireIntegerId($requestBody, 'location_id_from');

			if (!array_key_exists('location_id_to', $requestBody))
			{
				throw new \Exception('A transfer to location is required');
			}

			$locationIdTo = $this->RequireIntegerId($requestBody, 'location_id_to');

			$specificStockEntryId = 'default';

			if (array_key_exists('stock_entry_id', $requestBody) && !empty($requestBody['stock_entry_id']))
			{
				$specificStockEntryId = $requestBody['stock_entry_id'];
			}

			$transactionId = StockService::GetInstance()->TransferProduct($args['productId'], $requestBody['amount'], $locationIdFrom, $locationIdTo, $specificStockEntryId);
			return $transactionId;
		});
	}

	/**
	 * POST /api/stock/products/by-barcode/{barcode}/transfer - resolves the barcode to
	 * a product id and delegates to TransferProduct; when the barcode is a Grocycode
	 * carrying a stock entry id, that id is injected as the stock_entry_id body field.
	 * Requires the delegate's permission and STOCK_ENTRIES_READ, checked before the barcode is
	 * resolved (403 otherwise); a 400 error response when the barcode is unknown.
	 */
	public function TransferProductByBarcode(Request $request, Response $response, array $args)
	{
		// Both checked before the barcode is resolved (issue #785): an unknown barcode answers
		// 400, so resolving it first told any caller which barcodes exist. The delegate checks
		// both again.
		User::CheckPermission($request, User::PERMISSION_STOCK_TRANSFER);
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			$args['productId'] = StockService::GetInstance()->GetProductIdFromBarcode($args['barcode']);

			if (Grocycode::Validate($args['barcode']))
			{
				$gc = new Grocycode($args['barcode']);
				if ($gc->GetExtraData())
				{
					$requestBody = $request->getParsedBody();
					$requestBody['stock_entry_id'] = $gc->GetExtraData()[0];
					$request = $request->withParsedBody($requestBody);
				}
			}

			return $this->TransferProduct($request, $response, $args);
		});
	}

	/**
	 * POST /api/stock/locations/{locationId}/weigh - weighs a vessel (a bin, a spice jar)
	 * and corrects its stock TOTAL at that location to match (ADR-0033 decision 5). Requires
	 * the STOCK_ENTRIES_UPDATE and STOCK_ENTRIES_READ permissions (403 otherwise). Body field gross_amount is required;
	 * gross_qu_id is optional and, when given, must equal the location's own tare_qu_id -
	 * present so a client's unit mismatch is refused rather than silently misweighed
	 * (ADR-0022 question 5's "gross" contract; docs/plans/landed/29-working-container-replenishment.md).
	 * best_before_date is optional and used only when the reading turns out to be higher than
	 * what is on record, in which case it is required - StockService::WeighLocation() throws
	 * when a higher reading is given none.
	 * Returns the stock_log rows of the resulting transaction (200), an empty array (200) when
	 * the reading matched what was on record and nothing was booked, or a 400 error response.
	 */
	public function WeighLocation(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_UPDATE);
		// Check access to the booking response before the write commits (#785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			if ($requestBody === null)
			{
				throw new \Exception('Request body could not be parsed (probably invalid JSON format or missing/wrong Content-Type header)');
			}

			if (!array_key_exists('gross_amount', $requestBody))
			{
				throw new \Exception('A gross_amount is required');
			}

			// array_key_exists() is true for a JSON null, and (float) turns null, "", "abc",
			// true and arrays into 0.0 - which, at a vessel whose tare is 0, books a
			// correction of its stock to zero (issue #813).
			$this->RequireNumericAmount($requestBody, 'gross_amount');

			$grossQuId = array_key_exists('gross_qu_id', $requestBody) && $requestBody['gross_qu_id'] !== null
				? (int)$requestBody['gross_qu_id']
				: null;

			// Present-but-malformed must be refused outright (RequireIsoDate(), issue #519's
			// pattern), not silently treated as absent: falling through to null here would
			// report a higher reading's "best_before_date is required" refusal for a caller
			// who did supply one, just not a valid one - the wrong error for what actually
			// went wrong. Absence itself is still fine at this stage; StockService::
			// WeighLocation() is the one that refuses a higher reading with none.
			$bestBeforeDate = null;
			if (array_key_exists('best_before_date', $requestBody))
			{
				$bestBeforeDate = $this->RequireIsoDate($requestBody, 'best_before_date');
			}

			$transactionId = StockService::GetInstance()->WeighLocation((int)$args['locationId'], (float)$requestBody['gross_amount'], $grossQuId, $bestBeforeDate);

			// A matching reading books nothing (ADR-0033 decision 5) - StockService returns ''
			// rather than a transaction id, and TransactionResponse() requires one to exist, so
			// that call is skipped in favour of answering with an empty result directly.
			if ($transactionId === '')
			{
				return $this->ApiResponse($response, []);
			}

			$args['transactionId'] = $transactionId;
			return $this->TransactionResponse($response, $args);
		});
	}

	/**
	 * POST /api/stock/locations/by-label/{code}/weigh - resolves a scanned location label
	 * (a `vctl:` payload, plan 06/25) to a location id and delegates to WeighLocation. This
	 * is the device-facing route: a kitchen scale identifies the vessel by scanning its
	 * location label rather than knowing a numeric id (ADR-0022 decision 4).
	 * Requires the STOCK_ENTRIES_UPDATE and STOCK_ENTRIES_READ permissions (403 otherwise), checked before the
	 * label is resolved. A 400 error response when the label is unknown, retired, or
	 * resolves to no location.
	 */
	public function WeighLocationByLabel(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_UPDATE);
		// Before the label is resolved; WeighLocation() checks it again (issue #785).
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_READ);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			// Resolve() takes a per-kind callable rather than a single flag since plan 32
			// generalised it past locations. This endpoint only ever wants a location - scoping
			// the callable to that kind (rather than granting every kind and rejecting
			// afterwards) keeps Resolve()'s per-kind denial boundary intact: a scanned
			// recipe/chore/battery/product/stock_entry code is refused before any lookup for
			// it runs, not merely after.
			$resolved = (new LabelIdentityService(DatabaseService::GetInstance()->GetDbConnectionRaw()))
				->Resolve($args['code'], fn (string $kind): bool => $kind === 'location');

			if (($resolved['status'] ?? null) !== 'resolved' || ($resolved['kind'] ?? null) !== 'location')
			{
				throw new \Exception('Label does not resolve to an active location');
			}

			$args['locationId'] = $resolved['target']['id'];
			return $this->WeighLocation($request, $response, $args);
		});
	}

	/**
	 * POST /api/stock/bookings/{bookingId}/undo - reverts a single stock booking by
	 * its stock_log id. Requires the STOCK_BOOKINGS_UNDO permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function UndoBooking(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_BOOKINGS_UNDO);

		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			// The service returns only after its transaction committed; a refusal throws
			// before any header is set. The body stays the JSON null it always carried.
			$labelRevival = StockService::GetInstance()->UndoBooking($args['bookingId']);
			$this->ApiResponse($response, null);
			return $this->WithLabelRevival($this->EmptyApiResponse($response), $labelRevival);
		});
	}

	/**
	 * POST /api/stock/transactions/{transactionId}/undo - reverts every booking that
	 * belongs to a given transaction id. Requires the STOCK_BOOKINGS_UNDO permission
	 * (403 otherwise). Returns 204 on success or a 400 error response.
	 */
	public function UndoTransaction(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_BOOKINGS_UNDO);

		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			// See UndoBooking() above for the order: committed first, then the header.
			$labelRevival = StockService::GetInstance()->UndoTransaction($args['transactionId']);
			$this->ApiResponse($response, null);
			return $this->WithLabelRevival($this->EmptyApiResponse($response), $labelRevival);
		});
	}

	/**
	 * POST /api/stock/products/{productIdToKeep}/merge/{productIdToRemove} - merges
	 * two products, moving all stock, references and history from the
	 * productIdToRemove product onto productIdToKeep and deleting the former.
	 * Requires both the STOCK_ENTRIES_UPDATE and the PRODUCTS_MERGE permission (403 otherwise),
	 * checked before anything is changed: the merge rewrites stock and stock_log and
	 * irreversibly deletes shared master data (issue #782). Returns 204 on success or a 400
	 * error response (e.g. non-numeric ids).
	 */
	public function MergeProducts(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_STOCK_ENTRIES_UPDATE);
		User::CheckPermission($request, User::PERMISSION_PRODUCTS_MERGE);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			if (filter_var($args['productIdToKeep'], FILTER_VALIDATE_INT) === false || filter_var($args['productIdToRemove'], FILTER_VALIDATE_INT) === false)
			{
				throw new \Exception('Provided {productIdToKeep} or {productIdToRemove} is not a valid integer');
			}

			// The removed product is deleted, and its userfield values with it (#920)
			$this->ApiResponse($response, UserfileOwnerPolicy::GuardOwnershipChange($request, fn () => StockService::GetInstance()->MergeProducts($args['productIdToKeep'], $args['productIdToRemove'])));
			return $this->EmptyApiResponse($response);
		});
	}

	private function CheckStockLabelRequest(Request $request, $body): void
	{
		$mode = $body['stock_label_type'] ?? 0;
		if (VICTUAL_FEATURE_FLAG_LABELS && is_numeric($mode) && in_array($mode, [1, 2]))
		{
			User::CheckPermission($request, User::PERMISSION_LABELS_PRINT);
			User::CheckPermission($request, User::PERMISSION_PRODUCTS_READ);
		}
	}
}
