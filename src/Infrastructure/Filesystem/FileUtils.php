<?php

declare(strict_types=1);

namespace TotalCMS\Infrastructure\Filesystem;

use TotalCMS\Support\QuietCall;

class FileUtils
{
	public static function fileSizeString(int $size): string
	{
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$unit  = 0;

		while ($size >= 1024) {
			$size /= 1024;
			$unit++;
		}

		return sprintf('%.1f %s', $size, $units[$unit]);
	}

	/**
	 * Make sure a directory exists, creating it and its parents when it does
	 * not. Returns whether it exists afterwards.
	 *
	 * Race-safe. Two processes can pass an is_dir() check together (a web
	 * request and `jobs:process` building the same service, two requests
	 * writing the first object of a collection) and the loser's mkdir() fails
	 * with "File exists" even though the directory is there. QuietCall keeps
	 * that benign warning out of the logs and Sentry; the trailing is_dir()
	 * is the real success test. False means the directory truly could not be
	 * made (permissions, read-only filesystem, a file in the way) and the
	 * caller decides what that means for it.
	 */
	public static function ensureDirectory(string $dir, int $mode = 0755): bool
	{
		if (is_dir($dir)) {
			return true;
		}

		return QuietCall::run(fn (): bool => mkdir($dir, $mode, true)) || is_dir($dir);
	}

	/**
	 * Delete a directory with everything in it. A missing directory is not an
	 * error, and nothing is reported: callers use this to clean up, and check
	 * afterwards when the result matters.
	 *
	 * A symlink is removed, never followed: the tree it points to belongs to
	 * somebody else.
	 */
	public static function deleteTree(string $dir): void
	{
		if (!is_dir($dir) || is_link($dir)) {
			return;
		}

		$entries = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($entries as $entry) {
			/** @var \SplFileInfo $entry */
			$entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
		}
		@rmdir($dir);
	}

	/**
	 * Copy a directory tree. Directories are created as needed; a file that
	 * already exists is skipped unless `$force`. `$copy` replaces the plain
	 * copy() for callers that transform files on the way (the skill installer
	 * rewrites paths in Markdown for the zip layout); it returns false to
	 * report a failure. Paths in the result are relative to `$source`.
	 *
	 * @param callable(string, string): bool|null $copy
	 *
	 * @return array{copied: list<string>, skipped: list<string>, failed: list<string>}
	 */
	public static function copyTree(string $source, string $target, bool $force = true, ?callable $copy = null): array
	{
		$source = rtrim($source, DIRECTORY_SEPARATOR);
		$target = rtrim($target, DIRECTORY_SEPARATOR);
		$result = ['copied' => [], 'skipped' => [], 'failed' => []];

		if (!is_dir($source)) {
			return $result;
		}

		$copy ??= static fn (string $from, string $to): bool => @copy($from, $to);

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::SELF_FIRST,
		);

		foreach ($iterator as $item) {
			if (!$item instanceof \SplFileInfo) {
				continue;
			}

			$relative = ltrim(str_replace($source, '', $item->getPathname()), DIRECTORY_SEPARATOR);
			$dest     = $target . DIRECTORY_SEPARATOR . $relative;

			if ($item->isDir()) {
				if (!is_dir($dest) && !mkdir($dest, 0755, true) && !is_dir($dest)) {
					$result['failed'][] = $relative;
				}
				continue;
			}

			if (!$force && file_exists($dest)) {
				$result['skipped'][] = $relative;
				continue;
			}

			$destDir = dirname($dest);
			if (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
				$result['failed'][] = $relative;
				continue;
			}

			$result[$copy($item->getPathname(), $dest) ? 'copied' : 'failed'][] = $relative;
		}

		return $result;
	}

	/**
	 * A php.ini size (`8M`, `512K`, `1G`, `1000`) in bytes; empty is 0.
	 */
	public static function iniSizeToBytes(string $value): int
	{
		$value = trim($value);
		if ($value === '') {
			return 0;
		}

		$number = (int)$value;
		$unit   = strtolower($value[strlen($value) - 1]);

		return match ($unit) {
			'g'     => $number * 1024 * 1024 * 1024,
			'm'     => $number * 1024 * 1024,
			'k'     => $number * 1024,
			default => $number,
		};
	}

	/**
	 * A byte count as a short human string: `8 MB`, `1.5 GB`, `0 B`. Unlike
	 * {@see fileSizeString()} (always one decimal, for listings), trailing
	 * zeros are dropped — the form the admin's limits and diagnostics show.
	 */
	public static function formatBytes(int $bytes, int $precision = 1): string
	{
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$value = (float)max($bytes, 0);
		$unit  = 0;

		while ($value >= 1024 && $unit < count($units) - 1) {
			$value /= 1024;
			$unit++;
		}

		return round($value, $precision) . ' ' . $units[$unit];
	}
}
