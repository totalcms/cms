<?php

declare(strict_types=1);

namespace Tests\Unit\Property\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Property\Data\CardData;
use TotalCMS\Domain\Property\Data\ColorData;
use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Property\Data\DeckData;
use TotalCMS\Domain\Property\Data\IntegerData;
use TotalCMS\Domain\Property\Data\PasswordData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Domain\Property\Exception\PasswordTooShortException;
use TotalCMS\Domain\Property\Service\PropertyFactory;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\DeckCompatibilityChecker;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Tests for PropertyFactory service - critical component for property data creation and processing.
 */
#[AllowMockObjectsWithoutExpectations]
class PropertyFactoryTest extends TestCase
{
	private PropertyFactory $propertyFactory;
	private MockObject $schemaFetcher;
	private MockObject $deckCompatibilityChecker;

	protected function setUp(): void
	{
		$this->schemaFetcher            = $this->createMock(SchemaFetcher::class);
		$this->deckCompatibilityChecker = $this->createMock(DeckCompatibilityChecker::class);

		$this->propertyFactory = new PropertyFactory(
			$this->schemaFetcher,
			$this->deckCompatibilityChecker
		);
	}

	public function testGeneratePropertyDispatchesToCardWhenFieldIsCardEvenIfTypeIsArray(): void
	{
		// Schemas authored in the admin editor sometimes carry `type: "array"`
		// alongside `field: "card"`. Without dispatching on `field`, generateProperty
		// would fall through to ArrayData and strip the children's keys, corrupting
		// the card's `{image: ..., title: ...}` into `[imgData, text]`.
		$cardSchema             = new SchemaData();
		$cardSchema->id         = 'card-schema';
		$cardSchema->properties = [
			'image' => ['field' => 'image', 'type' => 'image'],
			'title' => ['field' => 'text', 'type' => 'string'],
		];

		$this->schemaFetcher->method('fetchSchema')->willReturn($cardSchema);
		$this->deckCompatibilityChecker->method('isCompatible')->willReturn(true);

		$definition = PropertyDefinition::fromArray([
			'type'      => 'array', // legacy/editor-set type
			'field'     => 'card',  // the real shape signal
			'schemaref' => 'card-schema',
		]);

		$value = ['image' => ['name' => 'pic.jpg', 'size' => 100], 'title' => 'card title'];

		$property = $this->propertyFactory->generateProperty($definition, $value);

		$this->assertInstanceOf(CardData::class, $property);
		$transformed = $property->transform();
		$this->assertFalse(array_is_list($transformed));
		$this->assertArrayHasKey('image', $transformed);
		$this->assertArrayHasKey('title', $transformed);
	}

	public function testCreateCardWithImageChildPreservesObjectShape(): void
	{
		// Repro of Phase 2 bug: card with image child being saved as a list `[imgData, text]`
		// instead of an object `{image: imgData, title: text}`.
		$cardSchema             = new SchemaData();
		$cardSchema->id         = 'card-schema';
		$cardSchema->properties = [
			'image' => ['field' => 'image', 'type' => 'image'],
			'title' => ['field' => 'text', 'type' => 'string'],
		];

		$this->schemaFetcher->method('fetchSchema')->willReturn($cardSchema);
		$this->deckCompatibilityChecker->method('isCompatible')->willReturn(true);

		// What the JS form sends after `card.getValue()` — an associative object.
		$value = [
			'image' => [
				'alt'        => '',
				'name'       => '',
				'palette'    => ['#000000', '#000000', '#000000', '#000000', '#000000'],
				'focalpoint' => ['x' => 50, 'y' => 50],
				'tags'       => [],
				'exif'       => ['nodata' => ''],
				'size'       => null,
				'width'      => null,
				'height'     => null,
				'mime'       => '',
				'link'       => '',
				'featured'   => false,
				'uploadDate' => '',
			],
			'title' => 'test card',
		];

		$definition = PropertyDefinition::fromArray([
			'field'     => 'card',
			'type'      => 'card',
			'schemaref' => 'card-schema',
		]);

		$card = $this->propertyFactory->createCard($definition, $value);

		$transformed = $card->transform();

		// Must be an associative array with named keys, never a sequential list.
		$this->assertFalse(array_is_list($transformed), 'CardData must serialize as object, not array');
		$this->assertArrayHasKey('image', $transformed);
		$this->assertArrayHasKey('title', $transformed);
		$this->assertSame('test card', $transformed['title']);
	}

