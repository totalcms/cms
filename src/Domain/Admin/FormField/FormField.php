<?php

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Rendering\Utilities\TemplatePlaceholder;

/**
 *  @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 *  @SuppressWarnings("PHPMD.NumberOfChildren")
 *  @SuppressWarnings("PHPMD.TooManyMethods")
 */
class FormField
{
	protected string $defaultInputType = 'text';
	protected string $defaultFieldType = 'text';

	protected string $uuid;
	protected bool $datalist = false;
	/** Set by hide(); see there. */
	private bool $hidden = false;

	/**
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
	 *
	 * @param array<string,mixed> $settings - JSON settings for the field added to data-settings attribute
	 * @param array<mixed> $options - Options for select fields and datalists
	 */
	public function __construct(
		protected TotalForm $form,
		protected string $name,
		protected string $class       = '',
		protected string $field       = '',
		protected string $inputType   = '',
		protected string $label       = '',
		protected string $placeholder = '',
		protected string $help        = '',
		protected mixed $value        = '',
		protected mixed $default      = '',
		protected string $pattern     = '',
		protected array $settings     = [],
		protected array $options      = [],
		protected bool $required      = false,
		protected bool $disabled      = false,
		protected bool $readonly      = false,
		protected bool $icon          = true,
		protected bool $multiple      = false,
		protected int $minlength      = 0,
		protected int $maxlength      = 0,
		protected int $rows           = 0,
		protected ?int $min           = null,
		protected ?int $max           = null,
		/** A number, or `any` — the HTML value that lifts the precision limit, for values a camera wrote */
		protected float|string|null $step = null,
		protected bool $hide          = false,
		// Dotted-path prefix when this field is rendered nested in a parent
		// property. Card child: a single segment (`mycard`). Deck child: two
		// segments (`mydeck.item-3`). Image/file fields use this to emit the
		// dotted `property` option to media/render macros and nested URLs.
		protected ?string $nestedPath = null,
	) {
		$this->init();
	}

	/**
	 * Translate an admin-catalog key for field chrome (placeholders, button
	 * labels). `$default` is the English fallback — see TotalForm::t().
	 *
	 * @param array<string,string> $params
	 */
	protected function t(string $key, string $default = '', array $params = []): string
	{
		return $this->form->t($key, $default, $params);
	}

	public function init(): void
	{
		$this->uuid      = uniqid();
		$this->field     = $this->field === '' ? $this->defaultFieldType : $this->field;
		$this->inputType = $this->inputType === '' ? $this->defaultInputType : $this->inputType;

		$this->datalist = ($this->options !== []
			|| isset($this->settings['propertyOptions'])
			|| isset($this->settings['relationalOptions'])
			|| isset($this->settings['accessGroupOptions'])
			|| isset($this->settings['datalistOptions']));

		// Set a default value on new object forms if one is not provided
		// Use strict comparison to preserve falsy values like false, 0, '0'
		// Only use default if value is empty string (not explicitly set)
		if (!$this->form->id && $this->value === '' && $this->default !== '') {
			$this->value = $this->default;
		}

		// Lock field when editing an existing object.
		// Sets both readonly (for input/textarea) and disabled (for select, which ignores readonly per HTML spec).
		// Values are still submitted because generateData() reads via JS field.getValue(), not HTML form submission.
		if (isset($this->settings['lockOnEdit']) && $this->settings['lockOnEdit'] === true && $this->form->isEditMode()) {
			$this->readonly = true;
			$this->disabled = true;
		}

		// Visibility 'disable' mode: lock the field server-side when it is initially
		// inactive, so it isn't editable in the window before JS runs (CSS greys it
		// but can't block keyboard input). FieldVisibility re-enables it on the client
		// if the condition is met. Only `disabled` is set (not `readonly`) so the
		// client's disabled-based enable() reverses it cleanly. The value is still
		// saved — TotalForm reads getValue(); SimpleForm.generateData includes disabled
		// inputs explicitly.
		if (
			isset($this->settings['visibility'])
			&& is_array($this->settings['visibility'])
			&& ($this->settings['visibility']['mode'] ?? 'hide') === 'disable'
			&& !$this->evaluateVisibility($this->settings['visibility'])
		) {
			$this->disabled = true;
		}

		// Allow required to be set via the field settings. This makes the form field required but
		// it may not be enforced at the schema level. This can be useful when a field using visibility.
		if (isset($this->settings['required']) && $this->settings['required'] === true) {
			$this->required = true;
		}

		// Add cms-hide class if hide setting is true (check both property-level and settings)
		if ($this->hide || (isset($this->settings['hide']) && $this->settings['hide'] === true)) {
			$this->class = trim($this->class . ' cms-hide');
		}
	}

