<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Download\Service;

use TotalCMS\Domain\Commerce\Contract\DownloadSource;
use TotalCMS\Domain\Commerce\Download\Data\Deliverable;
use TotalCMS\Domain\Commerce\Download\Data\Delivery;

/**
 * A download kept somewhere else: the product's Download, when it is a link. The store
 * counts the download and sends the buyer on to the link.
 *
 * The store's limits end at its own link. The address the buyer is sent to
 * is as open as wherever it is hosted makes it, and a buyer who has been
 * there once has it.
 */
final readonly class UrlDownloadSource implements DownloadSource
{
	#[\Override]
	public function id(): string
	{
		return 'url';
	}

	#[\Override]
	public function fieldType(): string
	{
		return 'url';
	}

	#[\Override]
	public function find(string $collection, array $product): ?Deliverable
	{
		$url = $this->url($product);

		return $url === '' ? null : new Deliverable($this->name($url), 0, DownloadSources::PROPERTY);
	}

	#[\Override]
	public function deliver(string $collection, array $product): ?Delivery
	{
		$url = $this->url($product);

		return $url === '' ? null : Delivery::redirect($this->name($url), $url);
	}

	/**
	 * The product's link, when it is a web address: http or https, with a
	 * host. Anything else is no download at all.
	 *
	 * @param array<string,mixed> $product
	 */
	private function url(array $product): string
	{
		$url = is_string($product[DownloadSources::PROPERTY] ?? null) ? trim($product[DownloadSources::PROPERTY]) : '';
		if ($url === '' || preg_match('/[\s\x00-\x1f]/', $url) === 1) {
			return '';
		}

		$parts = parse_url($url);
		if (!is_array($parts)) {
			return '';
		}

		return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && ($parts['host'] ?? '') !== '' ? $url : '';
	}

	/** What to call it: the file the link ends in, or the host when it ends in none. */
	private function name(string $url): string
	{
		$name = rawurldecode(basename((string)parse_url($url, PHP_URL_PATH)));

		return $name !== '' ? $name : (string)parse_url($url, PHP_URL_HOST);
	}
}