	public function testGeneratePropertyWithStringType(): void
	{
		$propertySchema = ['type' => 'string'];
		$value          = 'Hello World';

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(StringData::class, $property);
		$this->assertEquals('Hello World', $property->transform());
	}

	public function testGeneratePropertyWithDateType(): void
	{
		$propertySchema = ['type' => 'date'];
		$value          = '2024-01-15';

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(DateData::class, $property);
	}

	public function testGeneratePropertyWithColorType(): void
	{
		$propertySchema = ['type' => 'color'];
		$value          = '#ff0000';

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(ColorData::class, $property);
	}

	public function testGeneratePropertyWithRefSchema(): void
	{
		$propertySchema = ['$ref' => 'https://example.com/schemas/string.json'];
		$value          = 'Test Value';

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(StringData::class, $property);
		$this->assertEquals('Test Value', $property->transform());
	}

	public function testGeneratePropertyWithDefaultValue(): void
	{
		$propertySchema = [
			'type'    => 'string',
			'default' => 'Default Value',
		];
		$value = null;

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(StringData::class, $property);
		$this->assertEquals('Default Value', $property->transform());
	}

	public function testGeneratePropertyWithSettings(): void
	{
		$propertySchema = [
			'type'     => 'string',
			'settings' => ['maxLength' => 100],
		];
		$value = 'Test';

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(StringData::class, $property);
		$this->assertEquals(['maxLength' => 100], $property->settings);
	}

	public function testGeneratePropertyWithNullValue(): void
	{
		$propertySchema = ['type' => 'string'];
		$value          = null;

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(StringData::class, $property);
	}