	public function build(): string
	{
		$input = $this->buildFormField();
		$icon  = $this->icon ? HTMLUtils::element('div', '', ['class' => 'form-group-icon']) : '';

		$group = $this->createFormGroup($input . $icon);

		return $this->createFormField($group);
	}

	public function createFormGroup(string $content): string
	{
		return HTMLUtils::element('div', $content, ['class' => 'form-group']);
	}

	/**
	 * Build a proxy input for a field whose real UI is something other than a text
	 * box — a dropzone, a deck of items, a card's sub-fields. The input still
	 * carries the value and/or the constraint validation, but the user never types
	 * into it: CSS collapses it to zero size (kept rendered, not `display:none`, so
	 * it can still hold validity and anchor a native error bubble).
	 *
	 * `data-proxy` marks it so focus routines skip it — without that, opening a
	 * form whose first field is a deck or an image drops the cursor into a 0x0
	 * transparent box. See TotalForm.focusFirstInput().
	 *
	 * @param array<string,string|bool|null> $attributes
	 */
	protected function proxyInput(array $attributes): string
	{
		$attributes['data-proxy'] = 'true';

		return HTMLUtils::inlineElement('input', $attributes);
	}

	public function createFormField(string $content): string
	{
		return HTMLUtils::element('div', $this->createFieldLabel() . $content . $this->createHelpText(), $this->buildFieldAttributes());
	}

	/**
	 * Render the field's visible label. Defaults to `<label for="field-{uuid}">`;
	 * pass `'legend'` for fieldset-based fields (radio, checklist).
	 */
	protected function createFieldLabel(string $tag = 'label', ?string $content = null): string
	{
		if ($this->label === '' && $content === null) {
			return '';
		}

		$attributes = $tag === 'label' ? ['for' => "field-{$this->uuid}"] : [];

		return HTMLUtils::element($tag, $content ?? $this->label, $attributes);
	}

	/**
	 * Tags whose content model is raw text or RCDATA rather than markup. Left
	 * unescaped in help text, one of these makes the browser treat everything
	 * after it as that element's text content.
	 */
	private const string HELP_RAW_TEXT_TAGS = 'title|textarea|script|style|xmp|iframe|noscript|noembed|plaintext';

	/**
	 * Render the field's help text paragraph. Returns an empty string when no
	 * help is configured. The id matches the `aria-describedby` emitted by inputs.
	 *
	 * Help is intentionally HTML — schemas use `<code>`, `<strong>`, and links
	 * to explain a field. The exception is the handful of raw-text tags above:
	 * a schema documenting the `<title>` tag would otherwise emit a real
	 * `<title>`, and the browser would swallow the rest of the admin page, so
	 * the form silently truncated from that field down with nothing in the
	 * logs. Escaping just those turns that into visible literal text; all other
	 * markup passes through untouched.
	 */
	protected function createHelpText(): string
	{
		if ($this->help === '') {
			return '';
		}

		// Escape rather than strip, so the author sees what they actually wrote.
		$help = (string)preg_replace_callback(
			'#</?(' . self::HELP_RAW_TEXT_TAGS . ')(\s[^>]*)?/?>#i',
			static fn (array $m): string => htmlspecialchars($m[0], ENT_QUOTES, 'UTF-8'),
			$this->help,
		);

		return HTMLUtils::element('p', $help, [
			'class' => 'help',
			'id'    => "help-{$this->uuid}",
		]);
	}

	/**
	 * Build the outer HTML attributes shared by every form-field wrapper.
	 *
	 * @param array<string,string|int|float> $extraStyles Additional CSS custom properties to append (e.g. ['--fieldset-columns' => 2])
	 * @param array<string> $extraClasses Additional class names to append
	 *
	 * @return array<string,string>
	 */
	protected function buildFieldAttributes(array $extraStyles = [], array $extraClasses = []): array
	{
		$classes = "form-field {$this->field}-field {$this->class}";
		foreach ($extraClasses as $class) {
			$classes .= ' ' . $class;
		}

		$style = "--grid-area: {$this->name};";
		foreach ($extraStyles as $prop => $value) {
			$style .= $prop . ':' . $value . ';';
		}

		$attributes = [
			'class'     => $classes,
			'data-type' => $this->field,
			'style'     => $style,
		];

		// `attributes` went onto the control itself; the browser-side field
		// reads the rest of the settings from this attribute. `publicUpload` is
		// a depot's grant for anonymous visitors (folder, total cap); the page
		// is public, so no field type may print it.
		$settings = array_diff_key($this->settings, ['attributes' => true, 'publicUpload' => true]);
		if ($settings !== []) {
			$json = json_encode($settings);
			if ($json) {
				$attributes['data-settings'] = $json;
			}
		}

		$this->applyVisibility($attributes);
		$this->applyHidden($attributes);

		return $attributes;
	}

