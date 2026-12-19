<?php

namespace TotalCMS\Domain\Admin\DeckItem;

use TotalCMS\Domain\Admin\Form\Layout\FormGridBuilder;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Rendering\Utilities\TemplatePlaceholder;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Security\Sanitization\HTMLSanitizer;
use TotalCMS\Domain\Security\Sanitization\SVGSanitizer;
use TotalCMS\Support\Config;

/**
 * DeckItem - Represents a single item in a deck field.
 * Similar to SchemaField but for deck data items.
 */
class DeckItem
{
	protected SchemaFetcher $schemaFetcher;
	protected PropertyMetaResolver $metaResolver;

	/**
	 * @param array<string,mixed> $itemData
	 */
	public function __construct(
		protected TotalForm $form,
		protected string $itemId,
		protected array $itemData = [],
		protected string $schemaref = '',
		protected string $deckItemLabel = '${id}',
		// Name of the parent deck property on the object — passed by DeckField.
		// Used to compose the dotted `nestedPath` for image/file children so
		// they emit the right URLs (`mydeck.item-3.image`).
		protected string $parentProperty = '',
		protected string $modalSize = 'small',
	) {
		$this->schemaFetcher = $form->getSchemaFetcher();
		$this->metaResolver  = $form->getMetaResolver();
	}

	public function build(): string
	{
		$dialog = $this->buildDialog();

		// Generate the initial label from the pattern
		$labelText = $this->generateLabel();
		$label     = HTMLUtils::button($labelText, ['class' => 'deck-item-label sort-handle', 'type' => 'button']);

		// Edit button (separate from label, but both will be clickable)
		$buttons = HTMLUtils::button('', ['class' => 'edit', 'title' => "Edit {$this->itemId} item"]);

		// Add duplicate and delete buttons
		$buttons .= HTMLUtils::button('', ['class' => 'duplicate', 'title' => "Duplicate {$this->itemId} item"]);
		$buttons .= HTMLUtils::button('', ['class' => 'trash', 'title' => "Delete {$this->itemId} item"]);

		return HTMLUtils::element('div', $this->buildMoveButtons() . $label . $buttons . $dialog, [
			'class'                   => "deck-item deck-item-{$this->itemId}",
			'data-deck-label-pattern' => $this->deckItemLabel,
		]);
	}

	/**
	 * A stacked pair that moves the item one place up or down. Dragging the
	 * label is the other way to reorder: nothing on the page shows it, and a
	 * keyboard cannot do it. The pair sits before the label, apart from the
	 * item's other buttons, so it reads as the item's position.
	 */
	protected function buildMoveButtons(): string
	{
		$up   = "Move {$this->itemId} item up";
		$down = "Move {$this->itemId} item down";

		$buttons  = HTMLUtils::button('', ['class' => 'move-up', 'title' => $up, 'aria-label' => $up]);
		$buttons .= HTMLUtils::button('', ['class' => 'move-down', 'title' => $down, 'aria-label' => $down]);

		return HTMLUtils::element('div', $buttons, ['class' => 'deck-item-move']);
	}

	protected function buildDialog(): string
	{
		$content = $this->buildDialogContent();

		$close = HTMLUtils::button('Close', ['class' => 'close']);

		$dialogContent  = HTMLUtils::scroller($content);
		$dialogContent .= HTMLUtils::element('section', $close);

		// Medium maps to the default cms-modal sizing — no extra class needed.
		$sizeClass = $this->modalSize === 'medium' ? '' : $this->modalSize;

		return HTMLUtils::dialog($dialogContent, $sizeClass);
	}

	protected function buildDialogContent(): string
	{
		$content = '';

		// Generate form fields based on the referenced schema
		if ($this->schemaref !== '') {
			$content .= $this->buildSchemaBasedFields();
		}

		return $content;
	}

	protected function buildSchemaBasedFields(): string
	{
		try {
			$schema = $this->schemaFetcher->fetchSchema(SchemaFetcher::extractSchemaId($this->schemaref));
		} catch (\Exception $e) {
			return HTMLUtils::element(
				'p',
				'Unable to load schema fields: ' . htmlspecialchars($e->getMessage()),
				['class' => 'error']
			);
		}

		$fields = $this->buildFields($schema);

		$gridBuilder = new FormGridBuilder($schema->formgrid);
		$gridBuilder->ensureFieldsIncluded(array_keys($schema->properties));

		return $gridBuilder->renderLayout($fields);
	}

