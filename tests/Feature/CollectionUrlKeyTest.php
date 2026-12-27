<?php

declare(strict_types=1);

use TotalCMS\Domain\Builder\Service\PageRouter;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Sitemap\Service\SitemapUrlResolver;
use TotalCMS\Domain\Twig\Adapter\CollectionTwigAdapter;
use TotalCMS\Domain\Twig\Service\TwigEngine;

use function TotalCMS\Slim\Pest\get;

/*
 * A collection URL keyed on a unique property: `/@{handle}` is the page of
 * the member whose handle is in the address, with no id in it.
 *
 * Joe and JOE are two members: a unique value is compared exactly and by
 * case, and so is the address. Guest has no handle, so Guest has no page.
 */

/** The members' schema, with `handle` unique or not. */
function urlKeySchema(bool $unique = true): array
{
	return ['id' => 'member', 'type' => 'object', 'properties' => [
		'id'     => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id'],
		'name'   => ['type' => 'string', 'field' => 'text'],
		'handle' => ['type' => 'string', 'field' => 'text', 'unique' => $unique],
		'city'   => ['type' => 'string', 'field' => 'text'],
	], 'required' => ['id', 'name'], 'index' => ['id', 'name', 'handle', 'city']];
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	// Before boot: the Twig loader takes its paths when it is built.
	// The collection's id names its page template, and a worker keeps the
	// first compiled copy of a template name for every later test: `members`
	// is a page of the shop starter, whose tests can run first.
	is_dir(cmsDataDir() . 'builder/pages') || mkdir(cmsDataDir() . 'builder/pages', 0755, true);
	file_put_contents(templatePath('urlkeyed', 'pages'), '<h1>{{ object.name }}</h1><p>{{ params.handle }}</p>');
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema(urlKeySchema());
	$this->c->get(CollectionSaver::class)->saveCollection([
		'id' => 'urlkeyed', 'name' => 'Members', 'schema' => 'member', 'url' => '/@{handle}', 'prettyUrl' => true, 'sitemap' => ['enabled' => true],
	]);

	$save = fn (array $member) => $this->c->get(ObjectSaver::class)->saveObject('urlkeyed', $member);
	$save(['id' => 'm1', 'name' => 'Joe', 'handle' => 'joe', 'city' => 'San Diego']);
	$save(['id' => 'm2', 'name' => 'Shouting Joe', 'handle' => 'JOE']);
	$save(['id' => 'm3', 'name' => 'Guest', 'handle' => '']);
	$save(['id' => 'm4', 'name' => 'Ann', 'handle' => 'ann_b c']);

	$this->router  = $this->c->get(PageRouter::class);
	$this->members = fn () => $this->c->get(CollectionFetcher::class)->fetchCollection('urlkeyed');
	$this->urls    = $this->c->get(CollectionTwigAdapter::class);
});

it('finds the object by the unique value in the address', function (): void {
	$match = $this->router->match('/@joe');

	expect($match?->collection)->toBe('urlkeyed')
		->and($match?->template)->toBe('pages/urlkeyed.twig')
		->and($match?->pageData['id'] ?? '')->toBe('m1')
		->and($match?->params)->toBe(['handle' => 'joe']);
});

it('renders the page at the address', function (): void {
	$response = get('/@joe');

	expect($response->getStatusCode())->toBe(200)
		->and((string)$response->getBody())->toContain('<h1>Joe</h1>', '<p>joe</p>');
});

it('compares the address as the unique check compares the value: exactly, and by case', function (): void {
	expect($this->router->match('/@JOE')?->pageData['id'] ?? '')->toBe('m2')
		->and($this->router->match('/@Joe'))->toBeNull()
		->and($this->router->match('/@nobody'))->toBeNull()
		// The id is not a way in.
		->and($this->router->match('/@m1'))->toBeNull();
});

it('prints the value as it is saved, and finds it again from that address', function (): void {
	$url = $this->urls->objectUrl('urlkeyed', 'm4');

	expect($url)->toBe('/@ann_b%20c')
		->and($this->router->match($url)?->pageData['id'] ?? '')->toBe('m4')
		->and($this->router->match($url)?->params)->toBe(['handle' => 'ann_b c']);
});

