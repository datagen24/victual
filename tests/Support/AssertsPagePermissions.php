<?php

namespace Victual\Tests\Support;

/** Plan 42 piece 14. The two page suites run against separate fixture schemas. */
trait AssertsPagePermissions
{
	public static function seededPageRoles(): iterable
	{
		foreach (['ADMIN', 'HOUSEHOLD_MANAGER', 'ADULT', 'CHILD', 'GUEST'] as $role)
		{
			yield $role => [$role];
		}
	}

	/**
	 * victual.js disables permission-* controls using the rows embedded in the page.
	 * A missing row leaves a control enabled, so require the row even for a refusal.
	 *
	 * @param array<string, bool> $expected
	 */
	private static function assertPagePermissions(string $html, array $expected): void
	{
		self::assertSame(1, preg_match('/Victual\.UserPermissions = (.+);/', $html, $matches));
		$rows = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
		$grants = array_column($rows, 'has_permission', 'permission_name');
		foreach ($expected as $permission => $allowed)
		{
			self::assertMatchesRegularExpression('/\bpermission-' . $permission . '\b/', $html);
			self::assertArrayHasKey($permission, $grants);
			self::assertSame($allowed, (bool)$grants[$permission], $permission);
		}
	}
}
