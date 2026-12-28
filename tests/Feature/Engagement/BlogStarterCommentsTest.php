<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\Factory\TotalFormFactory;
use TotalCMS\Domain\Auth\Data\Actor;
use TotalCMS\Domain\Auth\Service\ActorContext;
use TotalCMS\Domain\Builder\Service\StarterService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaLinter;
use TotalCMS\Domain\Security\BotProtection;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

/**
 * Blog posts can take comments. The blog schema has the field, which does
 * nothing until a collection says where its comments are kept, and the blog
 * starter ships with it switched on.
 */
const BLOG_STARTER_POST = 'welcome-to-total-cms';

/** Boot a site, with a docroot of the test's own for what a starter copies there. */
function bootBlogSite(): void
{
	$app = bootstrap();
	test()->setUpApp($app);
	test()->keptApp = $app;

	$docroot = dirname(cmsDataDir()) . '/blog-starter-docroot';
	is_dir($docroot) || mkdir($docroot, 0755, true);
	$app->getContainer()->get(Config::class)->docroot = $docroot;
}

/** A service of the site under test. */
function blogSite(string $class): mixed
{
	return test()->keptApp->getContainer()->get($class);
}

afterAll(fn () => recursiveDelete(dirname(cmsDataDir()) . '/blog-starter-docroot'));

describe('a site made from the blog starter', function (): void {
	beforeEach(function (): void {
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_destroy();
		}
		if (bootKeptSite('blog-starter-comments')) {
			bootBlogSite();
			$this->result = blogSite(ActorContext::class)->runAs(Actor::system(), fn () => blogSite(StarterService::class)->scaffold('blog', true));
			expect($this->result->success)->toBeTrue($this->result->message);
			keepSite('blog-starter-comments');
		}
		// The folder a site's templates live in is found when the site boots,
		// and the starter has only now made it.
		bootBlogSite();
	});

	it('has a collection for the comments, and the blog points at it', function (): void {
		$comments = blogSite(CollectionFetcher::class)->fetchCollection('blog-comments');
		$settings = blogSite(PropertyMetaResolver::class)->resolveSettings('blog', 'comments');

		expect($comments?->schema)->toBe('comments')
			->and($comments?->name)->toBe('Blog Comments')
			->and($settings['collection'])->toBe('blog-comments')
			->and($settings['moderate'])->toBeTrue()
			->and($settings['requireLogin'])->toBeFalse()
			->and(blogSite(CollectionFetcher::class)->fetchCollection('blog')?->url)->toBe('/blog/{id}');
	});

	it('shows the comments of a post, and the form to write one', function (): void {
		$page = (string)get('/blog/' . BLOG_STARTER_POST)->getBody();

		expect($page)->toContain('cms-comments-widget')
			->and($page)->toContain('/api/comments/blog-comments/blog/' . BLOG_STARTER_POST)
			->and($page)->toContain('name="body"');
	});

	it('takes a visitor\'s comment, which waits for a moderator', function (): void {
		$response = post('/api/comments/blog-comments/blog/' . BLOG_STARTER_POST, [
			'body'                         => 'Thanks for this.',
			'name'                         => 'Sam',
			BotProtection::HONEYPOT_FIELD  => '',
			BotProtection::TIMESTAMP_FIELD => blogSite(BotProtection::class)->issue('blog-comments', 'comment', time() - 10),
		]);

		$stored = array_map(
			static fn (string $file): array => (array)json_decode((string)file_get_contents($file), true),
			glob(cmsDataDir() . 'blog-comments/*.json') ?: [],
		);

		expect($response->getStatusCode())->toBeIn([200, 302, 303])
			->and($stored)->toHaveCount(1)
			->and($stored[0])->toMatchArray(['targetCollection' => 'blog', 'targetId' => BLOG_STARTER_POST, 'name' => 'Sam', 'body' => 'Thanks for this.', 'status' => 'pending'])
			->and(storedObject('blog', BLOG_STARTER_POST)['comments'] ?? [])->toBe([]);
	});

	it('counts a comment on its post once a moderator approves it', function (): void {
		$post = storedObject('blog', BLOG_STARTER_POST);
		blogSite(ActorContext::class)->runAs(Actor::system(), fn () => blogSite(ObjectSaver::class)->saveObject('blog-comments', [
			'id'               => 'c1',
			'targetCollection' => 'blog',
			'targetId'         => BLOG_STARTER_POST,
			'name'             => 'Sam',
			'body'             => 'Thanks for this.',
			'status'           => 'approved',
			'created'          => '2026-09-05T14:02:11+00:00',
		], preserveDates: true));

		$after = storedObject('blog', BLOG_STARTER_POST);
		$page  = (string)get('/blog/' . BLOG_STARTER_POST)->getBody();

		expect($after['comments'])->toBe(['total' => 1, 'latest' => '2026-09-05T14:02:11+00:00'])
			->and(array_diff_key($after, ['comments' => 1]))->toEqual(array_diff_key($post, ['comments' => 1]))
			->and($page)->toContain('Thanks for this.');
	});
});

