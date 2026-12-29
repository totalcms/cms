<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Builder\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Builder\Data\StarterManifest;
use TotalCMS\Domain\Commerce\Store\Service\CommerceStarterSetup;
use TotalCMS\Domain\JumpStart\Service\Import\DirectoryFileSource;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Package\Plan\Service\JumpStartPackagePlanner;
use TotalCMS\Domain\Package\Theme\Repository\ThemeLibrary;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Template\Service\TemplateMigrationService;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\OperationResult;
use TotalCMS\Support\PathResolver;

readonly class StarterService
{
	private LoggerInterface $logger;

	public function __construct(
		private BuilderConfigService $builderConfig,
		private BuilderInstaller $builderInstaller,
		private TemplateLister $templateLister,
		private TemplateMigrationService $templateMigration,
		private JumpStartImporter $jumpStartImporter,
		private BuilderOrderService $pageOrder,
		private CommerceStarterSetup $commerce,
		private ThemeLibrary $themes,
		private JumpStartPackagePlanner $packagePlanner,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Builder);
	}

	/**
	 * List what a site can be built from: the starters that ship with Total
	 * CMS, then the themes installed on this site.
	 *
	 * @return list<StarterManifest>
	 */
	public function listStarters(): array
	{
		return [...$this->bundledStarters(), ...$this->installedThemes()];
	}

	/** @return list<StarterManifest> */
	private function bundledStarters(): array
	{
		$startersDir = $this->startersDir();
		$entries     = is_dir($startersDir) ? scandir($startersDir) : false;
		if ($entries === false) {
			return [];
		}

		$starters = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$manifest = $this->readManifest($startersDir . '/' . $entry);
			if ($manifest instanceof StarterManifest) {
				$starters[] = $manifest;
			}
		}

		return $starters;
	}

	/** @return list<StarterManifest> */
	private function installedThemes(): array
	{
		$themes = [];
		foreach ($this->themes->all() as $id => $dir) {
			$manifest = $this->readManifest($dir, $id);
			if ($manifest instanceof StarterManifest) {
				$themes[] = $manifest;
			}
		}

		return $themes;
	}

	/**
	 * Scaffold a new site from a starter template. Copies template + asset
	 * files, ensures the pages collection exists, then imports the starter's
	 * `jumpstart.json` to seed pages and any demo content. Starters that don't
	 * ship a jumpstart.json install templates only.
	 *
	 * With `$frontend`, the starter's assets are source for the Vite pipeline
	 * and go to the project root, not the docroot: the first build wipes
	 * public/assets/. Layouts name them the same way either way.
	 */
	public function scaffold(string $starterName, bool $force = false, bool $frontend = false): OperationResult
	{
		$manifest = $this->loadManifest($starterName);
		if (!$manifest instanceof StarterManifest) {
			return OperationResult::failure("Starter '{$starterName}' not found");
		}

		// Check if page templates already exist. Recursive, or a site that nests
		// its pages (pages/blog/index.twig) looks empty to this guard and gets
		// scaffolded over.
		//
		// Still scoped to pages/ rather than the whole tree: the built-in
		// defaults layer ships layouts/default.twig, so a whole-tree check is
		// non-empty on a fresh install and would refuse every first scaffold.
		if (!$force && $this->templateLister->listBuilderTemplates('pages', true) !== []) {
			return OperationResult::failure('Templates already exist. Use --force to overwrite.');
		}

		// A starter for a store needs the store: its collections, and the
		// settings its pages rely on. A site without Commerce is told why,
		// and nothing is copied.
		if (in_array('commerce', $manifest->requires, true)) {
			$refusal = $this->commerce->prepare();
			if ($refusal !== '') {
				return OperationResult::failure($refusal);
			}
		}

		// Copy template files
		$copied = $this->copyTemplateFiles($manifest->directory, $force);

		// Copy starter assets (CSS, JS, images). Done separately from template
		// copy because the destination is not tcms-data/builder/.
		$assetsCopied = $this->copyAssetFiles($manifest->directory, $force, $frontend);

		// Create builder-pages collection if it doesn't exist. Must run before
		// the jumpstart import so the page objects have a collection to land in.
		$this->builderInstaller->ensurePagesCollection();

		// Import the starter's jumpstart.json — pages + any demo content — then
		// put the pages in the order the file lists them. The nav and the
		// admin sidebar both follow that order.
		$jumpStart = $this->importJumpStart($manifest);
		if ($jumpStart !== null && $jumpStart['ok']) {
			$this->applyPageOrder($manifest);
		}

		$this->logger->info('Starter scaffolded', [
			'starter'    => $starterName,
			'files'      => $copied,
			'assetFiles' => $assetsCopied,
			'jumpStart'  => $jumpStart !== null,
		]);

		$assetsNote = $assetsCopied > 0 ? ", {$assetsCopied} asset(s) copied" : '';
		$message    = "Scaffolded '{$manifest->name}' starter: {$copied} files copied{$assetsNote}";
		if ($jumpStart !== null) {
			$message .= $jumpStart['ok']
				? ', jumpstart imported'
				: ', jumpstart import failed (' . ($jumpStart['error'] ?? 'unknown') . ')';
		}

		return OperationResult::success($message, [
			'starter'      => $starterName,
			'filesCopied'  => $copied,
			'assetsCopied' => $assetsCopied,
			'jumpStart'    => $jumpStart,
		]);
	}

	/**
	 * Resolve a user-supplied starter name to its manifest. Lookup is
	 * case-insensitive and matches against both the folder name and the
	 * manifest's display `name`, so the title-case labels shown by
	 * `builder:init --list` (e.g. "Blog") work as input alongside the
	 * lowercase folder names (e.g. "blog"). Returns null if no starter
	 * matches.
	 *
	 * An installed theme is named by its id (`vendor/name`). A starter that
	 * ships with Total CMS is found first, so a theme cannot take the place
	 * of `blog` by calling itself Blog; a theme's display name is tried last.
	 */
	private function loadManifest(string $starterName): ?StarterManifest
	{
		$themes = $this->themes->all();
		$id     = strtolower($starterName);
		if (isset($themes[$id])) {
			return $this->readManifest($themes[$id], $id);
		}

		$dir = str_contains($starterName, '/') ? null : $this->resolveStarterDir($starterName);
		if ($dir !== null) {
			return $this->readManifest($dir);
		}

		return array_find(
			$this->installedThemes(),
			static fn (StarterManifest $theme): bool => strtolower($theme->name) === $id,
		);
	}

	/**
	 * Resolve a starter name to its directory path. Tries an exact folder
	 * match first (the common case — `listStarters()` passes real folder
	 * names), then falls back to a case-insensitive match against each
	 * starter's folder name and manifest `name`.
	 */
	private function resolveStarterDir(string $starterName): ?string
	{
		$base = $this->startersDir();
		if (!is_dir($base)) {
			return null;
		}

		// Exact folder match — cheap, covers the canonical lowercase input.
		$exact = $base . '/' . $starterName;
		if (is_dir($exact)) {
			return $exact;
		}

		$entries = scandir($base);
		if ($entries === false) {
			return null;
		}

		$needle = strtolower($starterName);
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$dir = $base . '/' . $entry;
			if (!is_dir($dir)) {
				continue;
			}
			if (strtolower($entry) === $needle) {
				return $dir;
			}
			$manifest = $this->readManifest($dir);
			if ($manifest instanceof StarterManifest && strtolower($manifest->name) === $needle) {
				return $dir;
			}
		}

		return null;
	}

	/**
	 * Read and parse the manifest.json inside a known starter directory.
	 * Returns null if the manifest is missing or invalid.
	 */
	private function readManifest(string $starterDir, string $themeId = ''): ?StarterManifest
	{
		$manifestPath = $starterDir . '/manifest.json';

		if (!file_exists($manifestPath)) {
			return null;
		}

		$json = file_get_contents($manifestPath);
		if ($json === false) {
			return null;
		}

		$data = json_decode($json, true);
		if (!is_array($data)) {
			return null;
		}

		return new StarterManifest($data, $starterDir, $themeId);
	}

	/**
	 * Copy template files from a starter to the builder directory.
	 */
	private function copyTemplateFiles(string $starterDir, bool $force): int
	{
		$copied     = 0;
		$categories = ['layouts', 'pages', 'partials', 'macros', 'email'];

		foreach ($categories as $category) {
			$copied += $this->templateMigration->importDirectory(
				$starterDir . '/' . $category,
				$category,
				$force,
			);
		}

		return $copied;
	}

	/**
	 * Copy a starter's `assets/` directory (CSS, JS, images, fonts) into the
	 * docroot's assets directory, or the project root when the frontend
	 * pipeline will build them. Mirrors the layout `cms.builder.css()` and
	 * friends use to reference these files at render time.
	 *
	 * Skips when the starter doesn't ship any assets, or when the docroot
	 * isn't configured. Existing files are skipped unless `$force` is set so
	 * a re-run doesn't clobber user customizations.
	 */
	private function copyAssetFiles(string $starterDir, bool $force, bool $frontend): int
	{
		$source = $starterDir . '/assets';
		if (!is_dir($source)) {
			return 0;
		}

		$target = $frontend ? PathResolver::projectRoot() : $this->docrootAssetsDir();
		if ($target === null) {
			$this->logger->warning('Skipping starter asset copy — docroot not configured');

			return 0;
		}

		if (!FileUtils::ensureDirectory($target)) {
			$this->logger->warning('Could not create assets directory', ['path' => $target]);

			return 0;
		}

		$result = FileUtils::copyTree($source, $target, $force);
		foreach ($result['failed'] as $relative) {
			$this->logger->warning('Could not copy starter asset', ['source' => $source . '/' . $relative, 'dest' => $target . '/' . $relative]);
		}

		return count($result['copied']);
	}

	private function docrootAssetsDir(): ?string
	{
		$docroot = $this->builderConfig->getDocroot();

		return $docroot === '' ? null : rtrim($docroot, '/') . '/' . trim($this->builderConfig->getAssetsPath(), '/');
	}

	/**
	 * Run the starter's `jumpstart.json` through the JumpStart importer.
	 * Returns null when the starter doesn't ship a jumpstart file; otherwise
	 * an `{ok: bool, error?: string}` tuple summarizing the import result.
	 *
	 * Failure to import does NOT fail the scaffold — templates have already
	 * been copied and the user can re-run jumpstart manually via
	 * `tcms jumpstart:import`.
	 *
	 * @return array{ok:bool,error?:string}|null
	 */
	private function importJumpStart(StarterManifest $manifest): ?array
	{
		$path = $manifest->directory . '/jumpstart.json';
		if (!file_exists($path)) {
			return null;
		}

		try {
			// Builder scaffolding runs from the CLI (`tcms builder:init`), which
			// has shell trust, so starters may seed system collections.
			$result = $manifest->isInstalledTheme()
				? $this->importThemeContent($manifest, $path)
				: $this->jumpStartImporter->importFromFile($path, allowSystemCollections: true);
		} catch (\Throwable $e) {
			$this->logger->warning('Starter jumpstart import threw', [
				'starter' => $manifest->name,
				'error'   => $e->getMessage(),
			]);

			return ['ok' => false, 'error' => $e->getMessage()];
		}

		if (!$result->success) {
			$this->logger->warning('Starter jumpstart import reported errors', [
				'starter' => $manifest->name,
				'message' => $result->message,
			]);
		}

		return $result->success
			? ['ok' => true]
			: ['ok' => false, 'error' => $result->message];
	}

	/**
	 * A theme came from outside Total CMS, so its sample content is held to
	 * the rules of a package: it only adds, and it creates no users. What
	 * runs code (an automation, say) was named when the theme was installed,
	 * and the operator said yes to it there; building from it is the second
	 * yes. The images under the theme's `files/` go on the objects it adds.
	 */
	private function importThemeContent(StarterManifest $manifest, string $path): OperationResult
	{
		$definition = json_decode((string)file_get_contents($path), true);
		if (!is_array($definition) || array_is_list($definition)) {
			return OperationResult::failure('The theme\'s jumpstart.json is not valid JSON.');
		}

		/** @var array<string,mixed> $definition */
		$files   = new DirectoryFileSource($manifest->directory);
		$package = new PackageManifest(PackageKind::Theme, $manifest->name, $manifest->version, $manifest->description, $manifest->id, $manifest->requires);
		$planned = $this->packagePlanner->plan($package, $definition, $files);

		return $this->jumpStartImporter->importFromDefinition($planned['definition'], false, true, $files);
	}

	/**
	 * Move the starter's pages to the front of the page order, in the order
	 * its jumpstart.json lists them. Pages the site already had keep their
	 * place after them.
	 *
	 * Without this the order is built from the collection index the first
	 * time it is read, and the import does not leave the index in file
	 * order: the Business starter's nav came out as Services, Contact,
	 * About, Home.
	 */
	private function applyPageOrder(StarterManifest $manifest): void
	{
		$data = json_decode((string)file_get_contents($manifest->directory . '/jumpstart.json'), true);
		if (!is_array($data) || !is_array($data['objects'] ?? null)) {
			return;
		}

		$collection = $this->builderConfig->getPagesCollectionId();
		$starterIds = [];
		foreach ($data['objects'] as $object) {
			if (is_array($object) && ($object['collection'] ?? null) === $collection && is_string($object['id'] ?? null)) {
				$starterIds[] = $object['id'];
			}
		}
		if ($starterIds === []) {
			return;
		}

		try {
			$byId = [];
			foreach ($this->pageOrder->read($collection) as $node) {
				$byId[$node['id']] = $node;
			}

			$tree = [];
			foreach (array_unique($starterIds) as $id) {
				if (isset($byId[$id])) {
					$tree[] = $byId[$id];
					unset($byId[$id]);
				}
			}

			$this->pageOrder->write($collection, [...$tree, ...array_values($byId)]);
		} catch (\Throwable $e) {
			$this->logger->warning('Starter page order not applied', [
				'starter' => $manifest->name,
				'error'   => $e->getMessage(),
			]);
		}
	}

	private function startersDir(): string
	{
		return PathResolver::packageRoot() . '/resources/builder/starters';
	}
}
