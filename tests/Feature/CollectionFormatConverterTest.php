<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionFormatConverter;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$c = $this->app->getContainer();
	$c->get(CollectionSaver::class)->saveCollection(['id' => 'posts', 'name' => 'Posts', 'schema' => 'blog']);
	$saver = $c->get(ObjectSaver::class);
	foreach (['one', 'two', 'three'] as $id) {
		$saver->saveObject('posts', ['id' => $id, 'title' => ucfirst($id), 'content' => "<p>{$id}</p>"]);
	}
	$this->converter = $c->get(CollectionFormatConverter::class);
	$this->fetcher   = $c->get(ObjectFetcher::class);
	$this->files     = fn (string $ext): array => array_map('basename', glob(collectionPath('posts') . '*.' . $ext) ?: []);
});

it('converts json to markdown and back, deleting the old files and flipping the setting', function (): void {
	$report = $this->converter->convert('posts', 'markdown');
	expect($report->converted)->toBe(3)->and($report->failed)->toBe([]);
	expect(($this->files)('md'))->toHaveCount(3)->and(($this->files)('json'))->toBe([]);
	expect($this->app->getContainer()->get(CollectionFetcher::class)->fetchCollection('posts')->format)->toBe('markdown');
	expect($this->fetcher->fetchObjectFromDisk('posts', 'two')->toArray()['content'])->toBe('<p>two</p>');

	$this->converter->convert('posts', 'json');
	expect(($this->files)('json'))->toHaveCount(3)->and(($this->files)('md'))->toBe([]);
	expect($this->app->getContainer()->get(CollectionFetcher::class)->fetchCollection('posts')->format)->toBe('json');
});

it('dry run writes nothing', function (): void {
	$report = $this->converter->convert('posts', 'markdown', dryRun: true);
	expect($report->dryRun)->toBeTrue()->and($report->converted)->toBe(3);
	expect(($this->files)('md'))->toBe([])->and(($this->files)('json'))->toHaveCount(3);
	expect($this->app->getContainer()->get(CollectionFetcher::class)->fetchCollection('posts')->format)->toBe('json');
});

it('is a no-op when already in that format and rejects an unknown one', function (): void {
	expect($this->converter->convert('posts', 'json')->converted)->toBe(0);
	expect(fn () => $this->converter->convert('posts', 'toml'))->toThrow(DomainException::class);
	expect(fn () => $this->converter->convert('nope', 'markdown'))->toThrow(UnexpectedValueException::class);
});

it('reports an object it could not read, converts the rest, and leaves the collection readable', function (): void {
	file_put_contents(collectionPath('posts') . 'broken.json', '{not json');

	$report = $this->converter->convert('posts', 'markdown');
	expect($report->converted)->toBe(3)->and($report->failed)->toBe(['broken' => 'read']);
	expect(file_exists(collectionPath('posts') . 'broken.json'))->toBeTrue(); // left alone
	expect($this->fetcher->fetchObjectFromDisk('posts', 'one')->toArray()['title'])->toBe('One');
});

it('resumes an interrupted conversion by re-running, converting only what is left', function (): void {
	$this->converter->convert('posts', 'markdown');

	// Simulate a run that died after flipping the format but before 'two'
	// was rewritten: put 'two' back into the old (json) shape by hand, using
	// its real (full) data so it still passes schema validation on save.
	$original = $this->fetcher->fetchObjectFromDisk('posts', 'two')->toArray();
	file_put_contents(collectionPath('posts') . 'two.json', (string)json_encode($original));
	unlink(collectionPath('posts') . 'two.md');

	$report = $this->converter->convert('posts', 'markdown');
	expect($report->converted)->toBe(1)->and($report->skipped)->toBe(2)->and($report->failed)->toBe([]);
	expect(file_exists(collectionPath('posts') . 'two.md'))->toBeTrue();
	expect(file_exists(collectionPath('posts') . 'two.json'))->toBeFalse();
	expect($this->app->getContainer()->get(CollectionFetcher::class)->fetchCollection('posts')->format)->toBe('markdown');

	// Nothing left to do now — every object already reads back as markdown.
	$report = $this->converter->convert('posts', 'markdown');
	expect($report->converted)->toBe(0)->and($report->skipped)->toBe(3);
});

