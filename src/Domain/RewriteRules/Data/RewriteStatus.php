<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Data;

/** The state of the site's .htaccess, as Utilities → Rewrite Rules shows it. */
final readonly class RewriteStatus
{
	/**
	 * @param array<string,string> $prettyUrls Collection id => page path of the pretty-URL rules in the block
	 */
	public function __construct(
		/** 'apache' (LiteSpeed too), 'nginx' or 'unknown'. */
		public string $server,
		/** The .htaccess in the site's document root; null when that folder is not known. */
		public ?string $file,
		public bool $exists,
		/**
		 * The site rules: 'installed' (in the block, as they would be written
		 * now), 'outdated' (in the block, but different), 'manual' (in the
		 * file outside the block: pasted in, or the file a project ships
		 * with) or 'missing'.
		 */
		public string $site,
		public array $prettyUrls,
		/** Where a rule above the block already sends every request; a rule after it is not reached. */
		public ?string $blockedBy,
		public bool $canInstall,
		/** Why not: 'nginx', 'layout', 'not_readable', 'damaged', 'not_writable'; '' when it can. */
		public string $reason,
	) {
	}
}
