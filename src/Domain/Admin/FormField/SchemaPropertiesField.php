<?php

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Admin\Form\Builder\SchemaForm;
use TotalCMS\Domain\Admin\PropertyField\SchemaField;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;

class SchemaPropertiesField extends PropertiesField
{
	protected string $defaultInputType = 'schemaProperties';
	protected string $defaultFieldType = 'schemaProperties';

	public const DEFAULT_ID_OPTIONS = [
		'field'       => 'id',
		'type'        => 'slug',
		'label'       => 'ID',
		'help'        => 'The unique identifier',
		'placeholder' => 'Enter a unique identifier',
	];

	#[\Override]
	public function init(): void
	{
		parent::init();

		$this->properties['id'] ??= $this->createPropertyField('id', self::DEFAULT_ID_OPTIONS);
	}

	#[\Override]
	public function buildFormField(): string
	{
		$content = parent::buildFormField();

		if ($this->properties !== []) {
			$template = $this->createPropertyField('', []);
			$content .= HTMLUtils::element('template', $template->build(), ['class' => 'schema-template']);
		}

		// Don't add the add property button if the form is reserved
		if ($this->form instanceof SchemaForm && !$this->form->reserved) {
			$content .= HTMLUtils::add('Add Property');
		}

		return $content;
	}

	/** @param array<string,mixed> $options */
	#[\Override]
	protected function createPropertyField(string $property, array $options): SchemaField
	{
		if (isset($options['$ref'])) {
			// Resolve through PropertyDefinition so a custom card $ref (which points
			// at the user's sub-schema, e.g. `.../my-card.json`) still resolves to
			// the canonical type via `field` rather than the meaningless basename.
			$options['type'] = PropertyDefinition::fromArray($options)->resolveType();
			unset($options['$ref']);
		}

		// Coalesce legacy `deckref` input into the canonical `schemaref` before filtering,
		// so it's preserved as a schema property rather than being treated as extra.
		if (isset($options['deckref'])) {
			$options['schemaref'] ??= $options['deckref'];
			unset($options['deckref']);
		}

		// A schema `default` can be any JSON value (builder-page's `data` field defaults
		// to `{}`), but the editor renders it in a text input, so present it as a string.
		if (array_key_exists('default', $options) && !is_string($options['default'])) {
			$options['default'] = match (true) {
				$options['default'] === null    => '',
				is_scalar($options['default'])  => var_export($options['default'], true),
				default                         => (string)json_encode($options['default'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
			};
		}

		$extra   = SchemaField::filterExtraProperties($options);
		$options = SchemaField::filterSchemaProperties($options);

		// Check if this is a transformed deck property and reconstruct schemaref
		if (isset($extra['patternProperties']['^[a-zA-Z]\\w*$']['$ref'])) {
			$options['schemaref'] = $extra['patternProperties']['^[a-zA-Z]\\w*$']['$ref'];
			// Remove the patternProperties from extra since we've extracted the schemaref
			unset($extra['patternProperties']);
			if ($extra === []) {
				$extra = [];
			}
		}

		$options['property'] = $property;
		$options['form']     = $this->form;

		if ($extra !== []) {
			$options['extra'] = $extra;
		}

		return new SchemaField(...$options);
	}
}
