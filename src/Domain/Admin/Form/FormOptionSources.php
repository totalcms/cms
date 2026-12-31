<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\Form;

use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Builder\Service\PageMiddlewareRegistry;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\OwnerPropertyKind;
use TotalCMS\Domain\Commerce\Contract\PaymentProvider;
use TotalCMS\Domain\Commerce\Store\Service\CollectionRoles;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\DataView\Service\DataViewLister;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Feed\Service\PodcastCategories;
use TotalCMS\Domain\Locale\CountryNames;
use TotalCMS\Domain\Locale\CurrencyNames;
use TotalCMS\Domain\Locale\LocaleRegistry;
use TotalCMS\Domain\Schema\Data\PropertyDefinition;
use TotalCMS\Domain\Template\Service\TemplateLister;

/**
 * The option lists a form hands its fields.
 *
 * A field's `propertyOptions` names a source — `collections`, `pages`,
 * `views`, `locales`, `podcastCategories`, a schema's property keys, the
 * distinct values of a property across a collection — and the field asks its
 * form, which asks here. Every list is a function of the shared services and
 * the arguments named on the call; nothing reads form state. The TotalForm
 * methods of the same names are thin pass-throughs that fill in the form's
 * own collection where a caller leaves it out.
 *
 * One method for each named source, so the count grows with the sources.
 *
 * @SuppressWarnings("PHPMD.TooManyMethods")
 */
