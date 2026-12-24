<?php

declare(strict_types=1);

use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;

// A JumpStart on disk is a JSON file, or a zip with jumpstart.json and the
// files of its objects. Both read to the same definition.

beforeEach(function (): void {
	$this->dir = sys_get_temp_dir() . '/tcms-jumpstart-file-' . getmypid() . '-' . uniqid();
	mkdir($this->dir);
	$this->zip = function (array $entries): string {
		$path = $this->dir . '/' . uniqid() . '.zip';
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE);
		foreach ($entries as $name => $content) {
			$zip->addFromString($name, $content);
		}
		$zip->close();

		return $path;
	};
});

afterEach(function (): void {
	recursiveDelete($this->dir);
});

it('reads a JSON file as a definition with no files', function (): void {
	$path = $this->dir . '/site.json';
	file_put_contents($path, '{"name":"Site","objects":[]}');

	expect(JumpStartFile::isZip($path))->toBeFalse();
	expect(JumpStartFile::read($path))->toBe(['definition' => ['name' => 'Site', 'objects' => []], 'files' => null]);
});

it('reads a zip with jumpstart.json at its root, and hands on its files', function (): void {
	$path = ($this->zip)(['jumpstart.json' => '{"name":"Zipped"}', 'files/a/b.txt' => 'hello']);
	$read = JumpStartFile::read($path);

	expect(JumpStartFile::isZip($path))->toBeTrue();
	expect($read['definition'])->toBe(['name' => 'Zipped']);
	expect($read['files'])->toBeInstanceOf(FileSource::class);
	expect($read['files']->size('files/a/b.txt'))->toBe(5);
});

it('reads a zip that was made from a folder, past what macOS adds', function (): void {
	$path = ($this->zip)([
		'__MACOSX/jumpstart.json' => 'not it',
		'kit/jumpstart.json'      => '{"name":"Folder"}',
		'kit/files/one.txt'       => 'one',
	]);
	$read = JumpStartFile::read($path);

	expect($read['definition'])->toBe(['name' => 'Folder']);
	expect($read['files']->size('files/one.txt'))->toBe(3);
});

it('says what is wrong with a file it cannot read', function (Closure $make, string $message): void {
	expect(fn () => JumpStartFile::read($make->call($this)))->toThrow(RuntimeException::class, $message);
})->with([
	'no such file'        => [fn (): string => $this->dir . '/gone.json', 'Jumpstart file not found'],
	'a zip of other things' => [fn (): string => ($this->zip)(['readme.txt' => 'hi']), 'no jumpstart.json'],
	'jumpstart.json too deep' => [fn (): string => ($this->zip)(['a/b/jumpstart.json' => '{}']), 'no jumpstart.json'],
	'broken JSON'         => [function (): string {
		file_put_contents($this->dir . '/bad.json', '{"name":');

		return $this->dir . '/bad.json';
	}, 'Invalid JSON in jumpstart file'],
	'JSON that is a list' => [function (): string {
		file_put_contents($this->dir . '/list.json', '["a","b"]');

		return $this->dir . '/list.json';
	}, 'must be an object'],
	'broken JSON in a zip' => [fn (): string => ($this->zip)(['jumpstart.json' => 'nope']), 'Invalid JSON in jumpstart file'],
]);
