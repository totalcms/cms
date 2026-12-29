<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command\Engagement;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\CLI\Command\BaseCommand;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\EngagementAggregator;
use TotalCMS\Domain\Engagement\Service\EngagementCollections;

/**
 * Count the reviews and comments again and store the numbers on the objects
 * they are about.
 *
 * The numbers are kept as reviews and comments are saved, so this is for
 * what happens behind the site's back: a restored backup, files edited or
 * removed by hand, a lowered `max`.
 */
class EngagementRebuildCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('engagement:rebuild')
			->setAliases(['ratings:rebuild', 'comments:rebuild'])
			->setDescription('Recount the reviews and comments of a collection and store the totals on their objects')
			->addArgument('collection', InputArgument::OPTIONAL, 'Id of a reviews or comments collection (omit and use --all for every one)')
			->addOption('all', null, InputOption::VALUE_NONE, 'Rebuild every reviews and comments collection')
			->addOption('prune', null, InputOption::VALUE_NONE, 'Delete the reviews and comments whose object no longer exists');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$container   = $this->totalcms->container();
		$collections = $container->get(EngagementCollections::class);
		$collection  = trim((string)($input->getArgument('collection') ?? ''));

		if ($collection === '' && !$input->getOption('all')) {
			return $this->outputError($input, $output, 'Specify a collection or --all.');
		}
		if ($collection !== '' && !$collections->kindOf($collection) instanceof EngagementKind) {
			return $this->outputError($input, $output, "Not a reviews or comments collection: {$collection}");
		}

		$aggregator = $container->get(EngagementAggregator::class);
		$prune      = (bool)$input->getOption('prune');
		$reports    = [];
		foreach ($collection !== '' ? [$collection] : $collections->all() as $id) {
			$report       = $aggregator->rebuildCollection($id, $prune);
			$reports[$id] = [
				'updated'   => $report->updated,
				'unchanged' => $report->unchanged,
				'orphans'   => $report->orphans,
				'pruned'    => $report->pruned,
			];
		}

		return $this->outputData($input, $output, ['collections' => $reports]);
	}

	/** @param array<string,mixed>|list<mixed> $data */
	#[\Override]
	protected function renderHuman(InputInterface $input, OutputInterface $output, array $data): void
	{
		$reports = is_array($data['collections'] ?? null) ? $data['collections'] : [];
		if ($reports === []) {
			$output->writeln('<comment>This site has no reviews or comments collections.</comment>');

			return;
		}

		$left = 0;
		foreach ($reports as $id => $report) {
			$orphans = $report['orphans'] === 1 ? '1 orphan' : "{$report['orphans']} orphans";
			if ($input->getOption('prune') && $report['orphans'] > 0) {
				$orphans .= ", {$report['pruned']} removed";
			}
			$left += $report['orphans'] - $report['pruned'];

			$output->writeln("  {$id}: {$report['updated']} updated, {$report['unchanged']} unchanged, {$orphans}");
		}

		if ($left > 0) {
			$output->writeln('');
			$output->writeln('<comment>An orphan is a review or comment whose object no longer exists. Run again with --prune to delete them.</comment>');
		}
	}
}
