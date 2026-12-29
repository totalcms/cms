<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use TotalCMS\Domain\Engagement\Data\EngagementKind;

/**
 * The widget a rating or comment request belongs to: which object's, and how
 * to render it for an HTMX form to swap in.
 */
final readonly class WidgetReply
{
	/**
	 * @param \Closure(array<string,mixed>): string $render given `error` or `notice` (and whatever else the
	 *                                                      request learned), returns the widget, or an empty
	 *                                                      string when there is none to show
	 */
	public function __construct(
		public EngagementKind $kind,
		public string $collection,
		public string $id,
		public \Closure $render,
	) {
	}
}