describe('to and from sqlite', function (): void {
	beforeEach(function (): void {
		$c             = $this->app->getContainer();
		$this->index   = $c->get(TotalCMS\Domain\Index\Repository\IndexRepository::class);
		$this->format  = fn (): string => $c->get(CollectionFetcher::class)->fetchCollection('posts')->format;
		$this->objects = fn (): array => array_map(fn (string $id): array => $this->fetcher->fetchObject('posts', $id)->toArray(), ['one', 'three', 'two']);
	});

	it('moves a json collection into sqlite and removes the object files', function (): void {
		$before = ($this->objects)();

		$report = $this->converter->convert('posts', 'sqlite');

		expect($report->converted)->toBe(3)->and($report->failed)->toBe([])->and($report->from)->toBe('json')->and($report->to)->toBe('sqlite');
		expect(($this->files)('json'))->toBe([])->and(($this->files)('md'))->toBe([]);
		expect(($this->format)())->toBe('sqlite');
		expect(($this->objects)())->toBe($before);
		expect($this->index->database('posts')->ids())->toBe(['one', 'three', 'two']);
	});

	it('moves a markdown collection into sqlite', function (): void {
		$this->converter->convert('posts', 'markdown');
		$before = ($this->objects)();

		$report = $this->converter->convert('posts', 'sqlite');

		expect($report->converted)->toBe(3)->and($report->failed)->toBe([]);
		expect(($this->files)('md'))->toBe([]);
		expect(($this->objects)())->toBe($before);
	});

	it('keeps every object file when one object cannot be read, and leaves the format as it was', function (): void {
		file_put_contents(collectionPath('posts') . 'broken.json', '{not json');

		$report = $this->converter->convert('posts', 'sqlite');

		expect($report->failed)->toBe(['broken' => 'read'])->and($report->converted)->toBe(0);
		expect(($this->files)('json'))->toHaveCount(4);
		expect(($this->format)())->toBe('json');
		expect($this->fetcher->fetchObjectFromDisk('posts', 'one')->toArray()['title'])->toBe('One');
	});

	it('keeps every object file when one row does not read back the same', function (): void {
		// A row that differs is written again from its file, so this needs a
		// row that differs and a table that cannot be written: a converter
		// whose builder leaves both.
		$c       = $this->app->getContainer();
		$builder = new class($c->get(TotalCMS\Domain\Index\Service\IndexBuilder::class), $this->index) extends TotalCMS\Domain\Index\Service\IndexBuilder {
			/** @phpstan-ignore constructor.missingParentCall */
			public function __construct(private readonly TotalCMS\Domain\Index\Service\IndexBuilder $real, private readonly TotalCMS\Domain\Index\Repository\IndexRepository $index)
			{
			}

			public function buildIndex(string $collection): TotalCMS\Domain\Index\Data\IndexData
			{
				$built = $this->real->buildIndex($collection);
				$row   = $this->index->database($collection)->get('two');
				$this->index->database($collection)->upsert(['title' => 'Not what the file says'] + $row);
				// And the row cannot be put right: the table takes no writes.
				TotalCMS\Domain\Storage\Sqlite\CollectionDatabases::resetAll();
				chmod(indexPath($collection), 0444);
				array_map(unlink(...), glob(indexPath($collection) . '-*') ?: []);

				return $built;
			}
		};
		$converter = new CollectionFormatConverter(
			$c->get(CollectionFetcher::class),
			$c->get(TotalCMS\Domain\Collection\Repository\CollectionRepository::class),
			$c->get(TotalCMS\Domain\Object\Repository\ObjectRepository::class),
			$this->index,
			$builder,
			$c->get(TotalCMS\Domain\Collection\Service\CollectionFormatGuard::class),
			$c->get(TotalCMS\Domain\Object\Repository\ObjectFiles::class),
			new Psr\Log\NullLogger(),
		);

		$report = $converter->convert('posts', 'sqlite');

		expect($report->failed)->toBe(['two' => 'verify'])->and($report->converted)->toBe(0);
		expect(($this->files)('json'))->toHaveCount(3);
		expect(($this->format)())->toBe('json');
	});

	it('writes object files again when converting sqlite to json or markdown', function (string $to, string $ext): void {
		$this->converter->convert('posts', 'sqlite');
		$before = ($this->objects)();

		$report = $this->converter->convert('posts', $to);

		expect($report->converted)->toBe(3)->and($report->failed)->toBe([])->and($report->from)->toBe('sqlite');
		expect(($this->files)($ext))->toHaveCount(3);
		expect(($this->format)())->toBe($to);
		expect(($this->objects)())->toBe($before);
		// The rows stay: they are the copy of the files now.
		expect($this->index->database('posts')->ids())->toBe(['one', 'three', 'two']);
		expect($this->index->isBuilt('posts'))->toBeTrue();
	})->with([['json', 'json'], ['markdown', 'md']]);

	it('stays sqlite, with no object files, when one object cannot be written back', function (): void {
		$this->converter->convert('posts', 'sqlite');
		$before = ($this->objects)();
		// A folder where two.json would go: that file cannot be written.
		mkdir(collectionPath('posts') . 'two.json');

		$report = $this->converter->convert('posts', 'json');

		expect($report->failed)->toBe(['two' => 'write'])->and($report->converted)->toBe(0);
		expect(($this->format)())->toBe('sqlite');
		expect(array_filter(glob(collectionPath('posts') . '*.json') ?: [], 'is_file'))->toBe([]);
		expect(($this->objects)())->toBe($before);

		// Once the obstacle is gone the same command finishes the job.
		rmdir(collectionPath('posts') . 'two.json');
		expect($this->converter->convert('posts', 'json')->converted)->toBe(3);
		expect(($this->objects)())->toBe($before);
	});

	it('changes nothing on a dry run, in either direction', function (): void {
		$report = $this->converter->convert('posts', 'sqlite', dryRun: true);
		expect($report->dryRun)->toBeTrue()->and($report->converted)->toBe(3);
		expect(($this->files)('json'))->toHaveCount(3)->and(($this->format)())->toBe('json');

		$this->converter->convert('posts', 'sqlite');
		$report = $this->converter->convert('posts', 'json', dryRun: true);
		expect($report->converted)->toBe(3);
		expect(($this->files)('json'))->toBe([])->and(($this->format)())->toBe('sqlite');
	});

	it('refuses when the data folder fails the support check', function (): void {
		$c         = $this->app->getContainer();
		$converter = new CollectionFormatConverter(
			$c->get(CollectionFetcher::class),
			$c->get(TotalCMS\Domain\Collection\Repository\CollectionRepository::class),
			$c->get(TotalCMS\Domain\Object\Repository\ObjectRepository::class),
			$this->index,
			$c->get(TotalCMS\Domain\Index\Service\IndexBuilder::class),
			new TotalCMS\Domain\Collection\Service\CollectionFormatGuard(new TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck('/nonexistent/folder'), $this->index, $c->get(TotalCMS\Domain\Schema\Service\SchemaFetcher::class)),
			$c->get(TotalCMS\Domain\Object\Repository\ObjectFiles::class),
			new Psr\Log\NullLogger(),
		);

		expect(fn () => $converter->convert('posts', 'sqlite'))->toThrow(DomainException::class, 'could not');
		expect(($this->files)('json'))->toHaveCount(3)->and(($this->format)())->toBe('json');
	});

	it('keeps uploaded files, external code and the object\'s folder through a conversion', function (): void {
		mkdir(objectFilesPath('posts', 'one') . '/image', 0755, true);
		file_put_contents(objectFilesPath('posts', 'one') . '/image/photo.jpg', 'jpg');

		$this->converter->convert('posts', 'sqlite');
		expect(is_file(objectFilesPath('posts', 'one') . '/image/photo.jpg'))->toBeTrue();

		$this->converter->convert('posts', 'json');
		expect(is_file(objectFilesPath('posts', 'one') . '/image/photo.jpg'))->toBeTrue();
	});

	it('saves, lists and deletes as a sqlite collection after the conversion', function (): void {
		$this->converter->convert('posts', 'sqlite');
		$c = $this->app->getContainer();

		$c->get(ObjectSaver::class)->saveObject('posts', ['id' => 'four', 'title' => 'Four', 'content' => '<p>four</p>']);

		expect(($this->files)('json'))->toBe([]);
		expect($this->index->database('posts')->ids())->toBe(['four', 'one', 'three', 'two']);
		expect($c->get(TotalCMS\Domain\Collection\Repository\CollectionRepository::class)->fetchCollection('posts')->totalObjects)->toBe(4);
	});
});
