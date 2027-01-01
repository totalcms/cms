<?php

namespace TotalCMS;

use DI\Container;
use Monolog\Level;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Slim\ResponseEmitter;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Backup\Service\BackupStore;
use TotalCMS\Domain\Backup\Service\FileBackupStore;
use TotalCMS\Domain\Backup\Service\ObjectRestorer;
use TotalCMS\Domain\Buffer\BufferController;
use TotalCMS\Domain\Builder\Exception\PageResponseException;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Collection\Service\CollectionReferences;
use TotalCMS\Domain\Collection\Service\CollectionRemover;
use TotalCMS\Domain\Export\Service\CollectionZipper;
use TotalCMS\Domain\Export\Service\ObjectZipper;
use TotalCMS\Domain\Import\CsvImporter;
use TotalCMS\Domain\Import\DeckCsvImporter;
use TotalCMS\Domain\Import\DeckJsonImporter;
use TotalCMS\Domain\Import\JsonImporter;
use TotalCMS\Domain\Import\RssImporter;
use TotalCMS\Domain\Index\Service\IndexBuilder;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Index\Service\IndexSearcher;
use TotalCMS\Domain\JobQueue\Service\JobRunner;
use TotalCMS\Domain\JumpStart\Service\JumpStartExporter;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Object\Service\ObjectCloner;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Object\Service\ObjectPropertyIncrementer;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Service\DeckItemFetcher;
use TotalCMS\Domain\Property\Service\DeckItemRemover;
use TotalCMS\Domain\Property\Service\DeckItemSaver;
use TotalCMS\Domain\Property\Service\DeckItemUpdater;
use TotalCMS\Domain\Property\Service\FilePathResolver;
use TotalCMS\Domain\Property\Service\FileSaver;
use TotalCMS\Domain\Property\Service\ImageSaver;
use TotalCMS\Domain\Property\Service\PropertyFetcher;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLinter;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Schema\Service\SchemaRemover;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\Service\SessionBootstrap;
use TotalCMS\Domain\Sitemap\Service\SitemapBuilder;
use TotalCMS\Domain\Sync\Service\SyncService;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Domain\Update\Service\UpdateApplier;
use TotalCMS\Domain\Update\Service\UpdateChecker;
use TotalCMS\Domain\Update\Service\UpdateDownloader;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\ContainerFactory;

