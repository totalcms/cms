<?php

declare(strict_types=1);

namespace TotalCMS\Support;

use TotalCMS\Infrastructure\Filesystem\FileUtils;

/**
 * Fetch a URL into the configured temp directory.
 *
 * Every path that turns a remote URL into a local file — the admin's
 * upload-from-URL, the RSS and WordPress importers, MCP agents, dropped stock
 * photos — goes through here, so the safety posture is decided once: the
 * request goes through PublicHttpClient, which reaches only public addresses
 * and checks each redirect again, the response is capped at
 * `maxDownloadSize`, redirects are bounded, and the filename is derived from
 * the URL and sanitized. There is deliberately no way to fetch a private or
 * loopback address through this class.
 */
final readonly class RemoteFileDownloader
{
	private const string DEFAULT_USER_AGENT = 'TotalCMS File Downloader';

	public function __construct(
		private Config $config,
		private PublicHttpClient $publicHttpClient = new PublicHttpClient(),
	) {
	}

	/**
	 * Download a URL. Only public addresses are reached and each redirect is
	 * checked again.
	 *
	 * @param array{timeout?: int, user_agent?: string, prefix?: string} $options
	 *   `prefix` names the temp file `{prefix}-{unique}.{ext}` instead of
	 *   keeping the URL's own filename.
	 *
	 * @throws RefusedUrlException when the URL or an address it leads to is refused
	 * @throws \RuntimeException   when the download fails, or it exceeds the size cap
	 *
	 * @return string absolute path of the downloaded file
	 */
	public function downloadPublic(string $url, array $options = []): string
	{
		FileUtils::ensureDirectory($this->config->tmpdir, 0700);
		$prefix = $options['prefix'] ?? null;
		$path   = $this->config->tmpdir . '/' . ($prefix === null ? self::filenameFor($url) : self::uniqueFilenameFor($url, $prefix));

		// PublicHttpClient stops reading at max_bytes and keeps what it has, so
		// ask for one byte past the cap: getting it back means the file is too big.
		$maxBytes = $this->config->maxDownloadSize > 0 ? $this->config->maxDownloadSize * 1024 * 1024 : PHP_INT_MAX - 1;

		try {
			$response = $this->publicHttpClient->get($url, [
				'timeout'       => $options['timeout'] ?? 30,
				'max_bytes'     => $maxBytes + 1,
				'max_redirects' => 5,
				'user_agent'    => $options['user_agent'] ?? self::DEFAULT_USER_AGENT,
			]);
		} catch (RefusedUrlException $e) {
			// Passed through unwrapped: the caller's URL was refused, not a download failure.
			throw $e;
		} catch (\RuntimeException $e) {
			throw new \RuntimeException('Failed to download file from URL: ' . $e->getMessage(), $e->getCode(), $e);
		}

		if ($response->statusCode !== 200) {
			throw new \RuntimeException('HTTP error when downloading file: ' . $response->statusCode);
		}
		if (strlen($response->body) > $maxBytes) {
			throw new \RuntimeException('File exceeds maximum download size of ' . $this->config->maxDownloadSize . ' MB');
		}

		if (file_put_contents($path, $response->body) === false) {
			throw new \RuntimeException('Failed to save downloaded file to: ' . $path);
		}

		return $path;
	}

	/**
	 * The URL's own filename, sanitised to `[A-Za-z0-9._-]`; a generated
	 * `.tmp` name when the URL has no filename with an extension.
	 */
	public static function filenameFor(string $url): string
	{
		$path     = parse_url($url, PHP_URL_PATH);
		$filename = basename(rawurldecode(is_string($path) ? $path : ''));

		if ($filename === '' || pathinfo($filename, PATHINFO_EXTENSION) === '') {
			return 'downloaded_file_' . uniqid() . '.tmp';
		}

		return (string)preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
	}

	/**
	 * `{prefix}-{unique}.{ext}`, with the extension taken from the URL and
	 * `jpg` when it has none — the shape the importers have always used.
	 */
	public static function uniqueFilenameFor(string $url, string $prefix): string
	{
		$path = parse_url($url, PHP_URL_PATH);
		$ext  = pathinfo(is_string($path) ? $path : '', PATHINFO_EXTENSION);
		$ext  = $ext !== '' ? (string)preg_replace('/[^a-zA-Z0-9]/', '', $ext) : 'jpg';

		return $prefix . '-' . uniqid() . '.' . ($ext !== '' ? $ext : 'jpg');
	}
}