describe('a blog that has not switched comments on', function (): void {
	beforeEach(function (): void {
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_destroy();
		}
		recursiveDelete(cmsDataDir());
		restoreFixtures();
		bootBlogSite();
		signInAs(test()->keptApp, 'admin-user-test-com', 'auth');
		TotalCMS\Slim\Pest\postJson('/api/collections', ['id' => 'blog', 'schema' => 'blog'])->assertOk();
	});

	it('has the field in its schema, listed and on the form, and the schema is sound', function (): void {
		$schema = blogSite(SchemaFetcher::class)->fetchSchema('blog');

		expect($schema->properties['comments']['field'])->toBe('comments')
			->and($schema->properties['comments']['serverOnly'])->toBeTrue()
			->and($schema->properties['comments']['settings'] ?? [])->not->toHaveKey('collection')
			->and($schema->index)->toContain('comments')
			->and($schema->formgrid)->toContain('comments')
			->and($schema->required)->not->toContain('comments')
			->and(blogSite(SchemaLinter::class)->lint('blog')['errors'] ?? [])->toBe([]);
	});

	it('keeps every field of a post written before the field existed', function (): void {
		$before = ['id' => 'old-post', 'title' => 'An old post', 'date' => '2026-01-05T10:00:00+00:00', 'author' => 'Ann', 'summary' => '<p>Short.</p>', 'content' => '<p>Long.</p>', 'tags' => ['a', 'b'], 'draft' => false, 'featured' => true];
		// As it was stored by a version whose blog schema had no comments.
		is_dir(cmsDataDir() . 'blog') || mkdir(cmsDataDir() . 'blog', 0755, true);
		file_put_contents(cmsDataDir() . 'blog/old-post.json', (string)json_encode($before));

		$saved = blogSite(ObjectUpdater::class)->updateObject('blog', 'old-post', ['title' => 'An old post, edited'] + $before)->toArray();

		expect(array_intersect_key($saved, $before))->toEqual(['title' => 'An old post, edited'] + $before)
			->and($saved['comments'] ?? [])->toBe([]);
	});

	it('says on the post form that comments are not set up', function (): void {
		blogSite(ObjectSaver::class)->saveObject('blog', ['id' => 'a-post', 'title' => 'A post']);

		$form = (string)get('/admin/collections/blog/a-post')->getBody();

		expect($form)->toContain('Comments are not set up for this collection')
			->and($form)->not->toContain('engagement-link');
	});

	it('refuses a comment, and its helpers give nothing', function (): void {
		blogSite(ObjectSaver::class)->saveObject('blog', ['id' => 'a-post', 'title' => 'A post']);
		TotalCMS\Slim\Pest\postJson('/api/collections', ['id' => 'blog-comments', 'schema' => 'comments'])->assertOk();

		$response = TotalCMS\Slim\Pest\postJson('/api/comments/blog-comments/blog/a-post', ['body' => 'Hello', 'name' => 'Sam']);

		expect($response->getStatusCode())->toBe(403)
			->and(glob(cmsDataDir() . 'blog-comments/*.json') ?: [])->toBe([]);
	});
});