/**
 * Entry point for Total CMS PHP API.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
class TotalCMS
{
	/** Matches a Stacks page gated by the Protect extension's Twig function. */
	private const string PAGE_GATE = '/\{\{-?\s*protect_page\s*\(/';

	private BufferController $buffer;
	private readonly Container $container;
	private TwigEngine $twigEngine;
	private readonly LoggerInterface $logger;
	private readonly CacheManager $cacheManager;
	private PhpSession $session;
	private AccessManager $access;
	public Config $config;

	/** @SuppressWarnings("PHPMD.BooleanArgumentFlag") */
	public function __construct(bool $autoStartBuffer = true)
	{
		// Build PHP-DI Container instance (with compilation in prod)
		$this->container = ContainerFactory::build();

		$loggerFactory = $this->container->get(LoggerFactory::class);
		$this->logger  = $loggerFactory->channelLogger(LogChannel::Twig);

		// Initialize services needed for both CLI and web
		$this->cacheManager = $this->container->get(CacheManager::class);
		$this->config       = $this->container->get(Config::class);

		// CLI mode, no need to start the session or buffer
		if (PHP_SAPI === 'cli' && !self::isPreview()) {
			return;
		}

		$preservedSessionData = [];
		$sessionStarted       = false;

		try {
			// Close a session the host page already opened before PhpSession starts
			$sessionBootstrap     = $this->container->get(SessionBootstrap::class);
			$preservedSessionData = $sessionBootstrap->resolveConflict(
				$this->config->session['conflictStrategy'] ?? SessionBootstrap::PRESERVE,
				(string)($this->config->session['save_path'] ?? ''),
			);

			$this->session = $this->container->get(PhpSession::class);
			$this->access  = $this->container->get(AccessManager::class);

			// Start session and restore data if needed
			if (!self::isPreview()) {
				$this->session->start();
				$sessionStarted = true;

				if ($preservedSessionData !== []) {
					$sessionBootstrap->restore($this->session, $preservedSessionData);
				}
			}

			$this->buffer     = $this->container->get(BufferController::class);
			$this->twigEngine = $this->container->get(TwigEngine::class);
		} catch (\Throwable $th) {
			$this->logger->error($th->getMessage(), ['exception' => $th]);
		}

		// Discover and boot extensions so their Twig functions/filters/globals,
		// schemas, field types, and event listeners are available on the public API
		// (Stacks frontend). The Slim admin app and CLI run their own bootstrap;
		// the manager guards against double-init.
		try {
			$extensionManager = $this->container->get(Domain\Extension\Service\ExtensionManager::class);
			$extensionManager->discoverAndRegister();
			$extensionManager->bootAll();
		} catch (\Throwable $th) {
			$this->logger->error('Extension bootstrap failed: ' . $th->getMessage(), ['exception' => $th]);
		}

		// Start session if it wasn't started during preservation
		if (!self::isPreview() && !$sessionStarted) {
			$this->session->start();
		}

		if ($autoStartBuffer) {
			$this->startBuffer();
		}
	}

	// ---------------------------------------------------------------------------------
	// Public methods to access Total CMS services
	// ---------------------------------------------------------------------------------
	public function container(): Container
	{
		return $this->container;
	}

	public function collectionLister(): CollectionLister
	{
		return $this->container->get(CollectionLister::class);
	}

	public function collectionFetcher(): CollectionFetcher
	{
		return $this->container->get(CollectionFetcher::class);
	}

	/**
	 * Get the collection remover for deleting a collection's settings.
	 *
	 * Usage:
	 *   $totalcms->collectionRemover()->deleteCollection('old-news');
	 */
	public function collectionRemover(): CollectionRemover
	{
		return $this->container->get(CollectionRemover::class);
	}

	/**
	 * What still points at a collection: Data Views, owner/access collection
	 * settings, the public registration list.
	 */
	public function collectionReferences(): CollectionReferences
	{
		return $this->container->get(CollectionReferences::class);
	}

	public function indexReader(): IndexReader
	{
		return $this->container->get(IndexReader::class);
	}

	public function indexSearcher(): IndexSearcher
	{
		return $this->container->get(IndexSearcher::class);
	}

	public function objectFetcher(): ObjectFetcher
	{
		return $this->container->get(ObjectFetcher::class);
	}

	public function propertyFetcher(): PropertyFetcher
	{
		return $this->container->get(PropertyFetcher::class);
	}

	public function jobRunner(): JobRunner
	{
		return $this->container->get(JobRunner::class);
	}

	/**
	 * Get the email service for sending emails via configured mailer templates.
	 *
	 * Usage:
	 *   $result = $totalcms->mailer()->sendEmail('error-notification', ['error' => $message]);
	 */
	public function mailer(): EmailService
	{
		return $this->container->get(EmailService::class);
	}

	/**
	 * Get the deck item saver for adding items to deck properties.
	 *
	 * Usage:
	 *   $totalcms->deckItemSaver()->saveDeckItem('users', $userId, 'deposits', $itemId, $itemData);
	 */
	public function deckItemSaver(): DeckItemSaver
	{
		return $this->container->get(DeckItemSaver::class);
	}

	/**
	 * Get the deck item updater for updating existing deck items.
	 *
	 * Usage:
	 *   $totalcms->deckItemUpdater()->updateDeckItem('users', $userId, 'deposits', $itemId, $itemData);
	 */
	public function deckItemUpdater(): DeckItemUpdater
	{
		return $this->container->get(DeckItemUpdater::class);
	}

	/**
	 * Get the deck item remover for deleting deck items.
	 *
	 * Usage:
	 *   $totalcms->deckItemRemover()->removeDeckItem('users', $userId, 'deposits', $itemId);
	 */
	public function deckItemRemover(): DeckItemRemover
	{
		return $this->container->get(DeckItemRemover::class);
	}

	/**
	 * Get the deck item fetcher for retrieving specific deck items.
	 *
	 * Usage:
	 *   $item = $totalcms->deckItemFetcher()->fetchDeckItem('users', $userId, 'deposits', $itemId);
	 */
	public function deckItemFetcher(): DeckItemFetcher
	{
		return $this->container->get(DeckItemFetcher::class);
	}

	/**
	 * Get the object saver for creating new objects.
	 *
	 * Usage:
	 *   $object = $totalcms->objectSaver()->saveObject('blog', ['id' => 'my-post', 'title' => 'Hello']);
	 */
	public function objectSaver(): ObjectSaver
	{
		return $this->container->get(ObjectSaver::class);
	}

	/**
	 * Get the object updater for updating existing objects.
	 *
	 * Usage:
	 *   $object = $totalcms->objectUpdater()->updateObject('blog', 'my-post', ['title' => 'Updated Title']);
	 */
	public function objectUpdater(): ObjectUpdater
	{
		return $this->container->get(ObjectUpdater::class);
	}

	/**
	 * Get the object patcher for merging changes into existing objects.
	 *
	 * Unlike objectUpdater(), which replaces the whole object, this merges the
	 * given keys over what is already stored.
	 *
	 * Usage:
	 *   $object = $totalcms->objectPatcher()->patchObject('blog', 'my-post', ['title' => 'New Title']);
	 */
	public function objectPatcher(): ObjectPatcher
	{
		return $this->container->get(ObjectPatcher::class);
	}

	/**
	 * Get the object remover for deleting objects.
	 *
	 * Usage:
	 *   $totalcms->objectRemover()->removeObject('blog', 'my-post');
	 */
	public function objectRemover(): ObjectRemover
	{
		return $this->container->get(ObjectRemover::class);
	}

	public function backupStore(): BackupStore
	{
		return $this->container->get(BackupStore::class);
	}

	public function fileBackupStore(): FileBackupStore
	{
		return $this->container->get(FileBackupStore::class);
	}

	public function objectRestorer(): ObjectRestorer
	{
		return $this->container->get(ObjectRestorer::class);
	}

	/**
	 * Get the object cloner for duplicating objects.
	 *
	 * Usage:
	 *   $clonedObject = $totalcms->objectCloner()->cloneObject('blog', 'my-post', 'my-post-copy');
	 */
	public function objectCloner(): ObjectCloner
	{
		return $this->container->get(ObjectCloner::class);
	}

	/**
	 * Get the property incrementer for incrementing/decrementing numeric properties.
	 *
	 * Usage:
	 *   $result = $totalcms->propertyIncrementer()->incrementProperty('products', 'item-1', 'stock', 5);
	 *   $result = $totalcms->propertyIncrementer()->decrementProperty('products', 'item-1', 'stock', 1);
	 */
	public function propertyIncrementer(): ObjectPropertyIncrementer
	{
		return $this->container->get(ObjectPropertyIncrementer::class);
	}

	/**
	 * Get the schema fetcher for retrieving schema definitions.
	 *
	 * Usage:
	 *   $schema = $totalcms->schemaFetcher()->fetchSchema('blog');
	 */
	public function schemaFetcher(): SchemaFetcher
	{
		return $this->container->get(SchemaFetcher::class);
	}

	/**
	 * Get the schema lister for listing available schemas.
	 *
	 * Usage:
	 *   $schemas = $totalcms->schemaLister()->listSchemas();
	 */
	public function schemaLister(): SchemaLister
	{
		return $this->container->get(SchemaLister::class);
	}

	/**
	 * Get the schema remover for deleting custom schemas.
	 *
	 * Usage:
	 *   $totalcms->schemaRemover()->deleteSchema('old-schema');
	 */
	public function schemaRemover(): SchemaRemover
	{
		return $this->container->get(SchemaRemover::class);
	}

	/**
	 * Get the schema linter for validating stored schemas without saving.
	 *
	 * Usage:
	 *   $result = $totalcms->schemaLinter()->lint('blog');
	 */
	public function schemaLinter(): SchemaLinter
	{
		return $this->container->get(SchemaLinter::class);
	}

	/**
	 * Get the index builder for rebuilding collection indexes.
	 *
	 * Usage:
	 *   $totalcms->indexBuilder()->rebuildIndex('blog');
	 */
	public function indexBuilder(): IndexBuilder
	{
		return $this->container->get(IndexBuilder::class);
	}

	/**
	 * Get the file saver for programmatically saving files.
	 *
	 * Usage:
	 *   $totalcms->fileSaver()->saveFile('documents', 'doc-id', 'file', $uploadedFile);
	 */
	public function fileSaver(): FileSaver
	{
		return $this->container->get(FileSaver::class);
	}

	/**
	 * Get the image saver for programmatically saving images.
	 *
	 * Usage:
	 *   $totalcms->imageSaver()->saveImage('gallery', 'gallery-id', 'image', $uploadedFile);
	 */
	public function imageSaver(): ImageSaver
	{
		return $this->container->get(ImageSaver::class);
	}

	public function cacheManager(): CacheManager
	{
		return $this->cacheManager;
	}

	public function licenseValidator(): LicenseValidator
	{
		return $this->container->get(LicenseValidator::class);
	}

	public function editionFeatures(): EditionFeatureService
	{
		return $this->container->get(EditionFeatureService::class);
	}

	public function jumpStartExporter(): JumpStartExporter
	{
		return $this->container->get(JumpStartExporter::class);
	}

	public function jumpStartImporter(): JumpStartImporter
	{
		return $this->container->get(JumpStartImporter::class);
	}

	public function syncService(): SyncService
	{
		return $this->container->get(SyncService::class);
	}

	public function updateChecker(): UpdateChecker
	{
		return $this->container->get(UpdateChecker::class);
	}

	public function updateDownloader(): UpdateDownloader
	{
		return $this->container->get(UpdateDownloader::class);
	}

	public function updateApplier(): UpdateApplier
	{
		return $this->container->get(UpdateApplier::class);
	}

	public function collectionZipper(): CollectionZipper
	{
		return $this->container->get(CollectionZipper::class);
	}

	public function objectZipper(): ObjectZipper
	{
		return $this->container->get(ObjectZipper::class);
	}

	public function jsonImporter(): JsonImporter
	{
		return $this->container->get(JsonImporter::class);
	}

	public function csvImporter(): CsvImporter
	{
		return $this->container->get(CsvImporter::class);
	}

	public function deckJsonImporter(): DeckJsonImporter
	{
		return $this->container->get(DeckJsonImporter::class);
	}

	public function deckCsvImporter(): DeckCsvImporter
	{
		return $this->container->get(DeckCsvImporter::class);
	}

	public function rssImporter(): RssImporter
	{
		return $this->container->get(RssImporter::class);
	}

	public function schemaSaver(): SchemaSaver
	{
		return $this->container->get(SchemaSaver::class);
	}

	public function indexQueryService(): IndexQueryService
	{
		return $this->container->get(IndexQueryService::class);
	}

	/**
	 * Create a logger for custom scripts.
	 *
	 * Logs will appear in the Log Analyzer in the admin dashboard.
	 *
	 * @param string $name The logger name (used as channel and filename)
	 * @param bool $console Also output to console (useful for CLI scripts)
	 * @param Level|null $level Log level (null uses system default)
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function createLogger(string $name, bool $console = false, ?Level $level = null): LoggerInterface
	{
		$loggerFactory = $this->container->get(LoggerFactory::class);

		$loggerFactory->addFileHandler($name . '.log', level: $level);

		if ($console) {
			$consoleLevel = ($level === Level::Debug) ? Level::Debug : Level::Info;
			$loggerFactory->addConsoleHandler($consoleLevel);
		}

		return $loggerFactory->createLogger($name);
	}

	// ---------------------------------------------------------------------------------
	// Public methods for page access
	// ---------------------------------------------------------------------------------

	/**
	 * @SuppressWarnings("PHPMD.ExitExpression")
	 *
	 * @param string|array<string> $groups
	 */
	public function restrictPageAccess(array|string $groups = [], string $collection = '', ?string $customLoginUrl = null): void
	{
		$restricted = $this->access->restrictPageAccess($groups, $collection, $customLoginUrl);
		if ($restricted) {
			$this->endBuffer();
			exit(0);
		}
	}

	public function isUserLoggedIn(string $collection = ''): bool
	{
		return $this->access->userLoggedIn($collection);
	}

	/** @return array<string,mixed> */
	public function userData(): array
	{
		return $this->access->publicUserData();
	}

	/**
	 * Disable browser caching for authenticated users.
	 * Call this at the top of pages that should not be cached when a user is logged in.
	 * This prevents stale cached pages from being shown after logout.
	 */
	public function noCacheIfAuthenticated(string $collection = ''): void
	{
		if ($this->access->userLoggedIn($collection)) {
			header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
			header('Pragma: no-cache');
			header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
		}
	}

	// ---------------------------------------------------------------------------------
	// Public methods for buffer control and Twig rendering
	// ---------------------------------------------------------------------------------

	public function startBuffer(): void
	{
		$this->buffer->start();
	}

	public function endBuffer(): void
	{
		$this->buffer->end();
	}

	/**
	 * Clear all caches.
	 *
	 * @return array<string,array<string,mixed>> Results per cache backend
	 */
	public function clearCache(): array
	{
		return $this->cacheManager->clearAllCaches();
	}

	/**
	 * Disable cache reads for the current process.
	 * Useful for CLI scripts that need fresh data on every read.
	 * This is in-memory only and does not affect other processes (e.g., web server).
	 *
	 * Note: Cache writes still occur to warm shared caches with fresh data.
	 */
	public function disableCache(): void
	{
		$this->cacheManager->disableCache();
	}

	/**
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 * @SuppressWarnings("PHPMD.Superglobals")
	 *
	 * @param array<mixed> $data
	 */
	public function processBufferMacros(array $data = [], bool $restartBuffer = false): string
	{
		$content = $restartBuffer ? $this->buffer->get() : $this->buffer->end();

		try {
			return $this->twigEngine->renderString($content, $data);
		} catch (\Throwable $th) {
			$answer = PageResponseException::find($th);
			if ($answer instanceof PageResponseException) {
				$this->sendResponse($answer->response);
			}

			$scriptName  = $_SERVER['SCRIPT_NAME'] ?? '';
			$debuggerUrl = $this->config->api . '/admin/utils/twig-debugger?filepath=' . $scriptName;
			$error       = sprintf('Twig Error: %s <a href="%s">Check in Debugger</a>', $th->getMessage(), $debuggerUrl);
			$error       = HTMLUtils::element('p', $error, ['class' => 'cms-twig-error']);

			$this->logger->error(sprintf('%s: %s', $error, $th->getTraceAsString()));

			// The fallback below prints the page's source, which is the content a
			// gate is hiding and may hold the passcode. The gate never finished,
			// so a gated page shows the error alone.
			if (preg_match(self::PAGE_GATE, $content) === 1) {
				if (!headers_sent()) {
					http_response_code(500);
				}

				return $error;
			}

			$content = str_contains($content, '<body>') ? str_replace('<body>', '<body>' . $error, $content) : $error . $content;
		}

		return $content;
	}

	/**
	 * Send a response in place of the buffered page. Nothing has reached the
	 * browser yet: the page is held in the buffer until its Twig has rendered.
	 *
	 * @SuppressWarnings("PHPMD.ExitExpression")
	 */
	private function sendResponse(ResponseInterface $response): never
	{
		$this->buffer->end();
		new ResponseEmitter()->emit($response);

		exit(0);
	}

	/** @param array<mixed> $data */
	public function processMacros(string $templateName, array $data = []): string
	{
		try {
			return $this->twigEngine->render($templateName, $data);
		} catch (\Throwable $th) {
			$error = sprintf('processMacros: %s: %s', $th->getMessage(), $th->getTraceAsString());
			$this->logger->error($error);

			return '';
		}
	}

	/** @SuppressWarnings("PHPMD.Superglobals") */
	public static function isPreview(): bool
	{
		// Stacks internal PHP server
		$environment = $_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV');

		return $environment === 'preview' || PHP_SAPI === 'cli-server';
	}

	/** @param array<string,string> $options */
	public function sitemapForCollection(string $collection, array $options = []): string
	{
		$sitemapBuilder = $this->container->get(SitemapBuilder::class);

		return $sitemapBuilder->buildSitemap($collection, $options);
	}

	/**
	 * Create a PSR-7 response for sitemap output.
	 *
	 * @param array<string,string> $options
	 */
	public function createSitemapResponse(string $collection, array $options = []): ResponseInterface
	{
		$responseFactory = $this->container->get(ResponseFactoryInterface::class);
		$content         = $this->sitemapForCollection($collection, $options);

		$response = $responseFactory->createResponse(200);
		$response->getBody()->write($content);

		return $response
			->withHeader('Content-Type', 'application/xml; charset=utf-8')
			->withHeader('Cache-Control', 'public, max-age=86400');
	}

	/**
	 * @deprecated Use createSitemapResponse() instead. This method may be removed in future versions.
	 * The exit is here because this object is used in the CLI context, where the response is not returned.
	 *
	 * @SuppressWarnings("PHPMD.ExitExpression")
	 *
	 * @param array<string,string> $options
	 * */
	public function outputSitemapForCollection(string $collection, array $options = []): void
	{
		$this->buffer->end();

		// Output the sitemap
		header('Content-Type: application/xml; charset=utf-8');
		header('Cache-Control: public, max-age=86400');

		echo $this->sitemapForCollection($collection, $options);

		exit(0);
	}

	// ---------------------------------------------------------------------------------
	// Public methods for file and depot path generation
	// ---------------------------------------------------------------------------------

	/**
	 * Get the filesystem path for a file property.
	 *
	 * @param array<string,string> $options
	 */
	public function filePath(string $id, array $options = []): ?string
	{
		return $this->container->get(FilePathResolver::class)->filePath($id, $options);
	}

	/**
	 * Get the filesystem path for a depot file.
	 *
	 * @param array<string,string> $options
	 */
	public function depotPath(string $id, string $filePath, array $options = []): ?string
	{
		return $this->container->get(FilePathResolver::class)->depotPath($id, $filePath, $options);
	}
}
