<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\JobQueueUpkeep;
use TotalCMS\Domain\Storage\FileLock;
use TotalCMS\Factory\LoggerFactory;

test('upkeep prunes the queue by the given age, and sweeps the file history, unused lock files and unused image renders', function (): void {
	$jobs = $this->createMock(JobRepository::class);
	$jobs->expects($this->once())->method('maintenance')->with(15)->willReturn(['pruned' => 2, 'vacuumed' => true]);

	$fileBackups = $this->createMock(FileBackupStore::class);
	$fileBackups->expects($this->once())->method('sweep')->willReturn(0);

	$imageCache = $this->createMock(ImageCacheService::class);
	$imageCache->expects($this->once())->method('sweep')->willReturn(0);

	$loggers = $this->createStub(LoggerFactory::class);
	$loggers->method('channelLogger')->willReturn(new NullLogger());

	$datadir = sys_get_temp_dir() . '/tcms-upkeep-' . uniqid();
	$locks   = new FileLock($datadir);
	$locks->withRecordLock('orders', 'order-1', static fn (): bool => true);
	$unused = $datadir . '/' . FileLock::lockPath('orders/order-1');
	expect(is_file($unused))->toBeTrue();

	try {
		expect((new JobQueueUpkeep($jobs, $fileBackups, $locks, $imageCache, $loggers))->run(15))->toBe(['pruned' => 2, 'vacuumed' => true])
			->and(is_file($unused))->toBeFalse();
	} finally {
		recursiveDelete($datadir, [], true);
	}
});
