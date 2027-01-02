<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Builder\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Builder\Data\StarterManifest;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Builder\Service\BuilderInstaller;
use TotalCMS\Domain\Builder\Service\BuilderOrderService;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Builder\Service\StarterService;
use TotalCMS\Domain\Commerce\Store\Service\CommerceStarterSetup;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Package\Theme\Service\ThemeContentImporter;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Template\Service\TemplateMigrationService;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;
use TotalCMS\Support\PathResolver;

#[AllowMockObjectsWithoutExpectations]
final class StarterServiceTest extends TestCase
{
	private string $tmpRoot;
	private ?string $originalPackageRoot;

	private BuilderConfigService&Stub $config;
	private BuilderInstaller&MockObject $installer;
	private TemplateLister&Stub $templateLister;
	private TemplateMigrationService&MockObject $templateMigration;
	private JumpStartImporter&MockObject $jumpStart;
	private BuilderOrderService&MockObject $pageOrder;
	private StarterService $service;

	protected function setUp(): void
	{
		$this->tmpRoot = sys_get_temp_dir() . '/tcms-starter-test-' . uniqid();
		mkdir($this->tmpRoot . '/resources/builder/starters', 0755, true);

		// Redirect StarterService::startersDir() to our tmp dir by overriding
		// the cached PathResolver::$packageRoot static. Restored in tearDown.
		$prop                       = new \ReflectionProperty(PathResolver::class, 'packageRoot');
		$this->originalPackageRoot  = $prop->getValue();
		$prop->setValue(null, $this->tmpRoot);

		$this->config            = $this->createStub(BuilderConfigService::class);
		$this->installer         = $this->createMock(BuilderInstaller::class);
		$this->templateLister    = $this->createStub(TemplateLister::class);
		$this->templateMigration = $this->createMock(TemplateMigrationService::class);
		$this->jumpStart         = $this->createMock(JumpStartImporter::class);
		$this->pageOrder         = $this->createMock(BuilderOrderService::class);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		// docroot points inside the tmp dir so asset copies land where we can
		// inspect them. assetsPath stays at the default 'assets'.
		$this->config->method('getDocroot')->willReturn($this->tmpRoot . '/public');
		$this->config->method('getAssetsPath')->willReturn('assets');
		mkdir($this->tmpRoot . '/public', 0755, true);
		// listBuilderTemplates returning [] = "no existing templates" (default).
		$this->templateLister->method('listBuilderTemplates')->willReturn([]);

		$this->service = new StarterService(
			$this->config,
			$this->installer,
			$this->templateLister,
			$this->templateMigration,
			$this->jumpStart,
			$this->pageOrder,
			$this->createStub(CommerceStarterSetup::class),
			$this->createStub(ThemeContentImporter::class),
			$this->templatePaths(),
			$loggerFactory,
		);
	}

	/** Where the test's own site keeps its templates: scaffolding asks it which files are already there. */
	private function templatePaths(): BuilderTemplatePaths
	{
		$config          = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->env     = 'prod';
		$config->root    = $this->tmpRoot;
		$config->datadir = $this->tmpRoot . '/tcms-data';
		$config->builder = [];

		return new BuilderTemplatePaths($config);
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(PathResolver::class, 'packageRoot'))
			->setValue(null, $this->originalPackageRoot);

