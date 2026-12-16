<?php

declare(strict_types=1);

use TotalCMS\CLI\Command\BuilderHistoryCommand;
use TotalCMS\CLI\Command\BuilderRoutesCommand;
use TotalCMS\CLI\Command\ObjectPatchCommand;
use TotalCMS\Domain\Builder\Service\BuilderInstaller;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Template\Repository\TemplateSnapshotRepository;
use TotalCMS\Domain\Template\Service\TemplateSaver;
use TotalCMS\Domain\Template\Service\TemplateSnapshotService;

// object:patch, builder:routes and builder:history against a real site: what
// each command writes to disk, and what it tells the person who ran it.

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());
	$this->c   = $this->app->getContainer();
	$this->tmp = tcmsTestTempDir('cli-commands');
	mkdir($this->tmp, 0o777, true);
});

afterEach(function (): void {
	recursiveDelete($this->tmp);
});

/** Write $data as JSON to a file in $dir and return its path. */
function cliJsonFile(string $dir, mixed $data): string
{
	$path = $dir . '/' . uniqid('input-') . '.json';
	file_put_contents($path, is_string($data) ? $data : json_encode($data));

	return $path;
}

describe('object:patch', function (): void {
	beforeEach(function (): void {
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'blog', 'name' => 'Blog', 'schema' => 'blog']);
		$this->c->get(ObjectSaver::class)->saveObject('blog', ['id' => 'first', 'title' => 'First', 'summary' => 'Kept']);
		$this->tester = siteCommandTester($this->app, ObjectPatchCommand::class);
	});

	it('merges the fields it is given and keeps the rest', function (): void {
		$exit = $this->tester->execute(['collection' => 'blog', 'id' => 'first', 'file' => cliJsonFile($this->tmp, ['title' => 'Renamed'])]);

		$object = $this->c->get(ObjectFetcher::class)->fetchObject('blog', 'first')->toArray();
		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain("Patched on 'first' in 'blog': title")
			->and($object['title'])->toBe('Renamed')
			->and($object['summary'])->toBe('Kept');
	});

	it('prints the saved object with --json', function (): void {
		$this->tester->execute(['collection' => 'blog', 'id' => 'first', 'file' => cliJsonFile($this->tmp, ['title' => 'Renamed']), '--json' => true]);

		expect(json_decode($this->tester->getDisplay(), true))->toMatchArray(['id' => 'first', 'title' => 'Renamed']);
	});

	it('names the property it patched with --property, and keeps the rest of it', function (): void {
		$this->c->get(ObjectSaver::class)->saveObject('blog', [
			'id' => 'second', 'title' => 'Second', 'image' => ['name' => 'photo.jpg', 'alt' => 'Old', 'width' => 640],
		]);

		$exit = $this->tester->execute([
			'collection' => 'blog', 'id' => 'second', 'file' => cliJsonFile($this->tmp, ['alt' => 'New']), '--property' => 'image',
		]);

		$image = $this->c->get(ObjectFetcher::class)->fetchObject('blog', 'second')->toArray()['image'];
		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain("Patched property 'image' on 'second' in 'blog': alt")
			->and($image)->toMatchArray(['alt' => 'New', 'name' => 'photo.jpg', 'width' => 640]);
	});

	it('refuses, changing nothing, when', function (array $args, string $message): void {
		$args += ['collection' => 'blog', 'id' => 'first'];
		$args['file'] = str_starts_with($args['file'], '/') ? $args['file'] : cliJsonFile($this->tmp, $args['file']);

		$exit = $this->tester->execute($args);

		expect($exit)->toBe(1)
			->and($this->tester->getDisplay())->toContain($message)
			->and($this->c->get(ObjectFetcher::class)->fetchObject('blog', 'first')->toArray()['title'])->toBe('First');
	})->with([
		'the collection does not exist' => [['collection' => 'nope', 'file' => '{"title":"x"}'], "Collection 'nope' not found."],
		'the object does not exist'     => [['id' => 'missing', 'file' => '{"title":"x"}'], 'Use object:create'],
		'the input is a list'           => [['file' => '[{"title":"x"}]'], 'object:patch takes one object'],
		'the input is an empty object'  => [['file' => '{}'], 'Nothing to patch'],
		'the input is not JSON'         => [['file' => 'title: x'], 'Invalid JSON'],
		'the file does not exist'       => [['file' => '/no/such/patch.json'], 'File not found: /no/such/patch.json'],
	]);
});

