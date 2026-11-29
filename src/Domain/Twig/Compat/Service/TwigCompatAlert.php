<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Service;

/**
 * The dashboard's Needs Attention row for templates that Twig 4 (Total CMS
 * 3.8) will refuse. The dashboard is also where templates are first checked
 * after an update: scanIfStale() scans once per Total CMS version.
 */
final readonly class TwigCompatAlert
{
	public function __construct(
		private TwigCompatScanner $scanner,
		private TwigCompatStore $store,
	) {
	}

	/**
	 * @return array{level: string, message: string, link: string, linkText: string, critical: bool}|null
	 */
	public function alert(): ?array
	{
		try {
			$this->scanner->scanIfStale();
			$count = $this->store->templateCount();
		} catch (\Throwable) {
			return null; // a broken check must not take the dashboard down
		}
		if ($count === 0) {
			return null;
		}

		return [
			'level'    => 'warning',
			'message'  => $count === 1
				? '1 template uses Twig features that stop working in Total CMS 3.8.'
				: "{$count} templates use Twig features that stop working in Total CMS 3.8.",
			'link'     => 'utils/twig-debugger#twig4',
			'linkText' => 'Review templates',
			'critical' => false,
		];
	}
}