		$this->rrmdir($this->tmpRoot);
	}

	// --- listStarters ---

	public function testListStartersReturnsEmptyWhenDirIsAbsent(): void
	{
		$this->rrmdir($this->tmpRoot . '/resources/builder/starters');

		$this->assertSame([], $this->service->listStarters());
	}

	public function testListStartersReturnsValidManifests(): void
	{
		$this->writeManifest('blog', ['name' => 'Blog', 'description' => 'A blog']);
		$this->writeManifest('portfolio', ['name' => 'Portfolio']);

		$starters = $this->service->listStarters();

		$this->assertCount(2, $starters);
		$names = array_map(static fn (StarterManifest $s): string => $s->name, $starters);
		$this->assertContains('Blog', $names);
		$this->assertContains('Portfolio', $names);
	}

	public function testListStartersSkipsDirectoriesWithoutManifest(): void
	{
		mkdir($this->tmpRoot . '/resources/builder/starters/no-manifest', 0755, true);
		$this->writeManifest('blog', ['name' => 'Blog']);

		$starters = $this->service->listStarters();

		$this->assertCount(1, $starters);
		$this->assertSame('Blog', $starters[0]->name);
	}

	public function testListStartersSkipsMalformedManifests(): void
	{
		$path = $this->tmpRoot . '/resources/builder/starters/broken';
		mkdir($path, 0755, true);
		file_put_contents($path . '/manifest.json', 'not json');
		$this->writeManifest('blog', ['name' => 'Blog']);

		$starters = $this->service->listStarters();

		$this->assertCount(1, $starters);
		$this->assertSame('Blog', $starters[0]->name);
	}

	// --- scaffold: errors ---

	public function testScaffoldFailsForUnknownStarter(): void
	{
		$result = $this->service->scaffold('nope');

		$this->assertFalse($result->success);
		$this->assertStringContainsString("'nope' not found", $result->message);
	}

	public function testScaffoldResolvesTitleCaseManifestNameToLowercaseFolder(): void
	{
		// The list output shows the manifest's title-case `name` ("Blog"),
		// but the folder is lowercase ("blog"). Typing the displayed name
		// must resolve to the folder rather than erroring.
		$this->writeManifest('blog', ['name' => 'Blog']);
		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('Blog');

		$this->assertTrue($result->success, "Title-case 'Blog' should resolve to the 'blog' starter");
		$this->assertStringContainsString("'Blog' starter", $result->message);
	}

	public function testScaffoldResolvesFolderNameCaseInsensitively(): void
	{
		$this->writeManifest('business', ['name' => 'Business']);
		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('BUSINESS');

		$this->assertTrue($result->success);
	}

	public function testScaffoldFailsWhenTemplatesAlreadyExistAndNotForced(): void
	{
		$this->writeManifest('blog', ['name' => 'Blog']);

		$lister = $this->createMock(TemplateLister::class);
		// Asserts the recursive flag, not just the folder: a site nesting its
		// pages (pages/blog/index.twig) looks empty to a shallow scan, and the
		// guard would scaffold a starter over an existing site. PHPUnit ignores
		// arguments beyond the constraints given, so listing only 'pages' here
		// matched either way and let that regress silently.
		$lister->expects($this->atLeastOnce())->method('listBuilderTemplates')
			->with('pages', true)
			->willReturn(['blog/index']);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$service = new StarterService(
			$this->config,
			$this->installer,
			$lister,
			$this->templateMigration,
			$this->jumpStart,
			$this->pageOrder,
			$this->createStub(CommerceStarterSetup::class),
			$this->createStub(ThemeContentImporter::class),
			$this->templatePaths(),
			$loggerFactory,
		);

		$result = $service->scaffold('blog');

		$this->assertFalse($result->success);
		$this->assertStringContainsString('Templates already exist', $result->message);
	}

	// --- scaffold: happy path ---

	public function testScaffoldCopiesTemplatesAndEnsuresCollection(): void
	{
		$this->writeManifest('blog', ['name' => 'Blog']);

		// Each category gets imported: layouts, pages, partials, macros and emails.
		$this->templateMigration->expects($this->exactly(5))
			->method('importDirectory')
			->willReturn(2);

		$this->installer->expects($this->once())->method('ensurePagesCollection');

		// No jumpstart.json on disk → importer should not be called.
		$this->jumpStart->expects($this->never())->method('importFromFile');

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(10, $result->data['filesCopied'] ?? null);
		$this->assertArrayHasKey('jumpStart', $result->data);
		$this->assertNull($result->data['jumpStart']);
	}

	// --- scaffold: jumpstart import ---

	public function testJumpStartImportedWhenFileExists(): void
	{
		$this->writeManifest('blog', []);
		$this->writeJumpstart('blog', ['name' => 'Blog']);

		$this->jumpStart->expects($this->once())
			->method('importFromFile')
			->with($this->stringContains('starters/blog/jumpstart.json'), ImportTrust::Code)
			->willReturn(OperationResult::success('Imported'));

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(['ok' => true], $result->data['jumpStart'] ?? null);
		$this->assertStringContainsString('jumpstart imported', $result->message);
	}

	public function testPagesAreOrderedAsTheJumpStartListsThem(): void
	{
		$this->writeManifest('business', []);
		$this->writeJumpstart('business', ['objects' => [
			['collection' => 'builder-pages', 'id' => 'home', 'data' => []],
			['collection' => 'services', 'id' => 'design', 'data' => []],
			['collection' => 'builder-pages', 'id' => 'about', 'data' => []],
			['collection' => 'builder-pages', 'id' => 'contact', 'data' => []],
		]]);

		$this->config->method('getPagesCollectionId')->willReturn('builder-pages');
		$this->jumpStart->method('importFromFile')->willReturn(OperationResult::success('Imported'));
		$this->templateMigration->method('importDirectory')->willReturn(0);

		// The index came back scrambled, and the site already had a page of its own.
		$this->pageOrder->expects($this->atLeastOnce())->method('read')->with('builder-pages')->willReturn([
			['id' => 'contact', 'children' => []],
			['id' => 'mine', 'children' => [['id' => 'mine-child', 'children' => []]]],
			['id' => 'about', 'children' => []],
			['id' => 'home', 'children' => []],
		]);
		$this->pageOrder->expects($this->once())->method('write')->with('builder-pages', [
			['id' => 'home', 'children' => []],
			['id' => 'about', 'children' => []],
			['id' => 'contact', 'children' => []],
			['id' => 'mine', 'children' => [['id' => 'mine-child', 'children' => []]]],
		]);

		$this->assertTrue($this->service->scaffold('business')->success);
	}

	public function testPageOrderLeftAloneWhenTheImportFails(): void
	{
		$this->writeManifest('business', []);
		$this->writeJumpstart('business', ['objects' => [
			['collection' => 'builder-pages', 'id' => 'home', 'data' => []],
		]]);

		$this->jumpStart->method('importFromFile')->willReturn(OperationResult::failure('Nope'));
		$this->templateMigration->method('importDirectory')->willReturn(0);
		$this->pageOrder->expects($this->never())->method('write');

		$this->service->scaffold('business');
	}

	public function testJumpStartSkippedWhenFileMissing(): void
	{
		$this->writeManifest('blog', []);
		// No jumpstart.json — importer should not be called.

		$this->jumpStart->expects($this->never())->method('importFromFile');

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertArrayHasKey('jumpStart', $result->data);
		$this->assertNull($result->data['jumpStart']);
	}

	public function testJumpStartImporterFailureSurfacesAsWarningButScaffoldStillSucceeds(): void
	{
		$this->writeManifest('blog', []);
		$this->writeJumpstart('blog', ['name' => 'Blog']);

		// Importer reports an error — scaffold should still succeed (templates
		// are already on disk; the user can re-run jumpstart manually).
		$this->jumpStart->method('importFromFile')
			->willReturn(OperationResult::failure('schema invalid'));

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success, 'Scaffold should succeed even when jumpstart import fails');
		$this->assertSame(['ok' => false, 'error' => 'schema invalid'], $result->data['jumpStart'] ?? null);
		$this->assertStringContainsString('jumpstart import failed', $result->message);
	}

	public function testJumpStartImporterThrowingIsCaught(): void
	{
		$this->writeManifest('blog', []);
		$this->writeJumpstart('blog', ['name' => 'Blog']);

		$this->jumpStart->method('importFromFile')
			->willThrowException(new \RuntimeException('disk full'));

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertFalse($result->data['jumpStart']['ok'] ?? true);
		$this->assertStringContainsString('disk full', $result->data['jumpStart']['error'] ?? '');
	}

	// --- scaffold: asset copying ---

	public function testCopiesStarterAssetsIntoDocrootAssetsDir(): void
	{
		$this->writeManifest('blog', []);
		$this->writeAsset('blog', 'style.css', 'body { color: red; }');
		$this->writeAsset('blog', 'js/app.js', 'console.log("hi");');

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(2, $result->data['assetsCopied'] ?? null);
		$this->assertFileExists($this->tmpRoot . '/public/assets/style.css');
		$this->assertFileExists($this->tmpRoot . '/public/assets/js/app.js');
		$this->assertSame('body { color: red; }', file_get_contents($this->tmpRoot . '/public/assets/style.css'));
	}

	public function testFrontendInstallPutsAssetsAtTheProjectRootNotTheDocroot(): void
	{
		$prop     = new \ReflectionProperty(PathResolver::class, 'projectRoot');
		$original = $prop->getValue();
		$prop->setValue(null, $this->tmpRoot . '/project');

		try {
			$this->writeManifest('blog', []);
			$this->writeAsset('blog', 'css/style.css', 'body { color: red; }');
			$this->templateMigration->method('importDirectory')->willReturn(0);

			$result = $this->service->scaffold('blog', false, true);

			$this->assertSame(1, $result->data['assetsCopied'] ?? null);
			$this->assertFileExists($this->tmpRoot . '/project/css/style.css');
			// The first build would delete anything left in public/assets/.
			$this->assertDirectoryDoesNotExist($this->tmpRoot . '/public/assets');
		} finally {
			$prop->setValue(null, $original);
		}
	}

	public function testStarterWithoutAssetsDirIsHandledCleanly(): void
	{
		$this->writeManifest('blog', []);

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(0, $result->data['assetsCopied'] ?? null);
	}

	public function testAssetCopySkipsExistingFilesWithoutForce(): void
	{
		$this->writeManifest('blog', []);
		$this->writeAsset('blog', 'style.css', 'body { color: red; }');

		mkdir($this->tmpRoot . '/public/assets', 0755, true);
		file_put_contents($this->tmpRoot . '/public/assets/style.css', '/* customized */');

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(0, $result->data['assetsCopied'] ?? null);
		$this->assertSame('/* customized */', file_get_contents($this->tmpRoot . '/public/assets/style.css'));
	}

	public function testForceOverwritesExistingAssets(): void
	{
		$this->writeManifest('blog', []);
		$this->writeAsset('blog', 'style.css', 'body { color: red; }');

		mkdir($this->tmpRoot . '/public/assets', 0755, true);
		file_put_contents($this->tmpRoot . '/public/assets/style.css', '/* customized */');

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $this->service->scaffold('blog', force: true);

		$this->assertTrue($result->success);
		$this->assertSame(1, $result->data['assetsCopied'] ?? null);
		$this->assertSame('body { color: red; }', file_get_contents($this->tmpRoot . '/public/assets/style.css'));
	}

	public function testAssetCopySkippedWhenDocrootIsBlank(): void
	{
		$config = $this->createStub(BuilderConfigService::class);
		$config->method('getDocroot')->willReturn('');
		$config->method('getAssetsPath')->willReturn('assets');

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$service = new StarterService(
			$config,
			$this->installer,
			$this->templateLister,
			$this->templateMigration,
			$this->jumpStart,
			$this->pageOrder,
			$this->createStub(CommerceStarterSetup::class),
			$this->createStub(ThemeContentImporter::class),
			$this->templatePaths(),
			$loggerFactory,
		);

		$this->writeManifest('blog', []);
		$this->writeAsset('blog', 'style.css', 'body {}');

		$this->templateMigration->method('importDirectory')->willReturn(0);

		$result = $service->scaffold('blog');

		$this->assertTrue($result->success);
		$this->assertSame(0, $result->data['assetsCopied'] ?? null);
	}

	// --- helpers ---

	/** @param array<string,mixed> $data */
	private function writeManifest(string $name, array $data): void
	{
		$dir = $this->tmpRoot . '/resources/builder/starters/' . $name;
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/manifest.json', (string)json_encode($data));
	}

	/** @param array<string,mixed> $data */
	private function writeJumpstart(string $name, array $data): void
	{
		$dir = $this->tmpRoot . '/resources/builder/starters/' . $name;
		if (!is_dir($dir)) {
			mkdir($dir, 0755, true);
		}
		file_put_contents($dir . '/jumpstart.json', (string)json_encode($data));
	}

	private function writeAsset(string $starter, string $relative, string $contents): void
	{
		$path = $this->tmpRoot . '/resources/builder/starters/' . $starter . '/assets/' . $relative;
		$dir  = dirname($path);
		if (!is_dir($dir)) {
			mkdir($dir, 0755, true);
		}
		file_put_contents($path, $contents);
	}

	private function rrmdir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}
		$items = scandir($dir);
		if ($items === false) {
			return;
		}
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}
			$path = $dir . '/' . $item;
			is_dir($path) ? $this->rrmdir($path) : unlink($path);
		}
		rmdir($dir);
	}
}
