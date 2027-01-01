<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form;

use TotalCMS\Domain\Admin\Form\Builder\ExportDeckForm;
use TotalCMS\Domain\Admin\Form\Builder\FactoryForm;
use TotalCMS\Domain\Admin\Form\Builder\ForgotPasswordForm;
use TotalCMS\Domain\Admin\Form\Builder\ImportCollectionForm;
use TotalCMS\Domain\Admin\Form\Builder\ImportDeckForm;
use TotalCMS\Domain\Admin\Form\Builder\ImportJumpStartForm;
use TotalCMS\Domain\Admin\Form\Builder\ImportSchemaForm;
use TotalCMS\Domain\Admin\Form\Builder\JobQueueForm;
use TotalCMS\Domain\Admin\Form\Builder\JobQueueStats;
use TotalCMS\Domain\Admin\Form\Builder\LoginForm;
use TotalCMS\Domain\Admin\Form\Builder\ReportForm;
use TotalCMS\Domain\Admin\Form\Builder\ResetPasswordForm;
use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Cache\Service\DevModeManager;
use TotalCMS\Domain\JobQueue\Service\JobManager;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Translation\TranslationService;

/**
 * The forms the admin's own pages render: login, reports, the factory,
 * imports and exports, the job queue, dev mode.
 *
 * Each is one page's form rather than a content form; they live here so
 * TotalFormFactory holds the form runtime and nothing else. Reached through
 * the factory (`cms.form.importDeck()` …), which delegates.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") It builds one class per form, so every form adds one.
 */