	/**
	 * Mark a container hidden by hide(), with the same markers a false
	 * visibility rule sets, unless applyVisibility() already set them.
	 *
	 * @param array<string,string> $attributes
	 */
	private function applyHidden(array &$attributes): void
	{
		if (!$this->hidden) {
			return;
		}

		$classes = $attributes['class'] ?? '';
		if (!in_array('field-hidden', explode(' ', $classes), true)) {
			$attributes['class'] = $classes . ' field-hidden';
		}

		$style = $attributes['style'] ?? '';
		if (!str_contains($style, 'display: none;')) {
			$attributes['style'] = $style . ' display: none;';
		}
	}

	/**
	 * Apply visibility settings to form field attributes.
	 * This method can be called by child classes that override build().
	 *
	 * @param array<string,string> $attributes
	 */
	protected function applyVisibility(array &$attributes): void
	{
		if (!isset($this->settings['visibility'])) {
			return;
		}

		$visibility = $this->settings['visibility'];
		$mode       = (($visibility['mode'] ?? 'hide') === 'disable') ? 'disable' : 'hide';

		// Calculate initial visibility state for server-side rendering.
		$isVisible = $this->evaluateVisibility($visibility);

		if ($isVisible) {
			$attributes['class'] = ($attributes['class'] ?? '') . ' field-visible';

			return;
		}

		// Inactive. In 'disable' mode keep the field visible but greyed (no
		// field-hidden, so isVisible() stays true and dependents read its value);
		// in 'hide' mode collapse it as before.
		if ($mode === 'disable') {
			$attributes['class'] = ($attributes['class'] ?? '') . ' field-disabled';

			return;
		}

		$attributes['class'] = ($attributes['class'] ?? '') . ' field-hidden';
		$attributes['style'] = ($attributes['style'] ?? '') . ' display: none;';
	}

	/**
	 * Evaluate visibility condition based on form data.
	 *
	 * @param array<string,mixed> $visibility
	 */
	protected function evaluateVisibility(array $visibility): bool
	{
		// Fields with visibility settings default to hidden
		// Get the field name to watch
		$watchField = $visibility['watch'] ?? '';
		if ($watchField === '') {
			return false; // No watch field specified, hide by default
		}

		// Get the operator (default to equality)
		$operator = $visibility['operator'] ?? '==';

		// `empty` / `not_empty` ask about a missing value, so neither null
		// guard below applies: they take no expected value, and a watched
		// field with nothing in it (a new form) is exactly what `empty` means.
		$asksAboutEmptiness = in_array($operator, ['empty', 'not_empty'], true);

		// Get the expected value(s)
		$expectedValue = $visibility['value'] ?? null;
		if ($expectedValue === null && !$asksAboutEmptiness) {
			return false; // No expected value, hide by default
		}

		// Get the current value from the form
		$currentValue = $this->form->getFieldValue($watchField);

		// If we can't get the current value, hide the field by default
		// This ensures proper initial state for new forms
		if ($currentValue === null && !$asksAboutEmptiness) {
			return false;
		}

		// Evaluate based on operator
		return $this->evaluateCondition($currentValue, $expectedValue, $operator);
	}

	/**
	 * Evaluate a visibility condition.
	 */
	protected function evaluateCondition(mixed $currentValue, mixed $expectedValue, string $operator): bool
	{
		// Handle array expected values (multiple possible values)
		if (is_array($expectedValue)) {
			foreach ($expectedValue as $value) {
				if ($this->evaluateCondition($currentValue, $value, $operator)) {
					return true; // Match found
				}
			}

			return false; // No matches found
		}

		// Handle array current values (checkboxes, multiselect, etc.)
		// Mirror the JS evaluateCondition() switch in field-visibility.js (lines 148-162).
		if (is_array($currentValue)) {
			return match ($operator) {
				'in', '=='      => in_array($expectedValue, $currentValue, false),
				'not_in', '!='  => !in_array($expectedValue, $currentValue, false),
				'empty'         => count($currentValue) === 0,
				'not_empty'     => count($currentValue) > 0,
				default         => in_array($expectedValue, $currentValue, false),
			};
		}

		// Evaluate based on operator
		// Note: Array $expectedValue is handled earlier (lines 184-191), so it's never an array here
		return match ($operator) {
			'=='        => $currentValue == $expectedValue,
			'!='        => $currentValue != $expectedValue,
			'>'         => is_numeric($currentValue) && is_numeric($expectedValue) && $currentValue > $expectedValue,
			'<'         => is_numeric($currentValue) && is_numeric($expectedValue) && $currentValue < $expectedValue,
			'>='        => is_numeric($currentValue) && is_numeric($expectedValue) && $currentValue >= $expectedValue,
			'<='        => is_numeric($currentValue) && is_numeric($expectedValue) && $currentValue <= $expectedValue,
			'empty'     => $this->isEmptyValue($currentValue),
			'not_empty' => !$this->isEmptyValue($currentValue),
			default     => $currentValue == $expectedValue, // Default to equality
		};
	}