	protected function buildFields(SchemaData $schema): string
	{
		$content        = '';
		$requiredFields = $schema->required;

		foreach ($schema->properties as $propertyName => $propertySchema) {
			$fieldValue   = $this->itemData[$propertyName] ?? '';
			$defaultValue = $propertySchema['default'] ?? '';

			// Apply default value if field value is empty (not set in itemData)
			// This handles new deck items where defaults should be used
			if ($fieldValue === '' && $defaultValue !== '') {
				$fieldValue = $defaultValue;
			}

			// Resolve named presets and type-default presets for the field's settings
			// so deck sub-fields inherit dashboard preset values like top-level fields do.
			$resolvedSettings = $this->resolveDeckFieldSettings($propertySchema);

			$fieldConfig = [
				'field'        => $propertySchema['field'] ?? 'text',
				'label'        => $propertySchema['label'] ?? ucfirst($propertyName),
				'help'         => $propertySchema['help'] ?? '',
				'default'      => $defaultValue,
				'placeholder'  => $propertySchema['placeholder'] ?? '',
				'options'      => $propertySchema['options'] ?? [],
				'settings'     => $resolvedSettings,
				'value'        => $fieldValue,
				'deck_context' => true, // Indicate this field is within a deck item
				'required'     => in_array($propertyName, $requiredFields, true),
			];

			// Dotted path for nested children (image/file). Empty itemId means the
			// JavaScript template — children won't render a real path until the
			// item is materialized with an id, so leave nestedPath unset.
			if ($this->parentProperty !== '' && $this->itemId !== '') {
				$fieldConfig['nestedPath'] = "{$this->parentProperty}.{$this->itemId}";
			}

			// Extract attribute settings (min, max, pattern, etc.) from settings and merge at top level
			// This ensures they're available as constructor parameters for FormField.
			// Mirror of CardField::buildSubFields — keep the two in sync.
			$filteredAttributes = TotalForm::filterFieldAttributes($resolvedSettings);
			$fieldConfig        = array_merge($fieldConfig, $filteredAttributes);

			// For template items (empty itemId), keep the default value if present
			// The template is cloned by JavaScript to create new items, so defaults should be preserved
			// Only clear value if there's no default (to show placeholder instead)
			if ($this->itemId === '' && $defaultValue === '') {
				$fieldConfig['value'] = '';
			}

			$content .= $this->form->field($propertyName, $fieldConfig);
		}

		return $content;
	}

	/**
	 * Resolve a deck sub-field's settings through the preset pipeline so named
	 * presets (settings.preset) and type-default presets are applied.
	 *
	 * @param array<string,mixed> $propertySchema
	 *
	 * @return array<string,mixed>
	 */
	protected function resolveDeckFieldSettings(array $propertySchema): array
	{
		$settings = is_array($propertySchema['settings'] ?? null) ? $propertySchema['settings'] : [];
		$settings = $this->metaResolver->resolvePreset($settings);

		if ($settings === [] && !empty($propertySchema['field'])) {
			return $this->metaResolver->resolveTypePreset((string)$propertySchema['field']);
		}

		return $settings;
	}

	/**
	 * Generate label text from the pattern and item data.
	 * Does NOT slugify - just raw display of values.
	 */
	protected function generateLabel(): string
	{
		$label = TemplatePlaceholder::render($this->deckItemLabel, function (string $key): string {
			if ($key === 'id') {
				return $this->itemId;
			}

			// Dot notation walks into composite values — card.title, text.es, …
			return $this->safeLabelValue(TemplatePlaceholder::resolvePath($this->itemData, $key));
		});

		$label = trim($label);

		// Fall back to the item's id when the pattern resolves to an empty string
		if ($label === '') {
			return $this->itemId;
		}

		return $label;
	}

	/**
	 * The label is printed into the page as HTML, and not every field is
	 * sanitized when it is saved (code, markdown, `htmlclean: false`). An SVG
	 * value stays an icon; anything else with markup goes through the same
	 * sanitizer a string field uses. Mirror of updateLabel() in deckItem.js.
	 */
	private function safeLabelValue(string $value): string
	{
		if ($value === strip_tags($value)) {
			return $value;
		}

		if (str_starts_with(ltrim($value), '<svg')) {
			return SVGSanitizer::sanitize($value);
		}

		return HTMLSanitizer::sanitizeRichContent($value, Config::init()->htmlclean);
	}
}
