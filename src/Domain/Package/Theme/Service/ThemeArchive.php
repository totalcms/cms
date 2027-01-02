<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Theme\Service;

use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Theme\Data\ThemePlan;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Infrastructure\Filesystem\UnsafeZipException;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;

/**
 * Reads a theme zip. A theme is a starter folder, zipped:
 *
 *     manifest.json       what the theme is; its `id` is required
 *     layouts/ pages/ partials/ macros/     Twig templates
 *     assets/             CSS, JavaScript, images and fonts
 *     jumpstart.json      pages and sample content (optional)
 *     files/              the images that sample content uses (optional)
 *
 * Only those are unpacked, and only by kind: a template folder gives up its
 * `.twig` files, `assets/` the file types on ASSET_EXTENSIONS. The reason is
 * where they end up. Installing a theme copies its assets into the site's
 * document root, where a `.php` file or an `.htaccess` would run on the
 * server. Whatever else the zip holds is counted and left out.
 *
 * Nothing trusts an entry name. The checks are UntrustedZip's, the ones an
 * extension zip gets: each name is checked before a byte is written, and
 * files are streamed one at a time into a path built here.
 */
final readonly class ThemeArchive
{
	public const array TEMPLATE_FOLDERS = ['layouts', 'pages', 'partials', 'macros', 'email'];

	/** What a theme's `assets/` may hold. */
	public const array ASSET_EXTENSIONS = [
		'css', 'scss', 'js', 'mjs', 'map', 'json', 'webmanifest',
		'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico',
		'woff', 'woff2', 'ttf', 'otf', 'eot',
		'mp4', 'webm', 'mp3', 'txt', 'md',
	];

	/** Files kept from beside the manifest. */
	private const array ROOT_FILES = ['manifest.json', 'jumpstart.json', 'README.md', 'screenshot.png', 'screenshot.jpg', 'screenshot.webp'];

	public const int MAX_ENTRIES = 5000;
	public const int MAX_BYTES   = 500 * 1024 * 1024;

	public function __construct(private FileUploadValidator $uploads)
	{
	}

	/**
	 * Whether the zip's entries are a theme's: a Twig template in `layouts/`
	 * or `pages/` beside the manifest or the JumpStart.
	 *
	 * @param list<string> $names
	 */
	public static function holdsTemplates(array $names, string $prefix): bool
	{
		$pattern = '#^' . preg_quote($prefix, '#') . '(layouts|pages)/.+\.twig$#';

		return array_any($names, static fn (string $name): bool => preg_match($pattern, $name) === 1);
	}

	/**
	 * Count and name what the zip holds, and refuse one that is unsafe or too large.
	 *
	 * @throws PackageException
	 */
	public function inspect(string $zipPath, string $prefix): ThemePlan
	{
		$zip = $this->open($zipPath);

		try {
			$count     = ['template' => 0, 'asset' => 0, 'file' => 0, 'root' => 0, 'out' => 0];
			$bytes     = ['asset' => 0, 'all' => 0];
			$templates = [];
			$assets    = [];
			foreach ($zip->entries(self::MAX_ENTRIES) as $entry) {
				$kind = $this->kindOf($entry['name'], $prefix);
				if ($kind === null) {
					continue;
				}

				$count[$kind]++;
				if ($kind === 'out') {
					continue;
				}

				$relative = substr($entry['name'], strlen($prefix));
				if ($kind === 'template') {
					$templates[] = $relative;
				}
				if ($kind === 'asset') {
					$assets[substr($relative, strlen('assets/'))] = $entry['size'];
				}

				$bytes['all'] += $entry['size'];
				$bytes['asset'] += $kind === 'asset' ? $entry['size'] : 0;
				if ($bytes['all'] > self::MAX_BYTES) {
					throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('This theme unpacks to more than %s; refusing to install it.', FileUtils::formatBytes(self::MAX_BYTES)));
				}
			}

			return new ThemePlan($prefix, $count['template'], $count['asset'], $bytes['asset'], $count['out'], templateFiles: $templates, assetFiles: $assets);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		} finally {
			$zip->close();
		}
	}

	/**
	 * Unpack the theme's own files into $destination, the prefix stripped.
	 *
	 * @throws PackageException
	 */
	public function extractTo(string $zipPath, string $prefix, string $destination): void
	{
		$zip = $this->open($zipPath);

		try {
			foreach ($zip->names(self::MAX_ENTRIES) as $name) {
				$kind = $this->kindOf($name, $prefix);
				if ($kind === null || $kind === 'out') {
					continue;
				}

				$zip->extract($name, $destination . '/' . substr($name, strlen($prefix)));
			}
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		} finally {
			$zip->close();
		}
	}

	/**
	 * What an entry is: `template`, `asset`, `file` (for sample content),
	 * `root` (the manifest and the files beside it), `out` (not part of a
	 * theme), or null for a folder entry.
	 */
	private function kindOf(string $name, string $prefix): ?string
	{
		if (str_ends_with($name, '/')) {
			return null;
		}
		if ($prefix !== '' && !str_starts_with($name, $prefix)) {
			return 'out';
		}

		$relative = substr($name, strlen($prefix));
		$segments = explode('/', $relative);
		if (array_any($segments, static fn (string $segment): bool => $segment === '' || str_starts_with($segment, '.'))) {
			return 'out';
		}
		if (count($segments) === 1) {
			return in_array($relative, self::ROOT_FILES, true) ? 'root' : 'out';
		}

		$extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

		return match (true) {
			in_array($segments[0], self::TEMPLATE_FOLDERS, true)                             => $extension === 'twig' ? 'template' : 'out',
			$segments[0] === 'assets'                                                        => in_array($extension, self::ASSET_EXTENSIONS, true) ? 'asset' : 'out',
			$segments[0] === 'files' && $this->uploads->validateFilename($relative)['valid'] => 'file',
			default                                                                          => 'out',
		};
	}

	/**
	 * @throws PackageException
	 */
	private function open(string $zipPath): UntrustedZip
	{
		try {
			return UntrustedZip::open($zipPath);
		} catch (UnsafeZipException $e) {
			throw self::refusal($e);
		}
	}

	/**
	 * The shared reader's refusal, as a package reports one. An unsafe name or
	 * a link ends the install: a theme made in good faith has neither.
	 */
	private static function refusal(UnsafeZipException $e): PackageException
	{
		return PackageException::of(PackageException::INVALID_PACKAGE, 'The theme was not installed. ' . $e->getMessage(), $e);
	}
}
