<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\User;
use Victual\Controllers\Users\UserfileOwnerPolicy;
use Victual\Services\ChoresService;
use Victual\Services\DatabaseService;
use Victual\Services\WireBooleans;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the /api/chores endpoints: current chore overview, chore details,
 * execution tracking/undo, next assignment calculation, label printing and merging.
 */
class ChoresApiController extends BaseApiController
{
	/**
	 * POST /api/chores/executions/calculate-next-assignments - (re)calculates who is
	 * assigned to the next execution, either for the chore given via the numeric body
	 * field chore_id or for all chores when omitted.
	 *
	 * Requires the CHORES permission (403 otherwise). It had no check at all until wave 2,
	 * so any authenticated key could rewrite every chore's assignment. CHORES rather than
	 * something finer because it is the parent of CHORE_TRACK_EXECUTION in the permission
	 * hierarchy, so this excludes exactly one population - a user granted the leaf without
	 * its parent - and carves out no new tier. All four callers in the front end fire
	 * after a write the caller has just performed, so none of them is a render refresh
	 * that a viewer could reach. Plan 11, question 2.
	 *
	 * Returns 204 on success or a 400 error response.
	 */
	public function CalculateNextExecutionAssignments(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CHORES);

		return $this->HandleApiCall($response, function () use ($request, $response)
		{
			// requestBody.required is false for this route (victual.openapi.json): an
			// absent body defaults to [], applying chore_id's own documented default (every
			// chore) rather than 500ing on the null array_key_exists() below cannot accept
			// (issue #498/#487 H9).
			$requestBody = $this->GetParsedAndFilteredRequestBody($request) ?? [];

			$choreId = null;
			if (array_key_exists('chore_id', $requestBody) && !empty($requestBody['chore_id']) && is_numeric($requestBody['chore_id']))
			{
				$choreId = $requestBody['chore_id'];
			}

			if ($choreId === null)
			{
				DatabaseService::GetInstance()->InTransaction(function ()
				{
					foreach ($this->DB->chores() as $chore)
					{
						ChoresService::GetInstance()->CalculateNextExecutionAssignment($chore->id);
					}
				});
			}
			else
			{
				ChoresService::GetInstance()->CalculateNextExecutionAssignment($choreId);
			}

			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * GET /api/chores/{choreId} - returns details of the given chore (200)
	 * or a 400 error response (e.g. when the chore does not exist).
	 */
	public function ChoreDetails(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CHORES_VIEW);
		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			$details = ChoresService::GetInstance()->GetChoreDetails($args['choreId']);
			// The nested chore row carries Chore.track_date_only and Chore.rollover, both
			// documented boolean (issue #230). Coerced by the shape the nested row actually
			// is rather than by the response's own name - see WireBooleans::Coerce().
			$details['chore'] = WireBooleans::Coerce('chores', $details['chore']);

			return $this->ApiResponse($response, $details);
		});
	}

	/**
	 * GET /api/chores - returns all chores with their current execution status,
	 * filterable via the generic query/limit/offset/order query parameters (200).
	 */
	public function Current(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CHORES_VIEW);
		return $this->FilteredApiResponse($request, $response, ChoresService::GetInstance()->GetCurrent(), $request->getQueryParams());
	}

	/**
	 * POST /api/chores/{choreId}/execute - tracks an execution of the given chore.
	 * Optional body fields: tracked_time (a date or date/time in any rendering
	 * ParseApiDateTime() accepts; omit it to use the current time, send one it cannot read
	 * and the request is refused with 400 - see BaseApiController::RequestedTimestamp()),
	 * skipped (boolean, defaults to false), done_by (user id, defaults to the current user).
	 * Requires the CHORE_TRACK_EXECUTION permission (403 otherwise). A chore with
	 * consume_product_on_execution set also requires STOCK_CONSUME, checked once
	 * ChoresService::TrackChore() knows a product will actually be consumed (issue #604) -
	 * the same permission POST /api/stock/products/{id}/consume already requires for that
	 * same booking.
	 * Returns the created chores_log row (200) or a 400 error response.
	 */
	public function TrackChoreExecution(Request $request, Response $response, array $args)
	{
		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		User::CheckPermission($request, User::PERMISSION_CHORE_TRACK_EXECUTION);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			// requestBody.required is true for this route (victual.openapi.json), so an
			// absent body is refused with 400 here rather than reaching
			// RequestedTimestamp()'s non-nullable `array $requestBody` parameter as null,
			// which raised a TypeError and 500ed (issue #498/#487 H9).
			$requestBody = $this->RequireRequestBody($requestBody);

			$trackedTime = $this->RequestedTimestamp($request, $requestBody, 'tracked_time');

			// WireBooleans::RequireBoolean() rather than filter_var(...FILTER_VALIDATE_BOOLEAN):
			// the UI always sends a real boolean (public/viewjs/choretracking.js,
			// choresoverview.js), and filter_var() reads a malformed value as false, which
			// logs an ordinary execution instead of refusing the request (issue #498/#487
			// H9 round 2).
			$skipped = false;
			if (array_key_exists('skipped', $requestBody))
			{
				$skipped = WireBooleans::RequireBoolean($requestBody['skipped'], 'skipped');
			}

			$doneBy = VICTUAL_USER_ID;
			if (array_key_exists('done_by', $requestBody) && !empty($requestBody['done_by']))
			{
				$doneBy = $requestBody['done_by'];
			}

			if ($doneBy != VICTUAL_USER_ID)
			{
				User::CheckPermission($request, User::PERMISSION_CHORE_TRACK_EXECUTION);
			}

			$choreExecutionId = ChoresService::GetInstance()->TrackChore($args['choreId'], $trackedTime, $doneBy, $skipped, $request);
			return $this->ApiResponse($response, $this->DB->chores_log($choreExecutionId));
		});
	}

	/**
	 * POST /api/chores/executions/{executionId}/undo - undoes a tracked chore execution.
	 * Requires the CHORE_UNDO_EXECUTION permission (403 otherwise); an execution that
	 * will also undo a live linked stock booking (issue #506) additionally requires
	 * STOCK_EDIT - the same permission POST /api/stock/transactions/{id}/undo and
	 * POST /api/stock/bookings/{id}/undo already require for reversing stock this way -
	 * checked once ChoresService::UndoChoreExecution() knows whether a live booking is
	 * actually going to be reversed (CWE-863, CodeRabbit finding on this PR).
	 * Returns 204 on success or a 400/403 error response.
	 */
	public function UndoChoreExecution(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_CHORE_UNDO_EXECUTION);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			// ADR-0037 section 12a: an execution that booked a whole-row consumption can revive
			// a stock-entry label on undo. The counts are set only after the commit; the body
			// stays the JSON null it always carried.
			$labelRevival = ChoresService::GetInstance()->UndoChoreExecution($args['executionId'], $request);
			$this->ApiResponse($response, null);
			return $this->WithLabelRevival($this->EmptyApiResponse($response), $labelRevival);
		});
	}

	/**
	 * POST /api/chores/{choreIdToKeep}/merge/{choreIdToRemove} - merges two chores.
	 * Requires the MASTER_DATA_EDIT permission (403 otherwise).
	 * Returns 204 on success or a 400 error response (e.g. non-integer route arguments).
	 */
	public function MergeChores(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_MASTER_DATA_EDIT);

		return $this->HandleApiCall($response, function () use ($args, $request, $response)
		{
			if (filter_var($args['choreIdToKeep'], FILTER_VALIDATE_INT) === false || filter_var($args['choreIdToRemove'], FILTER_VALIDATE_INT) === false)
			{
				throw new \Exception('Provided {choreIdToKeep} or {choreIdToRemove} is not a valid integer');
			}

			// The removed chore is deleted, and its userfield values with it (#920)
			$this->ApiResponse($response, UserfileOwnerPolicy::GuardOwnershipChange($request, fn () => ChoresService::GetInstance()->MergeChores($args['choreIdToKeep'], $args['choreIdToRemove'])));
			return $this->EmptyApiResponse($response);
		});
	}
}
