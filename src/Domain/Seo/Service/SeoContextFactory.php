<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Seo\Service;

use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Seo\Data\SeoContext;
use TotalCMS\Domain\Seo\Data\SeoFields;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;

/**
 * Resolves the subject of a render — a Site Builder page, a collection object,
 * or nothing at all — into a SeoContext.
 *
 * It is the one place that reads collection meta and resolves object URLs and
 * image paths into a context; MetaBuilder and the JSON-LD builders consume the
 * result and stay pure.
 */
readonly class SeoContextFactory
{
	/**
	 * No collection mapping: every value falls through to the site defaults.
	 * `title`, `socialTitle`, `description` and `socialDescription` are all
	 * templates (`${property}`), empty meaning the value falls through;
	 * `image` is a property name.
	 */
	private const array EMPTY_BLOCK = ['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '', 'socialDescription' => '', 'image' => ''];

	/** The default mapping for `blog`-schema collections: a blog post is a BlogPosting. */
	private const array BLOG_BLOCK = ['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'image'];

	/**
	 * Site Builder pages carry a `title`; their description and social image
	 * live on the `seo` card only, so there is nothing else to map.
	 */
	private const array PAGE_BLOCK = self::EMPTY_BLOCK;

	/**
	 * Per-schema default mappings, keyed by schema id. Each reserved schema that
	 * carries an obvious title / description / image trio gets one so a site that
	 * never opens the collection's `seo` card still emits useful tags. Every
	 * property named here exists in the matching `resources/schemas/*.json`.
	 * A schema absent from the map falls back to EMPTY_BLOCK.
	 *
	 * @var array<string,array{type:string,title:string,socialTitle:string,description:string,socialDescription:string,image:string}>
	 */
	private const array SCHEMA_BLOCKS = [
		'blog'            => self::BLOG_BLOCK,
		'blog-legacy'     => self::BLOG_BLOCK,
		'blogdown'        => self::BLOG_BLOCK,
		'feed'            => ['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${content}', 'socialDescription' => '', 'image' => 'image'],
	];

	public function __construct(
		private SeoSettingsLoader $seoSettings,
		private CollectionFetcher $collectionFetcher,
		private ObjectUrlBuilder $urlBuilder,
		private MediaTwigAdapter $media,
		private BuilderConfigService $builderConfig,
	) {
	}

	/**
	 * @param mixed $subject A page record, a collection object, or null
	 * @param array<string,mixed> $options `collection` names the object's collection when the object doesn't
	 */
	public function make(mixed $subject, array $options = []): SeoContext
	{
		$settings = $this->seoSettings->load();
		$siteName = $settings->siteName;

		if (!is_array($subject)) {
			return new SeoContext('none', [], '', null, self::EMPTY_BLOCK, SeoFields::fromArray([]), $settings, $siteName, '', [], []);
		}

		/** @var array<string,mixed> $subject */
		$fields = SeoFields::fromArray(is_array($subject['seo'] ?? null) ? $subject['seo'] : []);

		if ($this->isPage($subject)) {
			return $this->pageContext($subject, $fields, $settings, $siteName);
		}

		if ($this->isAdHoc($subject, $options)) {
			return $this->adHocContext($subject, $fields, $settings, $siteName);
		}

		return $this->objectContext($subject, $fields, $settings, $siteName, $options);
	}

	/**
	 * A subject that is neither a page record nor a collection object: no
	 * `id`, and no collection named by the call or the array. A template that
	 * the page router did not render — a Stacks page, a hand-written PHP front
	 * end — can hand over a literal array and get a page-shaped head:
	 *
	 *   {{ cms.seo.head({title: 'Pricing', description: '…', image: '/img/pricing.jpg'}) }}
	 *   {{ cms.seo.head({seo: {title: '…', description: '…', noindex: true}}) }}
	 *
	 * Top-level `title` / `description` / `socialDescription` are the page's own
	 * values; an `seo` card overrides them exactly as on a page record. `url` names the
	 * canonical (absolute or site-relative); without it the current request
	 * path is the canonical. `image` (or `seo.image`) may be a URL string —
	 * there is no record for ImageWorks to resolve it against.
	 *
	 * @param array<string,mixed> $subject
	 * @param array<string,mixed> $options
	 */
	private function isAdHoc(array $subject, array $options): bool
	{
		return !array_key_exists('id', $subject)
			&& trim((string)($options['collection'] ?? $subject['_collection'] ?? '')) === '';
	}

	/**
	 * @param array<string,mixed> $subject
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	private function adHocContext(array $subject, SeoFields $fields, SeoSettings $settings, string $siteName): SeoContext
	{
		$url = trim((string)($subject['url'] ?? ''));
		if ($url === '') {
			$requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
			$url         = is_string($requestPath) ? $requestPath : '';
		}

		// A string image is used as given; the block points `image` at itself
		// so the meta builder picks it up by the same route a mapped property
		// takes. The SEO card's own image wins when it is a string too.
		$image = $subject['seo']['image'] ?? null;
		if (!is_string($image) || $image === '') {
			$image = $subject['image'] ?? null;
		}
		$imageUrls = is_string($image) && $image !== '' ? ['image' => $settings->absolute($image)] : [];
		$imageAlt  = trim((string)($subject['seo']['imageAlt'] ?? $subject['imageAlt'] ?? ''));
		$imageAlts = $imageUrls !== [] && $imageAlt !== '' ? ['image' => $imageAlt] : [];

		return new SeoContext(
			'page',
			$subject,
			'',
			null,
			['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '${description}', 'socialDescription' => '${socialDescription}', 'image' => $imageUrls !== [] ? 'image' : ''],
			$fields,
			$settings,
			$siteName,
			$url === '' ? '' : $settings->absolute($url),
			$imageUrls,
			$imageAlts,
		);
	}

	/**
	 * A Site Builder page record — `RouteMatch::$pageData` — is the only array
	 * that carries both a route and a template.
	 *
	 * @param array<string,mixed> $subject
	 */
	private function isPage(array $subject): bool
	{
		return array_key_exists('route', $subject) && array_key_exists('template', $subject);
	}

	/** @param array<string,mixed> $page */
	private function pageContext(array $page, SeoFields $fields, SeoSettings $settings, string $siteName): SeoContext
	{
		$route = (string)($page['route'] ?? '');

		// A templated route (`/blog/{id}`) is a pattern, not an address — the
		// page itself has no single canonical URL.
		$url = ($route !== '' && !str_contains($route, '{')) ? $settings->absolute($route) : '';

		return new SeoContext(
			'page',
			$page,
			'',
			null,
			self::PAGE_BLOCK,
			$fields,
			$settings,
			$siteName,
			$url,
			$this->imageUrls($page, $this->builderConfig->getPagesCollectionId(), self::PAGE_BLOCK, $fields, $settings),
			$this->imageAlts($page, self::PAGE_BLOCK, $fields),
		);
	}

	/**
	 * @param array<string,mixed> $object
	 * @param array<string,mixed> $options
	 */
	private function objectContext(array $object, SeoFields $fields, SeoSettings $settings, string $siteName, array $options): SeoContext
	{
		$collectionId = trim((string)($options['collection'] ?? $object['_collection'] ?? ''));
		$meta         = $collectionId === '' ? null : $this->collectionFetcher->fetchCollection($collectionId);
		$block        = $this->resolveBlock($meta);

		return new SeoContext(
			'object',
			$object,
			$collectionId,
			$meta,
			$block,
			$fields,
			$settings,
			$siteName,
			$this->objectUrl($meta, $object, $settings),
			$this->imageUrls($object, $collectionId, $block, $fields, $settings),
			$this->imageAlts($object, $block, $fields),
		);
	}

	/**
	 * The collection's `seo` card merged OVER the schema default, key by key:
	 * a mapped value wins, an unmapped one falls through to the default. A blog
	 * collection that maps only `image` therefore keeps `article` / `title` /
	 * `summary` for the keys it left alone.
	 *
	 * @return array{type:string,title:string,socialTitle:string,description:string,socialDescription:string,image:string}
	 */
	private function resolveBlock(?CollectionData $meta): array
	{
		if (!$meta instanceof CollectionData) {
			return self::EMPTY_BLOCK;
		}

		$default = self::SCHEMA_BLOCKS[$meta->schema] ?? self::EMPTY_BLOCK;

		return [
			'type'              => $this->blockValue($meta, 'type', $default['type']),
			'title'             => $this->blockValue($meta, 'title', $default['title']),
			'socialTitle'       => $this->blockValue($meta, 'socialTitle', $default['socialTitle']),
			'description'       => $this->blockValue($meta, 'description', $default['description']),
			'socialDescription' => $this->blockValue($meta, 'socialDescription', $default['socialDescription']),
			'image'             => $this->blockValue($meta, 'image', $default['image']),
		];
	}

	/** One `seo` card value off the collection, falling back to the schema default. */
	private function blockValue(CollectionData $meta, string $key, string $default): string
	{
		$value = trim((string)($meta->seo[$key] ?? ''));

		return $value !== '' ? $value : $default;
	}

	/** @param array<string,mixed> $object */
	private function objectUrl(?CollectionData $meta, array $object, SeoSettings $settings): string
	{
		if (!$meta instanceof CollectionData) {
			return '';
		}

		$url = $this->urlBuilder->buildUrl($meta, $object);

		// An unresolved placeholder leaves an empty path segment behind; a
		// half-built canonical is worse than none at all.
		if ($url === '' || $this->urlBuilder->hasEmptySegments($url)) {
			return '';
		}

		return $settings->absolute($url);
	}

	/**
	 * Pre-resolve the absolute ImageWorks URLs the meta/JSON-LD builders may
	 * need: the collection's mapped image property, and the `seo` card's own
	 * image. Doing it here keeps the Twig media adapter out of the builders.
	 *
	 * @param array<string,mixed> $object
	 * @param array{type:string,title:string,socialTitle:string,description:string,socialDescription:string,image:string} $block
	 *
	 * @return array<string,string>
	 */
	private function imageUrls(array $object, string $collectionId, array $block, SeoFields $fields, SeoSettings $settings): array
	{
		$urls = [];

		if ($block['image'] !== '') {
			$urls[$block['image']] = $this->imageUrl($object, $collectionId, $block['image'], $settings);
		}

		if ($fields->hasImage()) {
			$urls['seo.image'] = $this->imageUrl($object, $collectionId, 'seo.image', $settings);
		}

		return $urls;
	}

	/**
	 * The alt text of those same two images, under the same keys, so a builder
	 * can describe whichever image it ends up choosing. Only an image that
	 * actually exists contributes a key — an alt left behind on a cleared image
	 * property must not describe the image that wins instead.
	 *
	 * @param array<string,mixed> $object
	 * @param array{type:string,title:string,socialTitle:string,description:string,socialDescription:string,image:string} $block
	 *
	 * @return array<string,string>
	 */
	private function imageAlts(array $object, array $block, SeoFields $fields): array
	{
		$alts = [];

		if ($block['image'] !== '') {
			// A mapped gallery is described by the image that actually wins,
			// which is its first — not by the list, which has no alt of its own.
			$image = self::galleryFirstImage($object, $block['image']) ?? $object[$block['image']] ?? null;
			if (is_array($image) && trim((string)($image['name'] ?? '')) !== '') {
				$alts[$block['image']] = trim((string)($image['alt'] ?? ''));
			}
		}

		if ($fields->hasImage()) {
			$alts['seo.image'] = trim((string)($fields->image['alt'] ?? ''));
		}

		return $alts;
	}

	/** @param array<string,mixed> $object */
	private function imageUrl(array $object, string $collectionId, string $property, SeoSettings $settings): string
	{
		if ($collectionId === '') {
			return '';
		}

		$options = ['collection' => $collectionId, 'property' => $property];

		// A gallery is a list of images rather than an image, so imagePath()
		// finds no `size` on it and returns nothing — and the mapping offers
		// every property the schema has, so pointing it at a gallery is a
		// choice someone can already make and get silence from. Take the first
		// image: `first` is a real ImageWorks route with a deterministic cache
		// token. `featured` and `random` are routes too, but both land on
		// array_rand(), and a share image that changes between two scrapes is
		// one no scraper can cache.
		if (self::galleryFirstImage($object, $property) !== null) {
			return $settings->absolute($this->media->galleryPath($object, 'first', SeoSettings::OG_IMAGE, $options));
		}

		// imagePath() returns a root-relative path (the host is stripped when
		// building the ImageWorks API URL) — social crawlers need it absolute.
		return $settings->absolute($this->media->imagePath($object, SeoSettings::OG_IMAGE, $options));
	}

	/**
	 * The first image of a gallery property, or null when the property is not
	 * a gallery carrying at least one image.
	 *
	 * The test is the shape of the stored value, not the schema's field type:
	 * the factory would otherwise fetch a schema on every render, and the same
	 * check covers a page record and the ad-hoc array, which have no schema
	 * behind them at all. A non-empty `name` and a `size` above zero are what
	 * make an entry an image — the pair SeoFields::hasImage() reads — so a deck
	 * that happens to be a list of arrays is not taken for a gallery.
	 *
	 * Top-level only: galleryPath() reads its `property` option as a plain key
	 * and has no dot-path walk of its own, so a gallery nested in a card is
	 * left to fall through to the rest of the chain.
	 *
	 * @param array<string,mixed> $object
	 *
	 * @return array<string,mixed>|null
	 */
	public static function galleryFirstImage(array $object, string $property): ?array
	{
		$value = $object[$property] ?? null;
		if (!is_array($value) || $value === [] || !array_is_list($value)) {
			return null;
		}

		$first = $value[0];
		if (!is_array($first) || trim((string)($first['name'] ?? '')) === '' || (int)($first['size'] ?? 0) <= 0) {
			return null;
		}

		return $first;
	}
}
