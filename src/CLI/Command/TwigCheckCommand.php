<?php

declare(strict_types=1);

namespace TotalCMS\CLI\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatStore;

/**
 * `tcms twig:check` — find what the site's templates use that Twig 4
 * (Total CMS 3.8) will refuse. Scans every template, then lists those issues
 * with the ones renders recorded (a macro called with the wrong arguments only
 * shows when its page renders). Fails when there is anything to fix, so it can
 * gate a deploy.
 */
class TwigCheckCommand extends BaseCommand
{
	#[\Override]
	protected function configure(): void
	{
		parent::configure();
		$this
			->setName('twig:check')
			->setDescription('Check templates for Twig features that stop working in Total CMS 3.8 (Twig 4)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$container = $this->totalcms->container();
		$scan      = $container->get(TwigCompatScanner::class)->scan();
		$issues    = $container->get(TwigCompatStore::class)->issues();

		if ($this->isJson($input)) {
			$output->writeln((string)json_encode([
				'scanned' => $scan['scanned'],
				'issues'  => array_map(static fn (TwigCompatIssue $issue): array => $issue->toArray(), $issues),
				'passed'  => $issues === [],
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

			return $issues === [] ? Command::SUCCESS : Command::FAILURE;
		}

		$output->writeln("Checked {$scan['scanned']} templates.");
		if ($issues === []) {
			$output->writeln('<info>✓ Nothing found that Twig 4 will refuse.</info>');

			return Command::SUCCESS;
		}

		$current = null;
		foreach ($issues as $issue) {
			if ($issue->template !== $current) {
				$current = $issue->template;
				$output->writeln('');
				$output->writeln('<comment>' . ($issue->isStringTemplate() ? 'Twig text rendered by a page' : $issue->template) . '</comment>');
			}
			$where   = $issue->line > 0 ? "line {$issue->line}" : '';
			$seen    = $issue->source === TwigCompatIssue::SOURCE_RENDER
				? ' (seen ' . $issue->count . 'x' . ($issue->path !== '' ? ' on ' . $issue->path : '') . ')'
				: '';
			$output->writeln("  {$where}  " . str_replace('Since twig/twig ', 'Twig ', $issue->message) . $seen);
		}

		$templates = count(array_unique(array_map(static fn (TwigCompatIssue $issue): string => $issue->template, $issues)));
		$output->writeln('');
		$output->writeln("<error>" . count($issues) . " issue(s) in {$templates} template(s).</error> See https://docs.totalcms.co/twig/twig-4/");

		return Command::FAILURE;
	}
}
