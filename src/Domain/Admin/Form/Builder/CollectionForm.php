<?php

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\Admin\Form\FormOptions;
use TotalCMS\Domain\Admin\Form\FormServices;
use TotalCMS\Domain\Admin\FormField\SelectField;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Schema\Data\SchemaData;

/**
 * Total Form Builder.
 */
class CollectionForm extends TotalForm
{
	public function __construct(FormServices $services, FormOptions $options)
	{
		// A new collection lands on its own edit page; nothing pre-fills the form.
		if ($options->newActions === []) {
			$options = $options->with(newActions: [['action' => 'redirect-object', 'link' => '?id=']]);
		}

		parent::__construct($services, $options->with(data: []));
	}

	#[\Override]
	protected function init(): void
	{
		parent::init();

		$this->route = '/collections';

		if ($this->id !== '') {
			$this->initCollectionData();
			$this->route  = '/collections/' . $this->id;
			$this->method = 'PUT';
		}
		$this->formType   = 'collection';
		$this->schema     = 'collection';
		$this->schemaData = $this->services->schemaFetcher->fetchSchema($this->schema);
	}

	public function getCollectionSchema(): ?SchemaData
	{
		$schema = (string)$this->fields['schema']->getValue();
		if ($schema === '') {
			return null;
		}

		return $this->services->schemaFetcher->fetchSchema($schema);
	}

	private function initCollectionData(): void
	{
		$collectionData = $this->services->collectionFetcher->fetchCollection($this->id);

		if (is_null($collectionData)) {
			$this->buildError = "Collection {$this->id} not found for TotalForm";

			return;
		}

		$this->collectionData = $collectionData;
	}

	#[\Override]
	protected function fieldContent(): string
	{
		// Generate the schema field options
		$schemaField = $this->fields['schema'];
		if ($schemaField instanceof SelectField) {
			$options = $this->schemaOptions();

			$schemaField->setOptions($options);
			if ($this->method === 'PUT') {
				// disable schema for edit mode
				$schemaField->disable();
			}
		}
		$this->hideUserFields();

		return parent::fieldContent();
	}

	/**
	 * The registration and login page fields only mean something for a
	 * collection that holds users. The new-collection form has no schema yet
	 * and hides them too, as the owner picker is empty there.
	 */
	private function hideUserFields(): void
	{
		$holdsUsers = $this->collectionData instanceof CollectionData
			&& $this->optionSources()->schemaIsOrInherits($this->collectionData->schema, 'auth');

		if ($holdsUsers) {
			return;
		}

		foreach (['publicRegistration', 'requireEmailVerification', 'registrationGroups', ...CollectionData::AUTH_PAGES] as $name) {
			if (isset($this->fields[$name])) {
				$this->fields[$name]->hide();
			}
		}
	}

	/**
	 * The schema ids to choose from, grouped, in the order they are shown.
	 *
	 * The schema a collection already has is always one of them, whatever the
	 * lists leave out: without it the disabled select shows the first option,
	 * and saving would write that schema to the collection.
	 *
	 * @return array<int|string,string|array<string>>
	 */
	private function schemaOptions(): array
	{
		$groups = array_filter([
			'Custom Schemas'    => $this->customSchemas(),
			'Extension Schemas' => $this->extensionSchemas(),
			'Reserved Schemas'  => $this->reservedSchemas(),
		], static fn (array $ids): bool => $ids !== []);

		$stored = $this->collectionData instanceof CollectionData ? $this->collectionData->schema : '';
		if ($stored !== '' && !in_array($stored, array_merge(...array_values($groups)), true)) {
			return [$stored, ...$groups];
		}

		return $groups;
	}

	/** @return array<string> */
	private function reservedSchemas(): array
	{
		$schemas = $this->services->schemaLister->listReservedSchemas();
		$schemas = array_map(fn (SchemaData $schema): string => $schema->id, $schemas);
		$ignore  = ['collection', 'schema'];

		if ($this->id === '') {
			// Do not allow a new collection to be created with the blog-legacy schema
			$ignore[] = 'blog-legacy';
		}

		// Filter out schemas not accessible for current edition
		$schemas = array_filter($schemas, fn (string $schema): bool => !in_array($schema, $ignore));

		return array_filter($schemas, $this->services->collectionEditionService->isSchemaAccessible(...));
	}

	/** @return array<string> */
	private function customSchemas(): array
	{
		$schemas   = $this->services->schemaLister->listCustomSchemas();
		$schemaIds = array_map(fn (SchemaData $schema): string => $schema->id, $schemas);

		// Filter out custom schemas not accessible for current edition (Pro only)
		$schemaIds = array_filter($schemaIds, $this->services->collectionEditionService->isSchemaAccessible(...));

		// Sort alphabetically
		sort($schemaIds);

		return $schemaIds;
	}

	/**
	 * Not part of the reserved list, although no one can edit these either: the
	 * bundle check expects every schema in that list to be a file of the bundle.
	 *
	 * @return array<string>
	 */
	private function extensionSchemas(): array
	{
		$schemas   = $this->services->schemaLister->listExtensionSchemas();
		$schemaIds = array_map(fn (SchemaData $schema): string => $schema->id, $schemas);
		$schemaIds = array_filter($schemaIds, $this->services->collectionEditionService->isSchemaAccessible(...));

		sort($schemaIds);

		return $schemaIds;
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	protected function buildFieldOptions(string $name, array $options = []): array
	{
		$options['name'] = $name;
		$options['form'] = $this;

		// Without this a deck item's `id` field on a collection edit form (e.g.
		// tools inside the mcp card) inherits the collection's id and gets
		// locked as readonly.
		if (self::isCompositeChild($options)) {
			return $options;
		}

		// Get the schema settings for a property
		$defaults = $this->schemaData->properties[$name] ?? [];
		$defaults = TotalForm::filterFieldProperties($defaults);
		$defaults = array_merge($defaults, $this->fieldAttributeSettings($name));

		$options  = array_merge($defaults, $options);

		// Move schema-reference keys into settings so card/deck fields can read them.
		// Accept both the canonical `schemaref` and the legacy `deckref` alias.
		if (isset($options['schemaref'])) {
			$options['settings']['schemaref'] = $options['schemaref'];
			unset($options['schemaref']);
		}
		if (isset($options['deckref'])) {
			$options['settings']['schemaref'] ??= $options['deckref'];
			unset($options['deckref']);
		}
		if (isset($options['deckItemLabel'])) {
			$options['settings']['deckItemLabel'] = $options['deckItemLabel'];
			unset($options['deckItemLabel']);
		}

		if ($this->collectionData instanceof CollectionData) {
			$value = $this->collectionData->toArray()[$name] ?? '';
			if (!empty($value)) {
				$options['value'] = $value;
			}
		}

		// Storage format is creation-only. A disabled select is not submitted,
		// and CollectionSaver keeps the stored value when it is absent.
		if ($name === 'format' && $this->collectionData instanceof CollectionData) {
			$options['disabled'] = true;
			$options['readonly'] = true;
			$options['help']     = sprintf('Fixed after creation. Change it with `tcms collection:convert %s --to=%s`.', $this->collectionData->id, $this->collectionData->format === CollectionData::FORMAT_JSON ? 'markdown' : 'json');
		}

		return $options;
	}
}
