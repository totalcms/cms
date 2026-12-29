<?php

namespace Tests\Unit\Domain\Cache;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Cache\Service\APCuService;
use TotalCMS\Domain\Cache\Service\CacheInvalidationSignal;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Cache\Service\FilesystemService;
use TotalCMS\Domain\Cache\Service\MemcachedService;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Domain\Cache\Service\RedisService;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\ImageWorks\Watermark\Service\WatermarkCleanupService;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\Version;

#[AllowMockObjectsWithoutExpectations]
final class CacheManagerVersionCheckTest extends TestCase
{
	private string $testCacheDir;
	private string $appVersionFile;

	private MockObject $filesystemService;
	private Stub $opcacheService;
	private Stub $redisService;
	private Stub $memcachedService;
	private Stub $apcuService;
	private Stub $watermarkCleanupService;
	private Stub $devModeManager;
	private Stub $invalidationSignal;
	private EventDispatcher $eventDispatcher;
	private Stub $config;
	private Stub $loggerFactory;

	protected function setUp(): void
	{
		$this->testCacheDir   = sys_get_temp_dir() . '/totalcms-test-cache-' . uniqid();
		$this->appVersionFile = $this->testCacheDir . '/.app_version';
		mkdir($this->testCacheDir, 0777, true);

		$this->filesystemService       = $this->createMock(FilesystemService::class);
		$this->opcacheService          = $this->createStub(OPcacheService::class);
		$this->redisService            = $this->createStub(RedisService::class);
		$this->memcachedService        = $this->createStub(MemcachedService::class);
		$this->apcuService             = $this->createStub(APCuService::class);
		$this->watermarkCleanupService = $this->createStub(WatermarkCleanupService::class);
		$this->devModeManager          = $this->createStub(DevModeManager::class);
		$this->invalidationSignal      = $this->createStub(CacheInvalidationSignal::class);
		$this->eventDispatcher         = new EventDispatcher($this->createStub(LoggerInterface::class));
		$this->config                  = $this->createStub(Config::class);
		$this->loggerFactory           = $this->createStub(LoggerFactory::class);

		$this->config->domain = 'test.example.com';

		// In scoped mode (the default) the entry directory and the local
		// directory are the same path. The version stamp is written to the
		// local one — see CacheManager::clearIfVersionChanged().
		$this->filesystemService->method('getCachDir')->willReturn($this->testCacheDir);
		$this->filesystemService->method('getLocalDir')->willReturn($this->testCacheDir);
		$this->filesystemService->method('isAvailable')->willReturn(true);
		$this->filesystemService->method('isInstalled')->willReturn(true);

		// All other cache services unavailable for simplicity
		$this->opcacheService->method('isAvailable')->willReturn(false);
		$this->redisService->method('isAvailable')->willReturn(false);
		$this->memcachedService->method('isAvailable')->willReturn(false);
		$this->apcuService->method('isAvailable')->willReturn(false);

		$this->loggerFactory->method('addFileHandler')->willReturnSelf();
		$this->loggerFactory->method('createLogger')->willReturn(
			$this->createStub(LoggerInterface::class)
		);
	}

	protected function tearDown(): void
	{
		if (is_dir($this->testCacheDir)) {
			$files = array_diff((array)scandir($this->testCacheDir), ['.', '..']);
			foreach ($files as $file) {
				unlink($this->testCacheDir . '/' . $file);
			}
			rmdir($this->testCacheDir);
		}
	}

	private function createCacheManager(): CacheManager
	{
		return new CacheManager(
			$this->filesystemService,
			$this->opcacheService,
			$this->redisService,
			$this->memcachedService,
			$this->apcuService,
			$this->watermarkCleanupService,
			$this->devModeManager,
			$this->invalidationSignal,
			$this->eventDispatcher,
			$this->config,
			$this->loggerFactory,
		);
	}

	public function testReturnsFalseWhenVersionHasNotChanged(): void
	{
		file_put_contents($this->appVersionFile, Version::get());

		$manager = $this->createCacheManager();
		$result  = $manager->clearIfVersionChanged();

		$this->assertFalse($result);
	}

	public function testReturnsTrueAndClearsCachesWhenVersionChanged(): void
	{
		file_put_contents($this->appVersionFile, 'old-version-1.0.0');

		$this->filesystemService->expects($this->once())
			->method('clear')
			->willReturn(true);

		$manager = $this->createCacheManager();
		$result  = $manager->clearIfVersionChanged();

		$this->assertTrue($result);
		$this->assertSame(Version::get(), trim((string)file_get_contents($this->appVersionFile)));
	}

	public function testReturnsTrueWhenNoVersionFileExists(): void
	{
		$this->assertFileDoesNotExist($this->appVersionFile);

		$this->filesystemService->expects($this->once())
			->method('clear')
			->willReturn(true);

		$manager = $this->createCacheManager();
		$result  = $manager->clearIfVersionChanged();

		$this->assertTrue($result);
		$this->assertFileExists($this->appVersionFile);
		$this->assertSame(Version::get(), trim((string)file_get_contents($this->appVersionFile)));
	}

	public function testReturnsFalseWhenFilesystemNotAvailable(): void
	{
		$this->filesystemService = $this->createMock(FilesystemService::class);
		$this->filesystemService->method('getCachDir')->willReturn($this->testCacheDir);
		$this->filesystemService->method('getLocalDir')->willReturn($this->testCacheDir);
		$this->filesystemService->method('isAvailable')->willReturn(false);
		$this->filesystemService->method('isInstalled')->willReturn(false);

		$this->filesystemService->expects($this->never())
			->method('clear');

		$manager = $this->createCacheManager();
		$result  = $manager->clearIfVersionChanged();

		$this->assertFalse($result);
	}

	public function testWritesCurrentVersionAfterClear(): void
	{
		file_put_contents($this->appVersionFile, 'different-version');

		$this->filesystemService->expects($this->once())
			->method('clear')
			->willReturn(true);

		$manager = $this->createCacheManager();
		$manager->clearIfVersionChanged();

		$storedVersion = trim((string)file_get_contents($this->appVersionFile));
		$this->assertSame(Version::get(), $storedVersion);
	}

	public function testDoesNotClearWhenVersionMatches(): void
	{
		file_put_contents($this->appVersionFile, Version::get());

		$this->filesystemService->expects($this->never())
			->method('clear');

		$manager = $this->createCacheManager();
		$manager->clearIfVersionChanged();
	}

	public function testAFullClearWritesTheStampBackSoTheNextRequestDoesNotClearAgain(): void
	{
		file_put_contents($this->appVersionFile, Version::get());
		// The filesystem clear deletes the cache directory, stamp included.
		$this->filesystemService->method('clear')->willReturnCallback(function (): bool {
			unlink($this->appVersionFile);

			return true;
		});

		$manager = $this->createCacheManager();
		$manager->clearAllCaches();

		$this->assertSame(Version::get(), trim((string)file_get_contents($this->appVersionFile)));
		$this->assertFalse($manager->clearIfVersionChanged());
	}

	public function testReplayingTheCliClearDoesNotAnnounceItAgain(): void
	{
		$fired = 0;
		$this->eventDispatcher->listen(CoreEvent::CACHE_CLEARED, function () use (&$fired): void {
			$fired++;
		});
		$this->filesystemService->method('clear')->willReturn(true);

		$manager = $this->createCacheManager();
		$manager->clearAllCaches();
		$manager->setSuppressSignals(true);
		$manager->clearAllCaches();

		$this->assertSame(1, $fired);
	}
}
