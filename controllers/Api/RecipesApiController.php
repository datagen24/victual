<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\User;
use Victual\Services\DatabaseService;
use Victual\Services\FieldPolicy;
use Victual\Services\WireBooleans;
use Victual\Services\RecipesService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the /api/recipes endpoints: stock fulfillment info, consuming a recipe,
 * adding missing ingredients to the shopping list, copying and label printing.
 */
class RecipesApiController extends BaseApiController
{
	/**
	 * POST /api/recipes/{recipeId}/add-not-fulfilled-products-to-shoppinglist - puts all
	 * ingredients not currently in stock onto the shopping list; the optional body field
	 * excludedProductIds (array of product ids) skips the given products.
	 * Requires RECIPES_READ to read the recipe and SHOPPING_LIST_ITEMS_CREATE to write the
	 * shopping list (403 otherwise; checked in that order, so a caller without RECIPES_READ
	 * cannot learn whether the recipe exists - issue #532).
	 * Returns 204 on success or a 400 error response.
	 */
	public function AddNotFulfilledProductsToShoppingList(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_RECIPES_READ);
		User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_CREATE);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $requestBody, $response, $request)
		{
			$excludedProductIds = null;

			if ($requestBody !== null && array_key_exists('excludedProductIds', $requestBody))
			{
				$excludedProductIds = $requestBody['excludedProductIds'];
			}

			DatabaseService::GetInstance()->InTransaction(fn () => RecipesService::GetInstance()->AddNotFulfilledProductsToShoppingList(
				$args['recipeId'], $excludedProductIds, fn () => User::CheckPermission($request, User::PERMISSION_SHOPPING_LIST_ITEMS_UPDATE)
			));
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/recipes/{recipeId}/consume - consumes all ingredients of the recipe
	 * from stock. Requires RECIPES_READ to read the recipe and STOCK_CONSUME to consume it
	 * (403 otherwise; checked in that order, so a caller without RECIPES_READ cannot learn
	 * whether the recipe exists). A recipe that produces a product also requires
	 * STOCK_PURCHASE, checked once the output is resolved - including through a meal-plan
	 * shadow's original recipe (maintainer decision on issue #532, 2026-09-26).
	 * Returns 204 on success or a 400 error response.
	 */
	public function ConsumeRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_RECIPES_READ);
		User::CheckPermission($request, User::PERMISSION_STOCK_CONSUME);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			RecipesService::GetInstance()->ConsumeRecipe($args['recipeId'], $request);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * GET /api/recipes/fulfillment and GET /api/recipes/{recipeId}/fulfillment - returns
	 * stock fulfillment information for all recipes (filterable via the generic
	 * query/limit/offset/order query parameters) or for a single recipe.
	 * Returns a 400 error response when the given recipe does not exist.
	 */
	public function GetRecipeFulfillment(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_RECIPES_READ);
		User::CheckPermission($request, User::PERMISSION_RECIPE_INGREDIENTS_READ);
		User::CheckPermission($request, User::PERMISSION_RECIPE_NESTINGS_READ);
		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			if (!isset($args['recipeId']))
			{
				return $this->FilteredApiResponse($request, $response, RecipesService::GetInstance()->GetRecipesResolved(), $request->getQueryParams());
			}

			$recipeResolved = FindObjectInArrayByPropertyValue(RecipesService::GetInstance()->GetRecipesResolved(), 'recipe_id', $args['recipeId']);

			if (!$recipeResolved)
			{
				throw new \Exception('Recipe does not exist');
			}
			else
			{
				$recipeResolved = FieldPolicy::GetInstance()->RedactRow('recipes_resolved', $recipeResolved);
				$recipeResolved = WireBooleans::Coerce('recipes_resolved', $recipeResolved);
				return $this->ApiResponse($response, $recipeResolved);
			}
		});
	}

	/**
	 * POST /api/recipes/{recipeId}/copy - copies the given recipe and returns
	 * { "created_object_id": int } (200) or a 400 error response.
	 * The copy reads and creates recipes, ingredients and nestings in one operation.
	 */
	public function CopyRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_RECIPES_READ);
		User::CheckPermission($request, User::PERMISSION_RECIPE_INGREDIENTS_READ);
		User::CheckPermission($request, User::PERMISSION_RECIPE_NESTINGS_READ);
		User::CheckPermission($request, User::PERMISSION_RECIPES_CREATE);
		User::CheckPermission($request, User::PERMISSION_RECIPE_INGREDIENTS_CREATE);
		User::CheckPermission($request, User::PERMISSION_RECIPE_NESTINGS_CREATE);

		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			// RecipesService::CopyRecipe() returns $this->DB->lastInsertId(), always a
			// string in PHP; cast here to match the integer victual.openapi.json has
			// documented for this property (audit finding H10 / issue #499, maintainer
			// decision 2026-09-26), the same cast GenericEntityApiController::AddObject()
			// and RolesApiController::AddRole() apply for the same reason.
			return $this->ApiResponse($response, [
				'created_object_id' => (int)RecipesService::GetInstance()->CopyRecipe($args['recipeId'])
			]);
		});
	}

}
