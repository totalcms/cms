<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Cache\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Cache\Service\APCuService;
use TotalCMS\Domain\Cache\Service\CacheBackends;
use TotalCMS\Domain\Cache\Service\FilesystemService;
use TotalCMS\Domain\Cache\Service\IdentityCache;
use TotalCMS\Domain\Cache\Service\MemcachedService;
use TotalCMS\Domain\Cache\Service\RedisService;
use TotalCMS\Domain\License\Data\LicenseData;

/**
 * Per-domain identity data: the license verdict and password reset tokens.
 * The license is cached whatever the operator's cache config says (installed
 * backends + a mandatory filesystem copy); reset tokens use the configured
 * backends but a single layer.
 */
#[AllowMockObjectsWithoutExpectations]
final class IdentityCacheTest extends TestCase
{
	private const PREFIX = 'abc123';

	private APCuService&MockObject $apcu;
	private RedisService&MockObject $redis;
	private MemcachedService&Stub $memcached;
	private FilesystemService&MockObject $filesystem;

	protected function setUp(): void
	{
		$this->apcu       = $this->createMock(APCuService::class);
		$this->redis      = $this->createMock(RedisService::class);
		$this->memcached  = $this->createStub(MemcachedService::class);
		$this->filesystem = $this->createMock(FilesystemService::class);
	}

	private function cache(): IdentityCache
	{
		return new IdentityCache(
			new CacheBackends($this->apcu, $this->redis, $this->memcached, $this->filesystem),
			self::PREFIX,
		);
	}

	private function license(): LicenseData
	{
		return LicenseData::fromArray(['valid' => true, 'domain' => 'a.example.com', 'edition' => 'pro']);
	}

	public function testLicenseIsStoredAsAnArrayInTheFirstInstalledMemoryBackendAndAlwaysOnDisk(): void
	{
		$key = self::PREFIX . ':license';

		// APCu is installed but disabled in config: installed wins for the license.
		$this->apcu->method('isAvailable')->willReturn(false);
		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->expects($this->once())->method('set')
			->with($key, $this->callback(fn ($v): bool => is_array($v) && $v['domain'] === 'a.example.com'), 99)
			->willReturn(true);
		$this->redis->method('isInstalled')->willReturn(true);
		$this->redis->expects($this->never())->method('set');
		$this->filesystem->expects($this->once())->method('setMandatory')
			->with($key, $this->isArray(), 99)
			->willReturn(true);

		$this->assertTrue($this->cache()->storeLicense('license', $this->license(), 99));
	}

	public function testLicenseStoreSucceedsOnTheDiskCopyAlone(): void
	{
		$this->filesystem->method('setMandatory')->willReturn(true);

		$this->assertTrue($this->cache()->storeLicense('license', $this->license(), 99));
	}

	public function testLicenseReadFallsThroughToTheMandatoryDiskCopy(): void
	{
		$key = self::PREFIX . ':license';

		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->expects($this->atLeastOnce())->method('get')->with($key)->willReturn(null);
		$this->filesystem->expects($this->once())->method('getMandatory')->with($key)
			->willReturn(['valid' => true, 'domain' => 'a.example.com', 'edition' => 'pro']);

		$license = $this->cache()->getLicense('license');

		$this->assertInstanceOf(LicenseData::class, $license);
		$this->assertSame('a.example.com', $license->domain);
	}

	public function testLegacyLicenseObjectsStillReadBack(): void
	{
		$this->filesystem->method('getMandatory')->willReturn($this->license());

		$this->assertInstanceOf(LicenseData::class, $this->cache()->getLicense('license'));
	}

	public function testUnrecognizedLicensePayloadReadsAsMissing(): void
	{
		$this->filesystem->method('getMandatory')->willReturn(['garbage' => true]);

		$this->assertNull($this->cache()->getLicense('license'));
	}

	public function testClearLicenseHitsInstalledBackendsAndTheDiskCopyEvenWhenOneFails(): void
	{
		$key = self::PREFIX . ':license';

		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->expects($this->exactly(2))->method('delete')
			->willReturnCallback(fn (string $deleted): bool => $deleted !== $key);
		$this->filesystem->method('deleteMandatory')->willReturn(true);

		// The license's own memory copy failed to clear: that is the answer.
		$this->assertFalse($this->cache()->clearLicense('license'));
	}

