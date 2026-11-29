<?php

declare(strict_types=1);

use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\Admin\Form\Builder\DeckItemForm;
use TotalCMS\Domain\Admin\Form\FormOptions;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionEditionService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\DataView\Service\DataViewFilter;
use TotalCMS\Domain\Index\Service\IndexFilter;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Support\Config;

/**
 * Covers DeckItemForm's preset inheritance. DeckItemForm is used when a deck
 * item is edited in its own dedicated form (distinct code path from inline
 * DeckItem rendering). Its `deckFieldDefaults` and `fieldAttributeSettings`
 * must run schema settings through the preset pipeline so named presets like
 * `st-simple` and type-default presets reach the rendered field.
 */
describe('DeckItemForm preset resolution', function (): void {
	beforeEach(function (): void {
		$this->objectFetcher            = $this->createStub(ObjectFetcher::class);
		$this->collectionFetcher        = $this->createStub(CollectionFetcher::class);
		$this->collectionLister         = $this->createStub(CollectionLister::class);
		$this->indexReader              = $this->createStub(IndexReader::class);
		$this->indexFilter              = $this->createStub(IndexFilter::class);
		$this->schemaFetcher            = $this->createStub(SchemaFetcher::class);
		$this->schemaLister             = $this->createStub(SchemaLister::class);
		$this->accessGroupLister        = $this->createStub(AccessGroupLister::class);
		$this->collectionEditionService = $this->createStub(CollectionEditionService::class);
		$this->editionFeatures          = $this->createStub(EditionFeatureService::class);
		$this->dataViewFilter           = $this->createStub(DataViewFilter::class);
		$this->csrfManager              = $this->createStub(CSRFTokenManager::class);
		$this->config                   = Config::init();
		$this->metaResolver             = $this->createMock(PropertyMetaResolver::class);

		$this->collectionData         = new CollectionData();
		$this->collectionData->id     = 'blog-pro';
		$this->collectionData->schema = 'blog-pro';

		// Deck schema — the one swapped in by DeckItemForm::init() via detectDeckref().
		$this->deckSchema             = new SchemaData();
		$this->deckSchema->id         = 'comment';
		$this->deckSchema->properties = [
			'comment' => [
				'field'    => 'styledtext',
				'label'    => 'Comment',
				'settings' => ['preset' => 'st-simple'],
			],
			'title' => [
				'field' => 'text',
				'label' => 'Title',
			],
		];
		$this->deckSchema->required = [];

		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collectionData);
		$this->schemaFetcher->method('fetchSchema')->willReturn($this->deckSchema);

		$this->services = formServices([
			'objectFetcher'            => $this->objectFetcher,
			'collectionFetcher'        => $this->collectionFetcher,
			'collectionLister'         => $this->collectionLister,
			'collectionReader'         => $this->indexReader,
			'indexFilter'              => $this->indexFilter,
			'schemaFetcher'            => $this->schemaFetcher,
			'schemaLister'             => $this->schemaLister,
			'accessGroupLister'        => $this->accessGroupLister,
			'collectionEditionService' => $this->collectionEditionService,
			'editionFeatures'          => $this->editionFeatures,
			'dataViewFilter'           => $this->dataViewFilter,
			'csrfManager'              => $this->csrfManager,
			'config'                   => $this->config,
			'metaResolver'             => $this->metaResolver,
		]);
	});

	function buildDeckItemForm(object $ctx): DeckItemForm
	{
		$form = new DeckItemForm($ctx->services, new FormOptions(api: '/api', collection: 'blog-pro', id: 'post-1'), property: 'comments', itemId: 'c-1');

		// Force the swapped-in deck schema and schemaref so we can test in isolation.
		$ref = new ReflectionClass($form);
		$ref->getProperty('schemaData')->setValue($form, $ctx->deckSchema);
		$ref->getProperty('schemaref')->setValue($form, 'https://www.totalcms.co/schemas/deck/comment.json');

		return $form;
	}

	function callDeckFieldDefaults(DeckItemForm $form, string $property): array
	{
		$ref    = new ReflectionClass($form);
		$method = $ref->getMethod('deckFieldDefaults');

		return $method->invoke($form, $property);
	}

	function callFieldAttributeSettings(DeckItemForm $form, string $property): array
	{
		$ref    = new ReflectionClass($form);
		$method = $ref->getMethod('fieldAttributeSettings');

		return $method->invoke($form, $property);
	}

	test('deckFieldDefaults resolves a named preset on the schema settings', function (): void {
		$this->metaResolver
			->expects($this->atLeastOnce())
			->method('resolvePreset')
			->with(['preset' => 'st-simple'])
			->willReturn(['height' => 300, 'buttons' => ['bold', 'italic']]);

		$form     = buildDeckItemForm($this);
		$defaults = callDeckFieldDefaults($form, 'comment');

		expect($defaults['settings'])->toBe(['height' => 300, 'buttons' => ['bold', 'italic']]);
		expect($defaults['field'])->toBe('styledtext');
	});

	test('deckFieldDefaults falls back to type-default preset when settings are empty', function (): void {
		$this->metaResolver->method('resolvePreset')->willReturn([]);
		$this->metaResolver
			->expects($this->atLeastOnce())
			->method('resolveTypePreset')
			->with('text')
			->willReturn(['maxlength' => 120]);

		$form     = buildDeckItemForm($this);
		$defaults = callDeckFieldDefaults($form, 'title');

		expect($defaults['settings'])->toBe(['maxlength' => 120]);
	});

	test('fieldAttributeSettings extracts HTML attrs from preset-resolved settings', function (): void {
		$this->metaResolver
			->method('resolvePreset')
			->willReturn(['rows' => 6, 'maxlength' => 500, 'height' => 300]);

		$form  = buildDeckItemForm($this);
		$attrs = callFieldAttributeSettings($form, 'comment');

		// Only keys from TotalForm::ATTRIBUTE_SETTINGS are kept (rows, maxlength).
		// `height` isn't a form-field HTML attribute so it's filtered out.
		expect($attrs)->toHaveKey('rows');
		expect($attrs['rows'])->toBe(6);
		expect($attrs)->toHaveKey('maxlength');
		expect($attrs['maxlength'])->toBe(500);
		expect($attrs)->not->toHaveKey('height');
	});
});

allowMocksWithoutExpectations();
