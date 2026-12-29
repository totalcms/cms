<?php

declare(strict_types=1);

namespace TotalCMS\Support;

use Psr\Http\Message\ServerRequestInterface;

/**
 * What a request for a file is asking for, read from its method and its
 * `Range` header.
 */
final class FileRequest
{
	/**
	 * Whether this request starts the file: a GET from its first byte.
	 *
	 * A media player does not ask for a file once. It sends a two-byte probe
	 * to learn the size, then the file from the start, then a request for
	 * every seek. One play is the request that starts the file, so that is the
	 * one a download count counts; a HEAD, a seek and the probe are not.
	 */
	public static function startsFile(ServerRequestInterface $request): bool
	{
		if ($request->getMethod() !== 'GET') {
			return false;
		}

		$range = strtolower(str_replace(' ', '', $request->getHeaderLine('Range')));

		return $range === '' || (str_starts_with($range, 'bytes=0-') && $range !== 'bytes=0-1');
	}
}