	/**
	 * What `empty` / `not_empty` mean for a non-array value: null or a blank
	 * string. 0 and false are values — a zero quantity and an unticked toggle
	 * are not "empty", unlike PHP's empty(). Arrays (and an image or card
	 * value, which is one here) are handled by the array branch above.
	 * Mirrors isEmptyValue() in field-visibility.js.
	 */
	protected function isEmptyValue(mixed $value): bool
	{
		if ($value === null) {
			return true;
		}

		return is_string($value) && trim($value) === '';
	}

	/**
	 * @SuppressWarnings("PHPMD.NPathComplexity")
	 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
	 *
	 * @return array<string,?string>
	 */
	protected function formFieldAttributes(): array
	{
		if (!empty($this->value) && is_array($this->value)) {
			$this->value = json_encode($this->value);
		}

		$inputMode = match ($this->inputType) {
			'number' => ($this->step === 'any' || (is_numeric($this->step) && (float)$this->step < 1)) ? 'decimal' : 'numeric',
			'tel'    => 'tel',
			'url'    => 'url',
			'email'  => 'email',
			default  => null,
		};

		$attributes = [
			'type'             => $this->inputType,
			'id'               => "field-{$this->uuid}",
			'name'             => $this->name,
			'required'         => $this->required ? '' : null,
			'disabled'         => $this->disabled ? '' : null,
			'readonly'         => $this->readonly ? '' : null,
			'inputmode'        => $inputMode,
			'minlength'        => $this->minlength > 0 ? (string)$this->minlength : null,
			'maxlength'        => $this->maxlength > 0 ? (string)$this->maxlength : null,
			'pattern'          => $this->pattern === '' ? null : $this->pattern,
			'placeholder'      => $this->placeholder === '' ? null : $this->placeholder,
			'aria-describedby' => $this->help === '' ? null : "help-{$this->uuid}",
			// A scalar input's value attribute can only hold a scalar — guard against an
			// array value (e.g. a property whose stored data is `[]` or a list value
			// rendered through the base input) so it omits the attribute instead of
			// triggering an "Array to string conversion" warning / rendering value="Array".
			'value'            => ($this->value === null || $this->value === '' || is_array($this->value)) ? null : $this->value,
			'min'              => is_null($this->min) ? null : (string)$this->min,
			'max'              => is_null($this->max) ? null : (string)$this->max,
			'step'             => is_null($this->step) ? null : (string)$this->step,
			'list'             => $this->datalist ? "datalist-{$this->uuid}" : null,
			'autocomplete'     => 'nofill',
		];

		// Remove null values from the attributes array
		$attributes = array_filter($attributes, fn ($x): bool => !is_null($x));

		return $this->withExtraAttributes($attributes);
	}

	/**
	 * `settings.attributes`: extra attributes on the control for what the
	 * schema cannot say (WebMCP's toolparamdescription is the first user).
	 * Only names the field has not set itself — name, type and value stay
	 * the field's — and never an event handler. Every formFieldAttributes()
	 * override returns through here.
	 *
	 * @param array<string,string|null> $attributes
	 *
	 * @return array<string,string>
	 */
	protected function withExtraAttributes(array $attributes): array
	{
		$extra = $this->settings['attributes'] ?? [];
		if (is_array($extra)) {
			foreach (TotalForm::extraAttributes($extra) as $name => $value) {
				// Core's own attributes win, except autocomplete: core turns
				// autofill off for the admin, and a public form needs real
				// tokens (name, tel, email) so a visitor's browser can fill it.
				if (!array_key_exists($name, $attributes) || $name === 'autocomplete') {
					$attributes[$name] = $value;
				}
			}
		}

		return array_filter($attributes, static fn (?string $value): bool => $value !== null);
	}

	public function getValue(): mixed
	{
		return $this->value;
	}

