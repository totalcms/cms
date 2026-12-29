<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cache;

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
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\ImageWorks\Watermark\Service\WatermarkCleanupService;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * Regression: deleting a data key must NOT reset the pool-wide OPcache.
 * OPcache caches compiled PHP bytecode, not this key/value data, and
 * opcache_reset() is global — flushing it per data-key delete collapsed the
 * bytecode cache for every co-located site on a shared FPM pool.
 */
final class CacheManagerClearDataOpcacheTest extends TestCase
{
	private MockObject $opcacheService;
	private Stub $filesystemService;
	private CacheManager $cacheManager;

	protected function setUp(): void
	{
		$this->filesystemService = $this->createStub(FilesystemService::class);
		$this->opcacheService    = $this->createMock(OPcacheService::class);
		$redis                   = $this->createStub(RedisService::class);
		$memcached               = $this->createStub(MemcachedService::class);
		$apcu                    = $this->createStub(APCuService::class);
		$config                  = $this->createStub(Config::class);
		$loggerFactory           = $this->createStub(LoggerFactory::class);

		$config->domain = 'test.example.com';

		// OPcache IS available — yet clearData() must still not call clear().
		$this->opcacheService->method('isAvailable')->willReturn(true);
		$this->filesystemService->method('isAvailable')->willReturn(true);
		$this->filesystemService->method('delete')->willReturn(true);
		$redis->method('isAvailable')->willReturn(false);
		$memcached->method('isAvailable')->willReturn(false);
		$apcu->method('isAvailable')->willReturn(false);

		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn($this->createStub(LoggerInterface::class));

		$this->cacheManager = new CacheManager(
			$this->filesystemService,
			$this->opcacheService,
			$redis,
			$memcached,
			$apcu,
			$this->createStub(WatermarkCleanupService::class),
			$this->createStub(DevModeManager::class),
			$this->createStub(CacheInvalidationSignal::class),
			new EventDispatcher($this->createStub(LoggerInterface::class)),
			$config,
			$loggerFactory,
		);
	}

	public function testClearDataDoesNotResetOpcache(): void
	{
		$this->opcacheService->expects($this->never())->method('clear');

		$this->cacheManager->clearData('some:data:key');
	}

	/**
	 * With opcache.file_cache_only=1 there is no shared memory, and PHP answers
	 * opcache_reset() with false. That is not a failed clear: edited files are
	 * still picked up.
	 */
	public function testAFileCacheOnlyOpcacheDoesNotFailTheClear(): void
	{
		$this->filesystemService->method('clear')->willReturn(true);
		$this->filesystemService->method('getLocalDir')->willReturn(\tcmsTestTempDir('tcms-opcache-clear'));
		$this->opcacheService->method('isFileCacheOnly')->willReturn(true);
		$this->opcacheService->expects($this->never())->method('clear');

		$results = $this->cacheManager->clearAllCaches();

		$this->assertTrue($results['success']);
		$this->assertFalse($results['opcache']['cleared']);
		$this->assertStringContainsString('file cache only', $results['opcache']['reason']);
	}
}