final readonly class FormOptionSources
{
	public function __construct(private FormServices $services)
	{
	}

	/**
	 * The distinct, non-empty values of one property across a collection's index.
	 *
	 * @return array<int|string,mixed>
	 */
	public function propertyListForCollection(string $property, string $collection): array
	{
		$index = $this->services->collectionReader->fetchIndex($collection);

		// array_filter removes any empty values
		return array_filter($index->objects->pluck($property)->flatten()->unique()->toArray());
	}

	/**
	 * @return array<string>
	 */
	public function categoryListForCollections(): array
	{
		return $this->services->collectionLister->listCategories();
	}

	/**
	 * @return array<string>
	 */
	public function categoryListForSchemas(): array
	{
		return $this->services->schemaLister->listCategories();
	}

	/**
	 * @return array<string>
	 */
	public function collectionIdList(): array
	{
		$collections = $this->services->collectionLister->listAllCollections();

		return array_values(array_map(fn (CollectionData $c): string => $c->id, $collections));
	}

	/**
	 * @return array<int,array{value: string, label: string}>
	 */
	public function collectionIdListWithLabels(): array
	{
		$collections = $this->services->collectionLister->listAllCollections();

		return array_values(array_map(fn (CollectionData $c): array => [
			'value' => $c->id,
			'label' => $c->name !== '' ? $c->name : $c->id,
		], $collections));
	}

	/**
	 * @return array<int,array{value: string, label: string}>
	 */
	public function pageCollectionOptions(): array
	{
		return $this->collectionsUsingSchema(BuilderConfigService::DEFAULT_SCHEMA_ID);
	}

	/**
	 * @return list<array{value:string,label:string}>
	 */
	public function collectionsUsingSchema(string $schemaId): array
	{
		$options = [];

		foreach ($this->services->collectionLister->listAllCollections() as $collection) {
			if (!$this->schemaIsOrInherits($collection->schema, $schemaId)) {
				continue;
			}

			$options[] = [
				'value' => $collection->id,
				'label' => $collection->name !== '' ? $collection->name : $collection->id,
			];
		}

		return $options;
	}

	/** Whether a schema is `$target` or inherits it at any depth. False for a schema that cannot be read. */
	public function schemaIsOrInherits(string $schemaId, string $target): bool
	{
		return $this->services->schemaFetcher->isOrInherits($schemaId, $target);
	}

	/**
	 * @return list<array{value: string, label: string}>
	 */
	public function adminNavItemList(): array
	{
		return $this->services->navRegistry?->options() ?? [];
	}

	/**
	 * @return array<string>
	 */
	public function viewIdList(): array
	{
		if (!$this->services->dataViewLister instanceof DataViewLister) {
			return [];
		}

		$ids = [];
		foreach ($this->services->dataViewLister->listViews() as $view) {
			if (is_array($view) && isset($view['id']) && is_string($view['id'])) {
				$ids[] = $view['id'];
			}
		}

		return $ids;
	}

	/**
	 * @return array<int,array{value: string, label: string}>
	 */
	public function viewIdListWithLabels(): array
	{
		if (!$this->services->dataViewLister instanceof DataViewLister) {
			return [];
		}

		$views = [];
		foreach ($this->services->dataViewLister->listViews() as $view) {
			if (!is_array($view) || !isset($view['id']) || !is_string($view['id'])) {
				continue;
			}
			$name    = isset($view['name']) && is_string($view['name']) && $view['name'] !== '' ? $view['name'] : $view['id'];
			$views[] = ['value' => $view['id'], 'label' => $name];
		}

		return $views;
	}

	/**
	 * @return array<string,array<int,array{value: string, label: string}>>
	 */
	public function collectionAndViewOptions(): array
	{
		// Not strnatcasecmp: its case folding follows LC_CTYPE, so a collection
		// or view named in a non-Latin script sorted differently depending on
		// the server's locale. See FormField::compareLabels().
		$byLabel = (static fn (array $a, array $b): int => strnatcmp(
			mb_strtolower($a['label'], 'UTF-8'),
			mb_strtolower($b['label'], 'UTF-8'),
		));

		$groups      = [];
		$collections = $this->collectionIdListWithLabels();
		if ($collections !== []) {
			usort($collections, $byLabel);
			$groups['Collections'] = $collections;
		}
		$views = $this->viewIdListWithLabels();
		if ($views !== []) {
			usort($views, $byLabel);
			$groups['Data Views'] = $views;
		}

		return $groups;
	}

	/**
	 * @return array<string, list<array{value: string, label: string}>>
	 */
	public static function podcastCategoryOptions(): array
	{
		$groups = [];
		foreach (PodcastCategories::TAXONOMY as $parent => $children) {
			$options = [['value' => $parent, 'label' => $parent]];
			foreach ($children as $child) {
				$options[] = ['value' => $parent . ' > ' . $child, 'label' => $child];
			}
			$groups[$parent] = $options;
		}

		return $groups;
	}

	/**
	 * @return array<string>
	 */
	public function layoutListForBuilder(): array
	{
		if (!$this->services->templateLister instanceof TemplateLister) {
			return [];
		}

		return $this->services->templateLister->listBuilderTemplates('layouts', true);
	}

	/**
	 * The email templates of Site Builder, each by the value a Layout field
	 * stores for it: `email/<id>`. The site's email theme is in the same
	 * folder and is Sass, not a layout, so it is left out.
	 *
	 * @return array<int,array{value: string, label: string}>
	 */
	public function emailLayoutOptions(): array
	{
		if (!$this->services->templateLister instanceof TemplateLister) {
			return [];
		}

		// A template has an id and no name of its own, so the id is written as
		// one: "order-receipt" is Order Receipt, and a folder reads as the
		// Site Builder sidebar writes its groups, "Shop / Receipt".
		$name = static fn (string $id): string => implode(' / ', array_map(ucwords(...), explode('/', str_replace(['-', '_'], ' ', $id))));

		// The folder is the category's name (EmailLayout::CATEGORY), as 'pages'
		// is below, and 'theme' is the site's email theme (EmailTheme::SITE_THEME).
		$layouts = array_filter(
			$this->services->templateLister->listBuilderTemplates('email', true),
			static fn (string $id): bool => $id !== 'theme',
		);

		return array_map(
			static fn (string $id): array => ['value' => 'email/' . $id, 'label' => $name($id)],
			array_values($layouts),
		);
	}

	/**
	 * @return array<string>
	 */
	public function pageListForBuilder(): array
	{
		if (!$this->services->templateLister instanceof TemplateLister) {
			return [];
		}

		return $this->services->templateLister->listBuilderTemplates('pages', true);
	}

	/**
	 * @return array<string>
	 */
	public function pageMiddlewareList(): array
	{
		if (!$this->services->pageMiddlewareRegistry instanceof PageMiddlewareRegistry) {
			return [];
		}

		return $this->services->pageMiddlewareRegistry->availableNames();
	}

	/**
	 * Every payment provider an extension has registered, for the store's
	 * owner to switch on. One that has no keys yet is listed too: switching
	 * it on is how the owner says they mean to set it up.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function paymentProviderOptions(): array
	{
		return array_map(
			static fn (PaymentProvider $provider): array => ['value' => $provider->id(), 'label' => $provider->label()],
			$this->services->paymentProviders?->all() ?? [],
		);
	}

	/**
	 * The access groups Settings → Commerce lets a product grant. Read from
	 * the settings each time, so a change there shows on the next form.
	 *
	 * @return list<string>
	 */
	public function grantableGroupOptions(): array
	{
		return new CommerceSettings($this->services->config)->grantableGroups();
	}

	/**
	 * The collections one kind of commerce record can be kept in: products,
	 * orders, transactions, carts, subscriptions or discounts.
	 *
	 * The collection the store uses now is always on the list, so saving the
	 * form never changes it by accident. Before `tcms commerce:install` has
	 * run, or when `tcms.php` names a collection still to be made, that is an
	 * id with no collection behind it, and the label says so.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function commerceCollectionOptions(string $role): array
	{
		if (!CollectionRoles::isRole($role)) {
			return [];
		}

		$roles   = new CollectionRoles($this->services->schemaFetcher);
		$current = new CommerceSettings($this->services->config)->collection($role);
		$options = [];
		$missing = $current . ' (not created yet)';

		foreach ($this->services->collectionLister->listAllCollections() as $collection) {
			$label = $collection->name !== '' ? $collection->name : $collection->id;

			if ($roles->serves($role, $collection->schema)) {
				$options[] = ['value' => $collection->id, 'label' => $label];
				$missing   = $collection->id === $current ? null : $missing;
			} elseif ($collection->id === $current) {
				$missing = $label . ' (on another schema)';
			}
		}

		if ($missing !== null) {
			$options[] = ['value' => $current, 'label' => $missing];
		}

		return $options;
	}

	/**
	 * The property keys of a collection's (or a named schema's) schema.
	 *
	 * `$types` narrows the list to properties whose normalised JSON-Schema type
	 * is one of them; a property with no type counts as `string`. An empty
	 * `$types` returns every key. `$ownerOnly` keeps only properties that can
	 * hold an owner (OwnerPropertyKind): string properties and lists of
	 * strings, never a gallery or another list of objects. `$fields` keeps
	 * only properties of those field types (`image`, `gallery`, `video`), read
	 * from the property's `$ref` or its `field`.
	 *
	 * @param array<string> $types
	 * @param array<string> $fields
	 *
	 * @return array<string>
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function schemaPropertyKeys(string $collection = '', string $schema = '', array $types = [], bool $ownerOnly = false, array $fields = []): array
	{
		try {
			if ($collection !== '') {
				$properties = $this->services->schemaFetcher->fetchSchemaForCollection($collection)->properties;
			} elseif ($schema !== '') {
				$properties = $this->services->schemaFetcher->fetchSchema($schema)->properties;
			} else {
				return [];
			}
		} catch (\Throwable) {
			return [];
		}

		$keys = [];
		foreach ($properties as $key => $definition) {
			if ($ownerOnly) {
				if (is_array($definition) && OwnerPropertyKind::of($definition) !== null) {
					$keys[] = (string)$key;
				}

				continue;
			}

			$property = PropertyDefinition::fromArray(is_array($definition) ? $definition : []);
			if ($fields !== [] && !in_array($property->resolveType(), $fields, true) && !in_array($property->field, $fields, true)) {
				continue;
			}

			if ($types === [] || in_array($property->effectiveJsonType() ?? 'string', $types, true)) {
				$keys[] = (string)$key;
			}
		}

		return $keys;
	}

	/**
	 * @param array<string>        $properties Properties to fetch
	 * @param string               $collection Collection name (defaults to current collection)
	 * @param array<string,string> $filters    Optional include/exclude filters
	 *
	 * @return array<mixed>
	 */
	public function propertiesForCollection(array $properties, string $collection, array $filters = []): array
	{
		if ($filters !== []) {
			$objects = $this->services->indexFilter->fetchFilteredIndex($collection, $filters);
		} else {
			$objects = $this->services->collectionReader->fetchIndex($collection)->objects->toArray();
		}

		return array_map(static fn (mixed $item): array => collect(is_array($item) ? $item : [])->only($properties)->toArray(), $objects);
	}

	/**
	 * @param array<string>        $properties Properties to fetch
	 * @param string               $viewId     DataView ID
	 * @param array<string,string> $filters    Optional include/exclude filters
	 *
	 * @return array<mixed>
	 */
	public function propertiesForView(array $properties, string $viewId, array $filters = []): array
	{
		$data = $this->services->dataViewFilter->fetchFilteredViewData($viewId, $filters);

		return array_map(static fn (mixed $item): array => collect(is_array($item) ? $item : [])->only($properties)->toArray(), $data);
	}

	/**
	 * @return array<array<string,string>>
	 */
	public function accessGroupOptionsForField(): array
	{
		$groups = $this->services->accessGroupLister->listAll();

		return array_map(fn (AccessGroupData $group): array => [
			'value' => $group->id,
			'label' => $group->id,
		], $groups);
	}

	/**
	 * @return array<int,string>
	 */
	public function mediaTagsForCollection(string $field, string $type, string $collection): array
	{
		$index = $this->services->collectionReader->fetchIndex($collection);

		return TotalForm::extractMediaTags($index->objects->all(), $field, $type);
	}

	/**
	 * @return array<int,array<string,string>>
	 */
	public function getLocales(): array
	{
		return $this->services->config->i18n['available'];
	}

	public function getDefaultLocale(): string
	{
		return $this->services->config->i18n['default'];
	}

	/** How localized fields offer their languages: 'auto', 'tabs' or 'select'. */
	public function getLocalePicker(): string
	{
		return $this->services->config->i18n['picker'] ?? 'auto';
	}

	/** The currency the store sells in, as Settings → Commerce has it. */
	public function storeCurrency(): string
	{
		return new CommerceSettings($this->services->config)->currency();
	}

	/**
	 * @return array<int,array{value: string, label: string}>
	 */
	public function localeList(): array
	{
		return LocaleRegistry::options();
	}

	/**
	 * Every country, ISO 3166-1 alpha-2 code as the value and its name in the
	 * site's locale as the label — feeds `propertyOptions: "countries"`.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function countryList(): array
	{
		return CountryNames::options($this->services->config->locale !== '' ? $this->services->config->locale : null);
	}

	/**
	 * Every currency in use today, its ISO 4217 code as the value and its
	 * name in the site's locale, with the code, as the label — feeds
	 * `propertyOptions: "currencies"`.
	 *
	 * @return list<array{value: string, label: string}>
	 */
	public function currencyList(): array
	{
		return CurrencyNames::options($this->services->config->locale !== '' ? $this->services->config->locale : null);
	}

	/**
	 * @return array<int,array{value: string, label: string}>
	 */
	public function eventsList(): array
	{
		return CoreEvent::options();
	}
}
