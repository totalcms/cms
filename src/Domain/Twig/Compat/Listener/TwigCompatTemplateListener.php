<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Listener;

use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;

/**
 * Re-checks a template for Twig 4 issues as soon as it is saved, so a fix
 * leaves the report (and the dashboard alert) at once rather than at the
 * next scan.
 */
final readonly class TwigCompatTemplateListener
{
	public function __construct(private TwigCompatScanner $scanner)
	{
	}

	/**
	 * @param array<string,mixed> $payload a `template.saved` payload: `id` and an optional `folder`
	 *
	 * @SuppressWarnings("PHPMD.EmptyCatchBlock") a report refresh must never fail the save that triggered it
	 */
	public function onTemplateSaved(array $payload): void
	{
		$id     = is_string($payload['id'] ?? null) ? $payload['id'] : '';
		$folder = is_string($payload['folder'] ?? null) ? $payload['folder'] : '';
		if ($id === '') {
			return;
		}

		$name = ($folder !== '' ? $folder . '/' : '') . $id;
		if (!str_ends_with($name, '.twig')) {
			$name .= '.twig';
		}

		try {
			$this->scanner->rescanTemplate($name);
		} catch (\Throwable) {
		}
	}
}
