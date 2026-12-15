<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware\Development;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Middleware\Development\DevModeMiddleware;

/**
 * opcache_reset() empties the cache of every site under the same PHP-FPM
 * master, and keeps OPcache off until the requests using it have finished. One
 * live reload tab holds its request open for 30 seconds, so a reset per Dev
 * Mode request left a 34-site server without OPcache most of the time.
 */
final class DevModeMiddlewareTest extends TestCase
{
	protected function setUp(): void
	{
		$this->forgetDevMode();
	}

	protected function tearDown(): void
	{
		$this->forgetDevMode();
	}

	#[DataProvider('devModeStates')]
	public function testItNeverResetsTheSharedCache(bool $devMode, int $checks): void
	{
		$devModeManager = $this->createMock(DevModeManager::class);
		$devModeManager->method('isDevModeActive')->willReturn($devMode);

		$opcache = $this->createMock(OPcacheService::class);
		$opcache->method('isAvailable')->willReturn(true);
		$opcache->expects($this->never())->method('clear');
		$opcache->expects($this->exactly($checks))->method('checkFilesThisRequest');

		$response = $this->createMock(ResponseInterface::class);
		$handler  = $this->createMock(RequestHandlerInterface::class);
		$handler->method('handle')->willReturn($response);

		$this->assertSame(
			$response,
			(new DevModeMiddleware($devModeManager, $opcache))->process($this->createMock(ServerRequestInterface::class), $handler),
		);
	}

	/** @return array<string,array{bool,int}> */
	public static function devModeStates(): array
	{
		return [
			'on: this request checks its files for edits' => [true, 1],
			'off: OPcache is left alone'                  => [false, 0],
		];
	}

	/** The middleware remembers the answer for the whole process. */
	private function forgetDevMode(): void
	{
		(new \ReflectionProperty(DevModeMiddleware::class, 'devModeChecked'))->setValue(null, null);
		(new \ReflectionProperty(DevModeMiddleware::class, 'isDevModeActive'))->setValue(null, false);
	}
}
