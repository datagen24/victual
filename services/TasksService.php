<?php

namespace Victual\Services;

use Victual\Services\Time\Instant;

use LessQL\Result;

/**
 * Task list operations: listing open tasks and toggling their done state.
 */
class TasksService extends BaseService
{
	/**
	 * All not-done tasks (tasks_current view), with each row enriched with an
	 * assigned_to_user object (users_dto row) and a category object - either may be
	 * null when unassigned/uncategorised.
	 */
	public function GetCurrent(): Result
	{
		// Keep the tasks_current result for list filters and field policy. The related
		// rows are attached only to this result's loaded rows.
		$tasks = $this->DB->tasks_current()->execute();
		$resolvedByTaskId = [];
		foreach ($this->DB->tasks_current_resolved() as $resolved)
		{
			$resolvedByTaskId[$resolved->id] = $resolved;
		}

		foreach ($tasks as $task)
		{
			$resolved = $resolvedByTaskId[$task->id] ?? null;
			// A task can be edited between the two reads. Only attach the user and
			// category that match the IDs in the task row that will be returned.
			$task->assigned_to_user = null;
			if (isset($resolved->assignee_id) && $resolved->assignee_id === $task->assigned_to_user_id)
			{
				$task->assigned_to_user = $this->DB->createRow('users_dto', [
					'id' => $resolved->assignee_id,
					'username' => $resolved->assignee_username,
					'first_name' => $resolved->assignee_first_name,
					'last_name' => $resolved->assignee_last_name,
					'row_created_timestamp' => $resolved->assignee_created_at,
					'display_name' => $resolved->assignee_display_name,
					'picture_file_name' => $resolved->assignee_picture_file_name
				])->setClean();
			}

			$task->category = null;
			if (isset($resolved->category_id) && $resolved->category_id === $task->category_id)
			{
				$task->category = $this->DB->createRow('task_categories', [
					'id' => $resolved->category_id,
					'name' => $resolved->category_name,
					'description' => $resolved->category_description,
					'row_created_timestamp' => $resolved->category_created_at,
					'active' => $resolved->category_active
				])->setClean();
			}
		}

		return $tasks;
	}

	/**
	 * Marks a task done at the given time.
	 *
	 * @param int $taskId
	 * @param string $doneTime Timestamp "Y-m-d H:i:s"
	 * @return bool Always true; a missing task throws instead
	 * @throws \Exception When the task does not exist
	 */
	public function MarkTaskAsCompleted($taskId, $doneTime)
	{
		if (!$this->TaskExists($taskId))
		{
			throw new \Exception('Task does not exist');
		}

		$taskRow = $this->DB->tasks()->where('id = :1', $taskId)->fetch();
		$taskRow->update([
			'done' => 1,
			'done_timestamp' => Instant::ToWire(Instant::ParseStored($doneTime) ?? throw new \Exception('Invalid done time'))
		]);

		return true;
	}

	/**
	 * Reverts a task to not done, clearing its done timestamp.
	 *
	 * @param int $taskId
	 * @return bool Always true; a missing task throws instead
	 * @throws \Exception When the task does not exist
	 */
	public function UndoTask($taskId)
	{
		if (!$this->TaskExists($taskId))
		{
			throw new \Exception('Task does not exist');
		}

		$taskRow = $this->DB->tasks()->where('id = :1', $taskId)->fetch();
		$taskRow->update([
			'done' => 0,
			'done_timestamp' => null
		]);

		return true;
	}

	private function TaskExists($taskId)
	{
		$taskRow = $this->DB->tasks()->where('id = :1', $taskId)->fetch();
		return $taskRow !== null;
	}
}
