<?php

declare(strict_types=1);

use TotalCMS\Domain\JumpStart\Data\FileEntry;
use TotalCMS\Domain\JumpStart\Service\Import\DirectoryFileSource;
use TotalCMS\Domain\JumpStart\Service\Import\ZipFileSource;

// The `files` list of a JumpStart names files that travel beside it. A path
// in that list reaches the `files/` folder of its own zip or folder, and
// nothing else.

afterEach(function (): void {
	foreach (glob(sys_get_temp_dir() . '/tcms-filesource-*-' . getmypid() . '-*') ?: [] as $dir) {
		recursiveDelete($dir);
	}
});

describe('a file entry', function (): void {
	it('reads a line of the list', function (): void {
		$entry = FileEntry::fromArray([
			'collection' => 'drinks', 'id' => 'latte', 'property' => 'image',
			'file' => 'files/drinks/latte.jpg', 'meta' => ['alt' => 'A latte'],
		]);

		expect($entry->label())->toBe('drinks/latte/image');
		expect($entry->objectKey())->toBe('drinks/latte');
		expect($entry->name())->toBe('latte.jpg');
		expect($entry->subpath)->toBeNull();
		expect($entry->meta)->toBe(['alt' => 'A latte']);
	});

	it('takes a depot folder or a card child as the place inside the field', function (): void {
		$base = ['collection' => 'c', 'id' => 'i', 'property' => 'p', 'file' => 'files/a.pdf'];

		expect(FileEntry::fromArray($base + ['folder' => '/guides/2026/'])->subpath)->toBe('guides/2026');
		expect(FileEntry::fromArray($base + ['child' => 'image'])->subpath)->toBe('image');
		expect(FileEntry::fromArray($base + ['folder' => '../../etc'])->subpath)->toBe('etc');
		expect(FileEntry::fromArray($base + ['meta' => ['a', 'b']])->meta)->toBe([]);
	});

	it('refuses a line without its object or field', function (array $entry): void {
		expect(fn () => FileEntry::fromArray($entry))->toThrow(InvalidArgumentException::class);
	})->with([
		'no collection' => [['id' => 'i', 'property' => 'p', 'file' => 'files/a.jpg']],
		'no id'         => [['collection' => 'c', 'property' => 'p', 'file' => 'files/a.jpg']],
		'no property'   => [['collection' => 'c', 'id' => 'i', 'file' => 'files/a.jpg']],
		'no file'       => [['collection' => 'c', 'id' => 'i', 'property' => 'p']],
		'an id list'    => [['collection' => 'c', 'id' => ['i'], 'property' => 'p', 'file' => 'files/a.jpg']],
	]);

	it('accepts only a path that stays under files/', function (string $path, bool $safe): void {
		expect(FileEntry::isSafePath($path))->toBe($safe);
	})->with([
		['files/a.jpg', true],
		['files/deep/er/a.jpg', true],
		['files/..hidden.jpg', true],
		['a.jpg', false],
		['jumpstart.json', false],
		['files/', false],
		['files', false],
		['/files/a.jpg', false],
		['files/../a.jpg', false],
		['files/./a.jpg', false],
		['files//a.jpg', false],
		['files\\a.jpg', false],
		["files/a.jpg\0.php", false],
		['../files/a.jpg', false],
	]);
});

describe('a zip as the source of files', function (): void {
	it('answers for the files folder beside the definition, at the root or in one folder', function (string $prefix): void {
		$zip = buildTestZip([
			$prefix . 'jumpstart.json'  => '{}',
			$prefix . 'files/a.txt'     => 'alpha',
			$prefix . 'files/sub/'      => null,
			$prefix . 'files/sub/b.txt' => 'beta!',
			'files-elsewhere/c.txt'     => 'no',
		], 'tcms-filesource');
		$source = new ZipFileSource($zip, $prefix);
		$target = dirname($zip) . '/out.txt';

		expect($source->size('files/a.txt'))->toBe(5);
		expect($source->size('files/sub/b.txt'))->toBe(5);
		expect($source->size('files/sub'))->toBeNull();
		expect($source->size('files/missing.txt'))->toBeNull();
		expect($source->size('jumpstart.json'))->toBeNull();
		expect($source->size('files/../jumpstart.json'))->toBeNull();

		expect($source->copyTo('files/sub/b.txt', $target))->toBeTrue();
		expect(file_get_contents($target))->toBe('beta!');
		expect($source->copyTo('files/missing.txt', $target))->toBeFalse();
		expect($source->copyTo('jumpstart.json', $target))->toBeFalse();
	})->with(['at the root' => [''], 'in a folder' => ['kit/']]);

	it('answers for nothing when the file is not a zip', function (): void {
		$dir = tcmsTestTempDir('tcms-filesource');
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/not.zip', 'plain text');

		expect(new ZipFileSource($dir . '/not.zip')->size('files/a.txt'))->toBeNull();
		expect(new ZipFileSource($dir . '/absent.zip')->copyTo('files/a.txt', $dir . '/out'))->toBeFalse();
	});
});

describe('a folder as the source of files', function (): void {
	beforeEach(function (): void {
		$this->dir = tcmsTestTempDir('tcms-filesource');
		mkdir($this->dir . '/kit/files/sub', 0755, true);
		file_put_contents($this->dir . '/kit/jumpstart.json', '{}');
		file_put_contents($this->dir . '/kit/files/a.txt', 'alpha');
		file_put_contents($this->dir . '/kit/files/sub/b.txt', 'beta!');
		file_put_contents($this->dir . '/secret.txt', 'secret');
	});

	it('answers for the files folder and copies without touching the original', function (): void {
		$source = new DirectoryFileSource($this->dir . '/kit');
		$target = $this->dir . '/out.txt';

		expect($source->size('files/a.txt'))->toBe(5);
		expect($source->size('files/sub'))->toBeNull();
		expect($source->size('files/missing.txt'))->toBeNull();
		expect($source->size('jumpstart.json'))->toBeNull();
		expect($source->copyTo('files/sub/b.txt', $target))->toBeTrue();
		expect(file_get_contents($target))->toBe('beta!');
		expect(file_get_contents($this->dir . '/kit/files/sub/b.txt'))->toBe('beta!');
	});

	it('follows no link out of the folder', function (): void {
		symlink($this->dir . '/secret.txt', $this->dir . '/kit/files/link.txt');
		symlink($this->dir, $this->dir . '/kit/files/up');
		$source = new DirectoryFileSource($this->dir . '/kit');

		expect($source->size('files/link.txt'))->toBeNull();
		expect($source->size('files/up/secret.txt'))->toBeNull();
		expect($source->copyTo('files/link.txt', $this->dir . '/out.txt'))->toBeFalse();
		expect(new DirectoryFileSource($this->dir . '/nowhere')->size('files/a.txt'))->toBeNull();
	});
});
