<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Collection\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Property\Service\PropertyFactory;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\DeckCompatibilityChecker;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Storage\Sqlite\TableLayoutFactory;

#[AllowMockObjectsWithoutExpectations]
final class ObjectUrlBuilderTest extends TestCase
{
	private ObjectUrlBuilder $builder;
	private MockObject $schemaFetcher;

	protected function setUp(): void
	{
		$this->schemaFetcher = $this->createMock(SchemaFetcher::class);
		$this->builder       = new ObjectUrlBuilder(
			$this->schemaFetcher,
			new TableLayoutFactory($this->schemaFetcher, new PropertyFactory($this->schemaFetcher, $this->createMock(DeckCompatibilityChecker::class))),
		);
	}

	/**
	 * The `blog` schema, with these properties beside its id.
	 *
	 * @param array<string,array<string,mixed>> $properties
	 * @param list<string>                      $required
	 */
	private function schemaWith(array $properties, array $required = []): void
	{
		$schema             = new SchemaData();
		$schema->id         = 'blog';
		$schema->properties = ['id' => ['type' => 'string', 'field' => 'id']] + $properties;
		$schema->required   = $required;

		$this->schemaFetcher->method('fetchSchema')->willReturn($schema);
	}

	private function createCollection(string $url, bool $prettyUrl = true): CollectionData
	{
		$collection            = new CollectionData();
		$collection->id        = 'test-collection';
		$collection->schema    = 'blog';
		$collection->url       = $url;
		$collection->prettyUrl = $prettyUrl;

		return $collection;
	}

	// =========================================================================
	// buildUrl() tests
	// =========================================================================

