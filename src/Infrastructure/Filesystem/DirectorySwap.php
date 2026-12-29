<?php

declare(strict_types=1);

namespace TotalCMS\Infrastructure\Filesystem;

use TotalCMS\Support\QuietCall;

/**
 * Put a directory that was built somewhere else in the place of one that is
 * in use: an unpacked extension or theme over the installed copy.
 *
 * The installed copy is moved aside first and put back if the new one cannot
 * take its place, so a failed install leaves what was there. Readers never
 * see half of each.
 */
final class DirectorySwap
{
	/**
	 * @param string                               $backup where the directory at $target waits until the new one is in place; it must not exist
	 * @param (\Closure(string, string): void)|null $move   moves $staged to $target and throws when it cannot; replaced in tests
	 *
	 * @throws DirectorySwapException
	 */
	public static function replace(string $staged, string $target, string $backup, ?\Closure $move = null): void
	{
		$hadOld = is_dir($target);
		if ($hadOld && !QuietCall::run(static fn (): bool => rename($target, $backup))) {
			throw new DirectorySwapException("{$target} could not be moved aside.", false);
		}

		try {
			($move ?? self::move(...))($staged, $target);
		} catch (\Throwable $e) {
			// A copy may have got part of the way.
			FileUtils::deleteTree($target);
			$restored = !$hadOld || QuietCall::run(static fn (): bool => rename($backup, $target));

			throw new DirectorySwapException($e->getMessage(), true, $restored ? null : $backup, $e);
		}

		if ($hadOld) {
			FileUtils::deleteTree($backup);
		}
	}

	/**
	 * rename() when possible. It fails across devices (a staging folder on
	 * another mount), so fall back to a copy. copyTree() reports failures
	 * instead of throwing, so turn them into an exception here.
	 *
	 * @throws \RuntimeException
	 */
	private static function move(string $staged, string $target): void
	{
		if (QuietCall::run(static fn (): bool => rename($staged, $target))) {
			return;
		}

		$copied = FileUtils::copyTree($staged, $target);
		if ($copied['failed'] !== []) {
			throw new \RuntimeException('Could not copy: ' . implode(', ', array_slice($copied['failed'], 0, 5)));
		}
	}
}
