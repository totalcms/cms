<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form\Builder;

use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\UniqueValueChecker;
use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Security\BotProtection;
use TotalCMS\Domain\Security\BotSubmissionGate;

/**
 * Total Form Builder.
 */
class ObjectForm extends TotalForm
{
	/** @var array<string,mixed> Duplicate data for prefilling form (raw values, not PropertyData) */
	private array $duplicateData = [];

	#[\Override]
	protected function init(): void
	{
		// Public-registration mode forces add-only before parent::init() runs,
		// so the parent's $_GET['id'] auto-load path doesn't fire either.
		if ($this->register) {
			$this->addOnly = true;
		}

		parent::init();

		$this->route = "/collections/{$this->collection}";

		// Retarget the form at the public registration endpoint. `data-api`
		// stays the REST base: the JS resolves /admin routes against the site
		// base (TotalCMS::buildApiQuery), and the form's other calls — the id
		// "taken?" check, the mailer action — need /api.
		if ($this->register) {
			$this->route = "/admin/register/{$this->collection}";
		}

		$objectExists = $this->services->objectFetcher->existsObject($this->collection, $this->id);

		// A member of an owned collection must not see another member's object
		// prefilled: refuse before the object is read.
		if (!$this->addOnly && $this->id !== '' && $objectExists && $this->ownerForbids()) {
			$this->refuse(self::OWNER_REFUSAL);

			return;
		}

		// Users of the default auth collection are written by admins, and by a
		// user saving their own record. Nobody else is shown a form whose save
		// would be refused. A register form posts to the registration endpoint,
		// which has its own rules.
		if ($this->adminOnlyForbids($objectExists)) {
			$this->refuse(self::ADMIN_ONLY_REFUSAL);

			return;
		}

		// For addOnly forms, never load existing objects even if an ID is somehow present
		if (!$this->addOnly && $this->id !== '' && $objectExists) {
			// If the form is for editing an existing item, change the method to PUT
			$this->objectData = $this->services->objectFetcher->fetchObject($this->collection, $this->id);
			$this->route      = "/collections/{$this->collection}/{$this->id}";
			if ($this->method === 'POST') {
				$this->method = 'PUT';
			}
		}

		$this->initCollectionData();

		// Handle duplicate object - filter out file-based properties and store raw data
		if ($this->id === '' && $this->data !== []) {
			$this->duplicateData = $this->filterAutoStampedProperties($this->filterFileProperties($this->data));
			$this->isDuplicate   = true;
			// Blank out ID to allow autogen rules to work (unless keepIdOnDuplicate setting is enabled)
			$keepId = $this->services->config->dashboard['keepIdOnDuplicate'] ?? false;
			if (!$keepId) {
				$this->duplicateData['id'] = '';
			}
		}
	}

	#[\Override]
	public function build(string $content = '', string $contentAfter = ''): string
	{
		// `{{ cms.form.builder('contact') }}` on its own is a whole form. A
		// template that added fields, or passed its own markup, chose them.
		if ($this->fields === [] && trim($content) === '' && !$this->refused) {
			$this->addWritableFieldsFromSchema();
		}

		// A registration form that names where the verification link should
		// land posts it as a hidden field; the register endpoint moves it onto
		// the verification token. A field, not a bare input: the form script
		// only submits `.form-field` values.
		if ($this->register && $this->verifyRedirect !== '' && !$this->refused && $this->collectionData instanceof CollectionData) {
			$content = $this->field('verifyRedirect', ['field' => 'hidden', 'value' => $this->verifyRedirect]) . $content;
		}

		if ($this->wantsBotProtection()) {
			$content = $this->botFields() . $content;
		}

		return parent::build($content, $contentAfter);
	}

	/**
	 * Every field the visitor may set, with a save button unless the template
	 * turned it off. Fields the server would throw away are left out: a groups
	 * picker on a public page would list the site's groups for nothing. The
	 * register endpoint strips the protected fields for everyone, so a register
	 * form leaves them out for everyone too, an admin looking at the page included.
	 */
	private function addWritableFieldsFromSchema(): void
	{
		$this->addAllFields();

		foreach (array_keys($this->fields) as $name) {
			if (!$this->mayWrite($name)) {
				unset($this->fields[$name]);
			}
		}

		if ($this->fields !== [] && $this->save === '' && !$this->autosave) {
			$this->save = $this->defaultSave;
		}
	}

	private function mayWrite(string $property): bool
	{
		$guard  = $this->services->guard;
		$actors = $this->services->actors;
		if (!$guard instanceof AccessGuard || !$actors instanceof ActorContext) {
			return true;
		}

		if ($this->register) {
			return !in_array($property, $guard->protectedFieldsFor($this->collection), true);
		}

		return $guard->canWriteProperty($actors->current(), $this->collection, $property);
	}

