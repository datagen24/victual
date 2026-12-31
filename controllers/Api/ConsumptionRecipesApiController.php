<?php

namespace Victual\Controllers\Api;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Victual\Controllers\Users\User;
use Victual\Services\ConsumptionException;
use Victual\Services\ConsumptionRecipeService;

/**
 * Private consumption recipes (ADR-0040) and the manual consumption events they create (ADR-0041).
 *
 * Every route needs the preset read permission before the service is reached, so a caller with no grants gets 403
 * (RbacTest). Past that, access is the share and ownership rules inside ConsumptionRecipeService:
 * a recipe the caller holds no share on answers 404, exactly as one that does not exist.
 */
class ConsumptionRecipesApiController extends BaseApiController
{
	/** Returns the consumption recipe service instance. */
	private function Service(): ConsumptionRecipeService
	{
		return ConsumptionRecipeService::GetInstance();
	}

	/** Runs a handler in a request transaction and turns a ConsumptionException into its status. */
	private function Run(Request $request, Response $response, callable $work): Response
	{
		return $this->HandleApiCall($response, function () use ($request, $response, $work)
		{
			try
			{
				return $this->InRequestTransaction($request, $work);
			}
			catch (ConsumptionException $exception)
			{
				$response = $response->withStatus($exception->status);
				return $this->ApiResponse($response, ['error_message' => self::WithoutDriverText($exception->getMessage()), 'error' => $exception->errorCode]);
			}
		});
	}

	/** Returns the recipeId route argument as an int. */
	private static function RecipeId(array $args): int
	{
		return (int)$args['recipeId'];
	}

	/** @return array the JSON object of the request body, or an empty array when there is none */
	private function Body(Request $request): array
	{
		return $this->GetParsedAndFilteredRequestBody($request) ?? [];
	}

	/** Reads the consume, edit, undo and share booleans from a request body into a rights array. */
	private static function RightsFrom(array $body): array
	{
		$rights = [];
		foreach (['consume', 'edit', 'undo', 'share'] as $right)
		{
			$rights[$right] = isset($body[$right]) && ($body[$right] === true || $body[$right] === 1 || $body[$right] === '1' || $body[$right] === 'true');
		}

		return $rights;
	}

	/** Handles the list recipes route and returns the JSON or empty response. */
	public function ListRecipes(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);

		return $this->Run($request, $response, fn() => $this->ApiResponse($response, $this->Service()->ListRecipes((int)VICTUAL_USER_ID)));
	}

	/** Handles the create recipe route and returns the JSON or empty response. */
	public function CreateRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_CREATE);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $body)
		{
			$id = $this->Service()->CreateRecipe((string)($body['name'] ?? ''), isset($body['note']) ? (string)$body['note'] : null, (array)($body['lines'] ?? []), (int)VICTUAL_USER_ID);

			return $this->ApiResponse($response, ['created_object_id' => $id]);
		});
	}

	/** Handles the get recipe route and returns the JSON or empty response. */
	public function GetRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);

		return $this->Run($request, $response, fn() => $this->ApiResponse($response, $this->Service()->GetRecipe(self::RecipeId($args), (int)VICTUAL_USER_ID)));
	}

	/** Handles the update recipe route and returns the JSON or empty response. */
	public function UpdateRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_UPDATE);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $args, $body)
		{
			$this->Service()->UpdateRecipe(self::RecipeId($args), array_intersect_key($body, array_flip(['name', 'note', 'lines'])), (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}

	/** Handles the delete recipe route and returns the JSON or empty response. */
	public function DeleteRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_DELETE);

		return $this->Run($request, $response, function () use ($response, $args)
		{
			$this->Service()->DeleteRecipe(self::RecipeId($args), (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}

	/** Handles the consume recipe route and returns the JSON or empty response. */
	public function ConsumeRecipe(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_STOCK_CONSUME);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $args, $body)
		{
			$event = $this->Service()->Consume(self::RecipeId($args), isset($body['request_id']) ? (string)$body['request_id'] : null,
				isset($body['location_id']) ? (int)$body['location_id'] : null, isset($body['occurred_at']) ? (string)$body['occurred_at'] : null, (int)VICTUAL_USER_ID);

			return $this->ApiResponse($response->withStatus($event['replayed'] ? 200 : 201), $event);
		});
	}

	/** Handles the list events route and returns the JSON or empty response. */
	public function ListEvents(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_EVENTS_READ);

		return $this->Run($request, $response, fn() => $this->ApiResponse($response, $this->Service()->ListEvents(self::RecipeId($args), (int)VICTUAL_USER_ID)));
	}

	/** Handles the undo event route and returns the JSON or empty response. */
	public function UndoEvent(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_STOCK_BOOKINGS_UNDO);

		return $this->Run($request, $response, fn() => $this->ApiResponse($response, $this->Service()->UndoConsumption(self::RecipeId($args), (int)$args['eventId'], (int)VICTUAL_USER_ID)));
	}

	/** Handles the list shares route and returns the JSON or empty response. */
	public function ListShares(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_SHARES_READ);

		return $this->Run($request, $response, fn() => $this->ApiResponse($response, $this->Service()->ListShares(self::RecipeId($args), (int)VICTUAL_USER_ID)));
	}

	/** Turns a body user_id into an int id; a value that is not a whole number inside the user id range becomes 0, which no user holds, so it is answered like any unknown user. */
	private static function TargetUserId(mixed $value): int
	{
		$number = is_int($value) ? $value : (float)$value;
		if (is_float($number) && (!is_finite($number) || $number != floor($number) || abs($number) > 2147483647))
		{
			return 0;
		}

		return (int)$number;
	}

	/** Adds a share for `user_id` or `username` in the body. Answers 204 whether or not that user exists. */
	public function AddShare(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_SHARES_CREATE);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $args, $body)
		{
			if (isset($body['user_id']) && is_numeric($body['user_id']))
			{
				$target = self::TargetUserId($body['user_id']);
			}
			elseif (isset($body['username']) && is_string($body['username']) && $body['username'] !== '')
			{
				$target = $body['username'];
			}
			else
			{
				throw new ConsumptionException(400, 'invalid_request', 'A user_id or a username is required');
			}

			$this->Service()->SetShare(self::RecipeId($args), $target, self::RightsFrom($body), (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}

	/** Handles the set share rights route and returns the JSON or empty response. */
	public function SetShareRights(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_SHARES_UPDATE);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $args, $body)
		{
			$this->Service()->SetShare(self::RecipeId($args), (int)$args['userId'], self::RightsFrom($body), (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}

	/** Handles the remove share route and returns the JSON or empty response. */
	public function RemoveShare(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_SHARES_DELETE);

		return $this->Run($request, $response, function () use ($response, $args)
		{
			$this->Service()->RemoveShare(self::RecipeId($args), (int)$args['userId'], (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}

	/** Handles the transfer ownership route and returns the JSON or empty response. */
	public function TransferOwnership(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_READ);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_PRESETS_UPDATE);
		User::CheckPermission($request, User::PERMISSION_CONSUMPTION_SHARES_UPDATE);
		$body = $this->Body($request);

		return $this->Run($request, $response, function () use ($response, $args, $body)
		{
			if (!isset($body['user_id']) || !is_numeric($body['user_id']))
			{
				throw new ConsumptionException(422, 'invalid_user', 'A user_id is required');
			}

			$this->Service()->TransferOwnership(self::RecipeId($args), (int)$body['user_id'], (int)VICTUAL_USER_ID);

			return $this->EmptyApiResponse($response);
		});
	}
}
