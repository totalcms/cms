<?php

declare(strict_types=1);

use TotalCMS\Domain\Seo\Data\SeoContext;
use TotalCMS\Domain\Seo\Data\SeoFields;
use TotalCMS\Domain\Seo\Data\SeoSettings;
use TotalCMS\Domain\Seo\Service\JsonLd\ArticleProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\BreadcrumbProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\OrganizationProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\WebPageProvider;
use TotalCMS\Domain\Seo\Service\JsonLd\WebSiteProvider;
use TotalCMS\Domain\Seo\Service\JsonLdBuilder;
use TotalCMS\Domain\Seo\Service\MetaBuilder;

describe('JsonLdBuilder', function (): void {
	$build = fn (SeoContext $ctx): array => (new JsonLdBuilder(new OrganizationProvider(), new WebSiteProvider(), new WebPageProvider(), new BreadcrumbProvider(), new ArticleProvider()))->graph($ctx, (new MetaBuilder())->build($ctx));

	test('an article page yields the five nodes, cross-referenced by @id, once each', function () use ($build): void {
		$graph = $build(seoCtx(['settings' => SeoSettings::fromArray(['siteName' => 'Bistro', 'organizationName' => 'Bistro Ltd', 'organizationLogo' => 'https://cdn/logo.png', 'sameAs' => 'https://x.com/b'], 'example.com')]));
		$types = array_column($graph, '@type');
		expect($types)->toBe(['Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'Article']);
		$byId = array_column($graph, null, '@id');
		expect($byId['https://example.com/#website']['publisher'])->toBe(['@id' => 'https://example.com/#organization']);
		expect($byId['https://example.com/blog/hello#webpage']['isPartOf'])->toBe(['@id' => 'https://example.com/#website']);
		expect($byId['https://example.com/blog/hello#article']['mainEntityOfPage'])->toBe(['@id' => 'https://example.com/blog/hello#webpage']);
		expect($byId['https://example.com/#organization']['sameAs'])->toBe(['https://x.com/b']);
		expect(count(array_unique(array_column($graph, '@id'))))->toBe(count($graph));
	});

	test('a website page has no Article and no breadcrumb beyond Home', function () use ($build): void {
		$graph = $build(seoCtx(['seoBlock' => ['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '', 'image' => '']]));
		expect(array_column($graph, '@type'))->not->toContain('Article');
		$byType = array_column($graph, null, '@type');
		expect($byType['BreadcrumbList']['itemListElement'])->toHaveCount(2);
	});

	test('a contact email and URL become Organization.email and a support ContactPoint', function () use ($build): void {
		$graph = $build(seoCtx(['settings' => SeoSettings::fromArray(['siteName' => 'Bistro', 'contactEmail' => 'hello@bistro.test', 'contactUrl' => 'https://bistro.test/support'], 'example.com')]));
		$org   = array_values(array_filter($graph, fn (array $n): bool => $n['@type'] === 'Organization'))[0];

		expect($org['email'])->toBe('hello@bistro.test')
			->and($org['contactPoint'])->toBe([['@type' => 'ContactPoint', 'contactType' => 'customer support', 'email' => 'hello@bistro.test', 'url' => 'https://bistro.test/support']]);
	});

	test('an address becomes the PostalAddress of the Organization, with only the parts filled in', function () use ($build): void {
		$org = fn (array $settings): array => array_values(array_filter($build(seoCtx(['settings' => SeoSettings::fromArray(['siteName' => 'Bistro'] + $settings, 'example.com')])), fn (array $n): bool => $n['@type'] === 'Organization'))[0];

		// The address is a `postal-address` card: its two street lines are one streetAddress.
		expect($org(['address' => ['id' => '', 'line1' => ' 12  Mill Lane ', 'line2' => 'Suite 4', 'city' => 'Portland', 'region' => 'OR', 'postalCode' => '97201', 'country' => 'us']])['address'])->toBe([
			'@type' => 'PostalAddress', 'streetAddress' => '12 Mill Lane, Suite 4', 'addressLocality' => 'Portland', 'addressRegion' => 'OR', 'postalCode' => '97201', 'addressCountry' => 'US',
		])
			->and($org(['address' => ['city' => 'Lisbon', 'country' => 'PT']])['address'])->toBe(['@type' => 'PostalAddress', 'addressLocality' => 'Lisbon', 'addressCountry' => 'PT'])
			->and($org([]))->not->toHaveKey('address')
			->and($org(['address' => ['id' => 'address', 'line1' => '  ', 'city' => '', 'country' => null]]))->not->toHaveKey('address')
			->and($org(['address' => 'not a card']))->not->toHaveKey('address');
	});

	test('an address is written out as the lines of a letter', function (): void {
		$lines = fn (array $settings): array => SeoSettings::fromArray($settings, 'example.com')->addressLines();

		expect($lines(['address' => ['line1' => '12 Mill Lane', 'line2' => 'Suite 4', 'city' => 'Portland', 'region' => 'OR', 'postalCode' => '97201', 'country' => 'US']]))->toBe(['12 Mill Lane', 'Suite 4', 'Portland, OR 97201', 'United States'])
			->and($lines(['address' => ['city' => 'Lisbon', 'postalCode' => '1100-148', 'country' => 'PT']]))->toBe(['Lisbon 1100-148', 'Portugal'])
			->and($lines(['address' => ['region' => 'OR']]))->toBe(['OR'])
			->and($lines([]))->toBe([]);
	});

	test('no contact fields means no email and no ContactPoint on the Organization', function () use ($build): void {
		$org = array_values(array_filter($build(seoCtx()), fn (array $n): bool => $n['@type'] === 'Organization'))[0];

		expect($org)->not->toHaveKey('email')->not->toHaveKey('contactPoint');
	});

	test('no context yields Organization and WebSite only', function () use ($build): void {
		expect(array_column($build(seoCtx(['kind' => 'none', 'object' => [], 'url' => ''])), '@type'))->toBe(['Organization', 'WebSite']);
	});

	test('a blog post is a BlogPosting, and a page can opt into Article', function () use ($build): void {
		$blog = ['type' => 'blogposting', 'title' => '', 'socialTitle' => '', 'description' => 'summary', 'image' => 'image'];
		expect(array_column($build(seoCtx(['seoBlock' => $blog])), '@type'))->toContain('BlogPosting')->not->toContain('Article');

		// A Site Builder page is a subject too: its card alone decides.
		$page    = seoCtx(['kind' => 'page', 'collectionId' => 'builder-pages', 'object' => ['id' => 'essay', 'title' => 'Essay', 'route' => '/essay', 'template' => 'page', 'created' => '2026-01-01T00:00:00+00:00'], 'seoBlock' => ['type' => '', 'title' => '', 'socialTitle' => '', 'description' => '', 'image' => ''], 'fields' => SeoFields::fromArray(['jsonldType' => 'article']), 'url' => 'https://example.com/essay']);
		$graph   = $build($page);
		$article = array_values(array_filter($graph, fn (array $n): bool => $n['@type'] === 'Article'))[0] ?? null;
		expect($article)->not->toBeNull()->and($article['headline'])->toBe('Essay')->and($article['datePublished'])->toBe('2026-01-01T00:00:00+00:00');
	});

	test('an author string becomes a Person, an array is the author node, a reference stays a reference', function () use ($build): void {
		$article = fn (array $object): array => array_values(array_filter($build(seoCtx(['object' => $object])), fn (array $n): bool => $n['@type'] === 'Article'))[0];
		$base    = ['id' => 'hello', 'title' => 'Hello'];

		expect($article($base + ['author' => ' Ada '])['author'])->toBe(['@type' => 'Person', 'name' => 'Ada']);
		expect($article($base + ['author' => ['@id' => 'https://example.com/about#founder']])['author'])->toBe(['@id' => 'https://example.com/about#founder']);
		expect($article($base + ['author' => ['name' => 'Ada', 'url' => 'https://ada.test']])['author'])->toBe(['@type' => 'Person', 'name' => 'Ada', 'url' => 'https://ada.test']);
		expect($article($base + ['author' => ['@type' => 'Organization', 'name' => 'Bistro Ltd']])['author'])->toBe(['@type' => 'Organization', 'name' => 'Bistro Ltd']);
		expect($article($base))->not->toHaveKey('author');
		expect($article($base + ['author' => '']))->not->toHaveKey('author');
		expect($article($base + ['author' => []]))->not->toHaveKey('author');
		expect($article($base + ['author' => ['Ada', 'Grace']]))->not->toHaveKey('author');
	});

	test('jsonldType website suppresses the Article, and the script cannot break out', function () use ($build): void {
		$ctx = seoCtx(['fields' => SeoFields::fromArray(['jsonldType' => 'website', 'title' => '</script><script>alert(1)</script>'])]);
		expect(array_column($build($ctx), '@type'))->not->toContain('Article');
		$script = (new JsonLdBuilder(new WebPageProvider()))->script($ctx, (new MetaBuilder())->build($ctx));
		expect($script)->toStartWith('<script type="application/ld+json">')->not->toContain('</script><script>');
	});

	test('emitJsonLd off yields an empty script', function (): void {
		$ctx = seoCtx(['settings' => SeoSettings::fromArray(['emitJsonLd' => false], 'x')]);
		expect((new JsonLdBuilder(new WebSiteProvider()))->script($ctx, (new MetaBuilder())->build($ctx)))->toBe('');
	});

	test('extra nodes are appended after the providers', function (): void {
		$ctx     = seoCtx();
		$builder = new JsonLdBuilder(new OrganizationProvider(), new WebSiteProvider(), new WebPageProvider());
		$graph   = $builder->graph($ctx, (new MetaBuilder())->build($ctx), [
			['@type' => 'FAQPage', '@id' => 'https://example.com/blog/hello#faq', 'mainEntity' => []],
		]);

		expect(array_column($graph, '@type'))->toBe(['Organization', 'WebSite', 'WebPage', 'FAQPage']);
		expect($graph[3]['@id'])->toBe('https://example.com/blog/hello#faq');
	});

	test('an extra node reusing a provider @id extends that node and cannot replace it', function (): void {
		$ctx     = seoCtx();
		$builder = new JsonLdBuilder(new WebPageProvider());
		$graph   = $builder->graph($ctx, (new MetaBuilder())->build($ctx), [
			['@type' => 'FAQPage', '@id' => 'https://example.com/blog/hello#webpage', 'name' => 'Mine', 'founder' => ['@id' => 'https://example.com/about#founder']],
			['@type' => 'FAQPage', '@id' => 'https://example.com/blog/hello#faq'],
		]);

		expect(array_column($graph, '@type'))->toBe(['WebPage', 'FAQPage']);
		expect(array_column($graph, '@id'))->toBe(['https://example.com/blog/hello#webpage', 'https://example.com/blog/hello#faq']);
		// The provider's own values stand; only the property it did not set lands.
		expect($graph[0]['name'])->toBe('Hello <World>')
			->and($graph[0]['founder'])->toBe(['@id' => 'https://example.com/about#founder']);
	});

	test('the headline and breadcrumb leaf are the record title, not the authored page title', function () use ($build): void {
		$graph  = $build(seoCtx(['fields' => SeoFields::fromArray(['title' => 'Hello — Bistro'])]));
		$byType = array_column($graph, null, '@type');

		expect($byType['WebPage']['name'])->toBe('Hello — Bistro')
			->and($byType['Article']['headline'])->toBe('Hello <World>')
			->and(end($byType['BreadcrumbList']['itemListElement'])['name'])->toBe('Hello <World>');
	});

	test('a record without a title falls back to the page title for the headline', function () use ($build): void {
		$graph  = $build(seoCtx(['object' => ['id' => 'hello', 'summary' => 's'], 'fields' => SeoFields::fromArray(['title' => 'Authored'])]));
		$byType = array_column($graph, null, '@type');

		expect($byType['Article']['headline'])->toBe('Authored')
			->and(end($byType['BreadcrumbList']['itemListElement'])['name'])->toBe('Authored');
	});

	test('the WebPage and the Article agree on datePublished: the record date, else created', function () use ($build): void {
		$object = ['id' => 'hello', 'title' => 'Hello', 'created' => '2026-10-05T07:14:00+00:00', 'date' => '2026-10-01T00:00:00+00:00'];
		$byType = array_column($build(seoCtx(['object' => $object])), null, '@type');
		expect($byType['WebPage']['datePublished'])->toBe('2026-10-01T00:00:00+00:00')
			->and($byType['Article']['datePublished'])->toBe('2026-10-01T00:00:00+00:00');

		unset($object['date']);
		$byType = array_column($build(seoCtx(['object' => $object])), null, '@type');
		expect($byType['WebPage']['datePublished'])->toBe('2026-10-05T07:14:00+00:00')
			->and($byType['Article']['datePublished'])->toBe('2026-10-05T07:14:00+00:00');
	});

	test('a breakout attempt inside an extra node is encoded, not interpolated', function (): void {
		$ctx    = seoCtx();
		$script = (new JsonLdBuilder(new WebPageProvider()))->script($ctx, (new MetaBuilder())->build($ctx), [
			['@type' => 'FAQPage', 'name' => '</script><script>alert(1)</script>'],
		]);

		expect($script)->toStartWith('<script type="application/ld+json">')
			->toEndWith('</script>')
			->toContain('"FAQPage"')
			->not->toContain('</script><script>');
		expect(substr_count($script, '</script>'))->toBe(1);
	});
});
