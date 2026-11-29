<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Seo;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Seo\Service\SeoContextFactory;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;

#[AllowMockObjectsWithoutExpectations]
final class SeoContextFactoryTest extends TestCase
{
	private SeoContextFactory $factory;
	private Stub $seoSettings;
	private Stub $collectionFetcher;
	private Stub $urlBuilder;
	private MockObject $media;

	protected function setUp(): void
	{
		$this->seoSettings       = $this->createStub(SeoSettingsLoader::class);
		$this->collectionFetcher = $this->createStub(CollectionFetcher::class);
		$this->urlBuilder        = $this->createStub(ObjectUrlBuilder::class);
		$this->media             = $this->createMock(MediaTwigAdapter::class);
		$builderConfig           = $this->createStub(BuilderConfigService::class);

		// The loader owns the site-name fallback chain, so what it hands back is
		// already resolved — the factory just reads `siteName`.
		$this->seoSettings->method('load')->willReturn(
			SeoSettings::fromArray(['siteName' => 'Bistro', 'baseUrl' => 'https://example.com'], 'example.com'),
		);
		$builderConfig->method('getPagesCollectionId')->willReturn('builder-pages');
		$this->urlBuilder->method('hasEmptySegments')->willReturnCallback(
			static fn (string $url): bool => str_contains($url, '//'),
		);
		$this->media->method('imagePath')->willReturn('');

		$this->factory = new SeoContextFactory(
			$this->seoSettings,
			$this->collectionFetcher,
			$this->urlBuilder,
			$this->media,
			$builderConfig,
		);
	}

	/** @param array<string,mixed> $seo */
	private function blogCollection(array $seo = []): CollectionData
	{
		return $this->collection('blog', 'blog', $seo);
	}

	/** @param array<string,mixed> $seo */
	private function collection(string $id, string $schema, array $seo = []): CollectionData
	{
		$collection         = new CollectionData();
		$collection->id     = $id;
		$collection->schema = $schema;
		$collection->url    = '/' . $id;
		$collection->seo    = $seo;

		return $collection;
	}

	public function testNullSubjectIsTheNoneKind(): void
	{
		$ctx = $this->factory->make(null);

		$this->assertSame('none', $ctx->kind);
		$this->assertSame('', $ctx->url);
		$this->assertSame('', $ctx->collectionId);
		$this->assertSame([], $ctx->object);
		$this->assertSame('Bistro', $ctx->siteName);
	}

