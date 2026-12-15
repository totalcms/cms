<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\JobQueueUpkeep;
use TotalCMS\Factory\LoggerFactory;

test('upkeep prunes the queue by the given age and sweeps the file history', function (): void {
	$jobs = $this->createMock(JobRepository::class);
	$jobs->expects($this->once())->method('maintenance')->with(15)->willReturn(['pruned' => 2, 'vacuumed' => true]);

	$fileBackups = $this->createMock(FileBackupStore::class);
	$fileBackups->expects($this->once())->method('sweep')->willReturn(0);

	$loggers = $this->createMock(LoggerFactory::class);
	$loggers->method('channelLogger')->willReturn(new NullLogger());

	expect((new JobQueueUpkeep($jobs, $fileBackups, $loggers))->run(15))->toBe(['pruned' => 2, 'vacuumed' => true]);
});
