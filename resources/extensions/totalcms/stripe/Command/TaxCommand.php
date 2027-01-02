<?php

declare(strict_types=1);

namespace TotalCMS\Bundled\Stripe\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TotalCMS\Bundled\Stripe\StripeProvider;
use TotalCMS\Domain\Commerce\Payment\Service\TaxSetupChecker;

/**
 * tcms stripe:tax.
 *
 * Says whether Stripe Tax is ready on the account the site charges with.
 *
 * A store that leaves the tax to Stripe depends on things set up at Stripe,
 * not here: its tax settings, and a registration for each place tax is
 * collected. When they are missing a checkout still goes through, without
 * tax, so nothing on the site says anything is wrong. This asks Stripe and
 * says it in plain words. It reads; it changes nothing.
 */
final class TaxCommand extends Command
{
	/**
	 * @param \Closure(): TaxSetupChecker $checker resolved when the command runs: the container is still being built when the extension registers
	 */
	public function __construct(
		private readonly StripeProvider $provider,
		private readonly \Closure $checker,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void
	{
		$this
			->setName('stripe:tax')
			->setDescription('Check that Stripe Tax is ready to work out the tax on orders')
			->setHelp(
				"With Tax Worked Out By set to \"The payment provider, when it can\" in Settings → Commerce, Stripe works out the tax\n"
				. "on each order and adds it when the buyer pays. That needs two things set up at Stripe: its tax settings\n"
				. "(your head office address), and a registration for each place you collect tax.\n\n"
				. "If they are missing a buyer can still pay, but is charged no tax, and nothing on the site says so.\n"
				. "This asks Stripe, with the key of the mode the extension is in, and says what it found. It changes nothing.\n"
				. 'Check Tax Setup in Settings → Commerce does the same.'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$report = ($this->checker)()->report($this->provider);

		foreach ($report->lines as $line) {
			$output->writeln('  ' . ($line->ok ? '<info>✓</info>' : '<comment>!</comment>') . ' ' . $line->text);
		}

		$output->writeln('');
		$output->writeln($report->ready
			? 'Ready: Stripe works out the tax on an order paid with Stripe.'
			: 'Not ready: until the above is done, a buyer can still pay, but is charged no tax.');

		return $report->ready ? Command::SUCCESS : Command::FAILURE;
	}
}