it('gives an object without the value no address and no page', function (): void {
	expect($this->urls->objectUrl('urlkeyed', 'm3'))->toBe('')
		->and($this->urls->objectUrl('urlkeyed', ['id' => 'm3', 'name' => 'Guest', 'handle' => '']))->toBe('')
		->and($this->urls->objectUrl('urlkeyed', 'm1'))->toBe('/@joe')
		->and($this->router->match('/@'))->toBeNull()
		->and(get('/@')->getStatusCode())->toBe(404);
});

it('leaves an object without the value out of the sitemap', function (): void {
	$sitemap = $this->c->get(SitemapUrlResolver::class);

	expect($sitemap->urlFor('urlkeyed', ['id' => 'm1', 'name' => 'Joe', 'handle' => 'joe']))->toEndWith('/@joe')
		->and($sitemap->urlFor('urlkeyed', ['id' => 'm3', 'name' => 'Guest', 'handle' => '']))->toBeNull();
});

it('offers no link to a page in the admin list for an object that has none', function (): void {
	$row = fn (string $id): string => $this->c->get(TwigEngine::class)->render('admin/collection/table-row.twig', [
		'object'         => ['id' => $id],
		'_collection'    => 'urlkeyed',
		'_columns'       => [],
		'_labelSingular' => 'Member',
		'_collectionUrl' => '/@{handle}',
		'_objectUrl'     => $this->urls->objectUrl('urlkeyed', $id),
	]);

	expect($row('m1'))->toContain('href="/@joe"', 'Link to Webpage')
		->and($row('m3'))->toContain('data-object-id="m3"')->not->toContain('Link to Webpage');
});

it('sends the address the pattern had before it was keyed to the one it has now', function (): void {
	// `/@{handle}` used to be routed as `/@{handle}/{id}`.
	$response = get('/@joe/m1');

	expect($response->getStatusCode())->toBe(301)
		->and($response->getHeaderLine('Location'))->toBe('/@joe')
		// Whatever stood in the handle's place: the id found the object then.
		->and(get('/@old-name/m1')->getHeaderLine('Location'))->toBe('/@joe')
		// An object with no page now is not sent anywhere.
		->and(get('/@x/m3')->getStatusCode())->toBe(404)
		->and(get('/@joe/nobody')->getStatusCode())->toBe(404);
});

it('keeps the id as the key when the pattern has it', function (): void {
	$this->c->get(CollectionSaver::class)->patchCollection('urlkeyed', ['url' => '/@{handle}/{id}']);

	expect($this->urls->objectUrl('urlkeyed', 'm1'))->toBe('/@joe/m1')
		->and($this->router->match('/@anything/m1')?->pageData['id'] ?? '')->toBe('m1')
		->and($this->router->match('/@joe'))->toBeNull();
});

it('adds the id, as before, when no placeholder is unique', function (): void {
	$this->c->get(CollectionSaver::class)->patchCollection('urlkeyed', ['url' => '/in/{city}']);

	expect($this->urls->objectUrl('urlkeyed', 'm1'))->toBe('/in/san-diego/m1')
		->and($this->router->match('/in/san-diego/m1')?->pageData['id'] ?? '')->toBe('m1')
		->and($this->router->match('/in/san-diego'))->toBeNull();
});

it('serves neither of two objects that share a value saved before the property was unique', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema(urlKeySchema(unique: false));
	$this->c->get(ObjectSaver::class)->saveObject('urlkeyed', ['id' => 'm5', 'name' => 'Second Joe', 'handle' => 'joe']);
	$this->c->get(SchemaSaver::class)->saveSchema(urlKeySchema());

	expect($this->router->match('/@joe'))->toBeNull()
		->and($this->router->match('/@JOE')?->pageData['id'] ?? '')->toBe('m2');
});

it('warns about a unique property that cannot find an object, and not about the key', function (): void {
	expect($this->urls->validateUrlTemplateFields('urlkeyed'))
		->toBe(['notIndexed' => [], 'notRequired' => [], 'notKey' => [], 'prettyUrlDisabled' => false]);
});