describe('builder:routes', function (): void {
	beforeEach(function (): void {
		$this->tester = siteCommandTester($this->app, BuilderRoutesCommand::class);
	});

	it('says so when nothing is routed', function (): void {
		$this->tester->execute([]);

		expect($this->tester->getDisplay())->toContain('No routes registered.');
	});

	it('lists pages and pretty collection URLs as the router matches them', function (): void {
		$this->c->get(BuilderInstaller::class)->ensurePagesCollection();
		$pages = $this->c->get(ObjectSaver::class);
		$pages->saveObject('builder-pages', ['id' => 'about', 'title' => 'About', 'route' => '/about', 'template' => 'pages/about.twig']);
		$pages->saveObject('builder-pages', ['id' => 'soon', 'title' => 'Soon', 'route' => '/aaa-soon', 'template' => 'pages/soon.twig', 'draft' => true]);
		$collections = $this->c->get(CollectionSaver::class);
		$collections->saveCollection(['id' => 'blog', 'name' => 'Blog', 'schema' => 'blog', 'url' => '/blog', 'prettyUrl' => true]);
		$collections->saveCollection(['id' => 'news', 'name' => 'News', 'schema' => 'blog', 'url' => '/news/{{ id }}', 'prettyUrl' => true]);
		$collections->saveCollection(['id' => 'plain', 'name' => 'Plain', 'schema' => 'blog', 'url' => '/plain.php', 'prettyUrl' => false]);

		$this->tester->execute(['--json' => true]);
		$rows = array_column(json_decode($this->tester->getDisplay(), true), null, 'route');

		expect(array_keys($rows))->toBe(['/about', '/blog/{id}', '/news/{id}', '/aaa-soon'])
			->and($rows['/about'])->toMatchArray(['source' => 'page', 'id' => 'about', 'status' => 200, 'conflict' => false])
			->and($rows['/blog/{id}'])->toMatchArray(['source' => 'collection', 'template' => 'pages/blog.twig'])
			->and($rows['/aaa-soon']['draft'])->toBeTrue();
	});

	it('flags a route declared twice', function (): void {
		$this->c->get(BuilderInstaller::class)->ensurePagesCollection();
		$this->c->get(ObjectSaver::class)->saveObject('builder-pages', ['id' => 'post', 'title' => 'Post', 'route' => '/blog/{id}', 'template' => 'pages/post.twig']);
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'blog', 'name' => 'Blog', 'schema' => 'blog', 'url' => '/blog', 'prettyUrl' => true]);

		$this->tester->execute([]);

		expect($this->tester->getDisplay())->toContain('⚠ duplicate')
			->toContain('2 duplicate route(s) detected.');
	});
});

describe('builder:history', function (): void {
	beforeEach(function (): void {
		$this->saver  = $this->c->get(TemplateSaver::class);
		$this->tester = siteCommandTester($this->app, BuilderHistoryCommand::class);
		$this->saver->saveTemplate('home', '<h1>Now</h1>', 'pages');
	});

	it('says so for a template with no history', function (): void {
		$this->tester->execute(['path' => 'pages/home']);

		expect($this->tester->getDisplay())->toContain('No history for pages/home.');
	});

	it('lists earlier versions newest first, with their age', function (): void {
		$repo = $this->c->get(TemplateSnapshotRepository::class);
		$now  = time();
		foreach ([30, 600, 7200, 3 * 86400] as $age) {
			$repo->write('home', 'pages', $now - $age, "<h1>{$age}</h1>");
		}

		$this->tester->execute(['path' => 'pages/home']);
		$display = $this->tester->getDisplay();

		expect($display)->toContain('Versions for pages/home:')
			->toContain('10m ago')->toContain('2h ago')->toContain('3d ago')
			->toMatch('/\d+s ago/')
			->toContain('tcms builder:history pages/home --restore=<timestamp>')
			->and(strpos($display, (string)($now - 30)))->toBeLessThan(strpos($display, (string)($now - 600)));
	});

	it('lists the timestamps with --json', function (): void {
		$this->c->get(TemplateSnapshotRepository::class)->write('home', 'pages', 1_700_000_000, '<h1>Old</h1>');

		$this->tester->execute(['path' => 'pages/home', '--json' => true]);

		expect(json_decode($this->tester->getDisplay(), true))->toBe(['path' => 'pages/home', 'versions' => [1_700_000_000]]);
	});

	it('shows an old version', function (): void {
		$this->c->get(TemplateSnapshotRepository::class)->write('home', 'pages', 1_700_000_000, '<h1>Old</h1>');

		$this->tester->execute(['path' => 'pages/home', '--show' => '1700000000']);

		expect($this->tester->getDisplay())->toBe('<h1>Old</h1>');
	});

	it('restores an old version and keeps the current one as history', function (): void {
		$this->c->get(TemplateSnapshotRepository::class)->write('home', 'pages', 1_700_000_000, '<h1>Old</h1>');

		$exit = $this->tester->execute(['path' => 'pages/home', '--restore' => '1700000000']);

		$snapshots = $this->c->get(TemplateSnapshotService::class);
		$versions  = $snapshots->listVersions('home', 'pages');
		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('Restored to version')
			->and(file_get_contents(cmsDataDir() . '/builder/pages/home.twig'))->toBe('<h1>Old</h1>')
			->and($versions)->toHaveCount(2)
			->and($snapshots->readVersion('home', 'pages', $versions[0]))->toBe('<h1>Now</h1>');
	});

	it('refuses a version that does not exist', function (string $option): void {
		$exit = $this->tester->execute(['path' => 'pages/home', $option => '123']);

		expect($exit)->toBe(1)
			->and(file_get_contents(cmsDataDir() . '/builder/pages/home.twig'))->toBe('<h1>Now</h1>');
	})->with(['--show', '--restore']);
});
