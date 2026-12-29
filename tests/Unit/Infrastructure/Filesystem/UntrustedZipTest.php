<?php

declare(strict_types=1);

use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Infrastructure\Filesystem\UnsafeZipException;
use TotalCMS\Infrastructure\Filesystem\UntrustedZip;

// One reader for a zip nobody trusts. Extensions, themes, packages and
// JumpStart files all open theirs through it, so a rule about an entry's name
// is written once.

/** A zip holding one entry that claims to be a symlink. */
function zipWithLink(): string
{
	$dir = tcmsTestTempDir('tcms-untrusted-zip');
	mkdir($dir, 0755, true);
	$path = $dir . '/archive.zip';
	$zip  = new ZipArchive();
	$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
	$zip->addFromString('readme.txt', 'hello');
	$zip->addFromString('link', '/etc/passwd');
	// S_IFLNK | 0777, shifted into the high 16 bits where libzip keeps unix mode.
	$zip->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
	$zip->close();

	return $path;
}

describe('opening', function (): void {
	it('tells a zip from another file by its first bytes', function (): void {
		$zip = buildTestZip(['a.txt' => 'a'], 'tcms-untrusted-zip');
		$dir = dirname($zip);
		file_put_contents($dir . '/plain.json', '{"name":"Kit"}');

		expect(UntrustedZip::isZip($zip))->toBeTrue();
		expect(UntrustedZip::isZip($dir . '/plain.json'))->toBeFalse();
		expect(UntrustedZip::isZip($dir . '/gone.zip'))->toBeFalse();
		expect(UntrustedZip::startsAsZip("PK\x03\x04rest"))->toBeTrue();
		expect(UntrustedZip::startsAsZip('{"na'))->toBeFalse();
	});

	it('refuses a file that is not a zip', function (): void {
		$dir = tcmsTestTempDir('tcms-untrusted-zip');
		mkdir($dir, 0755, true);
		file_put_contents($dir . '/archive.zip', 'this is not a zip');

		expect(fn () => UntrustedZip::open($dir . '/archive.zip'))->toThrow(UnsafeZipException::class, 'not a zip');
	});
});

describe('entries', function (): void {
	it('lists what the zip holds with sizes, without what macOS adds', function (): void {
		$zip = UntrustedZip::open(buildTestZip([
			'kit/'                  => null,
			'kit/jumpstart.json'    => '{}',
			'kit/files/a.txt'       => 'hello',
			'kit/.DS_Store'         => 'x',
			'__MACOSX/kit/._a.txt'  => 'x',
		], 'tcms-untrusted-zip'));

		expect($zip->entries(100))->toBe([
			['name' => 'kit/', 'size' => 0],
			['name' => 'kit/jumpstart.json', 'size' => 2],
			['name' => 'kit/files/a.txt', 'size' => 5],
		]);
		expect($zip->names(100))->toBe(['kit/', 'kit/jumpstart.json', 'kit/files/a.txt']);
		$zip->close();
	});

	it('refuses a name that could leave the folder it is unpacked into', function (string $name): void {
		$zip = UntrustedZip::open(buildTestZip(['ok.txt' => 'ok', $name => 'x'], 'tcms-untrusted-zip'));

		expect(fn () => $zip->entries(100))->toThrow(UnsafeZipException::class, 'unsafe path');
	})->with([
		'a step up'       => ['../evil.php'],
		'a step up inside' => ['a/../../evil.php'],
		'an absolute path' => ['/etc/passwd'],
		'a backslash'     => ['src\\..\\evil.php'],
	]);

	it('refuses an unsafe name even among what macOS adds', function (): void {
		$zip = UntrustedZip::open(buildTestZip(['ok.txt' => 'ok', '__MACOSX/../../evil' => 'x'], 'tcms-untrusted-zip'));

		expect(fn () => $zip->entries(100))->toThrow(UnsafeZipException::class, 'unsafe path');
	});

	it('refuses a symlink', function (): void {
		$zip = UntrustedZip::open(zipWithLink());

		expect(fn () => $zip->entries(100))->toThrow(UnsafeZipException::class, 'symlink');
	});

	it('refuses more entries than the caller allows', function (): void {
		$zip = UntrustedZip::open(buildTestZip(['a' => '1', 'b' => '2', 'c' => '3'], 'tcms-untrusted-zip'));

		expect(fn () => $zip->entries(2))->toThrow(UnsafeZipException::class, 'the limit is 2');
		expect($zip->entries(3))->toHaveCount(3);
	});
});

