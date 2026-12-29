<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Service;

use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Support\RefusedUrlException;
use TotalCMS\Support\RemoteFileDownloader;

/**
 * Download a package and check it against the SHA-256 that came with its
 * link. Every install from an address goes through here, whatever the
 * package holds.
 *
 * The request is RemoteFileDownloader's: public addresses only, each redirect
 * checked again, the size capped at `maxDownloadSize`. The hash is what ties
 * the file to the link: a store page names a file by address and hash, so a
 * file changed on the way, or swapped on the server it is kept on, does not
 * install. A download whose hash is wrong is deleted before this returns.
 */
readonly class PackageDownloader
{
	public function __construct(
		private RemoteFileDownloader $downloader,
		private PackageHosts $hosts,
	) {
	}

	/**
	 * @param bool $allowedHostsOnly true for the admin, which downloads only from PackageHosts
	 *
	 * @throws PackageException
	 *
	 * @return string absolute path of the checked file, in the temp folder; the caller deletes it
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function fetch(string $url, string $sha256, bool $allowedHostsOnly = false): string
	{
		$sha256 = self::normalizeHash($sha256);

		if ($allowedHostsOnly && !$this->hosts->allows($url)) {
			throw PackageException::of(PackageException::HOST_NOT_ALLOWED, sprintf(
				'Packages can be installed from %s only. To allow %s, add it to packages.allowHosts in tcms.php, or download the file yourself and import it under Utilities → JumpStart.',
				PackageHosts::STORE,
				PackageHosts::host($url) !== '' ? PackageHosts::host($url) : 'this address',
			));
		}

		try {
			$path = $this->downloader->downloadPublic($url, ['prefix' => 'package', 'timeout' => 60]);
		} catch (RefusedUrlException $e) {
			throw PackageException::of(PackageException::REFUSED_URL, 'That address cannot be downloaded: ' . $e->getMessage(), $e);
		} catch (\RuntimeException $e) {
			throw PackageException::of(PackageException::DOWNLOAD_FAILED, 'The package could not be downloaded: ' . $e->getMessage(), $e);
		}

		$actual = hash_file('sha256', $path);
		if ($actual === false || !hash_equals($sha256, $actual)) {
			unlink($path);

			throw PackageException::of(PackageException::HASH_MISMATCH, 'The downloaded file is not the one the link describes (its SHA-256 does not match). Nothing was installed.');
		}

		return $path;
	}

	/**
	 * Lower case, 64 hex characters.
	 *
	 * @throws PackageException
	 */
	public static function normalizeHash(string $sha256): string
	{
		$sha256 = strtolower(trim($sha256));
		if ($sha256 === '') {
			throw PackageException::of(PackageException::SHA256_REQUIRED, 'A package from an address needs its SHA-256, so the file can be checked after it is downloaded. The store shows it beside the link.');
		}
		if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
			throw PackageException::of(PackageException::SHA256_REQUIRED, 'That is not a SHA-256: it must be 64 characters, 0-9 and a-f.');
		}

		return $sha256;
	}

	public static function isUrl(string $source): bool
	{
		return preg_match('#^https?://#i', $source) === 1;
	}
}