	public function testBuildUrlReturnsEmptyStringWhenUrlEmpty(): void
	{
		$collection = $this->createCollection('');
		$object     = ['id' => 'my-post'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('');
	}

	public function testBuildUrlUsesQueryStringWhenPrettyUrlDisabled(): void
	{
		$collection = $this->createCollection('/news/', false);
		$object     = ['id' => 'my-post'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/?id=my-post');
	}

	public function testBuildUrlStripsPageFilenameWhenPrettyUrlEnabled(): void
	{
		// /blog/post.php + prettyUrl must anchor at the folder — the .php form
		// would produce PATH_INFO links the generated rewrite rules never match.
		$collection = $this->createCollection('/blog/post.php');
		$object     = ['id' => 'my-post'];

		expect($this->builder->buildUrl($collection, $object))->toBe('/blog/my-post');
	}

	public function testBuildUrlStripsIndexPhpWhenPrettyUrlEnabled(): void
	{
		$collection = $this->createCollection('/blog/index.php');
		$object     = ['id' => 'my-post'];

		expect($this->builder->buildUrl($collection, $object))->toBe('/blog/my-post');
	}

	public function testBuildUrlStripsRootLevelPageFilename(): void
	{
		$collection = $this->createCollection('/post.php');
		$object     = ['id' => 'my-post'];

		expect($this->builder->buildUrl($collection, $object))->toBe('/my-post');
	}

	public function testBuildUrlKeepsPageFilenameForQueryStringUrls(): void
	{
		// Query-string mode needs the actual page file to execute.
		$collection = $this->createCollection('/blog/post.php', false);
		$object     = ['id' => 'my-post'];

		expect($this->builder->buildUrl($collection, $object))->toBe('/blog/post.php?id=my-post');
	}

	public function testBuildUrlRendersTemplateEvenWhenPrettyUrlFlagDisabled(): void
	{
		// Templated URLs are implicitly pretty — the `prettyUrl` flag is
		// ignored when placeholders are present. Writing a template and
		// leaving the flag off can't produce a useful `?id=` URL anyway.
		$collection = $this->createCollection('/news/{{ category }}/{{ id }}', false);
		$object     = ['id' => 'my-post', 'category' => 'tech'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/tech/my-post');
	}

	public function testBuildUrlRendersSlimStyleTemplateEvenWhenPrettyUrlFlagDisabled(): void
	{
		// Slim-style `{id}` placeholders are normalized to Twig-style and
		// rendered the same way — same implicit-pretty behaviour.
		$collection = $this->createCollection('/blog/{id}', false);
		$object     = ['id' => 'welcome'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/blog/welcome');
	}

	public function testBuildUrlUsesSimplePrettyUrlWithoutTemplate(): void
	{
		$collection = $this->createCollection('/news/');
		$object     = ['id' => 'my-post'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/my-post');
	}

	public function testBuildUrlTrimsTrailingSlashForSimplePrettyUrl(): void
	{
		$collection = $this->createCollection('/news');
		$object     = ['id' => 'my-post'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/my-post');
	}

	public function testBuildUrlRendersTemplateWithObjectData(): void
	{
		$collection = $this->createCollection('/news/{{ category }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => 'technology'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/technology/my-post');
	}

	public function testBuildUrlAutoAppendsIdWhenNotInTemplate(): void
	{
		$collection = $this->createCollection('/news/{{ category }}');
		$object     = ['id' => 'my-post', 'category' => 'tech'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/tech/my-post');
	}

	public function testBuildUrlSlugifiesValues(): void
	{
		$collection = $this->createCollection('/news/{{ category }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => 'Technology & Science'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/technology-science/my-post');
	}

	public function testBuildUrlHandlesMissingFieldsAsEmptyStrings(): void
	{
		$collection = $this->createCollection('/news/{{ category }}/{{ id }}');
		$object     = ['id' => 'my-post']; // category missing

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news//my-post');
	}

	public function testBuildUrlHandlesArrayValuesAsEmpty(): void
	{
		$collection = $this->createCollection('/news/{{ tags }}/{{ id }}');
		$object     = ['id' => 'my-post', 'tags' => ['tech', 'news']];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news//my-post');
	}

	// =========================================================================
	// Filter tests
	// =========================================================================

	public function testBuildUrlAppliesLowerFilter(): void
	{
		$collection = $this->createCollection('/news/{{ category | lower }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => 'TECHNOLOGY'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/technology/my-post');
	}

	public function testBuildUrlAppliesUpperFilter(): void
	{
		$collection = $this->createCollection('/news/{{ category | upper | raw }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => 'technology'];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/TECHNOLOGY/my-post');
	}

	public function testBuildUrlAppliesTrimFilter(): void
	{
		$collection = $this->createCollection('/news/{{ category | trim }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => '  tech  '];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/tech/my-post');
	}

	public function testBuildUrlRawFilterSkipsSlugify(): void
	{
		$collection = $this->createCollection('/news/{{ category | raw }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => 'Technology & Science'];

		$result = $this->builder->buildUrl($collection, $object);

		// With raw filter, special characters are preserved
		expect($result)->toBe('/news/Technology & Science/my-post');
	}

	public function testBuildUrlAppliesMultipleFilters(): void
	{
		$collection = $this->createCollection('/news/{{ category | trim | lower }}/{{ id }}');
		$object     = ['id' => 'my-post', 'category' => '  TECH  '];

		$result = $this->builder->buildUrl($collection, $object);

		expect($result)->toBe('/news/tech/my-post');
	}

	// =========================================================================
	// isTemplateUrl() tests
	// =========================================================================

	public function testIsTemplateUrlReturnsTrueForTemplateUrls(): void
	{
		expect($this->builder->isTemplateUrl('/news/{{ id }}'))->toBeTrue();
		expect($this->builder->isTemplateUrl('/news/{{ category }}/{{ id }}'))->toBeTrue();
		expect($this->builder->isTemplateUrl('{{id}}'))->toBeTrue();
	}

	public function testIsTemplateUrlReturnsFalseForNonTemplateUrls(): void
	{
		expect($this->builder->isTemplateUrl('/news/'))->toBeFalse();
		expect($this->builder->isTemplateUrl('/news/my-post'))->toBeFalse();
		expect($this->builder->isTemplateUrl(''))->toBeFalse();
	}

	// =========================================================================
	// hasEmptySegments() tests
	// =========================================================================

	public function testHasEmptySegmentsDetectsDoubleSlashes(): void
	{
		expect($this->builder->hasEmptySegments('/news//my-post'))->toBeTrue();
		expect($this->builder->hasEmptySegments('//news/my-post'))->toBeTrue();
		expect($this->builder->hasEmptySegments('/news/my-post//'))->toBeTrue();
	}

	public function testHasEmptySegmentsReturnsFalseForValidUrls(): void
	{
		expect($this->builder->hasEmptySegments('/news/my-post'))->toBeFalse();
		expect($this->builder->hasEmptySegments('/news/tech/my-post'))->toBeFalse();
		expect($this->builder->hasEmptySegments('/'))->toBeFalse();
	}

	// =========================================================================
	// extractTemplateFields() tests
	// =========================================================================

	public function testExtractTemplateFieldsReturnsFieldNames(): void
	{
		$fields = $this->builder->extractTemplateFields('/news/{{ category }}/{{ id }}');

		expect($fields)->toBe(['category', 'id']);
	}

	public function testExtractTemplateFieldsHandlesFilters(): void
	{
		$fields = $this->builder->extractTemplateFields('/news/{{ category | lower }}/{{ id | trim }}');

		expect($fields)->toBe(['category', 'id']);
	}

	public function testExtractTemplateFieldsHandlesWhitespace(): void
	{
		$fields = $this->builder->extractTemplateFields('/news/{{  category  }}/{{id}}');

		expect($fields)->toBe(['category', 'id']);
	}

	public function testExtractTemplateFieldsReturnsUniqueFields(): void
	{
		$fields = $this->builder->extractTemplateFields('/news/{{ id }}/related/{{ id }}');

		expect($fields)->toBe(['id']);
	}

	public function testExtractTemplateFieldsReturnsEmptyForNoTemplates(): void
	{
		$fields = $this->builder->extractTemplateFields('/news/my-post');

		expect($fields)->toBe([]);
	}

	// =========================================================================
	// A URL keyed on a unique property
	// =========================================================================

	private const array HANDLE = ['type' => 'string', 'field' => 'text', 'unique' => true];

	public function testAPatternWithAUniqueTextPropertyAndNoIdIsKeyedOnIt(): void
	{
		$this->schemaWith(['handle' => self::HANDLE, 'city' => ['type' => 'string', 'field' => 'text']]);

		expect($this->builder->keyOf($this->createCollection('/@{handle}')))->toBe('handle')
			->and($this->builder->keyOf($this->createCollection('/people/{{ city }}/{{ handle }}')))->toBe('handle');
	}

	public function testTheIdIsTheKeyWheneverThePatternHasIt(): void
	{
		$this->schemaWith(['handle' => self::HANDLE]);

		expect($this->builder->keyOf($this->createCollection('/@{handle}/{id}')))->toBeNull()
			->and($this->builder->buildUrl($this->createCollection('/@{handle}/{id}'), ['id' => 'm1', 'handle' => 'joe']))->toBe('/@joe/m1');
	}

	public function testAPlainPrefixAndAPatternWithNoUniquePropertyAreFoundById(): void
	{
		$this->schemaWith(['city' => ['type' => 'string', 'field' => 'text']]);

		expect($this->builder->keyOf($this->createCollection('/people')))->toBeNull()
			->and($this->builder->keyOf($this->createCollection('/people/{city}')))->toBeNull()
			// As before: the id is added to the end.
			->and($this->builder->buildUrl($this->createCollection('/people/{city}'), ['id' => 'm1', 'city' => 'San Diego']))->toBe('/people/san-diego/m1');
	}

	public function testAUniquePropertyThatIsNotPlainTextCannotBeTheKey(): void
	{
		$this->schemaWith([
			'number' => ['type' => 'integer', 'field' => 'number', 'unique' => true],
			'secret' => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'unique' => true],
			'tags'   => ['type' => 'array', 'field' => 'list', 'unique' => true],
		]);

		expect($this->builder->keyOf($this->createCollection('/n/{number}')))->toBeNull()
			->and($this->builder->keyOf($this->createCollection('/n/{secret}')))->toBeNull()
			->and($this->builder->keyOf($this->createCollection('/n/{tags}')))->toBeNull()
			->and($this->builder->buildUrl($this->createCollection('/n/{number}'), ['id' => 'm1', 'number' => 7]))->toBe('/n/7/m1');
	}

	public function testAKeyedUrlHoldsTheValueAndNoId(): void
	{
		$this->schemaWith(['handle' => self::HANDLE, 'city' => ['type' => 'string', 'field' => 'text']]);

		expect($this->builder->buildUrl($this->createCollection('/@{handle}'), ['id' => 'm1', 'handle' => 'joe']))->toBe('/@joe')
			// The other placeholders are still made URL-safe.
			->and($this->builder->buildUrl($this->createCollection('/people/{city}/{handle}'), ['id' => 'm1', 'handle' => 'joe', 'city' => 'San Diego']))->toBe('/people/san-diego/joe');
	}

	public function testTheKeyGoesIntoTheUrlAsItIsSaved(): void
	{
		$this->schemaWith(['handle' => self::HANDLE]);
		$members = $this->createCollection('/@{{ handle | lower }}');

		// Not lowered, not made a slug: the router looks this exact value up.
		expect($this->builder->buildUrl($members, ['id' => 'm1', 'handle' => 'Joe_W']))->toBe('/@Joe_W')
			->and($this->builder->buildUrl($members, ['id' => 'm2', 'handle' => 'a b&c']))->toBe('/@a%20b%26c');
	}

	public function testAnObjectWithoutItsKeyHasNoUrl(): void
	{
		$this->schemaWith(['handle' => self::HANDLE]);
		$members = $this->createCollection('/@{handle}');

		foreach ([[], ['handle' => ''], ['handle' => null], ['handle' => 'a/b'], ['handle' => '..'], ['handle' => ['x']]] as $without) {
			expect($this->builder->buildUrl($members, ['id' => 'm1'] + $without))->toBe('');
		}
	}

	public function testTheKeyIsNotReportedAsNotRequired(): void
	{
		$this->schemaWith(['handle' => self::HANDLE, 'city' => ['type' => 'string', 'field' => 'text']]);

		expect($this->builder->validateTemplateFields('/people/{city}/{handle}', 'blog'))
			->toBe(['notIndexed' => [], 'notRequired' => ['city'], 'notKey' => []]);
	}

	public function testAUniquePropertyThatCannotBeTheKeyIsReported(): void
	{
		$this->schemaWith(['number' => ['type' => 'integer', 'field' => 'number', 'unique' => true]], ['number']);

		expect($this->builder->validateTemplateFields('/n/{number}', 'blog')['notKey'])->toBe(['number'])
			// With the id in the pattern there is nothing to report: the id is the key.
			->and($this->builder->validateTemplateFields('/n/{number}/{id}', 'blog')['notKey'])->toBe([]);
	}

	// =========================================================================
	// validateTemplateFields() tests
	// =========================================================================

	public function testValidateTemplateFieldsReturnsNotIndexedFields(): void
	{
		$schema           = new SchemaData();
		$schema->id       = 'blog';
		$schema->index    = ['title', 'date'];
		$schema->required = ['title'];

		$this->schemaFetcher
			->expects($this->atLeastOnce())->method('fetchSchema')
			->with('blog')
			->willReturn($schema);

		$result = $this->builder->validateTemplateFields('/news/{{ category }}/{{ id }}', 'blog');

		expect($result['notIndexed'])->toBe(['category']);
	}

	public function testValidateTemplateFieldsReturnsNotRequiredFields(): void
	{
		$schema           = new SchemaData();
		$schema->id       = 'blog';
		$schema->index    = ['title', 'category'];
		$schema->required = ['title'];

		$this->schemaFetcher
			->expects($this->atLeastOnce())->method('fetchSchema')
			->with('blog')
			->willReturn($schema);

		$result = $this->builder->validateTemplateFields('/news/{{ category }}/{{ id }}', 'blog');

		expect($result['notRequired'])->toBe(['category']);
	}

	public function testValidateTemplateFieldsExcludesIdFromValidation(): void
	{
		$schema           = new SchemaData();
		$schema->id       = 'blog';
		$schema->index    = []; // id not in index
		$schema->required = []; // id not in required

		$this->schemaFetcher
			->expects($this->atLeastOnce())->method('fetchSchema')
			->with('blog')
			->willReturn($schema);

		$result = $this->builder->validateTemplateFields('/news/{{ id }}', 'blog');

		// id should not appear in either list
		expect($result['notIndexed'])->toBe([]);
		expect($result['notRequired'])->toBe([]);
	}

	public function testValidateTemplateFieldsHandlesMissingSchema(): void
	{
		$this->schemaFetcher
			->expects($this->atLeastOnce())->method('fetchSchema')
			->with('nonexistent')
			->willThrowException(new \Exception('Schema not found'));

		$result = $this->builder->validateTemplateFields('/news/{{ category }}/{{ id }}', 'nonexistent');

		// Should return empty arrays when schema not found
		expect($result['notIndexed'])->toBe([]);
		expect($result['notRequired'])->toBe([]);
	}
}