	public function disable(): void
	{
		$this->disabled = true;
		$this->readonly = true;
	}

	/**
	 * Hide the field server-side, for a field that does not apply to the
	 * record being edited. The container gets the `field-hidden` class and
	 * `display: none;`, so the browser treats it like a false visibility rule
	 * (and a section left with only hidden fields hides too). Idempotent.
	 */
	public function hide(): void
	{
		$this->hidden = true;
	}

	public function buildFormField(): string
	{
		$attributes = $this->formFieldAttributes();
		$input      = HTMLUtils::inlineElement('input', $attributes);
		$datalist   = $this->datalist ? $this->buildDatalist() : '';

		return $input . $datalist;
	}

	/** @param array<mixed> $options */
	public function setOptions(array $options): void
	{
		$this->options = $options;
	}

	/** @return array<string,string> */
	protected function optionFromString(string $option): array
	{
		return ['value' => $option, 'label' => $option];
	}

	/**
	 * propertyOptions descriptor that makes a media `tags` sub-field autocomplete
	 * from tags already used on the same property across the collection. Returns
	 * null when suggestions can't be sourced.
	 *
	 * Resolves the index path whose `.tags` seed the suggestions:
	 * - top-level field  → its own name (the property must be indexed);
	 * - field nested directly in a top-level card → "<card>.<field>" (the card
	 *   property must be indexed; Collection::pluck reads the dotted path).
	 * Deeper nesting (deck items / card-in-card — a dotted nestedPath) needs
	 * wildcard resolution and is out of scope for now.
	 *
	 * Callers MUST place the result under the sub-field's `settings` key:
	 * subField()/field() route only declared constructor params, and
	 * propertyOptions is read from the field's $settings.
	 *
	 * @return array<string,mixed>|null
	 */
	protected function mediaTagOptions(): ?array
	{
		if ($this->nestedPath === null) {
			if (!$this->form->isPropertyIndexed($this->name)) {
				return null;
			}
			$field = $this->name;
		} elseif (!str_contains($this->nestedPath, '.') && $this->form->isPropertyIndexed($this->nestedPath)) {
			$field = "{$this->nestedPath}.{$this->name}";
		} else {
			return null;
		}

		return [
			'source' => 'mediaTags',
			'field'  => $field,
			'type'   => $this->field, // 'image' | 'gallery' | 'file'
		];
	}

	/**
	 * Build options for propertyOptions setting.
	 * Supports:
	 * - true: fetch unique values from current collection for this property
	 * - "collections": fetch unique category values from all collections
	 * - "schemas": fetch unique category values from all schemas
	 * - "pageCollections": collections whose schema is builder-page or inherits from it
	 * - "schemaCollections:<id>": collections whose schema is <id> or inherits from it
	 * - "commerceCollections:<role>": collections that can hold one kind of commerce record
	 * - "locales": fetch locale codes from LocaleRegistry as {value, label} dicts.
	 * - "podcastCategories": Apple's podcast taxonomy as optgroups (static).
	 * - "schemaProperties": the property keys of the collection's schema.
	 * - {"source": "mediaTags", "field": ..., "type": ...}: tags on a media field.
	 * - {"source": "schemaProperties", "types": ["string", "array"]}: the
	 *   schema's property keys, narrowed to those JSON-Schema types (an untyped
	 *   property counts as string).
	 * - {"source": "schemaProperties", "owner": true}: only the properties that
	 *   can hold an owner (OwnerPropertyKind): strings and lists of strings.
	 * - {"source": "schemaProperties", "fields": ["image", "gallery"]}: only the
	 *   properties of those field types.
	 *
	 * Return shape varies by source, and all three shapes `HTMLUtils::options()`
	 * accepts are legal here: a flat list of strings, a list of `{value, label}`
	 * dicts (locales, relational sources), or a **grouped** map of group label to
	 * a list of those dicts, which renders as `<optgroup>` elements
	 * (collectionsAndViews).
	 *
	 * The grouped shape is not new to the field system — `HTMLUtils::options()`
	 * has always rendered it, and both `sortOptionsByLabel()` and
	 * `deduplicateOptionsByValue()` carve it out explicitly to preserve optgroup
	 * ordering. It simply had no propertyOptions source producing one until now,
	 * so the annotation described the sources that existed rather than the
	 * contract.
	 *
	 * @return array<int,string|array<string,string>>|array<string,array<int,array<string,string>>>
	 */
	protected function buildOptionsForProperty(): array
	{
		$source = $this->settings['propertyOptions'] ?? true;

		if (is_array($source)) {
			$options = $this->buildOptionsForStructuredSource($source);
		} elseif (is_string($source)) {
			$options = $this->buildOptionsForNamedSource($source);
		} else {
			$options = null;
		}

		// Default: fetch from current collection
		return $options ?? $this->form->propertyListForCollection($this->name);
	}