	/**
	 * Whoever clears the license wants a fresh check now, so the wait a failed
	 * check left behind goes with it, in memory and on disk.
	 */
	public function testClearLicenseAlsoClearsTheWaitAFailedCheckLeft(): void
	{
		$deleted = [];
		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->method('delete')->willReturnCallback(function (string $key) use (&$deleted): bool {
			$deleted[] = 'memory ' . $key;

			return true;
		});
		$this->filesystem->method('deleteMandatory')->willReturnCallback(function (string $key) use (&$deleted): bool {
			$deleted[] = 'disk ' . $key;

			return true;
		});

		$this->assertTrue($this->cache()->clearLicense('license'));

		sort($deleted);
		$this->assertSame([
			'disk ' . self::PREFIX . ':license',
			'disk ' . self::PREFIX . ':license:pause',
			'memory ' . self::PREFIX . ':license',
			'memory ' . self::PREFIX . ':license:pause',
		], $deleted);
	}

	public function testALicensePauseIsStoredInMemoryAndOnDiskUnderItsOwnKey(): void
	{
		$key   = self::PREFIX . ':license:pause';
		$pause = ['until' => 1_800_000_300, 'reason' => 'Connection timed out'];

		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->expects($this->once())->method('set')->with($key, $pause, 300)->willReturn(true);
		$this->filesystem->expects($this->once())->method('setMandatory')->with($key, $pause, 300)->willReturn(true);

		$this->assertTrue($this->cache()->storeLicensePause('license', 1_800_000_300, 'Connection timed out', 300));
	}

	public function testALicensePauseReadsBackFromDiskWhenMemoryHasNone(): void
	{
		$key = self::PREFIX . ':license:pause';

		$this->apcu->method('isInstalled')->willReturn(true);
		$this->apcu->method('get')->willReturn(null);
		$this->filesystem->expects($this->once())->method('getMandatory')->with($key)
			->willReturn(['until' => 1_800_000_300, 'reason' => 'Connection timed out']);

		$this->assertSame(['until' => 1_800_000_300, 'reason' => 'Connection timed out'], $this->cache()->getLicensePause('license'));
	}

	public function testAnythingElseUnderThePauseKeyReadsAsNoPause(): void
	{
		$this->filesystem->method('getMandatory')->willReturnOnConsecutiveCalls(null, 'soon', ['until' => 'soon'], ['reason' => 'x']);

		$this->assertNull($this->cache()->getLicensePause('license'));
		$this->assertNull($this->cache()->getLicensePause('license'));
		$this->assertNull($this->cache()->getLicensePause('license'));
		$this->assertNull($this->cache()->getLicensePause('license'));
	}

	public function testPasswordResetUsesOneConfiguredLayerUnderItsOwnPrefix(): void
	{
		$key = self::PREFIX . ':' . IdentityCache::PREFIX_PASSWORD_RESET . ':tok';

		$this->apcu->method('isAvailable')->willReturn(true);
		$this->apcu->expects($this->once())->method('set')->with($key, ['email' => 'a@b.c'], 1800)->willReturn(true);
		$this->redis->method('isAvailable')->willReturn(true);
		$this->redis->expects($this->never())->method('set');
		$this->filesystem->method('isAvailable')->willReturn(true);
		$this->filesystem->expects($this->never())->method('set');

		$this->assertTrue($this->cache()->storePasswordReset('tok', ['email' => 'a@b.c'], 1800));
	}

	public function testPasswordResetReadFallsThroughTheConfiguredBackends(): void
	{
		$key = self::PREFIX . ':' . IdentityCache::PREFIX_PASSWORD_RESET . ':tok';

		$this->apcu->method('isAvailable')->willReturn(true);
		$this->apcu->expects($this->atLeastOnce())->method('get')->with($key)->willReturn(null);
		$this->filesystem->method('isAvailable')->willReturn(true);
		$this->filesystem->expects($this->atLeastOnce())->method('get')->with($key)->willReturn(['email' => 'a@b.c']);

		$this->assertSame(['email' => 'a@b.c'], $this->cache()->getPasswordReset('tok'));
	}

	public function testPasswordResetClearHitsEveryConfiguredBackend(): void
	{
		$key = self::PREFIX . ':' . IdentityCache::PREFIX_PASSWORD_RESET . ':tok';

		$this->apcu->method('isAvailable')->willReturn(true);
		$this->apcu->expects($this->once())->method('delete')->with($key)->willReturn(true);
		$this->filesystem->method('isAvailable')->willReturn(true);
		$this->filesystem->expects($this->once())->method('delete')->with($key)->willReturn(true);

		$this->assertTrue($this->cache()->clearPasswordReset('tok'));
	}
}
