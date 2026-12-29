<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Twig\Adapter;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Automation\Service\AutomationLoader;
use TotalCMS\Domain\Automation\Service\AutomationRunReader;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Cache\CacheReporter;
use TotalCMS\Domain\Cache\CacheSizingAdvisor;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Cron\Service\CronTokenProvider;
use TotalCMS\Domain\Extension\Repository\ExtensionStateRepository;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\ImageWorks\Render\Service\ImageGenerator;
use TotalCMS\Domain\ImageWorks\Render\Service\ImageworksUrl;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Service\JobManager;
use TotalCMS\Domain\JobQueue\Service\JobQueueHealth;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\CollectionTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Domain\Update\Service\UpdateChecker;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Infrastructure\Diagnostics\LogAnalyzer;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class TotalCMSTwigAdapterStaticTest extends TestCase
{
	public function testBuildImageworksAPIStaticMethod(): void
	{
		// Test the static method that doesn't require dependencies
		$api   = '/api';
		$id    = 'test-id';
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];
		$imageworks = ['w' => 300, 'h' => 200];
		$options    = ['collection' => 'photos', 'property' => 'gallery'];

		$result = ImageworksUrl::buildImageworksAPI($api, $id, $image, $imageworks, $options);

		expect($result)->toContain('/imageworks/photos/test-id/gallery.jpg');
		expect($result)->toContain('w=300');
		expect($result)->toContain('h=200');
		expect($result)->toContain('cache=');
	}

	public function testBuildImageworksAPIWithEmptyImage(): void
	{
		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', []);

		expect($result)->toBe('');
	}

	public function testBuildImageworksAPIWithImageMissingName(): void
	{
		$image = ['size' => 12345, 'uploadDate' => '2024-01-15T12:30:45Z'];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

		expect($result)->toBe('');
	}

	public function testBuildImageworksAPIWithFormatConversion(): void
	{
		$image = [
			'name'       => 'test.png',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];
		$imageworks = ['w' => 300, 'fm' => 'webp'];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image, $imageworks);

		// Should convert to webp extension and remove fm parameter
		expect($result)->toContain('/imageworks/image/test-id/image.webp');
		expect($result)->not->toContain('fm=webp');
		expect($result)->toContain('w=300');
	}

	public function testBuildImageworksAPIDefaultsToJpgForUnknownExtension(): void
	{
		$image = [
			'name'       => 'test.unknown',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

		expect($result)->toContain('/imageworks/image/test-id/image.jpg');
	}

	public function testBuildImageworksAPIPreservesValidExtensions(): void
	{
		$validExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

		foreach ($validExtensions as $ext) {
			$image = [
				'name'       => "test.$ext",
				'uploadDate' => '2024-01-15T12:30:45Z',
			];

			$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

			expect($result)->toContain("/imageworks/image/test-id/image.$ext");
		}
	}

	public function testBuildImageworksAPIRemovesStacksPreviewParams(): void
	{
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];
		$imageworks = [
			'w'       => 300,
			'datadir' => '/some/path',  // Should be removed
			'route'   => '/some/route',    // Should be removed
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image, $imageworks);

		expect($result)->toContain('w=300');
		expect($result)->not->toContain('datadir');
		expect($result)->not->toContain('route');
	}

	public function testBuildImageworksAPICacheBustingFromUploadDate(): void
	{
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

		// Cache should be reversed uploadDate with non-word characters removed
		$expectedCache = strrev((string)preg_replace('/\W+/', '', '2024-01-15T12:30:45Z'));
		expect($result)->toContain("cache=$expectedCache");
	}

	public function testBuildImageworksAPICacheBustingPrefersHashOverUploadDate(): void
	{
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
			'hash'       => 'abc12345',
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

		expect($result)->toContain('cache=abc12345');
		// The reversed uploadDate fallback should NOT appear when hash is present.
		$legacy = strrev((string)preg_replace('/\W+/', '', '2024-01-15T12:30:45Z'));
		expect($result)->not->toContain("cache=$legacy");
	}

	public function testBuildImageworksAPIFallsBackToUploadDateWhenHashEmpty(): void
	{
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
			'hash'       => '',
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'test-id', $image);

		$expected = strrev((string)preg_replace('/\W+/', '', '2024-01-15T12:30:45Z'));
		expect($result)->toContain("cache=$expected");
	}

	public function testBuildImageworksGalleryAPICacheBustingPrefersHash(): void
	{
		$image = ['name' => 'photo.jpg', 'uploadDate' => '2024-01-15T12:30:45Z', 'hash' => 'deadbeef'];

		$result = ImageworksUrl::buildImageworksGalleryAPI('/api', 'gallery-1', 'photo.jpg', $image);

		expect($result)->toContain('cache=deadbeef');
	}

	public function testBuildImageworksGalleryAPIDynamicRouteUsesResolvedImageHash(): void
	{
		foreach (['first', 'last', 'featured'] as $route) {
			$image  = ['name' => 'chosen.jpg', 'uploadDate' => '2024-01-15T12:30:45Z', 'hash' => 'cafe1234'];
			$result = ImageworksUrl::buildImageworksGalleryAPI('/api', 'gallery-1', $route, $image);

			expect($result)->toContain("/imageworks/gallery/gallery-1/gallery/$route");
			expect($result)->toContain('cache=cafe1234');
		}
	}

	public function testBuildImageworksGalleryAPIRandomStillUsesUniqueToken(): void
	{
		$image = ['name' => 'chosen.jpg', 'uploadDate' => '2024-01-15T12:30:45Z', 'hash' => 'cafe1234'];

		$resultA = ImageworksUrl::buildImageworksGalleryAPI('/api', 'gallery-1', 'random', $image);
		$resultB = ImageworksUrl::buildImageworksGalleryAPI('/api', 'gallery-1', 'random', $image);

		// Random must never reuse the image's hash — successive builds should differ.
		expect($resultA)->not->toContain('cache=cafe1234');
		expect($resultA)->not->toBe($resultB);
	}

	public function testBuildImageworksGalleryAPIAcceptsHashWithoutUploadDate(): void
	{
		$result = ImageworksUrl::buildImageworksGalleryAPI(
			'/api',
			'gallery-1',
			'photo.jpg',
			['name' => 'photo.jpg', 'hash' => 'deadbeef'],
		);

		expect($result)->toContain('cache=deadbeef');
		expect($result)->toContain('/imageworks/gallery/gallery-1/gallery/photo.jpg');
	}

	public function testBuildImageworksAPIHandlesExistingQueryParams(): void
	{
		$api   = '/imageworks/image/test-id/image.jpg?existing=param';
		$image = [
			'name'       => 'test.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];
		$imageworks = ['w' => 300];

		$result = ImageworksUrl::buildImageworksAPI($api, 'test-id', $image, $imageworks);

		// Should preserve existing params and add new ones
		expect($result)->toContain('existing=param');
		expect($result)->toContain('w=300');
	}

	public function testBuildImageworksAPIWithCustomCollectionAndProperty(): void
	{
		$image = [
			'name'       => 'photo.jpg',
			'uploadDate' => '2024-01-15T12:30:45Z',
		];
		$options = [
			'collection' => 'portfolio',
			'property'   => 'featured',
		];

		$result = ImageworksUrl::buildImageworksAPI('/api', 'gallery-123', $image, [], $options);

		expect($result)->toContain('/imageworks/portfolio/gallery-123/featured.jpg');
	}

	public function testBuildImageworksGalleryAPIStaticMethod(): void
	{
		// Test the static gallery API method
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'photo.jpg';
		$image      = ['name' => 'photo.jpg', 'uploadDate' => '2024-01-15T12:30:45Z'];
		$imageworks = ['w' => 300, 'h' => 200];
		$options    = ['collection' => 'photos', 'property' => 'images'];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			$baseApi,
			$id,
			$name,
			$image,
			$imageworks,
			$options
		);

		expect($result)->toContain('/imageworks/photos/gallery-123/images/photo.jpg');
		expect($result)->toContain('w=300');
		expect($result)->toContain('h=200');
	}

	public function testBuildImageworksGalleryAPIWithDynamicRoute(): void
	{
		// Test with dynamic routes (first, last, random)
		$dynamicRoutes = ['first', 'last', 'random'];

		foreach ($dynamicRoutes as $route) {
			$result = ImageworksUrl::buildImageworksGalleryAPI(
				'/api',
				'gallery-123',
				$route,
				[],  // Empty image array for dynamic routes
				['w' => 200],
				[]
			);

			expect($result)->toContain("/imageworks/gallery/gallery-123/gallery/$route");
			expect($result)->toContain('w=200');
		}
	}

	public function testBuildImageworksGalleryAPIHandlesMissingUploadDate(): void
	{
		$result = ImageworksUrl::buildImageworksGalleryAPI(
			'/api',
			'gallery-123',
			'photo.jpg',
			['name' => 'photo.jpg'], // Missing uploadDate
			['w'    => 300],
			[]
		);

		// Should return empty string when uploadDate is missing for regular files
		expect($result)->toBe('');
	}

	public function testBuildImageworksGalleryAPIWithFormatConversion(): void
	{
		$image      = ['name' => 'photo.png', 'uploadDate' => '2024-01-15T12:30:45Z'];
		$imageworks = ['w' => 300, 'fm' => 'webp'];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			'/api',
			'gallery-123',
			'photo.png',
			$image,
			$imageworks,
			[]
		);

		expect($result)->toContain('/imageworks/gallery/gallery-123/gallery/photo.webp');
		expect($result)->not->toContain('fm=webp');
	}

	public function testImagePathMethodLogic(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		// Test null ID handling (returns early before accessing config)
		expect($adapter->imagePath(null))->toBe('');
		expect($adapter->imagePath(''))->toBe('');

		// Test with valid image data using array input (needs 'id' key for array path)
		$object = [
			'id'    => 'test-id',
			'image' => [
				'name'       => 'test.jpg',
				'size'       => 12345,
				'uploadDate' => '2024-01-15T12:30:45Z',
			],
		];

		$config      = $this->createStub(Config::class);
		$config->api = '';

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$fullAdapter = new MediaTwigAdapter(
			$this->createStub(ObjectFetcher::class),
			$config,
			$this->createStub(ImageGenerator::class),
			$loggerFactory,
		);

		$result = $fullAdapter->imagePath($object);
		expect($result)->toBeString();
		expect($result)->toContain('/imageworks/image/');

		// Test with zero-size image (should return empty)
		$zeroSizeObject = [
			'id'    => 'test-id',
			'image' => [
				'name'       => 'test.jpg',
				'size'       => 0,
				'uploadDate' => '2024-01-15T12:30:45Z',
			],
		];
		expect($fullAdapter->imagePath($zeroSizeObject))->toBe('');
	}

	public function testGalleryPathMethodEdgeCases(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		// Test null/empty ID handling
		expect($adapter->galleryPath(null, 'image.jpg'))->toBe('');
		expect($adapter->galleryPath('', 'image.jpg'))->toBe('');

		// Test null/empty name handling
		expect($adapter->galleryPath('gallery-id', null))->toBe('');
		expect($adapter->galleryPath('gallery-id', ''))->toBe('');
	}

	public function testPrettyUrlEdgeCases(): void
	{
		$adapter = $this->createPartialMock(CollectionTwigAdapter::class, []);

		$reflection     = new \ReflectionClass(CollectionTwigAdapter::class);
		$configProp     = $reflection->getProperty('config');
		$config         = $this->createStub(Config::class);
		$config->domain = 'example.com';
		$configProp->setValue($adapter, $config);

		// Test various URL formats
		expect($adapter->prettyUrl(''))->toBe('/');
		expect($adapter->prettyUrl('/'))->toBe('/');
		expect($adapter->prettyUrl('/page'))->toBe('/page/');
		expect($adapter->prettyUrl('/page/'))->toBe('/page/');
		expect($adapter->prettyUrl('/page.html'))->toBe('/page.html/'); // .html is not .php
		expect($adapter->prettyUrl('/category/page.php'))->toBe('/category/');

		// Test with domain
		expect($adapter->prettyUrl('/page', true))->toBe('https://example.com/page/');
		expect($adapter->prettyUrl('/', true))->toBe('https://example.com/');
	}

	public function testDownloadUrlParameterHandling(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$reflection  = new \ReflectionClass(MediaTwigAdapter::class);
		$configProp  = $reflection->getProperty('config');
		$config      = $this->createStub(Config::class);
		$config->api = '';
		$configProp->setValue($adapter, $config);

		// Test basic download URL
		expect($adapter->download('test-id'))->toBe('/download/file/test-id/file');

		// Test with collection and property options
		$result = $adapter->download('test-id', [
			'collection' => 'documents',
			'property'   => 'attachment',
		]);
		expect($result)->toBe('/download/documents/test-id/attachment');

		// Test with password (should contain encrypted pwd parameter)
		$result = $adapter->download('test-id', ['pwd' => 'secret123']);
		expect($result)->toContain('/download/file/test-id/file?pwd=');
		expect($result)->not->toContain('secret123'); // Password should be encrypted
	}

	public function testStreamUrlParameterHandling(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$reflection  = new \ReflectionClass(MediaTwigAdapter::class);
		$configProp  = $reflection->getProperty('config');
		$config      = $this->createStub(Config::class);
		$config->api = '';
		$configProp->setValue($adapter, $config);

		// Test basic stream URL
		expect($adapter->stream('test-id'))->toBe('/stream/file/test-id/file');

		// Test with collection and property options
		$result = $adapter->stream('test-id', [
			'collection' => 'videos',
			'property'   => 'video',
		]);
		expect($result)->toBe('/stream/videos/test-id/video');
	}

	public function testDepotUrlParameterHandling(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$reflection  = new \ReflectionClass(MediaTwigAdapter::class);
		$configProp  = $reflection->getProperty('config');
		$config      = $this->createStub(Config::class);
		$config->api = '';
		$configProp->setValue($adapter, $config);

		// Test depot download
		expect($adapter->depotDownload('depot-id', 'file.pdf'))
			->toBe('/download/depot/depot-id/depot/file.pdf');

		// Test depot stream
		expect($adapter->depotStream('depot-id', 'file.mp4'))
			->toBe('/stream/depot/depot-id/depot/file.mp4');

		// Test with path in filename
		$result = $adapter->depotDownload('depot-id', 'subfolder/file.pdf');
		expect($result)->toContain('/download/depot/depot-id/depot/file.pdf');
		expect($result)->toContain('path=subfolder');
	}

	public function testLoginUrlGeneration(): void
	{
		$adapter = $this->createPartialMock(AuthTwigAdapter::class, []);

		$reflection  = new \ReflectionClass(AuthTwigAdapter::class);
		$configProp  = $reflection->getProperty('config');
		$config      = $this->createStub(Config::class);
		$config->api = '';
		$configProp->setValue($adapter, $config);

		// login() falls back to $_SERVER['REQUEST_URI'] when no redirect is
		// given, so these assertions only hold when that global is unset.
		// Any earlier test in the same process can leave it populated —
		// harmless serially, but under `pest --parallel` file order differs
		// per worker and this started failing with a ?redirect= suffix.
		// Pin the global rather than depending on ambient state.
		$previousUri = $_SERVER['REQUEST_URI'] ?? null;
		unset($_SERVER['REQUEST_URI']);

		try {
			expect($adapter->login())->toBe('/admin/login');
			expect($adapter->login('admin'))->toBe('/admin/login/admin');
			expect($adapter->login(''))->toBe('/admin/login');
		} finally {
			if ($previousUri !== null) {
				$_SERVER['REQUEST_URI'] = $previousUri;
			}
		}
	}

	public function testProcessJobQueueCommandGeneration(): void
	{
		$config      = $this->createStub(Config::class);
		$config->env = 'prod';

		$adapter = buildAdminTwigAdapter(
			$config,
			$this->createStub(AuthTwigAdapter::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaLister::class),
			$this->createStub(TemplateLister::class),
			$this->createStub(JobManager::class),
			$this->createStub(DevModeManager::class),
			$this->createStub(CollectionEditionService::class),
			$this->createStub(CacheReporter::class),
			$this->createStub(LicenseStatus::class),
			$this->createStub(IndexReader::class),
			$this->createStub(ServerChecker::class),
			$this->createStub(LogAnalyzer::class),
			$this->createStub(ImageCacheService::class),
			$this->createStub(CacheSizingAdvisor::class),
			$this->createStub(UpdateChecker::class),
			$this->createStub(BuilderConfigService::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(BuilderTemplatePaths::class),
			$this->createStub(JobQueueHealth::class),
			$this->createStub(TranslationService::class),
			$this->createStub(EditionFeatureService::class),
			(new \ReflectionClass(AutomationLoader::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(AutomationRunReader::class))->newInstanceWithoutConstructor(),
			(new \ReflectionClass(ExtensionStateRepository::class))->newInstanceWithoutConstructor(),
			// final readonly, so it cannot be doubled — this adapter only needs it
			// for cronUrl(), which these tests do not exercise.
			(new \ReflectionClass(CronTokenProvider::class))->newInstanceWithoutConstructor(),
		);

		// Mock $_SERVER for test
		$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';

		$command = $adapter->processJobQueueCommand();

		expect($command)->toBeString();
		expect($command)->toContain('tcms');
		expect($command)->toContain('jobs:process');

		// Clean up
		unset($_SERVER['DOCUMENT_ROOT']);
	}
}
