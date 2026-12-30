<?php

namespace Victual\Services;

use Victual\Services\Time\Instant;

use Victual\Helpers\UrlManager;
use Victual\Controllers\Users\User;

/**
 * Aggregates upcoming due dates from all enabled feature areas (stock due dates, tasks,
 * chores, batteries, meal plan) into one event list for the calendar page and the
 * iCal export.
 */
class CalendarService extends BaseService
{
	public function __construct()
	{
		parent::__construct();
		$this->UrlManager = new UrlManager(VICTUAL_BASE_URL);
	}

	private $UrlManager;

	/**
	 * Collects the calendar events of every feature area enabled by feature flags.
	 *
	 * Meal plan entries without a section time are all-day events ('date_format' =>
	 * 'date'); a section time turns them into timed events ('datetime').
	 *
	 * Each event includes 'event_type' and 'entity_id' for deterministic UID generation.
	 *
	 * @return array[] Each event: {title: string, start: string, date_format: 'date'|'datetime', link: string, color: string, description?: string, allDay?: bool, event_type: string, entity_id: int}
	 */
	public function GetEvents()
	{
		$sources = [];
		if (VICTUAL_FEATURE_FLAG_STOCK_BEST_BEFORE_DATE_TRACKING && User::HasPermissions(User::PERMISSION_STOCK_ENTRIES_READ, User::PERMISSION_PRODUCTS_READ))
		{
			$sources['stock'] = [LocalizationService::GetInstance()->__t('Product due'), '/stockoverview', 'calendar_color_products'];
		}
		if (VICTUAL_FEATURE_FLAG_TASKS && User::HasPermissions(User::PERMISSION_TASKS_READ))
		{
			$sources['task'] = [LocalizationService::GetInstance()->__t('Task due'), '/tasks', 'calendar_color_tasks'];
		}
		if (VICTUAL_FEATURE_FLAG_CHORES && User::HasPermissions(User::PERMISSION_CHORES_READ))
		{
			$sources['chore'] = [LocalizationService::GetInstance()->__t('Chore due'), '/choresoverview', 'calendar_color_chores'];
		}
		if (VICTUAL_FEATURE_FLAG_BATTERIES && User::HasPermissions(User::PERMISSION_BATTERIES_READ))
		{
			$sources['battery'] = [LocalizationService::GetInstance()->__t('Battery charge cycle due'), '/batteriesoverview', 'calendar_color_batteries'];
		}
		if (VICTUAL_FEATURE_FLAG_RECIPES_MEALPLAN && User::HasPermissions(User::PERMISSION_MEAL_PLAN_ENTRIES_READ, User::PERMISSION_MEAL_PLAN_SECTIONS_READ))
		{
			if (User::HasPermissions(User::PERMISSION_RECIPES_READ))
			{
				$sources['meal_plan_recipe'] = [LocalizationService::GetInstance()->__t('Meal plan recipe'), '/recipes', 'calendar_color_meal_plan'];
			}
			$sources['meal_plan_note'] = [LocalizationService::GetInstance()->__t('Meal plan note'), '/mealplan', 'calendar_color_meal_plan'];
			if (User::HasPermissions(User::PERMISSION_PRODUCTS_READ))
			{
				$sources['meal_plan_product'] = [LocalizationService::GetInstance()->__t('Meal plan product'), '/mealplan', 'calendar_color_meal_plan'];
			}
		}
		if ($sources === [])
		{
			return [];
		}

		// Keep the established event family order even when PostgreSQL changes the plan.
		$events = array_fill_keys(array_keys($sources), []);
		$userSettings = null;
		foreach ($this->DB->calendar_event_facts()->where('event_type', array_keys($sources)) as $fact)
		{
			$type = $fact->event_type;
			[$titlePrefix, $path, $colorSetting] = $sources[$type];
			$title = $titlePrefix . ': ';
			if (!empty($fact->section_name))
			{
				$title .= $fact->section_name . ': ';
			}
			$title .= $fact->base_name;
			if (!empty($fact->assignee_id))
			{
				$title .= ' (' . LocalizationService::GetInstance()->__t('assigned to %s', $fact->assignee_name) . ')';
			}

			$isChore = $type === 'chore';
			$start = $fact->start_instant ?? $fact->start_date;
			$mealPlanStart = $fact->start_date;
			if ($isChore && $fact->all_day)
			{
				// The date-only chore instant marks the end of the day in the configured
				// zone. At this point UTC can already be on the next calendar day.
				$start = Instant::ServerDateOf($start);
			}
			if (!$fact->all_day && $fact->section_time !== null)
			{
				$mealPlanStart .= ' ' . $fact->section_time . ':00';
				$start = self::ServerWallClockToInstant($mealPlanStart);
			}

			$event = [
				'title' => $title,
				'start' => $start,
				'date_format' => $fact->all_day && !$isChore ? 'date' : 'datetime'
			];
			if ($type === 'meal_plan_recipe')
			{
				$event['description'] = $this->UrlManager->ConstructUrl('/mealplan?week=' . $fact->start_date);
				$path .= '?recipe=' . $fact->recipe_id . '#fullscreen';
			}
			elseif ($type === 'meal_plan_note' || $type === 'meal_plan_product')
			{
				$path .= '?start=' . $mealPlanStart;
			}
			$event['link'] = $this->UrlManager->ConstructUrl($path);
			if ($isChore)
			{
				$event['allDay'] = $fact->all_day;
			}

			$userSettings ??= UsersService::GetInstance()->GetUserSettings(VICTUAL_USER_ID);
			$event['color'] = $userSettings[$colorSetting];
			$event['event_type'] = $type;
			$event['entity_id'] = $fact->id;
			$events[$type][] = $event;
		}

		return array_merge(...array_values($events));
	}

	/**
	 * A meal plan section's time on a given day - a wall clock in the configured zone, the
	 * zone the household plans in - as the instant it names there, so the calendar shows it
	 * in each viewer's zone like every other timed event (ADR-0027 decision 2). A section
	 * time that is not a clock time (it is free text) is passed through unchanged.
	 */
	private static function ServerWallClockToInstant(string $wallClock): string
	{
		$instant = Instant::FromWallClock($wallClock, Instant::ServerZone(), false);
		return $instant === null ? $wallClock : Instant::ToWire($instant);
	}
}
