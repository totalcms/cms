<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Data;

/**
 * What Total CMS's block in the site's .htaccess holds: the site rules (send
 * every request that is not a file to Total CMS, keep tcms-data private),
 * and one pretty-URL rule per collection. Either part can be there without
 * the other.
 */
final readonly class RewriteBlock
{
	/** @var array<string,string> Collection id => path of the page that shows one object, in id order */
	public array $prettyUrls;

	/**
	 * @param array<string,string> $prettyUrls
	 */
	public function __construct(
		public bool $siteRules = false,
		array $prettyUrls = [],
	) {
		ksort($prettyUrls);
		$this->prettyUrls = $prettyUrls;
	}

	public function isEmpty(): bool
	{
		return !$this->siteRules && $this->prettyUrls === [];
	}

	public function withSiteRules(bool $on): self
	{
		return new self($on, $this->prettyUrls);
	}

	public function withPrettyUrl(string $collection, string $path): self
	{
		return new self($this->siteRules, [...$this->prettyUrls, $collection => $path]);
	}

	public function withoutPrettyUrl(string $collection): self
	{
		$prettyUrls = $this->prettyUrls;
		unset($prettyUrls[$collection]);

		return new self($this->siteRules, $prettyUrls);
	}
}
