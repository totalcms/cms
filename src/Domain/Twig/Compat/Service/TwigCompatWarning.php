<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Service;

use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/**
 * The Twig 4 warning an editor shows (builder preview, playground), as HTML:
 * `admin/partials/twig4-warning.twig`. Empty when there are no issues.
 */
final readonly class TwigCompatWarning
{
	/** Most issues one warning lists; a template with more needs the full report. */
	private const int MAX_SHOWN = 20;

	public function __construct(private TwigEngine $engine)
	{
	}

	/** @param list<TwigCompatIssue> $issues */
	public function html(array $issues): string
	{
		if ($issues === []) {
			return '';
		}

		return $this->engine->render('admin/partials/twig4-warning.twig', [
			'issues' => array_map(
				static fn (TwigCompatIssue $issue): array => $issue->toView(),
				array_slice($issues, 0, self::MAX_SHOWN),
			),
		]);
	}
}
