<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Data;

/**
 * What Inky 2 made of a mail: the HTML that is sent, and what Inky had to
 * say about the page it was given (a Sass variable it does not have, a
 * build option it does not know). A warning does not stop a build.
 */
final readonly class InkyBuild
{
	/**
	 * @param list<string> $warnings
	 */
	public function __construct(
		public string $html,
		public array $warnings = [],
	) {
	}
}