	/**
	 * The `{"source": ...}` object form of propertyOptions. Null for an
	 * unknown source, which falls back to the current collection's properties.
	 *
	 * @param array<string,mixed> $source
	 *
	 * @return array<int,string|array<string,string>>|array<string,array<int,array<string,string>>>|null
	 */
	private function buildOptionsForStructuredSource(array $source): ?array
	{
		if (($source['source'] ?? null) === 'mediaTags') {
			return $this->form->mediaTagsForCollection(
				(string)($source['field'] ?? ''),
				(string)($source['type'] ?? 'image'),
			);
		}

		if (($source['source'] ?? null) === 'schemaProperties') {
			$types  = array_values(array_filter((array)($source['types'] ?? []), is_string(...)));
			$fields = array_values(array_filter((array)($source['fields'] ?? []), is_string(...)));

			return $this->form->schemaPropertyKeys('', $types, ($source['owner'] ?? false) === true, $fields);
		}

		return null;
	}

	/**
	 * The string form of propertyOptions: a named source, or
	 * `schemaCollections:{schema}` or `commerceCollections:{role}`. Null for
	 * an unknown name.
	 *
	 * @return array<int,string|array<string,string>>|array<string,array<int,array<string,string>>>|null
	 */
	private function buildOptionsForNamedSource(string $source): ?array
	{
		if (str_starts_with($source, 'schemaCollections:')) {
			return $this->form->collectionsUsingSchema(substr($source, strlen('schemaCollections:')));
		}

		if (str_starts_with($source, 'commerceCollections:')) {
			return $this->form->commerceCollectionOptions(substr($source, strlen('commerceCollections:')));
		}

		return match ($source) {
			'collections'         => $this->form->categoryListForCollections(),
			'schemas'             => $this->form->categoryListForSchemas(),
			'collectionIds'       => $this->form->collectionIdListWithLabels(),
			'pageCollections'     => $this->form->pageCollectionOptions(),
			'viewIds'             => $this->form->viewIdList(),
			'collectionsAndViews' => $this->form->collectionAndViewOptions(),
			'layouts'             => $this->form->layoutListForBuilder(),
			'pages'               => $this->form->pageListForBuilder(),
			'emailLayouts'        => $this->form->emailLayoutOptions(),
			'pageMiddleware'      => $this->form->pageMiddlewareList(),
			'grantableGroups'     => $this->form->grantableGroupOptions(),
			'paymentProviders'    => $this->form->paymentProviderOptions(),
			'navItems'            => $this->form->adminNavItemList(),
			'quickActions'        => $this->form->quickActionList(),
			'schemaProperties'    => $this->form->schemaPropertyKeys(),
			'locales'             => $this->form->localeList(),
			'countries'           => $this->form->countryList(),
			'currencies'          => $this->form->currencyList(),
			'events'              => $this->form->eventsList(),
			'podcastCategories'   => TotalForm::podcastCategoryOptions(),
			default               => null,
		};
	}

