<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Update\Exception;

/**
 * A downloaded release needs a newer PHP than the one running the update.
 *
 * Thrown before anything on the site is touched, and its message is written
 * for the person who pressed Update.
 */
final class UnsupportedPhpVersion extends \RuntimeException
{
	/**
	 * @param int $requiredId the lowest PHP the release runs on, as PHP_VERSION_ID (80400 is 8.4.0)
	 */
	public static function for(string $release, int $requiredId, string $running = PHP_VERSION): self
	{
		$required = self::versionName($requiredId);

		return new self(sprintf(
			'Total CMS %s needs PHP %s or newer. This server runs PHP %s. Nothing was changed. Switch the site to PHP %s or newer, then update again.',
			$release,
			$required,
			$running,
			$required,
		));
	}

	/** 80400 is "8.4"; 80412 is "8.4.12". */
	private static function versionName(int $id): string
	{
		$name  = intdiv($id, 10000) . '.' . intdiv($id % 10000, 100);
		$patch = $id % 100;

		return $patch === 0 ? $name : $name . '.' . $patch;
	}
}
