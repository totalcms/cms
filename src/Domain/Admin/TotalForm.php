<?php

namespace TotalCMS\Domain\Admin;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Admin\Form\FormOptions;
use TotalCMS\Domain\Admin\Form\FormOptionSources;
use TotalCMS\Domain\Admin\Form\FormServices;
use TotalCMS\Domain\Admin\Form\Layout\AccordionRenderer;
use TotalCMS\Domain\Admin\Form\Layout\FieldsetRenderer;
use TotalCMS\Domain\Admin\Form\Layout\FormGridBuilder;
use TotalCMS\Domain\Admin\FormField\DeleteButton;
use TotalCMS\Domain\Admin\FormField\FormField;
use TotalCMS\Domain\Admin\FormField\SaveButton;
use TotalCMS\Domain\Auth\Access\Data\Decision;
use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Extension\Data\FormAction;
use TotalCMS\Domain\Extension\Service\FormActionRegistry;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\Media\Data\PublicUploadGrant;
use TotalCMS\Domain\Media\Service\PublicUploadPolicy;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Security\BotSubmissionGate;

/**
 * Total Form Builder.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
class TotalForm implements \Stringable
{
	/** @var array<string,FormField> */
	protected array $fields                = [];
	public ?CollectionData $collectionData = null;
	public ?ObjectData $objectData         = null;
	public ?SchemaData $schemaData         = null;
	public bool $isDuplicate               = false;

	public const FIELDS_BY_TYPE = [
		'Text (String) Fields' => [
			'code',
			'email',
			'hidden',
			'json',
			'markdown',
			'phone',
			'radio',
			'secret',
			'select',
			'styledmarkdown',
			'styledtext',
			'svg',
			'text',
			'textarea',
			'time',
			'url',
		],
		'Boolean Fields' => [
			'checkbox',
			'toggle',
		],
		'Number Fields' => [
			'number',
			'price',
			'range',
		],
		'Date Fields' => [
			'date',
			'datetime',
		],
		'List (Array) Fields' => [
			'checklist',
			'list',
			'multiselect',
		],
		'Special Fields' => [
			'card',
			'color',
			'deck',
			'deckTable',
			'depot',
			'file',
			'gallery',
			'id',
			'image',
			'password',
			'video',
		],
		'Localization Fields' => [
			'localizedtext',
			'localizedtextarea',
			'localizedstyledtext',
		],
		// Kept by the site from what visitors send; the form shows them to read.
		// Like, rating and reviews are one engine under three names: what a
		// member gives is one tap, a value, or a value with words.
		'Engagement Fields' => [
			'comments',
			'like',
			'rating',
			'reviews',
		],
	];

	/**
	 * Default property type for each built-in field. Used when a schema property
	 * omits an explicit `type`; the saver fills it in from the chosen `field`.
	 */
	public const FIELD_DEFAULT_TYPE = [
		'card'                => 'card',
		'checkbox'            => 'boolean',
		'code'                => 'code',
		'color'               => 'color',
		'comments'            => 'comments',
		'date'                => 'date',
		'datetime'            => 'date',
		'deck'                => 'deck',
		'deckTable'           => 'deck',
		'depot'               => 'depot',
		'email'               => 'email',
		'file'                => 'file',
		'gallery'             => 'gallery',
		'hidden'              => 'string',
		'id'                  => 'slug',
		'image'               => 'image',
		'json'                => 'json',
		// A like and a review are stored as a rating is: the same aggregate,
		// kept by the same engine. The `field` says what a member may send.
		'like'                => 'rating',
		'list'                => 'list',
		// All three localized field variants share a single stored type. The
		// `field` value still distinguishes them at the rendering layer
		// (FormField + JS class), but the saved-schema `type` is unified.
		'localizedtext'       => 'localizedtext',
		'localizedtextarea'   => 'localizedtext',
		'localizedstyledtext' => 'localizedtext',
		'checklist'           => 'array',
		'markdown'            => 'string',
		'multicheckbox'       => 'array',
		'multiselect'         => 'array',
		'number'              => 'number',
		'password'            => 'password',
		'phone'               => 'phone',
		'price'               => 'number',
		'radio'               => 'string',
		'range'               => 'number',
		'rating'              => 'rating',
		'reviews'             => 'rating',
		'secret'              => 'string',
		'select'              => 'string',
		'styledmarkdown'      => 'string',
		'styledtext'          => 'string',
		'svg'                 => 'svg',
		'text'                => 'string',
		'textarea'            => 'string',
		'time'                => 'time',
		'toggle'              => 'boolean',
		'url'                 => 'url',
		'video'               => 'video',
	];

	/**
	 * Field-type aliases: old name => canonical name. Populated when the type is renamed.
	 *
	 * @return array<string,string>
	 */
	private static function getFieldAliases(): array
	{
		return ['multicheckbox' => 'checklist'];
	}

	/** Resolve a field-type alias to its canonical name (e.g. multicheckbox → checklist). */
	public static function canonicalFieldType(string $fieldType): string
	{
		return self::getFieldAliases()[$fieldType] ?? $fieldType;
	}

	/** @var array<string,class-string> Extension-registered field types: name => FQCN */
	private static array $extensionFieldTypes = [];

	/** @var array<string,string> Extension-declared default property type per field: name => type */
	private static array $extensionFieldDefaultTypes = [];

	/**
	 * Register extension field types for both the form builder and schema property editor.
	 *
	 * @param array<string,class-string> $types Field name => fully qualified class name
	 */
	public static function registerExtensionFieldTypes(array $types): void
	{
		self::$extensionFieldTypes = array_merge(self::$extensionFieldTypes, $types);
	}

	/**
	 * Register extension-declared default property types per field.
	 *
	 * @param array<string,string> $types Field name => default schema property type
	 */
	public static function registerExtensionFieldDefaultTypes(array $types): void
	{
		self::$extensionFieldDefaultTypes = array_merge(self::$extensionFieldDefaultTypes, $types);
	}

	/**
	 * Get the extension field type class map.
	 *
	 * @return array<string,class-string>
	 */
	public static function getExtensionFieldTypes(): array
	{
		return self::$extensionFieldTypes;
	}

	/**
	 * Resolve the default schema property type for a given form field name.
	 * Built-in mappings win; extension-declared types fill in the rest;
	 * unknown fields fall back to `string`.
	 */
	public static function getDefaultTypeForField(string $field): string
	{
		return self::FIELD_DEFAULT_TYPE[$field]
			?? self::$extensionFieldDefaultTypes[$field]
			?? 'string';
	}

	/**
	 * Whether this install can render a field type: a built-in (aliases
	 * included), an admin-only field with its own FormField class
	 * (schemaProperties), or one an enabled extension registered. A schema can still
	 * name a type that is neither — an extension's, after it was disabled.
	 */
	public static function isKnownFieldType(string $fieldType): bool
	{
		$fieldType = self::canonicalFieldType($fieldType);

		return in_array($fieldType, self::FIELDS, true)
			|| array_key_exists($fieldType, self::FIELD_DEFAULT_TYPE)
			|| in_array($fieldType, array_merge(...array_values(self::FIELDS_BY_TYPE)), true)
			|| array_key_exists($fieldType, self::$extensionFieldTypes)
			|| self::resolveFieldClass($fieldType) !== FormField::class;
	}

	/**
	 * Whether a property is waiting for its field type to be installed: it
	 * says it is only for sites that have the type (`settings.ifFieldInstalled`)
	 * and this one does not. That is a field an extension provides, in a
	 * schema core ships: without the extension there is nothing to draw it
	 * with, so forms leave it out rather than show a plain text box, and the
	 * linter does not call it a mistake.
	 *
	 * @param array<string,mixed> $property the property as its schema has it
	 */
	public static function waitsForFieldType(array $property): bool
	{
		$settings = is_array($property['settings'] ?? null) ? $property['settings'] : [];

		return ($settings['ifFieldInstalled'] ?? false) === true
			&& !self::isKnownFieldType(is_string($property['field'] ?? null) ? $property['field'] : '');
	}

	/**
	 * Get all field types grouped by category, including extension types.
	 *
	 * @return array<string,list<string>>
	 */
	public static function getFieldsByType(): array
	{
		$fields = self::FIELDS_BY_TYPE;

		if (self::$extensionFieldTypes !== []) {
			$fields['Extension Fields'] = array_values(array_unique(array_keys(self::$extensionFieldTypes)));
		}

		return $fields;
	}

	public const FIELDS = [
		'checkbox',
		'code',
		'color',
		'comments',
		'date',
		'datetime',
		'deck',
		'deckTable',
		'depot',
		'email',
		'file',
		'gallery',
		'hidden',
		'id',
		'image',
		'json',
		'checklist',
		'like',
		'list',
		'localizedtext',
		'localizedtextarea',
		'localizedstyledtext',
		'markdown',
		'multiselect',
		'number',
		'password',
		'phone',
		'price',
		'radio',
		'range',
		'rating',
		'reviews',
		'secret',
		'select',
		'styledmarkdown',
		'styledtext',
		'svg',
		'text',
		'textarea',
		'time',
		'toggle',
		'url',
		'video',
	];

	public const PROPERTY_FIELDS = [
		'default',
		'field',
		'help',
		'hide',
		'label',
		'placeholder',
		'settings',
		'options',
		// Schema-reference keys for card / deck / deckTable fields.
		// These flow through buildFieldOptions and get moved into `settings`
		// before the field is constructed.
		'schemaref',
		'deckref',
		'deckItemLabel',
	];

	// These are settings that can get passed to the FormField class
	public const ATTRIBUTE_SETTINGS = [
		'minlength',
		'maxlength',
		'pattern',
		'min',
		'rows',
		'max',
		'step',
		'size',
		'readonly',
		'disabled',
		'class',
	];

	/**
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList")
	 *
	 * @param array<int,array<string,mixed>> $newActions Array of action objects
	 * @param array<int,array<string,mixed>> $editActions Array of action objects
	 * @param array<int,array<string,mixed>> $deleteActions Array of action objects
	 * @param array<string,mixed> $data Duplicate data for prefilling form
	 */
	// The per-form options, copied onto the form because init() and the
	// subclasses adjust several of them (id, addOnly, api, method, route …).
	public string $api;
	public string $collection;
	public string $id;
	protected string $method;
	protected string $class;
	protected string $buildError;
	protected string $helpStyle;
	protected string $save;
	protected string $defaultSave;
	protected string $delete;
	protected string $formType;
	protected string $schema;
	protected string $route;
	/** @var array<int,array<string,mixed>> */
	protected array $newActions;
	/** @var array<int,array<string,mixed>> */
	protected array $editActions;
	/** @var array<int,array<string,mixed>> */
	protected array $deleteActions;
	/** @var array<string,mixed> */
	protected array $data;
	protected bool $autosave;
	protected bool $helpOnHover;
	protected bool $helpOnFocus;
	protected bool $hideID;
	protected bool $useFormGrid;
	protected bool $addOnly;
	protected bool $register;
	protected string $verifyRedirect;
	protected bool $botProtection;
	protected ?FormActionRegistry $formActionRegistry;
	protected ?\Closure $translator;
	protected string $formgrid = '';
	protected bool $fieldIcons;
	/** @var array<string,string> */
	protected array $attributes;

	/** Shown, alone, instead of a form for another member's object. */
	public const OWNER_REFUSAL = 'You do not have permission to edit this object.';

	/** Shown, alone, instead of a form for a user only an admin may add or change. */
	public const ADMIN_ONLY_REFUSAL = 'Only an admin can add or change users in this collection.';

	/**
	 * Set when init() refused the form (the owner check): build() then
	 * renders only the buildError message — no fields, no save button, no
	 * object id.
	 */
	protected bool $refused = false;

	public function __construct(
		// Everything a form shares with every other form. Built once by
		// TotalFormFactory; a test builds one from stubs (formServices()).
		protected FormServices $services,
		// Everything that varies per form.
		FormOptions $options,
	) {
		$this->api                = $options->api;
		$this->collection         = $options->collection;
		$this->id                 = $options->id;
		$this->method             = $options->method;
		$this->class              = $options->class;
		$this->buildError         = $options->buildError;
		$this->helpStyle          = $options->helpStyle;
		$this->save               = $options->save;
		$this->defaultSave        = $options->defaultSave;
		$this->delete             = $options->delete;
		$this->formType           = $options->formType;
		$this->schema             = $options->schema;
		$this->route              = $options->route;
		$this->newActions         = $options->newActions;
		$this->editActions        = $options->editActions;
		$this->deleteActions      = $options->deleteActions;
		$this->data               = $options->data;
		$this->autosave           = $options->autosave;
		$this->helpOnHover        = $options->helpOnHover;
		$this->helpOnFocus        = $options->helpOnFocus;
		$this->hideID             = $options->hideID;
		$this->useFormGrid        = $options->useFormGrid;
		$this->addOnly            = $options->addOnly;
		$this->register           = $options->register;
		$this->verifyRedirect     = $options->verifyRedirect;
		$this->botProtection      = $options->botProtection;
		$this->formActionRegistry = $options->formActionRegistry;
		$this->translator         = $options->translator;
		$this->formgrid           = $options->formgrid;
		$this->fieldIcons         = $options->fieldIcons;
		$this->attributes         = $options->attributes;

		$this->init();
		$this->initClass();
	}

	/**
	 * Translate an admin-catalog key for form chrome.
	 *
	 * `$default` is the English text to show when no translator was injected,
	 * or when the key is missing from every catalog — without it a bare key
	 * ('depot.preview') would render straight into the UI.
	 *
	 * @param array<string,string> $params
	 */
	public function t(string $key, string $default = '', array $params = []): string
	{
		if (!$this->translator instanceof \Closure) {
			return $default !== '' ? $default : $key;
		}

		$text = (string)($this->translator)($key, $params, 'admin');

		return ($text === $key && $default !== '') ? $default : $text;
	}

	/** @SuppressWarnings("PHPMD.Superglobals") */
	protected function init(): void
	{
		// For addOnly forms, never allow editing existing objects - ignore any ID parameter
		if ($this->addOnly) {
			$this->id = '';
		} elseif ($this->id === '' && isset($_GET['id'])) {
			$this->id = $_GET['id'];
		}
	}

	public function services(): FormServices
	{
		return $this->services;
	}

	private ?FormOptionSources $optionSources = null;

	/**
	 * The option lists fields ask for. The same-named methods on the form
	 * delegate here, filling in the form's own collection where a caller
	 * leaves it out; anything new should call this directly.
	 */
	public function optionSources(): FormOptionSources
	{
		return $this->optionSources ??= new FormOptionSources($this->services);
	}

	public function getSchemaFetcher(): SchemaFetcher
	{
		return $this->services->schemaFetcher;
	}

	public function getMetaResolver(): PropertyMetaResolver
	{
		return $this->services->metaResolver;
	}

	/**
	 * What an anonymous visitor may drop into this form's collection property,
	 * or null: the property grants nothing, or someone is signed in (a signed-in
	 * visitor uploads as themselves, under the usual rules, and gets no bot check).
	 */
	public function publicUploadGrant(string $property): ?PublicUploadGrant
	{
		$policy = $this->services->uploads;
		if (!$policy instanceof PublicUploadPolicy || BotSubmissionGate::sessionSignedIn($this->services->session)) {
			return null;
		}

		return $policy->grantFor($this->collection, $property);
	}

	/** The TotalForm log channel; a NullLogger when nothing was injected. */
	public function logger(): LoggerInterface
	{
		return $this->services->logger;
	}

	protected function initClass(): void
	{
		if ($this->autosave) {
			$this->class .= ' autosave';
		}
		if ($this->helpOnHover) {
			$this->class .= ' help-on-hover';
		}
		if ($this->helpOnFocus) {
			$this->class .= ' help-on-focus';
		}
		if ($this->helpStyle !== '') {
			$this->class .= " help-{$this->helpStyle}";
		}
		if ($this->isEditMode()) {
			$this->class .= ' edit-mode';
		}
	}

	/**
	 * Filter form actions based on edition.
	 * - mailer actions require Standard edition
	 * - webhook actions require Pro edition
	 * - extension-registered form actions require Pro edition.
	 *
	 * @param array<int,array<string,mixed>> $actions
	 *
	 * @return array<int,array<string,mixed>>
	 */
	protected function filterActionsByEdition(array $actions): array
	{
		if ($actions === []) {
			return [];
		}

		return array_values(array_filter($actions, function (array $action): bool {
			$actionType = $action['action'] ?? '';

			return match ($actionType) {
				'mailer'   => $this->services->editionFeatures->can(EditionFeature::MAILER_ACTIONS),
				'webhook'  => $this->services->editionFeatures->can(EditionFeature::WEBHOOK_ACTIONS),
				default    => $this->formActionRegistry?->get($actionType) instanceof FormAction
					? $this->services->editionFeatures->can(EditionFeature::WEBHOOK_ACTIONS)
					: true,
			};
		}));
	}

	public function isEditMode(): bool
	{
		return strtoupper($this->method) !== 'POST' && $this->id !== '';
	}

	public function getFormType(): string
	{
		return $this->formType;
	}

	/**
	 * Build the form with every field its schema declares.
	 *
	 * `$fieldOptions` are per-property options for those fields, keyed by
	 * property — what a caller would pass to addField() if it were adding
	 * the fields itself. An extension annotating every control (WebMCP's
	 * toolparamdescription) is the case.
	 *
	 * @param array<string,array<string,mixed>> $fieldOptions
	 */
	public function autoBuild(string $content = '', array $fieldOptions = []): string
	{
		$this->autoFieldOptions = $fieldOptions;
		$this->addFieldsFromSchema();

		return $this->build($content);
	}

	/** Add every schema field, as autoBuild() does, for a subclass that builds on its own. */
	protected function addAllFields(): void
	{
		$this->addFieldsFromSchema();
	}

	/** @var array<string,array<string,mixed>> */
	private array $autoFieldOptions = [];

	/**
	 * True when the current actor may not edit object `$this->id`: on an owned
	 * collection, anyone but its owner or a trusted actor (see
	 * {@see AccessGuard::ownerDecision()}). Skipped (false) when the form was
	 * built without the access services. The caller checks that the object
	 * exists first.
	 */
	protected function ownerForbids(): bool
	{
		$guard  = $this->services->guard;
		$actors = $this->services->actors;
		if (!$guard instanceof AccessGuard || !$actors instanceof ActorContext) {
			return false;
		}

		return $guard->ownerDecision($actors->current(), $this->collection, Operation::Update, $this->id) !== Decision::Allow;
	}

	/**
	 * True when the form would write a user of the default auth collection
	 * that the current actor may not write: anyone's but their own, for
	 * everyone but a trusted actor (see {@see AccessGuard::adminOnlyWrite()}).
	 * Skipped (false) when the form was built without the access services,
	 * and for a register form, which posts to the registration endpoint.
	 *
	 * @param bool $objectExists whether `$this->id` names a stored object:
	 *                           the form then updates it, unless it is add-only
	 */
	protected function adminOnlyForbids(bool $objectExists): bool
	{
		$guard  = $this->services->guard;
		$actors = $this->services->actors;
		if ($this->register || !$guard instanceof AccessGuard || !$actors instanceof ActorContext) {
			return false;
		}

		$operation = !$this->addOnly && $this->id !== '' && $objectExists ? 'update' : 'create';

		return $guard->adminOnlyWrite($actors->current(), $this->collection, $operation, $this->id);
	}

	/**
	 * Refuse the form: build() renders only this message.
	 */
	protected function refuse(string $message): void
	{
		$this->buildError = $message;
		$this->refused    = true;
	}

	protected function buildError(): string
	{
		if ($this->buildError === '') {
			return '';
		}

		return HTMLUtils::element('p', $this->buildError, ['class' => 'cms-twig-error']);
	}

	public function build(string $content = '', string $contentAfter = ''): string
	{
		if ($this->refused) {
			return $this->buildError();
		}

		$formId       = null;
		$formStyleTag = '';
		$sectionHtml  = '';

		// A schema-driven form takes its layout from SchemaData; a form built from
		// pre-rendered HTML takes it from the injected string. Only the second can
		// be empty and still mean "no grid" — a SchemaData with no formgrid falls
		// back to one field per row, as it always has.
		$hasSchemaData = $this->schemaData instanceof SchemaData;
		$rawFormgrid   = $this->activeFormgrid();

		if ($this->useFormGrid && ($hasSchemaData || $rawFormgrid !== '')) {
			$formgrid = $rawFormgrid;

			// Generate a default formgrid from field names if none defined
			if ($formgrid === '') {
				$formgrid = implode("\n", array_keys($this->fields));
			}

			$this->class .= ' formgrid';
			$formId       = 'form-' . bin2hex(random_bytes(8));
			$gridBuilder  = new FormGridBuilder($formgrid);
			$gridBuilder->ensureFieldsIncluded(array_keys($this->fields));
			$formStyleTag = $gridBuilder->toStyleTag($formId);

			// Section headers and dividers normally come from fieldContent(), which
			// only runs for fields TotalForm built itself. A caller passing rendered
			// markup skips that entirely, so emit them here instead. They lead the
			// content either way — their visual position comes from the grid area,
			// not from source order.
			if (!$hasSchemaData) {
				$sectionHtml = $gridBuilder->buildGridSectionHtml();
			}
		}

		$attributes = array_filter([
			'id'                    => $formId,
			'class'                 => "totalform {$this->class}",
			'data-form'             => $this->formType,
			'data-schema'           => $this->schema,
			'data-collection'       => $this->collection === '' ? null : $this->collection,
			'data-collection-count' => $this->collectionData instanceof CollectionData ? $this->collectionData->count : null,
			// A singleton's first visit is the new-object form, but it reads as
			// settings, not data entry — TotalForm leaves the cursor alone.
			'data-singleton'        => $this->collectionData instanceof CollectionData && $this->collectionData->singleton ? 'true' : null,
			'data-method'           => $this->method,
			'data-api'              => $this->api,
			'data-route'            => $this->route,
			'data-id'               => $this->id === '' ? null : $this->id,
		]);

		$actions = [
			'newActions'    => 'data-new-actions',
			'editActions'   => 'data-edit-actions',
			'deleteActions' => 'data-delete-actions',
		];
		foreach ($actions as $action => $attribute) {
			$filteredActions = $this->filterActionsByEdition($this->$action);
			if ($filteredActions !== []) {
				$json = json_encode($filteredActions);
				if ($json) {
					$attributes[$attribute] = $json;
				}
			}
		}

		if ($this->formActionRegistry instanceof FormActionRegistry) {
			$jsonMap = $this->formActionRegistry->toJsonMap();
			if ($jsonMap !== '{}') {
				$attributes['data-extension-actions'] = $jsonMap;
			}
		}

		// Add CSRF token if manager is available and method requires protection
		$csrfField = '';
		if (in_array(strtoupper($this->method), ['POST', 'PUT', 'DELETE', 'PATCH'])) {
			$csrfField = $this->services->csrfManager->getTokenField();
		}

		$content  = $this->buildError() . $csrfField . $sectionHtml . $content;
		$content .= $this->fieldContent();

		$save     = $this->saveButton();
		$delete   = $this->deleteButton();
		$content .= HTMLUtils::element('div', $save . $delete, [
			'class' => 'form-inline-fields',
		]);

		// Caller-supplied attributes ride along, but never over core's own and
		// never as an event handler.
		$form = HTMLUtils::element('form', $content, array_merge(self::extraAttributes($this->attributes), $attributes));

		// Wrap in container div for container queries (formgrid responsive layout)
		if ($formId !== null) {
			$form = HTMLUtils::element('div', $form, ['id' => $formId . '-container']);
		}

		return $formStyleTag . $form . $contentAfter;
	}

	/**
	 * The grid this form lays out with: the `formgrid` option when given, so
	 * a front-end form can arrange a subset of a schema's fields without
	 * changing the admin's layout; otherwise the schema's own.
	 */
	protected function activeFormgrid(): string
	{
		if ($this->formgrid !== '') {
			return $this->formgrid;
		}

		return $this->schemaData instanceof SchemaData ? $this->schemaData->formgrid : '';
	}

	public function layout2Columns(string $col1, string $col2): string
	{
		$col1   = HTMLUtils::element('section', $col1);
		$col2   = HTMLUtils::element('section', $col2);

		return HTMLUtils::element('div', $col1 . $col2, ['class' => 'form-columns col-2']);
	}

	public function layoutInline(string $content): string
	{
		return HTMLUtils::element('div', $content, ['class' => 'form-inline-fields']);
	}

	// Get a list of all values from a property in a collection
	/** @return array<string> */
	public function propertyListForCollection(string $property, string $collection = ''): array
	{
		return $this->optionSources()->propertyListForCollection($property, $collection === '' ? $this->collection : $collection);
	}

	/**
	 * Get a list of unique category values from all collections.
	 * Used for propertyOptions: "collections" in schema settings.
	 *
	 * @return array<string>
	 */
	public function categoryListForCollections(): array
	{
		return $this->optionSources()->categoryListForCollections();
	}

	/**
	 * Get a list of unique category values from all schemas.
	 * Used for propertyOptions: "schemas" in schema settings.
	 *
	 * @return array<string>
	 */
	public function categoryListForSchemas(): array
	{
		return $this->optionSources()->categoryListForSchemas();
	}

	/**
	 * Get a list of all collection IDs.
	 * Used for propertyOptions: "collectionIds" in schema settings.
	 *
	 * @return array<string>
	 */
	public function collectionIdList(): array
	{
		return $this->optionSources()->collectionIdList();
	}

	/**
	 * Get a list of all collections as {value, label} pairs.
	 * Used by the "collectionIds" propertyOptions source so select/multiselect
	 * fields show human names instead of bare ids.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function collectionIdListWithLabels(): array
	{
		return $this->optionSources()->collectionIdListWithLabels();
	}

	/**
	 * Collections that can serve as the Site Builder pages collection, as
	 * {value, label} pairs. Used by the "pageCollections" propertyOptions
	 * source behind the `builder.pagesCollection` setting.
	 *
	 * Only a collection whose schema IS `builder-page`, or inherits from it,
	 * qualifies. The page router and the builder-page migrations treat every
	 * object in the configured collection as a page, so offering the full
	 * collection list here once let an operator point them at a 5,000-object
	 * catalogue with no page fields at all.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function pageCollectionOptions(): array
	{
		return $this->optionSources()->pageCollectionOptions();
	}

	/**
	 * `propertyOptions: "schemaCollections:<id>"` — the collections whose
	 * schema is `<id>` or inherits from it, as `{value, label}` options. The
	 * picker a schema uses to point at a sibling collection: the podcast
	 * show naming its episodes collection, a pages setting naming a pages
	 * collection.
	 *
	 * @return list<array{value:string,label:string}>
	 */
	public function collectionsUsingSchema(string $schemaId): array
	{
		return $this->optionSources()->collectionsUsingSchema($schemaId);
	}

	/**
	 * Every admin sidebar entry as `{value, label}` options.
	 * Used for propertyOptions: "navItems" — the dashboard settings checklist
	 * that moves rail items into the More menu.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function adminNavItemList(): array
	{
		return $this->optionSources()->adminNavItemList();
	}

	/**
	 * The dashboard's quick action catalog as `{value, label}` options.
	 * Used for propertyOptions: "quickActions".
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function quickActionList(): array
	{
		return $this->services->navRegistry?->quickActions()->options() ?? [];
	}

	/**
	 * View IDs for propertyOptions: "viewIds".
	 *
	 * @return array<string>
	 */
	public function viewIdList(): array
	{
		return $this->optionSources()->viewIdList();
	}

	/**
	 * Data Views as {value, label} pairs, mirroring collectionIdListWithLabels().
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function viewIdListWithLabels(): array
	{
		return $this->optionSources()->viewIdListWithLabels();
	}

	/**
	 * Collections and Data Views as grouped options, for propertyOptions: "collectionsAndViews".
	 *
	 * Returns the grouped-options-with-values shape — a map of group label to
	 * {value, label} pairs — so the picker shows plain names under "Collections"
	 * and "Data Views" headings rather than repeating the kind in every label.
	 * The two are separate namespaces and an id can exist in both, so the reader
	 * needs to see which is which; a heading says it once instead of N times.
	 *
	 * Collections are listed first, matching the resolution order consumers use:
	 * an id carried by both resolves as the collection.
	 *
	 * A group with no members is omitted entirely — a site with no Data Views
	 * should not see an empty heading inviting it to look for one.
	 *
	 * Each group is sorted by label here rather than left to the framework:
	 * FormField's automatic label sort deliberately skips grouped structures to
	 * preserve optgroup ordering, so a grouped provider has to sort its own
	 * members or they arrive in whatever order the listers happened to return.
	 *
	 * @return array<string,array<int,array{value: string, label: string}>>
	 */
	public function collectionAndViewOptions(): array
	{
		return $this->optionSources()->collectionAndViewOptions();
	}

	/**
	 * Apple's podcast category taxonomy as grouped options, for
	 * `propertyOptions: "podcastCategories"`. One <optgroup> per parent with
	 * the parent itself selectable first, children after; values are the
	 * canonical strings the feed writer validates against.
	 *
	 * Static: the taxonomy is a constant and needs no form state.
	 *
	 * @return array<string, list<array{value: string, label: string}>>
	 */
	public static function podcastCategoryOptions(): array
	{
		return FormOptionSources::podcastCategoryOptions();
	}

	/**
	 * Get a list of available layout templates from the builder/layouts/ directory.
	 * Used for propertyOptions: "layouts" in schema settings.
	 *
	 * @return array<string>
	 */
	public function layoutListForBuilder(): array
	{
		return $this->optionSources()->layoutListForBuilder();
	}

	/**
	 * The email templates of Site Builder, as the Layout fields of a mailer
	 * template and of Settings → Mailer store them.
	 * Used for propertyOptions: "emailLayouts" in schema settings.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function emailLayoutOptions(): array
	{
		return $this->optionSources()->emailLayoutOptions();
	}

	/**
	 * Get a list of available page templates from the builder/pages/ directory.
	 * Used for propertyOptions: "pages" in schema settings.
	 *
	 * @return array<string>
	 */
	public function pageListForBuilder(): array
	{
		return $this->optionSources()->pageListForBuilder();
	}

	/**
	 * Get a list of registered page middleware names.
	 * Used for propertyOptions: "pageMiddleware" in schema settings —
	 * the builder-page form's middleware multiselect populates from this.
	 *
	 * @return array<string>
	 */
	public function pageMiddlewareList(): array
	{
		return $this->optionSources()->pageMiddlewareList();
	}

	/**
	 * The payment providers installed on this site.
	 * Used for propertyOptions: "paymentProviders" — Settings → Commerce.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function paymentProviderOptions(): array
	{
		return $this->optionSources()->paymentProviderOptions();
	}

	/**
	 * The collections one kind of commerce record can be kept in.
	 * Used for propertyOptions: "commerceCollections:<role>" — Settings → Commerce.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function commerceCollectionOptions(string $role): array
	{
		return $this->optionSources()->commerceCollectionOptions($role);
	}

	/**
	 * The access groups a product may grant its buyer.
	 * Used for propertyOptions: "grantableGroups" — the product form's
	 * access-group select offers these and nothing else.
	 *
	 * @return list<string>
	 */
	public function grantableGroupOptions(): array
	{
		return $this->optionSources()->grantableGroupOptions();
	}

	/**
	 * Get the property names defined on the current collection's object schema.
	 * Used for propertyOptions: "schemaProperties" in schema settings — useful
	 * when a field needs to reference a property of the collection being edited
	 * (e.g. picking the date property for a sitemap).
	 *
	 * Resolution order: explicit `$collection` arg → loaded `collectionData->schema`
	 * (works for CollectionForm where the collection name lives in $this->id) →
	 * `$this->collection` (works for ObjectForm). Returns an empty list when no
	 * source is available or the schema can't be loaded.
	 *
	 * `$types` keeps only properties of those JSON-Schema types (an untyped
	 * property counts as `string`); empty keeps every property. `$ownerOnly`
	 * keeps only properties that can hold an owner (see OwnerPropertyKind).
	 * `$fields` keeps only properties of those field types, such as `image`.
	 *
	 * @param array<string> $types
	 * @param array<string> $fields
	 *
	 * @return array<string>
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function schemaPropertyKeys(string $collection = '', array $types = [], bool $ownerOnly = false, array $fields = []): array
	{
		if ($collection !== '') {
			return $this->optionSources()->schemaPropertyKeys($collection, '', $types, $ownerOnly, $fields);
		}

		// CollectionForm path: schema name lives on the loaded CollectionData
		if ($this->collectionData instanceof CollectionData && $this->collectionData->schema !== '') {
			return $this->optionSources()->schemaPropertyKeys('', $this->collectionData->schema, $types, $ownerOnly, $fields);
		}

		// ObjectForm path: collection name on the form itself
		return $this->optionSources()->schemaPropertyKeys($this->collection, '', $types, $ownerOnly, $fields);
	}

	/**
	 * Get properties from collection objects with optional filtering.
	 *
	 * @param array<string>        $properties Properties to fetch
	 * @param string               $collection Collection name (defaults to current collection)
	 * @param array<string,string> $filters    Optional include/exclude filters
	 *
	 * @return array<mixed>
	 */
	public function propertiesForCollection(array $properties, string $collection = '', array $filters = []): array
	{
		return $this->optionSources()->propertiesForCollection($properties, $collection === '' ? $this->collection : $collection, $filters);
	}

	/**
	 * Get properties from DataView data with optional filtering.
	 *
	 * @param array<string>        $properties Properties to fetch
	 * @param string               $viewId     DataView ID
	 * @param array<string,string> $filters    Optional include/exclude filters
	 *
	 * @return array<mixed>
	 */
	public function propertiesForView(array $properties, string $viewId, array $filters = []): array
	{
		return $this->optionSources()->propertiesForView($properties, $viewId, $filters);
	}

	/**
	 * Get access group options for form fields.
	 *
	 * @return array<array<string,string>>
	 */
	public function accessGroupOptionsForField(): array
	{
		return $this->optionSources()->accessGroupOptionsForField();
	}

	/**
	 * Get a field value from the form's object data or field defaults.
	 * Used for visibility condition evaluation.
	 */
	public function getFieldValue(string $fieldName): mixed
	{
		// First check if we have object data (edit mode)
		if ($this->objectData instanceof ObjectData) {
			return $this->objectData->$fieldName ?? null;
		}

		// For new forms, check if the field has been built with a default value
		if (isset($this->fields[$fieldName])) {
			return $this->fields[$fieldName]->getValue();
		}

		// Field not found or not built yet
		return null;
	}

	private function saveButton(): string
	{
		if ($this->save === '') {
			return '';
		}
		$button = new SaveButton($this->save);

		return $button->build();
	}

	private function deleteButton(): string
	{
		if ($this->delete === '') {
			return '';
		}
		$button = new DeleteButton($this->delete);

		return $button->build();
	}

	protected function fieldContent(): string
	{
		if ($this->fields !== [] && !isset($this->fields['id'])) {
			// Check if we should skip ID field for AddOnly forms with autogen
			$skipIdField = false;
			if ($this->addOnly && isset($this->schemaData->properties['id'])) {
				$settings = $this->schemaData->properties['id']['settings'] ?? [];
				if (isset($settings['autogen']) && !empty($settings['autogen'])) {
					$skipIdField = true;
				}
			}

			// Add the ID field if it does not exist (unless it should be skipped)
			if (!$skipIdField) {
				$this->addField('id', ['required' => true]);
			}
		}

		$content = '';
		$root    = null;

		if ($this->schemaData instanceof SchemaData && $this->activeFormgrid() !== '' && $this->useFormGrid) {
			$root = new FormGridBuilder($this->activeFormgrid());
			$content .= $root->buildGridSectionHtml();
		}

		// Every field name mapped to the slot that owns it. Fields named in no
		// container have no slot and render flat, exactly as they always have.
		$memberOf = $root instanceof FormGridBuilder ? self::slotMap($root, '') : [];

		// Bucket in $this->fields order — NOT grid order — so member ordering
		// inside a container is unchanged from before containers existed.
		/** @var array<string,string> $buckets */
		$buckets = [];
		foreach ($this->fields as $name => $field) {
			$html = $field->build();
			if (isset($memberOf[$name])) {
				$slot           = $memberOf[$name];
				$buckets[$slot] = ($buckets[$slot] ?? '') . $html;
			} else {
				$content .= $html; // flat outer field, as today
			}
		}

		// Containers are appended after the flat fields in DOM order; their visual
		// position comes from the outer grid-area, not source order (the same way
		// section headers/dividers already render ahead of all fields).
		if ($root instanceof FormGridBuilder) {
			$content .= $this->renderContainers($root, '', $buckets);
		}

		return $content;
	}

	/**
	 * Flatten the container tree to `fieldName => slot path`.
	 *
	 * A panel's own rows are mapped before recursing, and `+=` keeps the
	 * left-hand key, so if an author names one field in both a panel and a
	 * container nested inside it, the outer placement wins deterministically.
	 *
	 * @return array<string,string>
	 */
	private static function slotMap(FormGridBuilder $grid, string $prefix): array
	{
		$map = [];

		foreach ($grid->getContainers() as $ci => $container) {
			$slot = $prefix === '' ? (string)$ci : $prefix . '/' . $ci;

			if ($container['kind'] === 'accordion') {
				/** @var list<array{title:string,inner:FormGridBuilder}> $panels */
				$panels = $container['block']['panels'];
				foreach ($panels as $pi => $panel) {
					$panelSlot = $slot . ':' . $pi;
					foreach ($panel['inner']->getFieldNames() as $name) {
						$map[$name] = $panelSlot;
					}
					$map += self::slotMap($panel['inner'], $panelSlot);
				}
				continue;
			}

			/** @var FormGridBuilder $inner */
			$inner = $container['block']['inner'];
			foreach ($inner->getFieldNames() as $name) {
				$map[$name] = $slot;
			}
			$map += self::slotMap($inner, $slot);
		}

		return $map;
	}

	/**
	 * Render every container in a grid, depth first, pulling each one's members
	 * from the pre-built buckets. A container's content is its own bucketed
	 * fields followed by whatever containers are nested inside it.
	 *
	 * @param array<string,string> $buckets
	 */
	private function renderContainers(FormGridBuilder $grid, string $prefix, array $buckets): string
	{
		$html              = '';
		$fieldsetRenderer  = new FieldsetRenderer();
		$accordionRenderer = new AccordionRenderer();

		foreach ($grid->getContainers() as $ci => $container) {
			$slot = $prefix === '' ? (string)$ci : $prefix . '/' . $ci;

			if ($container['kind'] === 'accordion') {
				/** @var list<array{title:string,inner:FormGridBuilder}> $panels */
				$panels = $container['block']['panels'];
				$built  = [];
				foreach ($panels as $pi => $panel) {
					$panelSlot = $slot . ':' . $pi;
					$built[]   = [
						'title'   => $panel['title'],
						'inner'   => $panel['inner'],
						'members' => ($buckets[$panelSlot] ?? '')
							. $this->renderContainers($panel['inner'], $panelSlot, $buckets),
					];
				}
				$html .= $accordionRenderer->render($built, $container['id']);
				continue;
			}

			/** @var string|null $legend */
			$legend = $container['block']['legend'];
			/** @var FormGridBuilder $inner */
			$inner = $container['block']['inner'];
			$html .= $fieldsetRenderer->render(
				$legend,
				($buckets[$slot] ?? '') . $this->renderContainers($inner, $slot, $buckets),
				$inner,
				'',
				$container['id'],
			);
		}

		return $html;
	}

	/**
	 * @param array<string,mixed> $properties
	 *
	 * @return array<string,mixed>
	 */
	public static function filterFieldProperties(array $properties): array
	{
		// Remove any keys that are not needed for the field
		// Since PHP will unknown named parameters
		return array_filter($properties, fn ($key): bool => in_array($key, self::PROPERTY_FIELDS), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * @param array<string,mixed> $attributes
	 *
	 * @return array<string,mixed>
	 */
	public static function filterFieldAttributes(array $attributes): array
	{
		// Remove any keys that are not needed for the field
		// Since PHP will unknown named parameters
		return array_filter($attributes, fn ($key): bool => in_array($key, self::ATTRIBUTE_SETTINGS), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Extract field attributes from schema settings.
	 *
	 * @return array<string,mixed>
	 */
	protected function fieldAttributeSettings(string $property): array
	{
		// Get the schema settings for a property
		$schema = $this->schemaData->properties[$property]['settings'] ?? [];

		return self::filterFieldAttributes($schema);
	}

	/**
	 * @param array<string,mixed> $properties
	 *
	 * @return array<string,mixed>
	 */
	public static function filterExtraFields(array $properties): array
	{
		// Remove any keys that are not needed for the field
		// Since PHP will unknown named parameters
		return array_filter($properties, fn ($key): bool => !in_array($key, TotalForm::PROPERTY_FIELDS), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Extract a flat, de-duplicated list of tag strings from indexed media objects.
	 * Image values are single image arrays; gallery values are maps of
	 * imageId => imageData. Used by the `mediaTags` propertyOptions source.
	 *
	 * @param array<int,array<string,mixed>> $objects indexed object summaries
	 * @param string                         $field   the image/gallery property name
	 * @param string                         $type    'image' or 'gallery'
	 *
	 * @return array<int,string>
	 */
	public static function extractMediaTags(array $objects, string $field, string $type): array
	{
		$images = collect($objects)
			->pluck($field)
			->filter(fn ($value): bool => is_array($value));

		if ($type === 'gallery') {
			// Gallery values are maps of imageId => imageData; flatten to image items.
			$images = $images
				->flatMap(fn ($gallery): array => is_array($gallery) ? array_values($gallery) : [])
				->filter(fn ($value): bool => is_array($value));
		}

		return $images
			->pluck('tags')
			->flatten()
			->filter(fn ($tag): bool => is_string($tag) && $tag !== '')
			->unique()
			->values()
			->all();
	}

	/**
	 * Whether a listing of the active schema's collection returns $property.
	 */
	public function isPropertyIndexed(string $property): bool
	{
		return $this->schemaData instanceof SchemaData
			&& $this->schemaData->lists($property);
	}

	/**
	 * Resolve unique existing tags for an image/gallery property from the
	 * collection index. Backs the `mediaTags` propertyOptions source.
	 *
	 * @return array<int,string>
	 */
	public function mediaTagsForCollection(string $field, string $type, string $collection = ''): array
	{
		return $this->optionSources()->mediaTagsForCollection($field, $type, $collection === '' ? $this->collection : $collection);
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	protected function buildFieldOptions(string $name, array $options = []): array
	{
		return $options;
	}

	/**
	 * Whether a field is a child of a card or deck rather than a property of
	 * this form's schema. Such fields bring their own complete config from the
	 * composite's sub-schema iteration, so a builder must not look them up in
	 * the parent schema or pull a value for them — a sub-field named
	 * `description` (inside the mcp card, say) would otherwise inherit the
	 * parent's top-level `description` settings and value.
	 *
	 * Two flags because the two composites pass different ones: CardField goes
	 * through subField(), which sets `subfield: true`; DeckItem calls field()
	 * directly with `deck_context: true`.
	 *
	 * @param array<string,mixed> $options
	 */
	protected static function isCompositeChild(array $options): bool
	{
		return ($options['deck_context'] ?? false) === true || ($options['subfield'] ?? false) === true;
	}

	/** @param array<string,mixed> $options */
	public function addField(string $name, array $options = []): void
	{
		if (!isset($this->schemaData->properties[$name])) {
			// Field '{$name}' not found in schema
			return;
		}

		if (isset($this->autoFieldOptions[$name])) {
			$options = array_replace_recursive($this->autoFieldOptions[$name], $options);
		}

		$this->fields[$name] = $this->createDynamicField($name, $options);
	}

	/** @param array<string,mixed> $options */
	public function field(string $name, array $options = []): string
	{
		$field = $this->createDynamicField($name, $options);

		return $field->build();
	}

	/**
	 * Base URL with no `/api` suffix — for admin-routed iframes (`/admin/...`)
	 * and any other URL that lives outside the `/api/...` surface that
	 * `$this->api` points at. Server-side counterpart of the JS rule in
	 * TotalCMS::buildApiQuery(), which resolves /admin routes the same way.
	 */
	public function baseApi(): string
	{
		return $this->services->config->api;
	}

	/**
	 * Return the site-wide list of locales configured for `localizedtext` /
	 * `localizedstyledtext` field types. Each entry: ['code' => 'en_US',
	 * 'label' => 'English (US)', 'dir' => 'ltr']. Empty array means the
	 * operator has not opted in to localized content.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function getLocales(): array
	{
		return $this->optionSources()->getLocales();
	}

	public function getDefaultLocale(): string
	{
		return $this->optionSources()->getDefaultLocale();
	}

	/**
	 * How localized fields offer their languages: 'tabs', 'select' (a dropdown),
	 * or 'auto' — tabs while they fit on one line, the dropdown when they don't.
	 */
	public function getLocalePicker(): string
	{
		return $this->optionSources()->getLocalePicker();
	}

	/**
	 * The three-letter code of the currency the store sells in — what a
	 * price field set to `currency: "store"` shows.
	 */
	public function storeCurrency(): string
	{
		return $this->optionSources()->storeCurrency();
	}

	/**
	 * Return the locale registry as `{value, label}` options — feeds
	 * `propertyOptions: "locales"` on select / list / multiselect fields.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function localeList(): array
	{
		return $this->optionSources()->localeList();
	}

	/**
	 * Return every country as `{value, label}` options — feeds
	 * `propertyOptions: "countries"`.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function countryList(): array
	{
		return $this->optionSources()->countryList();
	}

	/**
	 * Return every currency in use today as `{value, label}` options — feeds
	 * `propertyOptions: "currencies"`.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function currencyList(): array
	{
		return $this->optionSources()->currencyList();
	}

	/**
	 * Return the core event names as `{value, label}` options — feeds
	 * `propertyOptions: "events"` (e.g. automation event triggers).
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function eventsList(): array
	{
		return $this->optionSources()->eventsList();
	}

	/**
	 * Render a field as a sub-field of a composite property (file, image, depot,
	 * gallery, deck-table, etc.). Skips parent-object schema inheritance so that
	 * a sub-field with a name matching a top-level property (e.g. `name`, `alt`,
	 * `tags`) does not pick up that property's settings/options.
	 *
	 * @param array<string,mixed> $options
	 */
	public function subField(string $name, array $options = []): string
	{
		$options['subfield'] = true;

		return $this->field($name, $options);
	}

	/**
	 * Resolve a field-type string to its FormField class-string: apply type
	 * aliases, then the built-in `…\FormField\{Ucfirst}Field`, then extension
	 * field types, falling back to the base FormField for unknown types.
	 *
	 * @return class-string<FormField>
	 */
	public static function resolveFieldClass(string $fieldType): string
	{
		$fieldType    = self::canonicalFieldType($fieldType);
		$builtInClass = 'TotalCMS\\Domain\\Admin\\FormField\\' . ucfirst($fieldType) . 'Field';
		$typeClass    = (class_exists($builtInClass) && is_subclass_of($builtInClass, FormField::class))
			? $builtInClass
			: (self::getExtensionFieldTypes()[$fieldType] ?? $builtInClass);

		return (class_exists($typeClass) && is_subclass_of($typeClass, FormField::class))
			? $typeClass
			: FormField::class;
	}

	/** @param array<string,mixed> $options */
	private function createDynamicField(string $name, array $options = []): FormField
	{
		$options = $this->buildFieldOptions($name, $options);

		// Remove context flags that aren't constructor parameters
		// Deck uses deck_context to determine if it is a deck field for
		// buildFieldOptions in an ObjectForm
		unset($options['deck_context']);
		unset($options['subfield']);

		if (!$this->fieldIcons && !array_key_exists('icon', $options)) {
			$options['icon'] = false;
		}

		$fieldType        = $options['field'] ?? '';
		$fieldType        = self::canonicalFieldType($fieldType); // canonicalize (multicheckbox → checklist)
		$options['field'] = $fieldType;                                        // render wrapper class + data-type as canonical
		$typeClass        = self::resolveFieldClass($fieldType);

		// Strip keys that aren't valid constructor parameters to avoid errors
		// from schema-only keys (e.g. $ref, factory, type) leaking through
		$options = $this->filterConstructorParams($typeClass, $options);

		return new $typeClass(...$options);
	}

	/**
	 * Filter an options array to only keys that match constructor parameter names.
	 *
	 * @param class-string $class
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	private function filterConstructorParams(string $class, array $options): array
	{
		/** @var array<string, array<string, true>> */
		static $cache = [];

		if (!isset($cache[$class])) {
			$ref           = new \ReflectionClass($class);
			$constructor   = $ref->getConstructor();
			$cache[$class] = [];
			if ($constructor instanceof \ReflectionMethod) {
				foreach ($constructor->getParameters() as $param) {
					$cache[$class][$param->getName()] = true;
				}
			}
		}

		return array_intersect_key($options, $cache[$class]);
	}

	private function addFieldsFromSchema(): void
	{
		if (!$this->schemaData instanceof SchemaData) {
			return;
		}

		foreach ($this->schemaData->properties as $property => $options) {
			// Skip ID field in AddOnly forms if it has autogen configured
			if ($property === 'id' && $this->addOnly) {
				$settings = $options['settings'] ?? [];
				if (isset($settings['autogen']) && !empty($settings['autogen'])) {
					continue; // Skip this field - ID will be auto-generated
				}
			}

			if (self::waitsForFieldType($options)) {
				continue;
			}

			$this->addField($property);
		}
	}

	/** @return array<string,mixed> */
	public function propertiesForSchema(): array
	{
		// A new collection form will not have a schema yet
		if (!$this->collectionData instanceof CollectionData) {
			return [];
		}
		$schema     = $this->collectionData->schema;
		$schemaData = $this->services->schemaFetcher->fetchSchema($schema);
		$properties = $schemaData->properties;
		foreach ($properties as $property => $options) {
			$properties[$property] = self::filterFieldProperties($options);
		}

		return $properties;
	}

	/**
	 * Filter caller-supplied HTML attributes: a plain attribute name, a scalar
	 * (or null, for a boolean attribute) value, and never an event handler.
	 * Shared by the form tag and, through FormField, every field control.
	 *
	 * @param array<mixed> $attributes
	 *
	 * @return array<string,string>
	 */
	public static function extraAttributes(array $attributes): array
	{
		$clean = [];
		foreach ($attributes as $name => $value) {
			if (!is_string($name) || !preg_match('/^[a-z][a-z0-9-]*$/i', $name) || str_starts_with(strtolower($name), 'on')) {
				continue;
			}
			if ($value !== null && !is_scalar($value)) {
				continue;
			}
			$clean[$name] = $value === null || $value === true ? '' : (string)$value;
		}

		return $clean;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->build();
	}
}
