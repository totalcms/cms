<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Twig\Adapter;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\ImageWorks\Render\Service\ImageworksUrl;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Twig\Adapter\DataTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Domain\Twig\Service\GridRenderer;
use TotalCMS\Domain\Twig\Service\HtmxRenderer;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class TotalCMSTwigAdapterAdvancedTest extends TestCase
{
	public function testIsEncryptedPasswordDetectsEncryptedPasswords(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		// Use reflection to access private method
		$reflection = new \ReflectionClass(MediaTwigAdapter::class);
		$method     = $reflection->getMethod('isEncryptedPassword');

		// Test plain password (should not be detected as encrypted)
		$result = $method->invoke($adapter, 'plainpassword');
		expect($result)->toBeFalse();

		// Test short string (should not be detected as encrypted)
		$result = $method->invoke($adapter, 'short');
		expect($result)->toBeFalse();

		// Test base64 string that's too short (should not be detected as encrypted)
		$result = $method->invoke($adapter, base64_encode('short'));
		expect($result)->toBeFalse();

		// Test valid base64 string of reasonable length (should be detected as encrypted)
		$longEncrypted = base64_encode('this is a long encrypted password data that should be detected');
		$result        = $method->invoke($adapter, $longEncrypted);
		expect($result)->toBeTrue();

		// Test invalid base64 (should not be detected as encrypted)
		$result = $method->invoke($adapter, 'invalid@base64#string!');
		expect($result)->toBeFalse();
	}

	public function testBuildImageworksGalleryAPIWithDynamicRoutes(): void
	{
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'first'; // Dynamic route
		$image      = [];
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

		expect($result)->toContain('/imageworks/photos/gallery-123/images/first');
		expect($result)->toContain('w=300');
		expect($result)->toContain('h=200');
		expect($result)->toContain('cache=');
	}

	public function testBuildImageworksGalleryAPIWithRegularFilename(): void
	{
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'photo.jpg';
		$image      = ['name' => 'photo.jpg', 'uploadDate' => '2024-01-15T12:30:45Z'];
		$imageworks = ['w' => 300];
		$options    = [];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			$baseApi,
			$id,
			$name,
			$image,
			$imageworks,
			$options
		);

		expect($result)->toContain('/imageworks/gallery/gallery-123/gallery/photo.jpg');
		expect($result)->toContain('w=300');
		expect($result)->toContain('cache=');
	}

	public function testBuildImageworksGalleryAPIWithMissingUploadDate(): void
	{
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'photo.jpg';
		$image      = ['name' => 'photo.jpg']; // Missing uploadDate
		$imageworks = ['w' => 300];
		$options    = [];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			$baseApi,
			$id,
			$name,
			$image,
			$imageworks,
			$options
		);

		// Should return empty string when uploadDate is missing for regular files
		expect($result)->toBe('');
	}

	public function testBuildImageworksGalleryAPIWithFormatConversion(): void
	{
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'photo.png';
		$image      = ['name' => 'photo.png', 'uploadDate' => '2024-01-15T12:30:45Z'];
		$imageworks = ['w' => 300, 'fm' => 'webp']; // Format conversion
		$options    = [];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			$baseApi,
			$id,
			$name,
			$image,
			$imageworks,
			$options
		);

		expect($result)->toContain('/imageworks/gallery/gallery-123/gallery/photo.webp');
		expect($result)->toContain('w=300');
		expect($result)->not->toContain('fm=webp'); // fm should be removed after processing
	}

	public function testBuildImageworksGalleryAPIRemovesStacksPreviewParams(): void
	{
		$baseApi    = '/api';
		$id         = 'gallery-123';
		$name       = 'first';
		$image      = [];
		$imageworks = [
			'w'       => 300,
			'datadir' => '/some/path', // Should be removed
			'route'   => '/some/route',   // Should be removed
		];
		$options = [];

		$result = ImageworksUrl::buildImageworksGalleryAPI(
			$baseApi,
			$id,
			$name,
			$image,
			$imageworks,
			$options
		);

		expect($result)->toContain('w=300');
		expect($result)->not->toContain('datadir');
		expect($result)->not->toContain('route');
	}

	public function testAltMethodWithValidImageData(): void
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$data = $this->createPartialMock(DataTwigAdapter::class, ['raw']);
		$data->expects($this->atLeastOnce())->method('raw')
			->with('image', 'test-id', 'image')
			->willReturn(['alt' => 'Test alt text', 'filename' => 'test.jpg']);

		$adapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$data,
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $adapter->alt('test-id');

		expect($result)->toBe('Test alt text');
	}

	public function testAltMethodWithMissingAlt(): void
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$data = $this->createPartialMock(DataTwigAdapter::class, ['raw']);
		$data->expects($this->atLeastOnce())->method('raw')
			->with('image', 'test-id', 'image')
			->willReturn(['filename' => 'test.jpg']); // No alt field

		$adapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$data,
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $adapter->alt('test-id');

		expect($result)->toBe('');
	}

	public function testAltMethodWithNonArrayData(): void
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$data = $this->createPartialMock(DataTwigAdapter::class, ['raw']);
		$data->expects($this->atLeastOnce())->method('raw')
			->with('image', 'test-id', 'image')
			->willReturn('not an array');

		$adapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$data,
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $adapter->alt('test-id');

		expect($result)->toBe('');
	}

	public function testGalleryImageDataFindsCorrectImage(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
			['name' => 'image3.jpg', 'alt' => 'Image 3'],
		];

		// Use array input to bypass fetchData
		$object = ['gallery' => $galleryData];
		$result = $adapter->galleryImageData($object, 'image2.jpg');

		expect($result)->toBe(['name' => 'image2.jpg', 'alt' => 'Image 2']);
	}

	public function testGalleryImageDataReturnsNullForNotFound(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
		];

		$object = ['gallery' => $galleryData];
		$result = $adapter->galleryImageData($object, 'nonexistent.jpg');

		expect($result)->toBeNull();
	}

	public function testGalleryImageDataReturnsNullForNonArrayData(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$reflection  = new \ReflectionClass(MediaTwigAdapter::class);
		$logProperty = $reflection->getProperty('logger');
		$logProperty->setValue($adapter, new NullLogger());

		// Pass object with non-array gallery property
		$object = ['gallery' => 'not an array'];
		$result = $adapter->galleryImageData($object, 'image.jpg');

		expect($result)->toBeNull();
	}

	public function testGalleryImageDataWithNumericIndexReturnsCorrectImage(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
			['name' => 'image3.jpg', 'alt' => 'Image 3'],
		];

		$object = ['gallery' => $galleryData];

		// Test 1-based indexing: index 1 returns first image
		$result = $adapter->galleryImageData($object, 1);
		expect($result)->toBe(['name' => 'image1.jpg', 'alt' => 'Image 1']);
	}

	public function testGalleryImageDataWithNumericIndexReturnsThirdImage(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
			['name' => 'image3.jpg', 'alt' => 'Image 3'],
		];

		$object = ['gallery' => $galleryData];

		// Test 1-based indexing: index 3 returns third image
		$result = $adapter->galleryImageData($object, 3);
		expect($result)->toBe(['name' => 'image3.jpg', 'alt' => 'Image 3']);
	}

	public function testGalleryImageDataWithNumericIndexOutOfBoundsReturnsNull(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
		];

		$object = ['gallery' => $galleryData];

		// Index 5 is out of bounds for a 2-item gallery
		$result = $adapter->galleryImageData($object, 5);
		expect($result)->toBeNull();
	}

	public function testGalleryImageDataWithZeroIndexReturnsNull(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
		];

		$object = ['gallery' => $galleryData];

		// Index 0 is invalid for 1-based indexing
		$result = $adapter->galleryImageData($object, 0);
		expect($result)->toBeNull();
	}

	public function testGalleryAltWithNumericIndex(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, ['galleryImageData']);

		$adapter->expects($this->atLeastOnce())->method('galleryImageData')
			->with('gallery-id', 2, ['collection' => 'gallery', 'property' => 'gallery'])
			->willReturn(['name' => 'image2.jpg', 'alt' => 'Second image alt']);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$renderAdapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$this->createStub(DataTwigAdapter::class),
			$adapter,
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $renderAdapter->galleryAlt('gallery-id', 2);

		expect($result)->toBe('Second image alt');
	}

	public function testGalleryImageDataWithStringNumericIndex(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		$galleryData = [
			['name' => 'image1.jpg', 'alt' => 'Image 1'],
			['name' => 'image2.jpg', 'alt' => 'Image 2'],
			['name' => 'image3.jpg', 'alt' => 'Image 3'],
		];

		$object = ['gallery' => $galleryData];

		// String numeric "2" should work the same as integer 2
		$result = $adapter->galleryImageData($object, '2');
		expect($result)->toBe(['name' => 'image2.jpg', 'alt' => 'Image 2']);
	}

	public function testGalleryAltReturnsCorrectAlt(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, ['galleryImageData']);

		$adapter->expects($this->atLeastOnce())->method('galleryImageData')
			->with('gallery-id', 'image.jpg', ['collection' => 'gallery', 'property' => 'gallery'])
			->willReturn(['name' => 'image.jpg', 'alt' => 'Gallery image alt']);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$renderAdapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$this->createStub(DataTwigAdapter::class),
			$adapter,
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $renderAdapter->galleryAlt('gallery-id', 'image.jpg');

		expect($result)->toBe('Gallery image alt');
	}

	public function testGalleryAltReturnsEmptyForMissingAlt(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, ['galleryImageData']);

		$adapter->expects($this->atLeastOnce())->method('galleryImageData')
			->with('gallery-id', 'image.jpg', ['collection' => 'gallery', 'property' => 'gallery'])
			->willReturn(['name' => 'image.jpg']); // No alt

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$renderAdapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$this->createStub(DataTwigAdapter::class),
			$adapter,
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $renderAdapter->galleryAlt('gallery-id', 'image.jpg');

		// When alt is missing, the function falls back to returning the image name
		expect($result)->toBe('image.jpg');
	}

	public function testGalleryAltReturnsEmptyForNullImageData(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, ['galleryImageData']);

		$adapter->expects($this->atLeastOnce())->method('galleryImageData')
			->with('gallery-id', 'image.jpg', ['collection' => 'gallery', 'property' => 'gallery'])
			->willReturn(null);

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$renderAdapter = buildRenderTwigAdapter(
			$this->createStub(HtmxRenderer::class),
			$this->createStub(Config::class),
			$this->createStub(DataTwigAdapter::class),
			$adapter,
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
		);

		$result = $renderAdapter->galleryAlt('gallery-id', 'image.jpg');

		expect($result)->toBe('');
	}

	public function testGalleryPathReturnsEmptyForNullOrEmptyId(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		expect($adapter->galleryPath(null, 'image.jpg'))->toBe('');
		expect($adapter->galleryPath('', 'image.jpg'))->toBe('');
	}

	public function testGalleryPathReturnsEmptyForNullOrEmptyName(): void
	{
		$adapter = $this->createPartialMock(MediaTwigAdapter::class, []);

		expect($adapter->galleryPath('gallery-id', null))->toBe('');
		expect($adapter->galleryPath('gallery-id', ''))->toBe('');
	}

	public function testEmailMethodWithObfuscation(): void
	{
		$adapter = $this->createPartialMock(DataTwigAdapter::class, ['raw']);

		$adapter->expects($this->atLeastOnce())->method('raw')
			->with('email', 'test-id', 'email')
			->willReturn('test@example.com');

		// Test without obfuscation
		$result = $adapter->email('test-id', [], false);
		expect($result)->toBe('test@example.com');

		// Test with obfuscation
		$result = $adapter->email('test-id', [], true);
		expect($result)->not->toBe('test@example.com');
		expect($result)->toContain('&#'); // Should contain HTML entities
	}

	public function testSvgMethodWithValidData(): void
	{
		$adapter = $this->createPartialMock(DataTwigAdapter::class, ['raw']);

		$adapter->expects($this->atLeastOnce())->method('raw')
			->with('svg', 'test-id', 'svg')
			->willReturn('<svg>test</svg>');

		$result = $adapter->svg('test-id');

		expect($result)->toBe('<svg>test</svg>');
	}
}
