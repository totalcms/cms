<?php

declare(strict_types=1);

namespace TotalCMS\CLI;

use Sentry\State\IsolationScope;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\Middleware\Development\SentryMiddleware;
use TotalCMS\Support\PathResolver;
use TotalCMS\Support\Version;
use TotalCMS\TotalCMS;

use function Sentry\captureException;
use function Sentry\configureIsolationScope;
use function Sentry\flush;

/**
 * CLI application bootstrap.
 *
 * Shared between the zip-install entry point (resources/bin/tcms)
 * and the Composer-install entry point (vendor/bin/tcms).
 */
class CliApplication
{
	/**
	 * Names of the commands extensions added, so a fatal error during one is
	 * tagged as the extension's (see tagCommand()).
	 *
	 * @var array<string,true>
	 */
	private static array $extensionCommands = [];

	/**
	 * Write to stderr without assuming the CLI SAPI.
	 *
	 * STDIN/STDOUT/STDERR are defined only under `cli`, so a bare
	 * `fwrite(STDERR, ...)` is a fatal ("Undefined constant STDERR") anywhere
	 * else — including the php-cgi crons some shared hosts run. That turned
	 * every warning path here into a crash on exactly the installs least able
	 * to diagnose it. The `php://stderr` wrapper works in any SAPI.
	 */
	private static function stderr(string $message): void
	{
		$handle = defined('STDERR') ? STDERR : fopen('php://stderr', 'wb');
		if ($handle === false) {
			return;
		}

		fwrite($handle, $message);
	}

