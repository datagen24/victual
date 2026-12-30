<?php

namespace Victual\Controllers\Api;

use Victual\Controllers\Users\User;
use Victual\Services\TasksService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Serves the /api/tasks endpoints: current task list, completing and undoing tasks.
 */
class TasksApiController extends BaseApiController
{
	/**
	 * GET /api/tasks - returns the current tasks (TasksService::GetCurrent), filterable
	 * via the generic query/limit/offset/order query parameters (200).
	 */
	public function Current(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_TASKS_READ);
		User::CheckPermission($request, User::PERMISSION_TASK_CATEGORIES_READ);
		return $this->FilteredApiResponse($request, $response, TasksService::GetInstance()->GetCurrent(), $request->getQueryParams());
	}

	/**
	 * POST /api/tasks/{taskId}/complete - marks the given task as completed.
	 * The optional body field done_time defaults to now when omitted, and otherwise takes a
	 * date or date/time in any rendering ParseApiDateTime() accepts. A value it cannot read
	 * is refused with 400 - see BaseApiController::RequestedTimestamp().
	 * Requires the TASKS_MARK_COMPLETED permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function MarkTaskAsCompleted(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_TASKS_MARK_COMPLETED);

		$requestBody = $this->GetParsedAndFilteredRequestBody($request);

		return $this->HandleApiCall($response, function () use ($args, $request, $requestBody, $response)
		{
			// requestBody.required is true for this route (victual.openapi.json), so an
			// absent body is refused with 400 here rather than reaching
			// RequestedTimestamp()'s non-nullable `array $requestBody` parameter as null,
			// which raised a TypeError and 500ed (issue #498/#487 H9).
			$requestBody = $this->RequireRequestBody($requestBody);

			$doneTime = $this->RequestedTimestamp($request, $requestBody, 'done_time');

			TasksService::GetInstance()->MarkTaskAsCompleted($args['taskId'], $doneTime);
			return $this->EmptyApiResponse($response);
		});
	}

	/**
	 * POST /api/tasks/{taskId}/undo - marks the given task as not completed again.
	 * Requires the TASKS_UNDO_EXECUTION permission (403 otherwise).
	 * Returns 204 on success or a 400 error response.
	 */
	public function UndoTask(Request $request, Response $response, array $args)
	{
		User::CheckPermission($request, User::PERMISSION_TASKS_UNDO_EXECUTION);

		return $this->HandleApiCall($response, function () use ($args, $response)
		{
			TasksService::GetInstance()->UndoTask($args['taskId']);
			return $this->EmptyApiResponse($response);
		});
	}
}