	public function testGeneratePropertyThrowsExceptionForUnknownType(): void
	{
		$propertySchema = ['type' => 'unknowntype'];
		$value          = 'test';

		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Unknown property type "unknowntype" for property "position".');

		$this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value, 'position');
	}

	public function testGeneratePropertyNamesTheTypeWhenThePropertyIsAnonymous(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Unknown property type "unknowntype".');

		$this->propertyFactory->generateProperty(PropertyDefinition::fromArray(['type' => 'unknowntype']), 'test');
	}

	/**
	 * The docs recommend `"type": "integer"` for whole numbers, and the reserved
	 * schemas use it, but there is no IntegerData class: building the class
	 * name from the type threw "Unknown property type" on every save.
	 */
	public function testGeneratePropertyAcceptsIntegerAsAWholeNumber(): void
	{
		$definition = PropertyDefinition::fromArray(['type' => 'integer', 'field' => 'number', 'default' => 0]);

		$property = $this->propertyFactory->generateProperty($definition, '3', 'position');
		$this->assertInstanceOf(IntegerData::class, $property);
		$this->assertSame(3, $property->transform());

		$fromDefault = $this->propertyFactory->generateProperty($definition, null, 'position');
		$this->assertSame(0, $fromDefault->transform());

		// Objects are validated against the schema after transform, so a
		// fraction must survive to be rejected there, not be truncated to 2
		$fraction = $this->propertyFactory->generateProperty($definition, 2.5, 'position');
		$this->assertSame(2.5, $fraction->transform());
	}

	public function testCreateDeckWithEmptyValue(): void
	{
		$propertySchema = ['type' => 'deck'];
		$value          = [];
		$settings       = ['deckref' => 'test-schema'];

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value, $settings);

		$this->assertInstanceOf(DeckData::class, $deck);
		$this->assertSame([], $deck->transform());
	}

	public function testCreateDeckWithNullValue(): void
	{
		$propertySchema = ['type' => 'deck'];
		$value          = null;
		$settings       = [];

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value, $settings);

		$this->assertInstanceOf(DeckData::class, $deck);
		$this->assertSame([], $deck->transform());
	}

	public function testCreateDeckWithNonArrayValue(): void
	{
		$propertySchema = ['type' => 'deck'];
		$value          = 'not an array';
		$settings       = [];

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value, $settings);

		$this->assertInstanceOf(DeckData::class, $deck);
		$this->assertSame([], $deck->transform());
	}

	public function testCreateDeckWithoutDeckref(): void
	{
		$propertySchema = ['type' => 'deck'];
		$value          = [
			'item1' => ['title' => 'Test Item', 'description' => 'Test Description'],
		];
		$settings = [];

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value, $settings);

		$this->assertInstanceOf(DeckData::class, $deck);
		$deckArray = $deck->transform();
		$this->assertArrayHasKey('item1', $deckArray);
		$this->assertEquals('Test Item', $deckArray['item1']['title']);
	}

	public function testCreateDeckWithSchemaExceptionFallsBackToOriginalData(): void
	{
		$propertySchema = [
			'type'    => 'deck',
			'deckref' => 'https://example.com/schemas/error.json',
		];
		$value = [
			'item1' => ['title' => 'Test Item'],
		];

		$this->schemaFetcher
			->expects($this->once())
			->method('fetchSchema')
			->with('error')
			->willThrowException(new \Exception('Schema not found'));

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(DeckData::class, $deck);
		$deckArray = $deck->transform();
		$this->assertArrayHasKey('item1', $deckArray);
		$this->assertEquals('Test Item', $deckArray['item1']['title']);
	}

	public function testCreateDeckSkipsNonArrayItems(): void
	{
		$propertySchema = [
			'type'    => 'deck',
			'deckref' => 'https://example.com/schemas/item.json',
		];
		$value = [
			'item1' => ['title' => 'Valid Item'],
			'item2' => 'not an array',
			'item3' => ['title' => 'Another Valid Item'],
		];

		// Mock schema data
		$mockSchema = new SchemaData([
			'properties' => [
				'title' => ['type' => 'string'],
			],
		]);

		$this->schemaFetcher
			->expects($this->once())
			->method('fetchSchema')
			->willReturn($mockSchema);

		$this->deckCompatibilityChecker
			->expects($this->once())
			->method('isCompatible')
			->willReturn(true);

		$deck = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema), $value);

		$deckArray = $deck->transform();
		$this->assertArrayHasKey('item1', $deckArray);
		$this->assertArrayNotHasKey('item2', $deckArray); // Non-array item should be skipped
		$this->assertArrayHasKey('item3', $deckArray);
	}

	public function testProcessIndividualDeckItemWithoutPropertyConfig(): void
	{
		$collection   = 'test-collection';
		$propertyName = 'nonexistent';
		$itemData     = ['id' => 'item1', 'title' => 'Test'];

		// Mock collection schema without the requested property
		$mockCollectionSchema = new SchemaData([
			'$schema'    => 'https://json-schema.org/draft/2020-12/schema',
			'type'       => 'object',
			'properties' => [
				'other_property' => ['type' => 'string'],
			],
		]);

		$this->schemaFetcher
			->expects($this->once())
			->method('fetchSchemaForCollection')
			->with($collection)
			->willReturn($mockCollectionSchema);

		$result = $this->propertyFactory->processIndividualDeckItem($collection, $propertyName, $itemData);

		// Should return original data unchanged
		$this->assertEquals($itemData, $result);
	}

	public function testGeneratePropertyWithDeckType(): void
	{
		$propertySchema = [
			'type'     => 'deck',
			'settings' => ['maxItems' => 5],
		];
		$value = [
			'item1' => ['title' => 'Test Item'],
		];

		$property = $this->propertyFactory->generateProperty(PropertyDefinition::fromArray($propertySchema), $value);

		$this->assertInstanceOf(DeckData::class, $property);
		$this->assertEquals(['maxItems' => 5], $property->settings);
	}

	public function testDeckrefFromDifferentSchemaLocations(): void
	{
		// Test deckref in property root
		$propertySchema1 = [
			'type'    => 'deck',
			'deckref' => 'root-schema',
		];

		// Test deckref in settings
		$propertySchema2 = [
			'type'     => 'deck',
			'settings' => ['deckref' => 'settings-schema'],
		];

		$value = [
			'item1' => ['title' => 'Test'],
		];

		// Mock for first test
		$mockSchema = new SchemaData([
			'$schema'    => 'https://json-schema.org/draft/2020-12/schema',
			'type'       => 'object',
			'properties' => ['title' => ['type' => 'string']],
		]);
		$this->schemaFetcher->expects($this->exactly(2))
			->method('fetchSchema')
			->willReturn($mockSchema);

		$this->deckCompatibilityChecker->expects($this->exactly(2))
			->method('isCompatible')
			->willReturn(true);

		$deck1 = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema1), $value);
		$deck2 = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema2), $value);

		$this->assertInstanceOf(DeckData::class, $deck1);
		$this->assertInstanceOf(DeckData::class, $deck2);
	}

	/**
	 * Canonical-path coverage: createDeck resolves the schema via the new `schemaref`
	 * key (top-level and inside settings).
	 */
	public function testSchemaRefFromDifferentSchemaLocations(): void
	{
		$propertySchema1 = [
			'type'      => 'deck',
			'schemaref' => 'root-schemaref',
		];
		$propertySchema2 = [
			'type'     => 'deck',
			'settings' => ['schemaref' => 'settings-schemaref'],
		];

		$value = ['item1' => ['title' => 'Test']];

		$mockSchema = new SchemaData([
			'$schema'    => 'https://json-schema.org/draft/2020-12/schema',
			'type'       => 'object',
			'properties' => ['title' => ['type' => 'string']],
		]);
		$this->schemaFetcher->expects($this->exactly(2))
			->method('fetchSchema')
			->willReturn($mockSchema);

		$this->deckCompatibilityChecker->expects($this->exactly(2))
			->method('isCompatible')
			->willReturn(true);

		$deck1 = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema1), $value);
		$deck2 = $this->propertyFactory->createDeck(PropertyDefinition::fromArray($propertySchema2), $value);

		$this->assertInstanceOf(DeckData::class, $deck1);
		$this->assertInstanceOf(DeckData::class, $deck2);
	}

	/** The schema check sees the hash, which is always long enough: the length is checked here. */
	public function testAPasswordShorterThanItsMinLengthIsRefused(): void
	{
		$definition = PropertyDefinition::fromArray(['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'minLength' => 8]);

		try {
			$this->propertyFactory->generateProperty($definition, 'seven77', 'password');
			$this->fail('A seven-character password passed a minLength of 8.');
		} catch (PasswordTooShortException $e) {
			$this->assertSame(8, $e->minimum);
			$this->assertSame('Schema Validation Failed. (/password) Minimum string length is 8, found 7', $e->getMessage());
		}
	}

	public function testAPasswordIsMeasuredInCharactersAndHashedWhenLongEnough(): void
	{
		$definition = PropertyDefinition::fromArray(['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'minLength' => 8]);

		// Eight characters, sixteen bytes.
		$property = $this->propertyFactory->generateProperty($definition, 'éééééééé', 'password');

		$this->assertInstanceOf(PasswordData::class, $property);
		$this->assertTrue(password_verify('éééééééé', (string)$property));
	}

	public function testAStoredHashAndAnEmptyPasswordAreNotMeasured(): void
	{
		$definition = PropertyDefinition::fromArray(['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'minLength' => 80]);
		$hash       = '$2y$04$HV/ttxWmitQWiZXWNoH9uOqM20DkbF81IjpQfIMdCXJYh00aFqZfa';

		$this->assertSame($hash, (string)$this->propertyFactory->generateProperty($definition, $hash, 'password'));
		$this->assertSame('', (string)$this->propertyFactory->generateProperty($definition, '', 'password'));
	}
}
