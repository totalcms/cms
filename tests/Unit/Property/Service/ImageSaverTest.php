<?php

declare(strict_types=1);

namespace Tests\Unit\Property\Service;

use Monolog\Level;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Property\Repository\PropertyRepository;
use TotalCMS\Domain\Property\Service\FileSaver;
use TotalCMS\Domain\Property\Service\ImageSaver;
use TotalCMS\Domain\Property\Service\PropertyFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Traits\LoggerAwareTrait;

#[AllowMockObjectsWithoutExpectations]
class ImageSaverTest extends TestCase
{
	private ImageSaver $imageSaver;
	private MockObject $mockStorage;
	private Stub $mockPropFetcher;
	private MockObject $mockObjectSaver;
	private Stub $mockObjectPatcher;
	private MockObject $mockObjectFetcher;
	private LoggerFactory $loggerFactory;
	private Stub $mockLogger;

	protected function setUp(): void
	{
		$this->mockStorage       = $this->createMock(PropertyRepository::class);
		$this->mockPropFetcher   = $this->createStub(PropertyFetcher::class);
		$this->mockObjectSaver   = $this->createMock(ObjectSaver::class);
		$this->mockObjectPatcher = $this->createStub(ObjectPatcher::class);
		$this->mockObjectFetcher = $this->createMock(ObjectFetcher::class);
		$this->mockLogger        = $this->createStub(LoggerInterface::class);

		// Create LoggerFactory in test mode with mock logger
		$this->loggerFactory = new LoggerFactory(['test' => $this->mockLogger, 'level' => Level::Debug]);

		$this->imageSaver = new ImageSaver(
			$this->mockStorage,
			$this->mockPropFetcher,
			$this->mockObjectSaver,
			$this->mockObjectPatcher,
			$this->mockObjectFetcher,
			$this->loggerFactory,
			$this->createStub(Config::class),
		);
	}

	public function testTypeProperty(): void
	{
		$this->assertEquals('image', $this->imageSaver->type);
	}

	public function testSaveCreateObjectException(): void
	{
		$collection = 'test-collection';
		$objectID   = 'test-object';
		$property   = 'photo';
		$filePath   = '/tmp/test.jpg';

		// Object doesn't exist
		$this->mockObjectFetcher->expects($this->once())
			->method('existsObject')
			->willReturn(false);

		// Object creation fails
		$this->mockObjectSaver->expects($this->once())
			->method('saveObject')
			->willThrowException(new \Exception('Creation failed'));

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Object test-object does not exist in collection test-collection to save file (photo) to.');

		$this->imageSaver->save($collection, $objectID, $property, $filePath);
	}

	public function testSaveRejectsSvgByExtension(): void
	{
		// SVG must never land in an image field (it would be served back raw as
		// image/svg+xml → stored XSS). Rejected before any storage interaction.
		$this->mockObjectFetcher->expects($this->never())->method('existsObject');
		$this->mockStorage->expects($this->never())->method('saveFile');

		$this->expectException(\DomainException::class);
		$this->expectExceptionMessage('SVG files are not supported');

		$this->imageSaver->save('image', 'obj', 'photo', '/tmp/evil.svg');
	}

	public function testSaveRejectsSvgByContentEvenWhenRenamed(): void
	{
		// The served mime is content-detected, so a .png-named SVG would still
		// execute — the guard must sniff content, not just the extension.
		$tmp = tempnam(sys_get_temp_dir(), 'svgtest') . '.png';
		file_put_contents($tmp, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

		$this->mockStorage->expects($this->never())->method('saveFile');

		try {
			$this->expectException(\DomainException::class);
			$this->expectExceptionMessage('SVG files are not supported');
			$this->imageSaver->save('image', 'obj', 'photo', $tmp);
		} finally {
			@unlink($tmp);
		}
	}

	public function testInheritsFromFileSaver(): void
	{
		// Test that ImageSaver properly extends FileSaver
		$this->assertInstanceOf(FileSaver::class, $this->imageSaver);
	}

	public function testHasLoggerFactoryInjected(): void
	{
		// Test that logger factory is properly injected via dependency injection
		$reflection = new \ReflectionClass($this->imageSaver);
		$this->assertTrue($reflection->hasProperty('loggerFactory'));

		$loggerFactoryProperty = $reflection->getProperty('loggerFactory');
		$injectedFactory       = $loggerFactoryProperty->getValue($this->imageSaver);

		$this->assertInstanceOf(LoggerFactory::class, $injectedFactory);
	}

	public function testUsesLoggerAwareTrait(): void
	{
		// Test that the class inherits LoggerAwareTrait from FileSaver
		$reflection = new \ReflectionClass($this->imageSaver);
		$allTraits  = $this->getAllTraitsFromClass($reflection);
		$this->assertContains(LoggerAwareTrait::class, $allTraits);
	}

	private function getAllTraitsFromClass(\ReflectionClass $class): array
	{
		$traits = [];

		// Get traits from current class and all parent classes
		do {
			$traits = array_merge($traits, $class->getTraitNames());
		} while ($class = $class->getParentClass());

		return $traits;
	}
}