describe('finding a file', function (): void {
	it('finds it at the root or inside one top-level folder, and nowhere deeper', function (): void {
		expect(UntrustedZip::folderOf(['jumpstart.json', 'files/a.txt'], 'jumpstart.json'))->toBe('');
		expect(UntrustedZip::folderOf(['kit/', 'kit/jumpstart.json'], 'jumpstart.json'))->toBe('kit/');
		expect(UntrustedZip::folderOf(['a/b/jumpstart.json'], 'jumpstart.json'))->toBeNull();
		expect(UntrustedZip::folderOf(['readme.txt'], 'jumpstart.json'))->toBeNull();
	});

	it('gives every place it sits, so a caller can refuse two', function (): void {
		expect(UntrustedZip::foldersOf(['extension.json', 'other/extension.json'], 'extension.json'))->toBe(['', 'other/']);
	});
});

describe('reading and unpacking', function (): void {
	it('reads an entry up to a size limit', function (): void {
		$zip = UntrustedZip::open(buildTestZip(['small.json' => '{"a":1}', 'big.json' => str_repeat('x', 200)], 'tcms-untrusted-zip'));

		expect($zip->read('small.json', 100))->toBe('{"a":1}');
		expect(fn () => $zip->read('big.json', 100))->toThrow(UnsafeZipException::class, 'too large');
		expect(fn () => $zip->read('gone.json', 100))->toThrow(UnsafeZipException::class, 'gone.json');
	});

	it('streams one entry to the path the caller built', function (): void {
		$path = buildTestZip(['kit/pages/home.twig' => '<h1>Home</h1>'], 'tcms-untrusted-zip');
		$zip  = UntrustedZip::open($path);
		$out  = dirname($path) . '/out/pages/home.twig';

		$zip->extract('kit/pages/home.twig', $out);

		expect(file_get_contents($out))->toBe('<h1>Home</h1>');
		expect(fileperms($out) & 0777)->toBe(0644);
	});

	it('says so when the entry cannot be written', function (): void {
		$path = buildTestZip(['a.txt' => 'a'], 'tcms-untrusted-zip');
		$zip  = UntrustedZip::open($path);
		file_put_contents(dirname($path) . '/blocker', 'a file where a folder is needed');

		$caught = null;

		try {
			$zip->extract('a.txt', dirname($path) . '/blocker/a.txt');
		} catch (UnsafeZipException $e) {
			$caught = $e;
		}

		expect($caught?->writeFailed)->toBeTrue();
	});
});

describe('FileUtils::deleteTree', function (): void {
	it('deletes a folder with everything in it, and removes a link without following it', function (): void {
		$dir = tcmsTestTempDir('tcms-delete-tree');
		mkdir($dir . '/tree/sub', 0755, true);
		mkdir($dir . '/kept', 0755, true);
		file_put_contents($dir . '/tree/sub/a.txt', 'a');
		file_put_contents($dir . '/kept/b.txt', 'b');
		symlink($dir . '/kept', $dir . '/tree/link');

		FileUtils::deleteTree($dir . '/tree');

		expect(is_dir($dir . '/tree'))->toBeFalse();
		expect(file_get_contents($dir . '/kept/b.txt'))->toBe('b');
	});

	it('does nothing for a folder that is not there', function (): void {
		FileUtils::deleteTree(sys_get_temp_dir() . '/tcms-no-such-folder-' . bin2hex(random_bytes(4)));

		expect(true)->toBeTrue();
	});
});