	/**
	 * Bot protection is for anonymous create forms: the `botProtection`
	 * option, a mailer action whose template has Require Bot Protection on,
	 * or a collection with Require Bot Protection on a register form or a
	 * create form the public may create through. Never for an edit form
	 * (the POST check), and never for a signed-in visitor, whom the endpoints
	 * skip too.
	 */
	private function wantsBotProtection(): bool
	{
		if ($this->refused || !$this->collectionData instanceof CollectionData || strtoupper($this->method) !== 'POST') {
			return false;
		}

		if (BotSubmissionGate::sessionSignedIn($this->services->session)) {
			return false;
		}

		if ($this->botProtection || $this->mailerRequiresBotProtection()) {
			return true;
		}

		if (!$this->collectionData->requireBotProtection) {
			return false;
		}

		return $this->register
			|| in_array('create', array_map(strtolower(...), $this->collectionData->publicOperations), true);
	}

	/**
	 * Whether a mailer action this form runs after a create uses a template
	 * with Require Bot Protection on: the endpoint would refuse its send
	 * without the fields.
	 */
	private function mailerRequiresBotProtection(): bool
	{
		$mailers = $this->services->mailers;
		if (!$mailers instanceof MailerFetcher) {
			return false;
		}

		foreach ($this->newActions as $action) {
			$mailerId = $action['mailerId'] ?? '';
			if (($action['action'] ?? '') !== 'mailer' || !is_string($mailerId) || $mailerId === '' || !$mailers->exists($mailerId)) {
				continue;
			}
			if ($mailers->fetchMailer($mailerId)->requireBotProtection) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The honeypot (an empty text field hidden off-screen and from assistive
	 * tech) and the signed time-trap token. Both are `.form-field`s, since
	 * the form script only submits those.
	 */
	private function botFields(): string
	{
		$id       = 'field-' . bin2hex(random_bytes(6));
		$honeypot = HTMLUtils::element(
			'div',
			HTMLUtils::element('label', 'Leave this field empty', ['for' => $id])
				. HTMLUtils::element('div', HTMLUtils::inlineElement('input', [
					'type'         => 'text',
					'id'           => $id,
					'name'         => BotProtection::HONEYPOT_FIELD,
					'tabindex'     => '-1',
					'autocomplete' => 'off',
					// Password managers: 1Password, LastPass, Bitwarden, Dashlane.
					'data-1p-ignore'  => '',
					'data-lpignore'   => 'true',
					'data-bwignore'   => '',
					'data-form-type'  => 'other',
				]), ['class' => 'form-group']),
			['class' => 'form-field text-field bot-field', 'data-type' => 'text', 'aria-hidden' => 'true'],
		);

		$token = new BotProtection()->issue($this->collection, $this->register ? 'register' : 'create');

		return $honeypot . $this->field(BotProtection::TIMESTAMP_FIELD, ['field' => 'hidden', 'value' => $token]);
	}

	/**
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	#[\Override]
	protected function buildFieldOptions(string $name, array $options = []): array
	{
		// Set the name of the field
		$options['name'] = $name;

		// Setup communication between the field and the form
		$options['form'] = $this;

		if (self::isCompositeChild($options)) {
			return $options;
		}

		$defaults = $this->fieldDefaults($name);
		$defaults = array_merge($defaults, $this->fieldAttributeSettings($name));

		// Only set required from schema if not explicitly provided in options
		if (!isset($options['required'])) {
			$defaults['required'] = $this->isRequired($name);
		}

		// Handle ID field hiding (must be checked before object data check)
		if ($name === 'id' && !isset($options['deck_context'])) {
			// Hide the ID field if requested
			if ($this->hideID) {
				$options['field'] = 'hidden';
			}

			// Set ID value if form has an ID
			if ($this->id !== '') {
				$options['value'] = $this->id;
			}
		}

		// Get the value from the object data if it exists (for editing)
		// Set value from object data
		if ($this->id !== '' && $this->objectData instanceof ObjectData && !isset($options['value'])) {
			$value = $this->objectData->toArray()[$name] ?? null;
			// Use strict checks to preserve zero values (0, 0.0, '0')
			if ($value !== '' && $value !== null) {
				$options['value'] = $value;
			}
		}

		// Get the value from duplicate data if it exists (for duplicating)
		if ($this->duplicateData !== [] && !isset($options['value'])) {
			$value = $this->duplicateData[$name] ?? null;
			// Use strict checks to preserve zero values (0, 0.0, '0')
			if ($value !== '' && $value !== null) {
				$options['value'] = $value;
			}
		}

		// Deep merge settings to preserve schema settings when overriding specific values
		if (isset($defaults['settings']) && isset($options['settings']) && (is_array($defaults['settings']) && is_array($options['settings']))) {
			$options['settings'] = array_merge($defaults['settings'], $options['settings']);
		}

		return $this->withUniqueCheck($name, array_merge($defaults, $options));
	}

	/**
	 * Switch on the field's live "already in use" check (`uniqueCheck` in
	 * its settings, which the browser reads) for a unique property this
	 * viewer would be answered about ({@see UniqueValueChecker::answers()}).
	 * Nobody else gets the script, so it never asks in vain. A form that sets
	 * `uniqueCheck` itself keeps its own value: false switches the check off.
	 *
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	private function withUniqueCheck(string $name, array $options): array
	{
		if ($this->services->uniques?->answers($this->services->actors?->current(), $this->collection, $name) === true) {
			$options['settings'] = (array)($options['settings'] ?? []) + ['uniqueCheck' => true];
		}

		return $options;
	}

	/** @return array<string,mixed> */
	private function fieldDefaults(string $property): array
	{
		$defaults = $this->services->metaResolver->resolve($this->collection, $property, $this->id);

		// Only the site writes a server-only property; the server would revert
		// any edit, so the form shows the value without offering one.
		if (($defaults['serverOnly'] ?? false) === true) {
			$defaults['readonly'] = true;
		}
		unset($defaults['serverOnly']);

		// Handle schema reference for deck/card fields — move to settings after resolve
		// This is a form-specific concern, not part of general resolution.
		// Accept both the canonical `schemaref` and the legacy `deckref` alias.
		if (isset($defaults['schemaref'])) {
			$defaults['settings']['schemaref'] = $defaults['schemaref'];
			unset($defaults['schemaref']);
		}
		if (isset($defaults['deckref'])) {
			$defaults['settings']['schemaref'] ??= $defaults['deckref'];
			unset($defaults['deckref']);
		}
		if (isset($defaults['deckItemLabel'])) {
			$defaults['settings']['deckItemLabel'] = $defaults['deckItemLabel'];
			unset($defaults['deckItemLabel']);
		}

		return $defaults;
	}

	private function isRequired(string $property): bool
	{
		if (!$this->schemaData instanceof SchemaData) {
			return false;
		}

		return in_array($property, $this->schemaData->required);
	}

	private function initCollectionData(): void
	{
		$collectionData = $this->services->collectionFetcher->fetchCollection($this->collection);

		if (is_null($collectionData)) {
			$this->buildError = "Collection {$this->collection} not found for TotalForm";

			return;
		}

		$this->collectionData = $collectionData;
		$this->schema         = $this->collectionData->schema;
		$this->schemaData     = $this->services->schemaFetcher->fetchSchema($this->schema);
	}

	/**
	 * Filter out onCreate/onUpdate properties from duplicate data. The save
	 * re-stamps them anyway (ObjectSaver), so copying the original's
	 * timestamps into the form would only show dates the duplicate won't keep.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function filterAutoStampedProperties(array $data): array
	{
		if (!$this->schemaData instanceof SchemaData) {
			return $data;
		}

		foreach ($this->schemaData->properties as $propertyName => $propertySchema) {
			foreach ([DateData::CREATION_DATE, DateData::UPDATE_DATE] as $setting) {
				if (($propertySchema[$setting] ?? false) === true || ($propertySchema['settings'][$setting] ?? false) === true) {
					unset($data[$propertyName]);
				}
			}
		}

		return $data;
	}

	/**
	 * Filter out file-based properties from duplicate data.
	 * Excludes: file, image, depot, gallery (but keeps SVG).
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function filterFileProperties(array $data): array
	{
		$excludedTypes = ['file', 'image', 'depot', 'gallery'];

		if (!$this->schemaData instanceof SchemaData) {
			return $data;
		}

		foreach ($this->schemaData->properties as $propertyName => $propertySchema) {
			// Get the property type from $ref or type field
			$propertyType = null;

			if (isset($propertySchema['$ref'])) {
				// Extract type from $ref URL
				foreach (SchemaData::PROPERTY_TYPE_TO_REF as $type => $ref) {
					if ($propertySchema['$ref'] === $ref) {
						$propertyType = $type;
						break;
					}
				}
			} elseif (isset($propertySchema['type'])) {
				$propertyType = $propertySchema['type'];
			}

			// Remove property if it's a file-based type
			if ($propertyType !== null && in_array($propertyType, $excludedTypes, true)) {
				unset($data[$propertyName]);
			}
		}

		return $data;
	}
}