	/**
	 * @return array<array<string,string>>
	 */
	protected function buildRelationalOptions(): array
	{
		$settings = $this->settings['relationalOptions'];
		if (!is_array($settings)) {
			return []; // Invalid settings, return empty array
		}

		$labelJoin     = $settings['join'] ?? ' ';
		$labelProperty = trim($settings['label'] ?? 'id');
		$valueProperty = trim($settings['value'] ?? 'id');
		$collection    = $settings['collection'] ?? '';
		$view          = $settings['view'] ?? '';
		$format        = isset($settings['format']) ? (string)$settings['format'] : '';

		if ($collection === '' && $view === '') {
			return []; // No data source specified, return empty array
		}

		// When a format template is provided, derive the property list from ${placeholder} tokens.
		// Otherwise fall back to splitting the label by the join character.
		if ($format !== '') {
			$labelProperties = TemplatePlaceholder::extractKeys($format);
		} else {
			$labelProperties = explode($labelJoin, $labelProperty);
		}

		// Combine label properties with value property for fetching
		$propertiesToFetch = array_unique(array_merge($labelProperties, [$valueProperty]));

		// Extract include/exclude/sort filters from settings
		$filters = [];
		if (isset($settings['include'])) {
			$filters['include'] = $settings['include'];
		}
		if (isset($settings['exclude'])) {
			$filters['exclude'] = $settings['exclude'];
		}
		if (isset($settings['sort'])) {
			$filters['sort'] = $settings['sort'];
		}

		// Degrade gracefully when the referenced collection/view doesn't exist:
		// the dependency could be missing on a fresh install (reserved
		// collections not yet seeded), after an admin deletes the source, or
		// when an extension that registered the view gets disabled. Without
		// this guard, a single stale `relationalOptions` reference takes the
		// entire form-rendering pipeline down with an UnexpectedValueException.
		try {
			if ($view !== '') {
				$properties = $this->form->propertiesForView($propertiesToFetch, $view, $filters);
			} else {
				$properties = $this->form->propertiesForCollection($propertiesToFetch, $collection, $filters);
			}
		} catch (\Throwable $e) {
			$this->form->logger()->warning('relationalOptions references missing source — rendering empty options', [
				'field'      => $this->name,
				'collection' => $collection,
				'view'       => $view,
				'error'      => $e->getMessage(),
			]);

			return [];
		}

		// Validate that properties is a list of arrays (not a wrapped structure like {"items": [...]})
		$source = $view !== '' ? "view '{$view}'" : "collection '{$collection}'";
		if ($properties === []) {
			return [];
		}
		if (!array_is_list($properties) || !is_array($properties[0])) {
			return [['value' => '', 'label' => "Error: {$source} returned invalid data for relationalOptions"]];
		}

		// Build the label using either a format template or label/join concatenation
		return array_map(function (array $o) use ($valueProperty, $labelProperties, $labelJoin, $format): array {
			if ($format !== '') {
				$label = TemplatePlaceholder::render(
					$format,
					fn (string $key): string => (string)($o[$key] ?? ''),
				);
			} elseif (count($labelProperties) > 1) {
				// If multiple label properties, concatenate them with the join character
				$labelParts = array_map(fn (string $prop) => $o[$prop] ?? '', $labelProperties);
				$label      = implode($labelJoin, array_filter($labelParts)); // Filter out empty values
			} else {
				$label = $o[$labelProperties[0]] ?? '';
			}

			// Normalize to strings: JSON-decoded objects yield int/float values,
			// but the selected-value match in HTMLUtils::options() is a strict
			// string comparison against the string-cast stored value.
			return ['value' => (string)($o[$valueProperty] ?? ''), 'label' => (string)$label];
		}, $properties);
	}

	/**
	 * @SuppressWarnings("PHPMD.NPathComplexity")
	 * @SuppressWarnings("PHPMD.CyclomaticComplexity")
	 */
	protected function buildOptions(string $options = ''): string
	{
		// propertyOptions can be true (use current collection), a string source ("collections", "schemas"),
		// or an array descriptor (e.g. ['source' => 'mediaTags', 'field' => ..., 'type' => ...])
		$propertyOptions = $this->settings['propertyOptions'] ?? null;
		if ($propertyOptions === true || is_string($propertyOptions) || is_array($propertyOptions)) {
			$this->options = array_merge($this->options, $this->buildOptionsForProperty());
		}
		if (isset($this->settings['relationalOptions'])) {
			$this->options = array_merge($this->options, $this->buildRelationalOptions());
		}
		if (isset($this->settings['accessGroupOptions']) && $this->settings['accessGroupOptions'] === true) {
			$this->options = array_merge($this->options, $this->form->accessGroupOptionsForField());
		}
		// Stored values are merged into the option list by default so that
		// orphaned values (e.g. a previously-selected option whose source has
		// since gone away) remain visible. Setting `mergeStoredValues: false`
		// strips orphans — useful when option sources are fully owned by code,
		// e.g. extension-provided pageMiddleware entries that vanish when the
		// extension is disabled.
		$mergeStoredValues = $this->settings['mergeStoredValues'] ?? true;
		if (
			$mergeStoredValues
			&& is_array($this->value) && $this->value !== []
			&& !isset($this->settings['relationalOptions'])
		) {
			// Only merge values that aren't already represented in the options
			// to avoid duplicating predefined options (e.g. checklist fields)
			$existingValues = [];
			foreach ($this->options as $key => $option) {
				if (is_array($option) && isset($option['value'])) {
					$existingValues[] = (string)$option['value'];
				} elseif (is_string($option)) {
					$existingValues[] = $option;
				}
				if (is_string($key) && is_array($option)) {
					// Grouped options: harvest nested values too
					foreach ($option as $groupedOption) {
						if (is_array($groupedOption) && isset($groupedOption['value'])) {
							$existingValues[] = (string)$groupedOption['value'];
						} elseif (is_string($groupedOption)) {
							$existingValues[] = $groupedOption;
						}
					}
				}
			}
			$newValues = array_values(array_diff(array_map(strval(...), $this->value), $existingValues));
			if ($newValues !== []) {
				$this->options = array_merge($newValues, $this->options); // value is first to maintain order
			}
		}

		if ($this->options !== []) {
			$this->options = self::deduplicateOptionsByValue($this->options);
		}

		// Sort options by label. Defaults ON when the options are derived from
		// propertyOptions (a checklist of ids/values reads better alphabetized);
		// set "sortOptions": false to preserve a curated source's order.
		// Note: media-tag suggestions also go through this path, so they are
		// alphabetized by default too — intentional, but add "sortOptions": false
		// to the field schema if frequency/recency order is preferred instead.
		$sortOptions = $this->settings['sortOptions'] ?? isset($this->settings['propertyOptions']);
		if ($sortOptions === true) {
			$this->options = self::sortOptionsByLabel($this->options);
		}

		$selected = is_array($this->value) ? $this->value : (string)($this->value ?? '');

		return $options . HTMLUtils::options($this->options, $selected);
	}