	public function testBuilderPageResolvesToThePageKind(): void
	{
		$ctx = $this->factory->make([
			'id'       => 'about',
			'route'    => '/about',
			'template' => 'pages/about.twig',
			'seo'      => ['noindex' => true],
		]);

		$this->assertSame('page', $ctx->kind);
		$this->assertSame('https://example.com/about', $ctx->url);
		$this->assertTrue($ctx->fields->noindex);
		$this->assertSame(['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '', 'socialDescription' => '', 'image' => ''], $ctx->seoBlock);
	}

	public function testPageDescriptionAndImageComeOnlyFromTheCard(): void
	{
		// Legacy top-level values (pre-3.5.1 records, or a hand-built array) are
		// not mapped any more — the SEO card is the only page-level source.
		$ctx = $this->factory->make([
			'id'          => 'about',
			'route'       => '/about',
			'template'    => 'pages/about.twig',
			'description' => 'Legacy description',
			'image'       => ['name' => 'hero.jpg', 'size' => 10, 'alt' => 'Legacy alt'],
		]);

		$this->assertSame('', $ctx->seoBlock['description']);
		$this->assertSame('', $ctx->seoBlock['image']);
		$this->assertSame([], $ctx->imageUrls);
		$this->assertSame([], $ctx->imageAlts);
	}

	public function testTemplatedPageRouteHasNoCanonicalUrl(): void
	{
		$ctx = $this->factory->make([
			'id'       => 'blog-post',
			'route'    => '/blog/{id}',
			'template' => 'pages/blog-post.twig',
		]);

		$this->assertSame('page', $ctx->kind);
		$this->assertSame('', $ctx->url);
	}

	public function testBlogObjectGetsTheArticleDefaultBlock(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection());
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		$ctx = $this->factory->make(['id' => 'hello', 'title' => 'Hello'], ['collection' => 'blog']);

		$this->assertSame('object', $ctx->kind);
		$this->assertSame('blog', $ctx->collectionId);
		$this->assertSame(['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'image'], $ctx->seoBlock);
		$this->assertSame('https://example.com/blog/hello', $ctx->url);
	}

	public function testResolvesTheAltOfTheMappedAndCardImages(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection());
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		$ctx = $this->factory->make([
			'id'    => 'hello',
			'image' => ['name' => 'hero.jpg', 'size' => 10, 'alt' => 'Hero alt'],
			'seo'   => ['image' => ['name' => 'card.jpg', 'size' => 10, 'alt' => 'Card alt']],
		], ['collection' => 'blog']);

		$this->assertSame(['image' => 'Hero alt', 'seo.image' => 'Card alt'], $ctx->imageAlts);
	}

	public function testAnImagePropertyWithoutAnImageContributesNoAlt(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection());
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		// The property is mapped but holds no image, and the card has none —
		// neither key exists rather than mapping to an empty alt.
		$ctx = $this->factory->make(['id' => 'hello', 'image' => ['name' => '', 'size' => 0, 'alt' => 'Orphan']], ['collection' => 'blog']);

		$this->assertSame([], $ctx->imageAlts);
	}

	public function testLegacyBlogObjectGetsTheArticleDefaultBlock(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('archive', 'blog-legacy'));
		$this->urlBuilder->method('buildUrl')->willReturn('/archive/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'archive']);

		$this->assertSame(['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'image'], $ctx->seoBlock);
	}

	public function testFeedObjectDescribesItselfFromContent(): void
	{
		// The `feed` schema has no `summary` — `content` is the only prose it carries.
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('news', 'feed'));
		$this->urlBuilder->method('buildUrl')->willReturn('/news/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'news']);

		$this->assertSame(['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${content}', 'socialDescription' => '', 'image' => 'image'], $ctx->seoBlock);
	}

	public function testExplicitCollectionSeoBlockOverridesTheDefault(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn(
			$this->blogCollection(['type' => 'website', 'title' => '${name}', 'description' => 'excerpt', 'socialDescription' => 'tagline', 'image' => 'cover']),
		);
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'blog']);

		$this->assertSame(['type' => 'website', 'title' => '${name}', 'socialTitle' => '', 'description' => 'excerpt', 'socialDescription' => 'tagline', 'image' => 'cover'], $ctx->seoBlock);
	}

	public function testPartialBlogBlockMergesOverTheArticleDefault(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection(['image' => 'cover']));
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'blog']);

		// Only `image` was mapped — the others keep the article default.
		$this->assertSame(['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'cover'], $ctx->seoBlock);
	}

	public function testMappedTitlePropertyMergesOverTheArticleDefault(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection(['title' => '${name}']));
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'blog']);

		// Only `title` was mapped — the others keep the article default.
		$this->assertSame(['type' => 'blogposting', 'title' => '${name}', 'socialTitle' => '', 'description' => '${summary}', 'socialDescription' => '', 'image' => 'image'], $ctx->seoBlock);
	}

	public function testPartialBlockOnANonBlogCollectionLeavesTheOtherKeysEmpty(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn(
			$this->collection('recipes', 'recipe', ['description' => 'intro']),
		);
		$this->urlBuilder->method('buildUrl')->willReturn('/recipes/pie');

		$ctx = $this->factory->make(['id' => 'pie'], ['collection' => 'recipes']);

		$this->assertSame(['type' => '', 'title' => '', 'socialTitle' => '', 'description' => 'intro', 'socialDescription' => '', 'image' => ''], $ctx->seoBlock);
	}

	public function testAbsoluteCollectionUrlIsNotPrefixedTwice(): void
	{
		// A collection whose `url` is already an absolute address (another host,
		// a CDN) builds an absolute object URL — prefixing baseUrl again would
		// produce `https://example.com/https://cdn.example.com/...`.
		$collection      = $this->collection('news', 'blog');
		$collection->url = 'https://cdn.example.com/news';

		$this->collectionFetcher->method('fetchCollection')->willReturn($collection);

		// A dedicated URL builder: the shared mock's hasEmptySegments treats the
		// scheme's own `//` as an empty segment, which would mask the pass-through.
		$urlBuilder = $this->createStub(ObjectUrlBuilder::class);
		$urlBuilder->method('buildUrl')->willReturn('https://cdn.example.com/news/hello');
		$urlBuilder->method('hasEmptySegments')->willReturn(false);

		$builderConfig = $this->createStub(BuilderConfigService::class);
		$builderConfig->method('getPagesCollectionId')->willReturn('builder-pages');

		$factory = new SeoContextFactory(
			$this->seoSettings,
			$this->collectionFetcher,
			$urlBuilder,
			$this->media,
			$builderConfig,
		);

		$ctx = $factory->make(['id' => 'hello'], ['collection' => 'news']);

		$this->assertSame('https://cdn.example.com/news/hello', $ctx->url);
	}

	public function testUnknownCollectionYieldsAnEmptyBlockAndNoUrl(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn(null);

		$ctx = $this->factory->make(['id' => 'hello', '_collection' => 'nope']);

		$this->assertSame('object', $ctx->kind);
		$this->assertSame('nope', $ctx->collectionId);
		$this->assertNull($ctx->collectionMeta);
		$this->assertSame(['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '', 'socialDescription' => '', 'image' => ''], $ctx->seoBlock);
		$this->assertSame('', $ctx->url);
	}

	// ---- ad-hoc subjects: templates the page router did not render ----

	public function testAnArrayWithNoIdAndNoCollectionIsAnAdHocPage(): void
	{
		$ctx = $this->factory->make(['title' => 'Pricing', 'description' => 'What it costs.', 'url' => '/pricing']);

		$this->assertSame('page', $ctx->kind);
		$this->assertSame('https://example.com/pricing', $ctx->url);
		$this->assertSame('', $ctx->seoBlock['title']);
		$this->assertSame('${description}', $ctx->seoBlock['description']);
		$this->assertSame('${socialDescription}', $ctx->seoBlock['socialDescription']);
	}

	public function testAdHocCanonicalFallsBackToTheCurrentRequestPath(): void
	{
		$_SERVER['REQUEST_URI'] = '/about?utm=x';

		try {
			$ctx = $this->factory->make(['title' => 'About']);
			$this->assertSame('https://example.com/about', $ctx->url);
		} finally {
			unset($_SERVER['REQUEST_URI']);
		}
	}

	public function testAdHocStringImageIsUsedAsGivenAndAbsolutized(): void
	{
		$ctx = $this->factory->make(['title' => 'Pricing', 'image' => '/img/pricing.jpg', 'imageAlt' => 'The plans']);

		$this->assertSame('image', $ctx->seoBlock['image']);
		$this->assertSame(['image' => 'https://example.com/img/pricing.jpg'], $ctx->imageUrls);
		$this->assertSame(['image' => 'The plans'], $ctx->imageAlts);
	}

	public function testAdHocSeoCardStillOverridesAndItsStringImageWins(): void
	{
		$ctx = $this->factory->make([
			'title' => 'Pricing',
			'image' => '/img/pricing.jpg',
			'seo'   => ['title' => 'Plans & pricing', 'noindex' => true, 'image' => 'https://cdn.example/share.png'],
		]);

		$this->assertSame('Plans & pricing', $ctx->fields->title);
		$this->assertTrue($ctx->fields->noindex);
		$this->assertSame(['image' => 'https://cdn.example/share.png'], $ctx->imageUrls);
	}

	// ---- a mapped gallery resolves to its first image ----

	/** @return array<int,array<string,mixed>> */
	private function galleryOfTwo(): array
	{
		return [
			['name' => 'first.jpg', 'size' => 1200, 'alt' => 'The first shot'],
			['name' => 'second.jpg', 'size' => 900, 'alt' => 'The second shot'],
		];
	}

	public function testAMappedGalleryUsesItsFirstImageAndThatImagesAlt(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('trips', 'trip', ['image' => 'photos']));
		$this->urlBuilder->method('buildUrl')->willReturn('/trips/patagonia');
		// imagePath() would find no `size` on the list and return '' — the
		// gallery route is the one that has to be called.
		$this->media->expects($this->once())->method('galleryPath')
			->with($this->anything(), 'first', SeoSettings::OG_IMAGE, ['collection' => 'trips', 'property' => 'photos'])
			->willReturn('/imageworks/trips/patagonia/photos/first');

		$ctx = $this->factory->make(['id' => 'patagonia', 'photos' => $this->galleryOfTwo()], ['collection' => 'trips']);

		$this->assertSame(['photos' => 'https://example.com/imageworks/trips/patagonia/photos/first'], $ctx->imageUrls);
		$this->assertSame(['photos' => 'The first shot'], $ctx->imageAlts);
	}

	public function testAMappedImagePropertyStillTakesTheImageRoute(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->blogCollection(['image' => 'image']));
		$this->urlBuilder->method('buildUrl')->willReturn('/blog/hello');
		$this->media->expects($this->never())->method('galleryPath');

		$ctx = $this->factory->make(
			['id' => 'hello', 'image' => ['name' => 'hero.jpg', 'size' => 10, 'alt' => 'Hero alt']],
			['collection' => 'blog'],
		);

		$this->assertSame(['image' => 'Hero alt'], $ctx->imageAlts);
	}

	public function testAListThatIsNotAGalleryIsNotTakenForOne(): void
	{
		// A deck is a list of arrays too. Without a name and a size on the
		// first entry it is not an image, and the gallery route must not fire.
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('trips', 'trip', ['image' => 'stops']));
		$this->urlBuilder->method('buildUrl')->willReturn('/trips/patagonia');
		$this->media->expects($this->never())->method('galleryPath');

		$object = ['id' => 'patagonia', 'stops' => [['title' => 'Day one'], ['title' => 'Day two']]];
		$ctx    = $this->factory->make($object, ['collection' => 'trips']);

		$this->assertSame([], $ctx->imageAlts);
	}

	public function testAnEmptyGalleryFallsThroughInsteadOfPointingAtNothing(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('trips', 'trip', ['image' => 'photos']));
		$this->urlBuilder->method('buildUrl')->willReturn('/trips/patagonia');
		$this->media->expects($this->never())->method('galleryPath');

		$ctx = $this->factory->make(['id' => 'patagonia', 'photos' => []], ['collection' => 'trips']);

		$this->assertSame([], $ctx->imageAlts);
	}

	public function testAnArrayWithAnIdIsStillACollectionObject(): void
	{
		// The ad-hoc branch must not swallow a real object passed without its
		// collection name — that stays the object path (and its empty URL).
		$ctx = $this->factory->make(['id' => 'hello', 'title' => 'Hello']);

		$this->assertSame('object', $ctx->kind);
	}

	public function testBlogdownGetsTheBlogDefaults(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->collection('notes', 'blogdown'));

		$this->urlBuilder->method('buildUrl')->willReturn('/notes/hello');

		$ctx = $this->factory->make(['id' => 'hello'], ['collection' => 'notes']);

		$this->assertSame('blogposting', $ctx->seoBlock['type']);
		$this->assertSame('${summary}', $ctx->seoBlock['description']);
	}
}
