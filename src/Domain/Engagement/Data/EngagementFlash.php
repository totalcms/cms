<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * The session flash keys a plain rating or comment form leaves its answer
 * under, for the widget of the same object to show once on the page the form
 * returns to. One key per object and kind, so a page with several widgets
 * shows each answer where it belongs.
 */
final class EngagementFlash
{
	/** Why the form was refused. */
	public static function error(EngagementKind $kind, string $collection, string $id): string
	{
		return self::key('error', $kind, $collection, $id);
	}

	/** Something the person should know about a write that went through. */
	public static function notice(EngagementKind $kind, string $collection, string $id): string
	{
		return self::key('notice', $kind, $collection, $id);
	}

	private static function key(string $what, EngagementKind $kind, string $collection, string $id): string
	{
		return "engagement.{$what}.{$kind->value}.{$collection}.{$id}";
	}
}
