<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

use TotalCMS\Domain\RewriteRules\Data\RewriteBlock;
use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;

/** Writes Total CMS's block of an .htaccess file, for this install's folders. */
final readonly class RewriteRuleBuilder
{
	public function __construct(
		private ServerConfigAdvisor $advisor,
	) {
	}

	/**
	 * The block, markers included, without a newline at the end.
	 *
	 * The order is the point: tcms-data is refused before anything can serve
	 * it, and a collection's pretty URLs are answered before the last rule
	 * hands everything left to Total CMS.
	 */
	public function block(RewriteBlock $block): string
	{
		$rules = $this->advisor->apacheRules();
		$lines = [
			HtaccessFile::BEGIN,
			'# Written by Total CMS in Utilities > Rewrite Rules. A change made between',
			'# these two markers is replaced the next time the rules are saved there.',
			'<IfModule mod_rewrite.c>',
			'RewriteEngine On',
		];

		if ($block->siteRules && $rules['deny'] !== []) {
			array_push($lines, '', HtaccessFile::SITE_RULES . ': keep tcms-data private', ...$rules['deny']);
		}
		foreach ($block->prettyUrls as $collection => $path) {
			array_push($lines, '', HtaccessFile::PRETTY_URLS . $collection . ' (' . $path . ')', ...PrettyUrlRule::apacheLines($path));
		}
		if ($block->siteRules) {
			array_push($lines, '', HtaccessFile::SITE_RULES . ': send every request that is not a file or a folder to Total CMS', ...$rules['route']);
		}

		array_push($lines, '</IfModule>', HtaccessFile::END);

		return implode("\n", $lines);
	}
}