	/**
	 * @SuppressWarnings("PHPMD.ExitExpression") the CLI entry point: a failed
	 *                                            bootstrap has no caller to return to
	 */
	public static function run(): void
	{
		// Auto-detect project root for Composer installs
		if (!defined('TCMS_PROJECT_ROOT')) {
			$vendorDir = dirname(PathResolver::packageRoot());
			if (basename($vendorDir) === 'totalcms' && basename(dirname($vendorDir)) === 'vendor') {
				define('TCMS_PROJECT_ROOT', dirname($vendorDir, 2));
			}
		}

		try {
			$totalcms = new TotalCMS(autoStartBuffer: false);
		} catch (\Throwable $e) {
			self::stderr("Error: Failed to initialize Total CMS.\n");
			self::stderr("This usually means no web request has been made yet to setup the environment.\n");
			self::stderr("Visit your Total CMS site in a browser first, then retry.\n");
			self::stderr($e->getMessage() . "\n");
			exit(1);
		}
		$totalcms->disableCache();

		// Commands are the operator's own hand: every write they make (and
		// every job or automation they drain) runs as the system actor.
		$totalcms->container()->get(ActorContext::class)->set(Actor::system());

		$app = new Application('Total CMS', Version::number());

		// Forward CLI/cron errors to Sentry. Without this, exceptions thrown
		// during a command (e.g. by `jobs:process` on cron) only ever reach
		// stderr — invisible in Sentry, which is wired solely into the web
		// request lifecycle.
		self::enableSentry($app, $totalcms);

		// Cron starts jobs:process every minute, mostly to find nothing. Loading
		// every extension is the largest part of starting up, and only a job
		// needs them, so look at the queue first.
		if (self::isIdleJobsRun(new ArgvInput(), $totalcms->container()->get(JobRepository::class))) {
			$app->addCommand(new Command\JobsProcessCommand($totalcms, idle: true));
			$app->run();

			return;
		}

		// Info & cache
		$app->addCommand(new Command\InfoCommand($totalcms));
		$app->addCommand(new Command\CheckCommand($totalcms));
		$app->addCommand(new Command\CacheClearCommand($totalcms));
		$app->addCommand(new Command\ImageWorksWarmCommand($totalcms));
		$app->addCommand(new Command\ImageWorksPruneCommand($totalcms));
		$app->addCommand(new Command\BackupListCommand($totalcms));
		$app->addCommand(new Command\BackupRestoreCommand($totalcms));
		$app->addCommand(new Command\DeployCommand($totalcms));
		$app->addCommand(new Command\JobsProcessCommand($totalcms));
		$app->addCommand(new Command\JobsRetryCommand($totalcms));
		$app->addCommand(new Command\AutomationsProcessCommand($totalcms));

		// MCP server status + local tool dispatch helper
		$app->addCommand(new Command\Mcp\McpStatusCommand($totalcms));
		$app->addCommand(new Command\Mcp\McpLocalKeyCommand($totalcms));
		$app->addCommand(new Command\Mcp\McpTestCommand($totalcms));

		// OAuth commands
		$app->addCommand(new Command\OAuth\OAuthSetupCommand($totalcms));
		$app->addCommand(new Command\OAuth\OAuthGcCommand($totalcms));

		// Commerce commands
		$app->addCommand(new Command\Commerce\CommerceInstallCommand($totalcms));
		$app->addCommand(new Command\Commerce\CommerceReconcileCommand($totalcms));

		// Search commands
		$app->addCommand(new Command\Search\SearchReindexCommand($totalcms));

		// Ratings, reviews and comments
		$app->addCommand(new Command\Engagement\EngagementRebuildCommand($totalcms));

		// Maintenance commands
		$app->addCommand(new Command\Maintenance\RepairFilesCommand($totalcms));
		$app->addCommand(new Command\Maintenance\RepairIndexCommand($totalcms));

		// Schema commands
		$app->addCommand(new Command\SchemaListCommand($totalcms));
		$app->addCommand(new Command\SchemaGetCommand($totalcms));
		$app->addCommand(new Command\SchemaExportCommand($totalcms));
		$app->addCommand(new Command\SchemaImportCommand($totalcms));
		$app->addCommand(new Command\SchemaLintCommand($totalcms));
		$app->addCommand(new Command\TwigCheckCommand($totalcms));
		$app->addCommand(new Command\SchemaDeleteCommand($totalcms));

		// Collection commands
		$app->addCommand(new Command\CollectionListCommand($totalcms));
		$app->addCommand(new Command\CollectionGetCommand($totalcms));
		$app->addCommand(new Command\CollectionCreateCommand($totalcms));
		$app->addCommand(new Command\CollectionQueryCommand($totalcms));
		$app->addCommand(new Command\CollectionExportCommand($totalcms));
		$app->addCommand(new Command\CollectionImportCommand($totalcms));
		$app->addCommand(new Command\CollectionConvertCommand($totalcms));
		$app->addCommand(new Command\CollectionUpdateCommand($totalcms));
		$app->addCommand(new Command\CollectionDeleteCommand($totalcms));

		// Access group commands
		$app->addCommand(new Command\AccessGroup\AccessGroupListCommand($totalcms));
		$app->addCommand(new Command\AccessGroup\AccessGroupGetCommand($totalcms));
		$app->addCommand(new Command\AccessGroup\AccessGroupSetCommand($totalcms));
		$app->addCommand(new Command\AccessGroup\AccessGroupPatchCommand($totalcms));

		// Object commands
		$app->addCommand(new Command\ObjectListCommand($totalcms));
		$app->addCommand(new Command\ObjectGetCommand($totalcms));
		$app->addCommand(new Command\ObjectCreateCommand($totalcms));
		$app->addCommand(new Command\ObjectPatchCommand($totalcms));
		$app->addCommand(new Command\ObjectExportCommand($totalcms));
		$app->addCommand(new Command\ObjectDeleteCommand($totalcms));

		// Deck commands
		$app->addCommand(new Command\DeckImportCommand($totalcms));

		// Feed / external imports
		$app->addCommand(new Command\RssImportCommand($totalcms));

		// JumpStart commands
		$app->addCommand(new Command\JumpStartExportCommand($totalcms));
		$app->addCommand(new Command\JumpStartImportCommand($totalcms));

		// Package commands
		$app->addCommand(new Command\PackageInstallCommand($totalcms));

		// Sync commands
		$app->addCommand(new Command\PushCommand($totalcms));
		$app->addCommand(new Command\PullCommand($totalcms));

		// Update commands
		$app->addCommand(new Command\UpdateCheckCommand($totalcms));
		$app->addCommand(new Command\UpdateApplyCommand($totalcms));
		$app->addCommand(new Command\UpdateRollbackCommand($totalcms));

		// Builder commands
		$app->addCommand(new Command\BuilderInitCommand($totalcms));
		$app->addCommand(new Command\BuilderFrontendCommand($totalcms));
		$app->addCommand(new Command\BuilderRoutesCommand($totalcms));
		$app->addCommand(new Command\BuilderHistoryCommand($totalcms));
		$app->addCommand(new Command\StarterExportCommand($totalcms));
		$app->addCommand(new Command\SetupAdminCommand($totalcms));

		// Skill commands
		$app->addCommand(new Command\Skill\SkillInstallCommand($totalcms));

		// Extension management commands
		$app->addCommand(new Command\Extension\ExtensionListCommand($totalcms));
		$app->addCommand(new Command\Extension\ExtensionEnableCommand($totalcms));
		$app->addCommand(new Command\Extension\ExtensionDisableCommand($totalcms));
		$app->addCommand(new Command\Extension\ExtensionRemoveCommand($totalcms));
		$app->addCommand(new Command\Extension\ExtensionPackageCommand($totalcms));
		$app->addCommand(new Command\Extension\ExtensionInstallCommand($totalcms));

		// Extension-provided commands (with collision protection)
		try {
			$extensionManager = $totalcms->container()->get(
				ExtensionManager::class
			);
			$extensionManager->discoverAndRegister();

			// Run the boot phase in CLI too. The TotalCMS constructor early-returns
			// for CLI (TotalCMS.php), so without this the CLI only ever ran the
			// register phase — leaving extension schema dirs, MCP tools, field
			// types, event listeners, and boot-time provisioning unwired. That made
			// CLI a reduced subset of HTTP: collection:import into an extension
			// schema threw "Schema type does not exist", mcp:status/mcp:test
			// couldn't see extension tools, and boot-provisioned collections were
			// empty until the first browser request. bootAll() registers no Slim
			// routes (it only fills in-memory lookup arrays the CLI never reads),
			// guards every wire with container->has(), and try/catches each boot(),
			// so it's safe here. Booting before command collection also means an
			// extension whose boot() fails is correctly excluded from getAllCommands().
			$extensionManager->bootAll();

			$coreNames = array_map(
				fn (string $name): string => $name,
				array_keys($app->all()),
			);

			foreach ($extensionManager->getAllCommands() as $command) {
				$name = $command->getName();
				if ($name !== null && in_array($name, $coreNames, true)) {
					self::stderr("Warning: Extension command '{$name}' blocked: conflicts with a core command.\n");

					continue;
				}
				$app->addCommand($command);
				if ($name !== null) {
					self::$extensionCommands[$name] = true;
				}
			}
		} catch (\Throwable $e) {
			self::stderr("Warning: Failed to load extension commands: {$e->getMessage()}\n");
		}

		$app->run();
	}

