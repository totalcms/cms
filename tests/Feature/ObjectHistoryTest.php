<?php

declare(strict_types=1);

use TotalCMS\Domain\Activity\Data\ActivityEntry;
use TotalCMS\Domain\Activity\Repository\ActivityRepository;
use TotalCMS\Domain\Backup\Service\ObjectHistory;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Property\Service\SaverFactory;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Support\Config;

/*
 * An object's history as the Backups utility reads it, through the real
 * container: real snapshots written by real saves, compared with the real
 * schema.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'articles', 'type' => 'object', 'properties' => [
		'id'      => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id'],
		'title'   => ['type' => 'string', 'field' => 'text', 'label' => 'Title'],
		'price'   => ['type' => 'number', 'field' => 'number', 'label' => 'Price'],
		'cover'   => ['$ref' => 'https://www.totalcms.co/schemas/properties/image.json', 'field' => 'image', 'label' => 'Cover'],
		'secret'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/password.json', 'field' => 'password', 'label' => 'Password'],
	], 'index' => ['id', 'title']]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'articles', 'name' => 'Articles', 'schema' => 'articles']);
	$this->c->get(ObjectSaver::class)->saveObject('articles', ['id' => 'one', 'title' => 'Autumn Sale', 'price' => 49, 'secret' => 'first password']);

	$this->history = $this->c->get(ObjectHistory::class);

	$this->update = function (array $fields): void {
		$record = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('articles', 'one')->toArray();
		$this->c->get(ObjectUpdater::class)->updateObject('articles', 'one', $fields + $record);
	};

	$this->upload = function (string $name, string $fixture = 'test-image.jpg'): void {
		$dir = tcmsTestTempDir('object-history');
		is_dir($dir) || mkdir($dir, 0755, true);
		copy(testData($fixture), "{$dir}/{$name}");
		$this->c->get(SaverFactory::class)->generateSaverService('articles', 'cover', 'one')->save('articles', 'one', 'cover', "{$dir}/{$name}");
	};
});

test('an object that was never changed has no history', function (): void {
	expect($this->history->entries('articles', 'one'))->toBe([])
		->and($this->history->isLive('articles', 'one'))->toBeTrue()
		->and($this->history->entries('articles', 'nobody'))->toBe([]);
});

test('each entry says which fields the change touched, newest first', function (): void {
	($this->update)(['title' => 'Winter Sale']);
	($this->update)(['price' => 39, 'title' => 'Winter Sale!']);

	$entries = $this->history->entries('articles', 'one');

	expect(array_column($entries, 'changed'))->toBe([['Title', 'Price'], ['Title']])
		->and(array_column($entries, 'event'))->toBe(['changed', 'changed'])
		->and($entries[0]['file'])->toMatch('/^one-\d{8}-\d{6}(-\d+)?\.json$/')
		->and($entries[0]['at'])->toMatch('/^\d{4}-\d\d-\d\dT/');
});

test('each entry carries what its change did, for a list that can be read without opening it', function (): void {
	($this->update)(['title' => 'Winter Sale']);
	($this->update)(['price' => 39, 'secret' => 'second password']);

	$entries = $this->history->entries('articles', 'one');
	$line    = fn (array $c): string => "{$c['label']} ({$c['kind']}): {$c['before']} → {$c['after']}";

	expect(array_map($line, $entries[1]['summary']))->toBe(['Title (text): Autumn Sale → Winter Sale'])
		// A password is named and never shown, here as anywhere.
		->and(array_map($line, $entries[0]['summary']))->toBe(['Price (text): 49 → 39', 'Password (secret):  → '])
		->and(json_encode($entries))->not->toContain('$2y$');
});

test('an entry that replaced an image says which of its pictures can be shown', function (): void {
	$config          = $this->c->get(Config::class);
	$config->backups = ['keepImages' => 1] + $config->backups;
	($this->upload)('hero.jpg');
	($this->upload)('banner.jpg', 'image-exif.jpg');

	$change = $this->history->entries('articles', 'one')[0]['summary'][0];

	expect($change)->toMatchArray(['kind' => 'file', 'label' => 'Cover', 'before' => 'hero.jpg', 'beforePicture' => true, 'after' => 'banner.jpg', 'afterPicture' => true]);
});

test('a changed text carries its marked words: cut around the change for the history, in full for the comparison and the preview', function (): void {
	($this->update)(['title' => 'The annual report for the northern region was approved by the board']);
	($this->update)(['title' => 'The annual report for the southern region was approved by the board']);

	$entry   = $this->history->entries('articles', 'one')[0];
	$change  = $this->history->changes('articles', 'one', $entry['file'])[0];
	$preview = $this->history->preview('articles', 'one', $entry['file'])['changes'][0];
	$whole   = fn (array $parts): string => implode('', array_column($parts, 'text'));

	expect($entry['summary'][0]['brief']['after'])->toContain(['text' => 'southern', 'changed' => true])
		->and($whole($entry['summary'][0]['brief']['after']))->toStartWith('…')
		->and($change['beforeParts'])->toContain(['text' => 'northern', 'changed' => true])
		->and($change['afterParts'])->toContain(['text' => 'southern', 'changed' => true])
		->and($whole($change['afterParts']))->toBe($change['after'])
		// The preview runs the other way: from now to the snapshot.
		->and($preview['afterParts'])->toContain(['text' => 'northern', 'changed' => true]);
});

describe('versions', function (): void {
	test('an object that was never changed has none to show', function (): void {
		expect($this->history->versions('articles', 'one'))->toBe([]);
	});

	test('are the states the object has been in, newest first: the current one, then each earlier one with the snapshot that restores it', function (): void {
		($this->update)(['title' => 'Winter Sale']);
		($this->update)(['price' => 39]);

		$entries  = $this->history->entries('articles', 'one');
		$versions = $this->history->versions('articles', 'one');

		expect($versions)->toHaveCount(3)
			// The current version: made by the newest change, and nothing restores it.
			->and($versions[0])->toMatchArray(['current' => true, 'file' => null, 'savedAt' => $entries[0]['at'], 'compare' => $entries[0]['file'], 'changed' => ['Price'], 'until' => null, 'ended' => null])
			// The one before: the newest snapshot holds it, and the change before made it.
			->and($versions[1])->toMatchArray(['current' => false, 'file' => $entries[0]['file'], 'savedAt' => $entries[1]['at'], 'compare' => $entries[1]['file'], 'changed' => ['Title'], 'until' => $entries[0]['at'], 'ended' => 'replaced'])
			// The earliest kept: nothing says when it was saved or what that save did.
			->and($versions[2])->toMatchArray(['current' => false, 'file' => $entries[1]['file'], 'savedAt' => null, 'compare' => null, 'changed' => [], 'summary' => [], 'until' => $entries[1]['at'], 'ended' => 'replaced'])
			->and($versions[1]['summary'][0])->toMatchArray(['label' => 'Title', 'before' => 'Autumn Sale', 'after' => 'Winter Sale']);
	});

	test('a deleted object has no current version: the newest is its final state, and says it ended in a delete', function (): void {
		($this->update)(['title' => 'Winter Sale']);
		$this->c->get(ObjectRemover::class)->deleteObject('articles', 'one');

		$entries  = $this->history->entries('articles', 'one');
		$versions = $this->history->versions('articles', 'one');

		expect($versions)->toHaveCount(2)
			->and($versions[0])->toMatchArray(['current' => false, 'file' => $entries[0]['file'], 'savedAt' => $entries[1]['at'], 'compare' => $entries[1]['file'], 'changed' => ['Title'], 'until' => $entries[0]['at'], 'ended' => 'deleted'])
			->and($versions[1])->toMatchArray(['file' => $entries[1]['file'], 'savedAt' => null, 'ended' => 'replaced']);
	});
});

test('an object is called by its title: the one it has now, or the one it had when it was deleted', function (): void {
	expect($this->history->title('articles', 'one'))->toBe('Autumn Sale');

	($this->update)(['title' => 'Winter Sale']);
	expect($this->history->title('articles', 'one'))->toBe('Winter Sale');

	$this->c->get(ObjectRemover::class)->deleteObject('articles', 'one');
	expect($this->history->title('articles', 'one'))->toBe('Winter Sale')
		->and($this->history->title('articles', 'nobody'))->toBe('');
});

test('opening an entry shows each field before and after that change', function (): void {
	($this->update)(['title' => 'Winter Sale']);
	($this->update)(['price' => 39]);

	$entries = $this->history->entries('articles', 'one');
	$older   = $this->history->changes('articles', 'one', $entries[1]['file']);
	$newer   = $this->history->changes('articles', 'one', $entries[0]['file']);

	expect(array_map(fn (array $c): string => "{$c['label']}: {$c['before']} → {$c['after']}", $older))->toBe(['Title: Autumn Sale → Winter Sale'])
		->and(array_map(fn (array $c): string => "{$c['label']}: {$c['before']} → {$c['after']}", $newer))->toBe(['Price: 49 → 39'])
		->and($this->history->changes('articles', 'one', 'one-19990101-000000.json'))->toBe([]);
});

test('a changed password is named and never shown', function (): void {
	($this->update)(['secret' => 'second password']);

	$entries = $this->history->entries('articles', 'one');
	$changes = $this->history->changes('articles', 'one', $entries[0]['file']);

	expect($entries[0]['changed'])->toBe(['Password'])
		->and($changes[0])->toMatchArray(['kind' => 'secret', 'before' => '', 'after' => ''])
		->and(json_encode([$entries, $changes]))->not->toContain('$2y$');
});

test('a replaced image says whether the old one can still be had', function (bool $kept, string $state): void {
	if ($kept) {
		$config          = $this->c->get(Config::class);
		$config->backups = ['keepImages' => 1] + $config->backups;
	}
	($this->upload)('hero.jpg');
	($this->upload)('banner.jpg', 'image-exif.jpg');

	$entries = $this->history->entries('articles', 'one');
	$change  = $this->history->changes('articles', 'one', $entries[0]['file'])[0];

	expect($change)->toMatchArray(['kind' => 'file', 'label' => 'Cover', 'before' => 'hero.jpg', 'after' => 'banner.jpg', 'beforeState' => $state]);
})->with([
	'kept'     => [true, 'kept'],
	'not kept' => [false, 'gone'],
]);

test('a replaced image says which side has a picture to show', function (bool $kept, bool $before): void {
	if ($kept) {
		$config          = $this->c->get(Config::class);
		$config->backups = ['keepImages' => 1] + $config->backups;
	}
	($this->upload)('hero.jpg');
	($this->upload)('banner.jpg', 'image-exif.jpg');

	$entries = $this->history->entries('articles', 'one');
	$change  = $this->history->changes('articles', 'one', $entries[0]['file'])[0];

	// The new picture is the one in the field. The old one can only be shown
	// when it was kept.
	expect($change)->toMatchArray(['before' => 'hero.jpg', 'beforePicture' => $before, 'after' => 'banner.jpg', 'afterPicture' => true]);
})->with([
	'kept'     => [true, true],
	'not kept' => [false, false],
]);

test('the restore preview has the pictures too: the one in the field now and the kept one coming back', function (): void {
	$config          = $this->c->get(Config::class);
	$config->backups = ['keepImages' => 1] + $config->backups;
	($this->upload)('hero.jpg');
	($this->upload)('banner.jpg', 'image-exif.jpg');
	$file = $this->history->entries('articles', 'one')[0]['file'];

	$change = $this->history->preview('articles', 'one', $file)['changes'][0];

	expect($change)->toMatchArray(['before' => 'banner.jpg', 'beforePicture' => true, 'after' => 'hero.jpg', 'afterPicture' => true]);
});

describe('preview', function (): void {
	test('says what a restore would change, from now to the snapshot', function (): void {
		($this->update)(['title' => 'Winter Sale']);
		($this->update)(['price' => 39]);
		$oldest = $this->history->entries('articles', 'one')[1]['file'];

		$preview = $this->history->preview('articles', 'one', $oldest);

		expect(array_map(fn (array $c): string => "{$c['label']}: {$c['before']} → {$c['after']}", $preview['changes']))->toBe(['Title: Winter Sale → Autumn Sale', 'Price: 39 → 49'])
			->and($preview)->toMatchArray(['live' => true, 'back' => [], 'lost' => [], 'passwordKept' => false]);
	});

	test('for one field, says only what that field would do', function (): void {
		($this->update)(['title' => 'Winter Sale', 'price' => 39]);
		$file = $this->history->entries('articles', 'one')[0]['file'];

		expect(array_column($this->history->preview('articles', 'one', $file, 'price')['changes'], 'label'))->toBe(['Price']);
	});

	test('names the files that would come back and those that cannot', function (bool $kept, array $back, array $lost): void {
		if ($kept) {
			$config          = $this->c->get(Config::class);
			$config->backups = ['keepImages' => 1] + $config->backups;
		}
		($this->upload)('hero.jpg');
		($this->upload)('banner.jpg', 'image-exif.jpg');
		$file = $this->history->entries('articles', 'one')[0]['file'];

		$preview = $this->history->preview('articles', 'one', $file);

		expect(array_column($preview['back'], 'name'))->toBe($back)
			->and(array_column($preview['lost'], 'name'))->toBe($lost);
	})->with([
		'kept'     => [true, ['hero.jpg'], []],
		'not kept' => [false, [], ['hero.jpg']],
	]);

	test('a password the snapshot would change is left as it is now, and the preview says so', function (): void {
		($this->update)(['secret' => 'second password', 'title' => 'Winter Sale']);
		$file = $this->history->entries('articles', 'one')[0]['file'];

		$preview = $this->history->preview('articles', 'one', $file);

		expect($preview['passwordKept'])->toBeTrue()
			->and(array_column($preview['changes'], 'label'))->toBe(['Title']);
	});

	test('for a deleted object it lists what comes back: every field the snapshot holds, and never a secret', function (): void {
		($this->update)(['title' => 'Winter Sale']);
		$this->c->get(ObjectRemover::class)->deleteObject('articles', 'one');
		$file = $this->history->entries('articles', 'one')[0]['file'];

		$preview = $this->history->preview('articles', 'one', $file);
		$values  = array_column($preview['values'], 'after', 'label');

		expect($preview['live'])->toBeFalse()
			->and($preview['changes'])->toBe([])
			->and($values)->toMatchArray(['Title' => 'Winter Sale', 'Price' => '49'])
			->and(array_filter($preview['values'], fn (array $value): bool => $value['kind'] === 'secret' && $value['after'] !== ''))->toBe([]);
	});

	test('a snapshot that cannot be read has no preview', function (): void {
		expect($this->history->preview('articles', 'one', 'one-19990101-000000.json'))->toBeNull();
	});
});

test('a collection lists its changed objects that are still there: the newest change first, never a deleted or an untouched one', function (): void {
	$save = $this->c->get(ObjectSaver::class);
	$save->saveObject('articles', ['id' => 'untouched', 'title' => 'Never edited']);
	$save->saveObject('articles', ['id' => 'gone', 'title' => 'To delete']);
	$this->c->get(ObjectRemover::class)->deleteObject('articles', 'gone');
	($this->update)(['title' => 'Winter Sale']);
	($this->update)(['price' => 39]);

	$changed = $this->history->changed('articles');
	$entries = $this->history->entries('articles', 'one');

	expect($changed)->toBe([['id' => 'one', 'at' => $entries[0]['at'], 'file' => $entries[0]['file'], 'snapshots' => 2]])
		->and($this->history->describe('articles', 'one', $changed[0]['file'], $changed[0]['at'], false)['title'])->toBe('Winter Sale')
		->and($this->history->changed('nothing-here'))->toBe([]);
});

describe('a deleted object', function (): void {
	beforeEach(function (): void {
		($this->update)(['title' => 'Winter Sale']);
		$this->c->get(ObjectRemover::class)->deleteObject('articles', 'one');
	});

	test('keeps its history, with its final state on top', function (): void {
		$entries = $this->history->entries('articles', 'one');

		expect($this->history->isLive('articles', 'one'))->toBeFalse()
			->and(array_column($entries, 'event'))->toBe(['deleted', 'changed'])
			->and($entries[0]['changed'])->toBe([])
			// The change before the delete still reads against the state that followed it.
			->and($entries[1]['changed'])->toBe(['Title'])
			->and($this->history->changes('articles', 'one', $entries[0]['file']))->toBe([]);
	});

	test('is listed among the collection\'s deleted objects, with a name from its final state', function (): void {
		$this->c->get(ObjectSaver::class)->saveObject('articles', ['id' => 'still-here', 'title' => 'Live']);
		$this->c->get(ObjectUpdater::class)->updateObject('articles', 'still-here', ['id' => 'still-here', 'title' => 'Live, edited']);

		$deleted = $this->history->deleted('articles');

		expect(array_column($deleted, 'id'))->toBe(['one'])
			->and($deleted[0]['snapshots'])->toBe(2)
			->and($this->history->describe('articles', 'one', $deleted[0]['file'], $deleted[0]['at'])['title'])->toBe('Winter Sale')
			->and($this->history->deleted('nothing-here'))->toBe([]);
	});

	test('previews as coming back whole', function (): void {
		$file = $this->history->entries('articles', 'one')[0]['file'];

		expect($this->history->preview('articles', 'one', $file))->toMatchArray(['live' => false, 'changes' => []]);
	});
});

test('who made a change comes from the activity log entry of the same moment', function (): void {
	($this->update)(['title' => 'Winter Sale']);
	$at = $this->history->entries('articles', 'one')[0]['at'];

	// Whatever the save itself logged, a signed-in editor's entry at that moment is the one shown.
	$log = $this->c->get(ActivityRepository::class);
	$log->prune(PHP_INT_MAX);
	$log->record(new ActivityEntry(event: CoreEvent::OBJECT_UPDATED, actorKind: 'user', userId: 'joe', authCollection: 'auth', collection: 'articles', objectId: 'one', createdAt: (int)strtotime($at)));
	$log->record(new ActivityEntry(event: CoreEvent::OBJECT_UPDATED, actorKind: 'user', userId: 'sam', authCollection: 'auth', collection: 'articles', objectId: 'one', createdAt: (int)strtotime($at) - 3600));
	$log->record(new ActivityEntry(event: CoreEvent::OBJECT_UPDATED, actorKind: 'user', userId: 'amy', authCollection: 'auth', collection: 'articles', objectId: 'two', createdAt: (int)strtotime($at)));

	expect($this->history->entries('articles', 'one')[0]['who'])->toBe('auth/joe');

	$log->prune(PHP_INT_MAX);

	expect($this->history->entries('articles', 'one')[0]['who'])->toBe('');
});
