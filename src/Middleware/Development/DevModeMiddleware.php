<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Development;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Cache\Service\OPcacheService;

/**
 * While dev mode is active, has PHP check every file it includes for edits, so
 * a code change shows on the next request. It must not reset OPcache: that is
 * shared by every site on the server, and the live reload stream comes through
 * here every half minute.
 */
class DevModeMiddleware implements MiddlewareInterface
{
	private static ?bool $devModeChecked = null;
	private static bool $isDevModeActive = false;

	public function __construct(
		private readonly DevModeManager $devModeManager,
		private readonly OPcacheService $opcacheService,
	) {
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// Check dev mode status only once per request (performance optimization)
		if (self::$devModeChecked === null) {
			self::$isDevModeActive = $this->devModeManager->isDevModeActive();
			self::$devModeChecked  = true;
		}

		if (self::$isDevModeActive) {
			$this->opcacheService->checkFilesThisRequest();
		}

		return $handler->handle($request);
	}
}
