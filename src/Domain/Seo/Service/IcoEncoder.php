<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Seo\Service;

/**
 * Wraps PNGs in an ICO container.
 *
 * `/favicon.ico` is requested by browsers and crawlers whether or not the head
 * lists an icon. Neither GD nor Glide writes ICO, but the container has
 * accepted PNG data since Windows Vista and every browser reads it, so the
 * PNGs ImageWorks already produces only need a 6-byte header and a
 * 16-byte directory entry each in front of them. No raster library involved, which
 * keeps it working on GD-only shared hosts.
 */
final class IcoEncoder
{
	private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** ICONDIR. */
	private const int DIRECTORY_SIZE = 6;

	/** One ICONDIRENTRY. */
	private const int ENTRY_SIZE = 16;

	public static function fromPng(string $png): string
	{
		return self::fromPngs([$png]);
	}

	/**
	 * One ICO holding every PNG given, smallest first by convention. Whatever
	 * shows the icon picks the size nearest what it draws: 16 for a tab on a
	 * plain screen, 32 on a sharp one, 48 for a Windows shortcut. With one
	 * size in the file the others are scaled from it, and a 32px icon scaled
	 * to 16 is soft.
	 *
	 * @param list<string> $pngs
	 *
	 * @throws \InvalidArgumentException for an empty list, or anything in it that is not a PNG
	 */
	public static function fromPngs(array $pngs): string
	{
		if ($pngs === []) {
			throw new \InvalidArgumentException('IcoEncoder needs at least one PNG');
		}

		// The directory stores width and height in one byte each, with 0
		// meaning 256 — the largest size the classic format can name.
		$dimension = static fn (int $px): int => $px >= 256 ? 0 : $px;

		$entries = '';
		$offset  = self::DIRECTORY_SIZE + (count($pngs) * self::ENTRY_SIZE);

		foreach ($pngs as $png) {
			if (!str_starts_with($png, self::PNG_SIGNATURE) || strlen($png) < 24) {
				throw new \InvalidArgumentException('IcoEncoder needs PNG data');
			}

			// IHDR: width and height are the two big-endian 32-bit ints after the
			// 8-byte signature and the chunk length/type (bytes 16–23).
			/** @var array{w:int,h:int} $size */
			$size = unpack('Nw/Nh', substr($png, 16, 8));

			$entries .= pack('CCCCvvVV', $dimension($size['w']), $dimension($size['h']), 0, 0, 1, 32, strlen($png), $offset);
			$offset  += strlen($png);
		}

		return pack('vvv', 0, 1, count($pngs)) . $entries . implode('', $pngs);
	}
}