final readonly class AdminForms
{
	private string $api;

	public function __construct(
		private TotalFormFactory $forms,
		private FormServices $services,
		private PhpSession $session,
		private JobManager $jobManager,
		private TranslationService $translationService,
		private DevModeManager $devModeManager,
	) {
		$this->api = $this->services->config->api . '/api';
	}

	/**
	 * Create a report export form.
	 *
	 * @param array<string,mixed> $options Options: include, exclude, includeOptions, excludeOptions, includeSelect, excludeSelect
	 */
	public function report(string $collection = '', array $options = []): string
	{
		$includeOptions = $options['includeOptions'] ?? [];
		$excludeOptions = $options['excludeOptions'] ?? [];

		$form = new ReportForm(
			api              : $this->api,
			collectionLister : $this->services->collectionLister,
			translator       : $this->translationService->trans(...),
			collection       : $collection,
			include          : (string)($options['include'] ?? ''),
			exclude          : (string)($options['exclude'] ?? ''),
			includeOptions   : is_array($includeOptions) ? $includeOptions : [],
			excludeOptions   : is_array($excludeOptions) ? $excludeOptions : [],
			includeSelect    : (bool)($options['includeSelect'] ?? false),
			excludeSelect    : (bool)($options['excludeSelect'] ?? false),
		);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function factory(string $collection, array $options = []): string
	{
		$options['api']         = $this->api;
		$options['collection']  = $collection;
		$options['csrfManager'] = $this->services->csrfManager;

		$form = new FactoryForm(...$options);

		return $form->build();
	}

	/**
	 * Create a login form.
	 *
	 * @param array<string,mixed> $options Options: collection, redirect, showForgotPassword, showRememberMe, fieldIcons, submitLabel, class, flashMessages, emailLabel, passwordLabel, rememberLabel, forgotPasswordLabel
	 */
	public function loginForm(array $options = []): string
	{
		$options['api']          = $this->services->config->api;
		$options['session']      = $this->session;
		$options['csrfManager']  = $this->services->csrfManager;
		// LoginForm resolves all labels/help from the admin translation domain
		// (with empty label overrides falling through to localized defaults).
		$options['translator'] = $this->translationService->trans(...);
		$options['loginWith'] ??= $this->services->config->auth['loginWith'] ?? 'both';
		$options['showPasskeys'] ??= $this->services->editionFeatures->can(EditionFeature::PASSKEYS)
			&& ($this->services->config->auth['usePasskeys'] ?? true);
		// The login page passes `?redirect=` straight from the query, and
		// `?redirect[]=x` arrives as an array. Anything but a string is no
		// redirect at all.
		if (array_key_exists('redirect', $options) && !is_string($options['redirect'])) {
			$options['redirect'] = null;
		}
		// Only the forgot password link: where a sign-in ends stays the template's to say.
		if (($options['redirect'] ?? '') === '') {
			$options['forgotRedirect'] ??= $this->siteReturn($options['collection'] ?? '');
		}

		$form = new LoginForm(...$options);

		return $form->build();
	}

	/**
	 * Create a form that emails a password reset link.
	 *
	 * @param array<string,mixed> $options see ForgotPasswordForm
	 */
	public function forgotPasswordForm(array $options = []): string
	{
		$options = $this->withSiteReturn($options);

		return (new ForgotPasswordForm($this->services->config->api, $this->session, $this->translationService->trans(...), $this->services->csrfManager, $options))->build();
	}

	/**
	 * Create the form a password reset link opens.
	 *
	 * @param array<string,mixed> $options see ResetPasswordForm
	 */
	public function resetPasswordForm(array $options = []): string
	{
		$options = $this->withSiteReturn($options);

		return (new ResetPasswordForm($this->services->config->api, $this->session, $this->translationService->trans(...), $this->services->csrfManager, $options))->build();
	}

	/**
	 * The options with a return address, when the template gave none and the
	 * form is on a site page of the default auth collection.
	 *
	 * @param array<string,mixed> $options
	 *
	 * @return array<string,mixed>
	 */
	private function withSiteReturn(array $options): array
	{
		if (!is_string($options['redirect'] ?? null) || $options['redirect'] === '') {
			$options['redirect'] = $this->siteReturn($options['collection'] ?? '');
		}

		return $options;
	}

	/**
	 * See AuthPages::siteReturn(). The page is the one being rendered, which
	 * a form tag in a site's own template has no request object for.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals") The same source LoginForm reads its own page from.
	 */
	private function siteReturn(mixed $collection): string
	{
		$page = $_SERVER['REQUEST_URI'] ?? '';
		if (!is_string($page) || $page === '') {
			return '';
		}

		return (new AuthPages($this->services->config, $this->services->collectionFetcher))
			->siteReturn(is_string($collection) ? $collection : '', $page);
	}

	/** @param array<string,mixed> $options */
	public function importCollection(string $collection, array $options = []): string
	{
		$options['api']         = $this->api;
		$options['collection']  = $collection;
		$options['csrfManager'] = $this->services->csrfManager;

		$form = new ImportCollectionForm(...$options);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function importDeck(string $collection, array $options = []): string
	{
		[$objects, $deckProperties] = $this->getDeckFormData($collection);

		$options['api']            = $this->api;
		$options['collection']     = $collection;
		$options['objects']        = $objects;
		$options['deckProperties'] = $deckProperties;
		$options['csrfManager']    = $this->services->csrfManager;

		$form = new ImportDeckForm(...$options);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function exportDeck(string $collection, array $options = []): string
	{
		[$objects, $deckProperties] = $this->getDeckFormData($collection);

		// Nothing to export — return empty so the caller (export.twig) can
		// suppress the section entirely instead of rendering a useless form.
		if ($deckProperties === []) {
			return '';
		}

		$options['api']            = $this->api;
		$options['collection']     = $collection;
		$options['objects']        = $objects;
		$options['deckProperties'] = $deckProperties;

		$form = new ExportDeckForm(...$options);

		return $form->build();
	}

	/**
	 * Build the object list and deck property list for a collection.
	 *
	 * Returns `[[], []]` when the schema has no deck properties — the deck
	 * export UI uses that as a signal to suppress the section entirely, and
	 * we skip the per-object index walk that would otherwise run pointlessly.
	 *
	 * @return array{0: array<array{value:string,label:string}>, 1: array<array{value:string,label:string}>}
	 */
	private function getDeckFormData(string $collection): array
	{
		$deckProperties = [];
		try {
			$schema = $this->services->schemaFetcher->fetchSchemaForCollection($collection);
			foreach ($schema->properties as $propName => $propConfig) {
				// Match only true deck properties — cards also carry a
				// `schemaref`, so checking `extractSchemaRef !== null` (the
				// old behaviour) leaked card properties into this dropdown.
				if (is_array($propConfig) && ($propConfig['$ref'] ?? null) === SchemaData::PROPERTY_TYPE_TO_REF['deck']) {
					$deckProperties[] = ['value' => $propName, 'label' => $propName];
				}
			}
		} catch (\Exception) {
			// Schema lookup failed, leave empty
		}

		if ($deckProperties === []) {
			return [[], []];
		}

		$index   = $this->services->collectionReader->fetchIndex($collection);
		$objects = [];
		foreach ($index->objects->all() as $object) {
			$id        = (string)($object['id'] ?? '');
			$title     = $this->indexLabelToString($object['title'] ?? $object['name'] ?? $id, $id);
			$objects[] = ['value' => $id, 'label' => $title];
		}

		return [$objects, $deckProperties];
	}

	/**
	 * Coerce an index-stored label value to a display string. Localized
	 * fields store a locale-keyed dict — pick the default-locale value (or
	 * the first non-empty locale, falling back to the object's ID) so
	 * dropdowns and listings show something sensible without `(string)` on
	 * an array triggering a warning.
	 */
	private function indexLabelToString(mixed $value, string $fallback): string
	{
		if (is_scalar($value)) {
			return (string)$value;
		}

		if (is_array($value) && $value !== []) {
			// Prefer the first non-empty entry — for localized values this
			// gives the most reasonable display. The dict isn't ordered by
			// locale preference at the storage layer; the data shape is
			// transparent here, the caller just wants *some* string.
			foreach ($value as $entry) {
				if (is_scalar($entry) && (string)$entry !== '') {
					return (string)$entry;
				}
			}
		}

		return $fallback;
	}

	/** @param array<string,mixed> $options */
	public function importSchema(array $options = []): string
	{
		$options['api']         = $this->api;
		$options['csrfManager'] = $this->services->csrfManager;

		$form = new ImportSchemaForm(...$options);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function importJumpStart(array $options = []): string
	{
		$options['api']         = $this->api;
		$options['csrfManager'] = $this->services->csrfManager;

		$form = new ImportJumpStartForm(...$options);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function jobqueueStats(array $options = []): string
	{
		$options['api']        = $this->api;
		$options['jobManager'] = $this->jobManager;

		$stats = new JobQueueStats(...$options);

		return $stats->allStats();
	}

	/** @param array<string,mixed> $options */
	public function jobqueueByStatus(array $options = []): string
	{
		$options['api']        = $this->api;
		$options['jobManager'] = $this->jobManager;

		$header = $options['header'] ?? null;
		unset($options['header']);

		$stats = new JobQueueStats(...$options);

		// No header option means the table's own default heading; passing the
		// null through was a TypeError.
		return is_string($header) ? $stats->tableByStatus($header) : $stats->tableByStatus();
	}

	/** @param array<string,mixed> $options */
	public function jobqueueByType(array $options = []): string
	{
		$options['api']        = $this->api;
		$options['jobManager'] = $this->jobManager;

		$header = $options['header'] ?? null;
		unset($options['header']);

		$stats = new JobQueueStats(...$options);

		// No header option means the table's own default heading; passing the
		// null through was a TypeError.
		return is_string($header) ? $stats->tableByType($header) : $stats->tableByType();
	}

	/** @param array<string,mixed> $options */
	public function clearqueue(array $options = []): string
	{
		$options['api']         = $this->api;
		$options['csrfManager'] = $this->services->csrfManager;

		$form = new JobQueueForm(...$options);

		return $form->build();
	}

	/** @param array<string,mixed> $options */
	public function devmode(array $options = []): string
	{
		$devModeStatus = $this->devModeManager->getDevModeStatus();

		$options = array_merge([
			'field' => 'toggle',
			'label' => 'Development Mode',
			'help'  => $devModeStatus['enabled']
				? sprintf('<strong>Development mode is active.</strong> Remaining time: <span id="devmode-countdown">%s</span>', $devModeStatus['remaining_formatted'])
				: 'Development mode is disabled. Caching is active.',
		], $options);

		// Add JavaScript variable for remaining seconds
		$jsVariable = sprintf(
			'<script>globalThis.DEVMODE_REMAINING_SECONDS = %d;</script>',
			$devModeStatus['remaining_seconds']
		);

		// Generate the field using the existing field system
		$fieldHtml = $this->forms->field('toggle', 'devmode', $options);

		// Add the API endpoint attribute and checked state
		$fieldHtml = str_replace(
			'type="checkbox"',
			sprintf(
				'type="checkbox" %s data-api="%s"',
				$devModeStatus['enabled'] ? 'checked' : '',
				$this->api
			),
			$fieldHtml
		);

		return $jsVariable . $fieldHtml;
	}
}