	/**
	 * Sort a flat option list by label, case-insensitive + natural order.
	 * Handles both option shapes — plain strings (label = the string) and
	 * `{value, label}` dicts. Grouped (optgroup) structures use string keys
	 * and are left untouched so `<optgroup>` ordering is preserved.
	 *
	 * @param  array<mixed> $options
	 *
	 * @return array<mixed>
	 */
	protected static function sortOptionsByLabel(array $options): array
	{
		if (!array_is_list($options)) {
			return $options;
		}

		usort($options, static function (mixed $a, mixed $b): int {
			$labelA = is_array($a) ? (string)($a['label'] ?? $a['value'] ?? '') : (string)$a;
			$labelB = is_array($b) ? (string)($b['label'] ?? $b['value'] ?? '') : (string)$b;

			return self::compareLabels($labelA, $labelB);
		});

		return $options;
	}

	/**
	 * Case-insensitive natural comparison of two option labels that gives the
	 * same answer on every machine.
	 *
	 * `strnatcasecmp()` cannot: it folds case one byte at a time through the C
	 * library, which consults LC_CTYPE. A UTF-8 locale applies Latin-1 case
	 * folding to the lead bytes of multi-byte characters and a C/POSIX locale
	 * does not, so any list with non-ASCII labels — the locale picker most
	 * visibly — came out in a different order on a developer machine than on a
	 * CI runner or a bare server. It also silently reordered itself if the
	 * server's LANG ever changed.
	 *
	 * `mb_strtolower()` case-folds by Unicode rules rather than the locale, and
	 * `strnatcmp()` does no folding of its own, so the pair is deterministic.
	 * Ordering within a script is by code point, which is the same arbitrary-
	 * but-stable answer strnatcasecmp gave under C.
	 */
	protected static function compareLabels(string $a, string $b): int
	{
		return strnatcmp(mb_strtolower($a, 'UTF-8'), mb_strtolower($b, 'UTF-8'));
	}

	/** @param array<mixed> $array */
	protected static function isMultiDimensionalArray(array $array): bool
	{
		foreach ($array as $element) {
			if (is_array($element)) {
				return true; // The array is multidimensional
			}
		}

		return false; // The array is not multidimensional
	}

	/**
	 * Remove duplicate options by their value, keeping the first occurrence.
	 * Works across mixed shapes (plain strings, {value,label} arrays) so that
	 * static options and derived options (propertyOptions, relationalOptions)
	 * don't produce duplicates when merged.
	 *
	 * Grouped options (string key => array of options) are passed through
	 * untouched since they represent <optgroup> structures.
	 *
	 * @param  array<mixed> $options
	 *
	 * @return array<mixed>
	 */
	protected static function deduplicateOptionsByValue(array $options): array
	{
		$seen   = [];
		$result = [];
		foreach ($options as $key => $option) {
			// Grouped options: preserve the group key and its children as-is
			if (is_string($key) && is_array($option) && !isset($option['value'])) {
				$result[$key] = $option;
				continue;
			}

			if (is_array($option) && isset($option['value'])) {
				$value = (string)$option['value'];
			} elseif (is_string($option) || is_numeric($option)) {
				$value = (string)$option;
			} else {
				$result[] = $option;
				continue;
			}

			if (in_array($value, $seen, true)) {
				continue;
			}
			$seen[]   = $value;
			$result[] = $option;
		}

		return $result;
	}

	protected function buildDatalist(): string
	{
		return HTMLUtils::element('datalist', $this->buildOptions(), ['id' => "datalist-{$this->uuid}"]);
	}
}