	/**
	 * Whether this is `jobs:process` with nothing ready to run. A queue that
	 * cannot be read is not idle: the normal run reports what is wrong with it.
	 */
	public static function isIdleJobsRun(InputInterface $input, JobRepository $jobs): bool
	{
		if ($input->getFirstArgument() !== 'jobs:process') {
			return false;
		}

		try {
			return !$jobs->hasRunnableJobs(JobRunner::MAX_RETRY_ATTEMPTS);
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Wire Sentry into the CLI when enabled. Symfony Console catches command
	 * exceptions and renders them to stderr without forwarding them anywhere,
	 * so a ConsoleEvents::ERROR listener is the seam that gets them to Sentry.
	 * Observability must never take the CLI down — a failed init is swallowed
	 * and the command runs on unreported.
	 */
	private static function enableSentry(Application $app, TotalCMS $totalcms): void
	{
		if (!$totalcms->config->sentry) {
			return;
		}

		try {
			// cli: true surfaces DI/container failures that the web context
			// ignores as bot-during-upload noise — on cron they're real bugs.
			SentryMiddleware::initSentry(cli: true);

			// The error listener needs symfony/event-dispatcher — an OPTIONAL
			// Console dependency that a slim (--no-dev) install can lack. A
			// missing class here would otherwise fatal EVERY command with a
			// silent 255, so guard on it: no dispatcher means no CLI error
			// reporting, but the command still runs. (This is the promise the
			// docblock makes — observability must never take the CLI down.)
			if (class_exists(EventDispatcher::class)) {
				$app->setDispatcher(self::sentryErrorDispatcher());
			}
		} catch (\Throwable) {
			return;
		}
	}

	/**
	 * Event dispatcher that captures command errors to Sentry, then flushes —
	 * the transport is async and this process is about to exit, so an explicit
	 * flush is required or the event is lost.
	 *
	 * The CLI context and command name are tagged when the command starts, not
	 * when it fails: a fatal error (memory, time limit) never reaches the ERROR
	 * listener, and Sentry's shutdown handler reports it with whatever the
	 * scope holds by then (TOTAL-CMS-RM, -RQ arrived with no command).
	 */
	public static function sentryErrorDispatcher(): EventDispatcher
	{
		$dispatcher = new EventDispatcher();

		$dispatcher->addListener(ConsoleEvents::COMMAND, static function (ConsoleCommandEvent $event): void {
			self::tagCommand($event->getCommand());
		});

		$dispatcher->addListener(ConsoleEvents::ERROR, static function (ConsoleErrorEvent $event): void {
			self::tagCommand($event->getCommand());
			captureException($event->getError());
			flush();
		});

		return $dispatcher;
	}

	private static function tagCommand(?ConsoleCommand $command): void
	{
		configureIsolationScope(static function (IsolationScope $scope) use ($command): void {
			$scope->setTag('context', 'cli');

			$name = $command?->getName();
			if ($name !== null) {
				$scope->setTag('command', $name);
				$scope->setTag(SentryMiddleware::COMMAND_SOURCE_TAG, isset(self::$extensionCommands[$name]) ? 'extension' : 'core');
			}
		});
	}
}
