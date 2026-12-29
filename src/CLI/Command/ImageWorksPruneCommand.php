<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Support\Config;

/**
 * Clear the ImageWorks renders nobody has asked for in a number of days.
 * The command only parses options and prints; ImageCacheService does the
 * work, the same work as the Image Cache page and the daily clearing.
 */
class ImageWorksPruneCommand extends BaseCommand
{
	private const int DEFAULT_DAYS = 30;

	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('imageworks:prune')
			->setDescription('Clear the ImageWorks renders nobody has requested in a number of days')
			->addArgument('collection', InputArgument::OPTIONAL, 'Collection ID (default: every collection)')
			->addOption('days', null, InputOption::VALUE_REQUIRED, 'Clear renders unused for this many days (default: the imageworks.cacheUnusedDays setting, or 30)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Count what would be cleared, clear nothing');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$container  = $this->totalcms->container();
		$argument   = $input->getArgument('collection');
		$collection = is_string($argument) && $argument !== '' ? $argument : null;
		$dryRun     = (bool)$input->getOption('dry-run');

		$days = $input->getOption('days');
		if ($days === null) {
			$setting = (int)($container->get(Config::class)->imageworks['cacheUnusedDays'] ?? 0);
			$days    = $setting > 0 ? $setting : self::DEFAULT_DAYS;
		} elseif (!is_string($days) || !ctype_digit($days) || (int)$days < 1) {
			return $this->outputError($input, $output, '--days must be a whole number of 1 or more.');
		}

		try {
			$result = $container->get(ImageCacheService::class)->clearUnused((int)$days, $collection, $dryRun);
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->outputError($input, $output, $e->getMessage());
		}

		$this->outputData($input, $output, [
			'days'           => $result['days'],
			'dryRun'         => $dryRun,
			'files'          => $result['files'],
			'bytes'          => $result['bytes'],
			'collections'    => $result['collections'],
			'recordingSince' => gmdate('c', $result['since']),
			'readyAt'        => gmdate('c', $result['ready_at']),
			'errors'         => $result['errors'],
		]);

		return $result['errors'] === [] ? Command::SUCCESS : Command::FAILURE;
	}

	/**
	 * @param array<string,mixed>|list<mixed> $data
	 */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		/** @var array{days: int, dryRun: bool, files: int, bytes: int, collections: array<string,array{files: int, bytes: int}>, recordingSince: string, readyAt: string, errors: list<string>} $report */
		$report = $data;
		foreach ($report['collections'] as $name => $cleared) {
			$output->writeln(OutputFormatter::escape(sprintf('  %-30s %8d files %10s', $name, $cleared['files'], self::megabytes($cleared['bytes']))));
		}

		$output->writeln(sprintf(
			'%s %d render%s unused for %d days (%s).',
			$report['dryRun'] ? 'Would clear' : 'Cleared',
			$report['files'],
			$report['files'] === 1 ? '' : 's',
			$report['days'],
			self::megabytes($report['bytes']),
		));

		// Before then nothing can be found: say so, or 0 reads as a clean cache.
		$readyAt = (int)strtotime($report['readyAt']);
		if ($readyAt > time()) {
			$output->writeln(sprintf(
				'This site has recorded which renders it serves since %s, so none can be found unused for %d days before %s.',
				date('Y-m-d', (int)strtotime($report['recordingSince'])),
				$report['days'],
				date('Y-m-d', $readyAt),
			));
		}

		foreach ($report['errors'] as $error) {
			$output->writeln('<error>' . OutputFormatter::escape($error) . '</error>');
		}
	}

	private static function megabytes(int $bytes): string
	{
		return number_format($bytes / 1024 / 1024, 1) . ' MB';
	}
}
