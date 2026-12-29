<?php

declare(strict_types=1);

use TotalCMS\Infrastructure\Filesystem\DirectorySwap;
use TotalCMS\Infrastructure\Filesystem\DirectorySwapException;

// An unpacked extension or theme takes the place of the installed copy, and
// the installed copy comes back when it cannot.

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('tcms-directory-swap');
	mkdir($this->dir . '/staged', 0755, true);
	file_put_contents($this->dir . '/staged/version.txt', 'new');
});

afterEach(function (): void {
	recursiveDelete($this->dir);
});

it('moves the new directory into an empty place', function (): void {
	DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/.backup');

	expect(file_get_contents($this->dir . '/live/version.txt'))->toBe('new');
	expect(is_dir($this->dir . '/staged'))->toBeFalse();
	expect(is_dir($this->dir . '/.backup'))->toBeFalse();
});

it('replaces the installed copy and leaves no backup behind', function (): void {
	mkdir($this->dir . '/live');
	file_put_contents($this->dir . '/live/version.txt', 'old');
	file_put_contents($this->dir . '/live/gone-in-new.txt', 'old');

	DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/.backup');

	expect(file_get_contents($this->dir . '/live/version.txt'))->toBe('new');
	expect(is_file($this->dir . '/live/gone-in-new.txt'))->toBeFalse();
	expect(is_dir($this->dir . '/.backup'))->toBeFalse();
});

it('keeps the installed copy out of the way while the new one moves in', function (): void {
	mkdir($this->dir . '/live');
	file_put_contents($this->dir . '/live/version.txt', 'old');
	$seen = null;

	DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/.backup', function (string $staged, string $target) use (&$seen): void {
		$seen = [is_dir($target), file_get_contents($this->dir . '/.backup/version.txt')];
		rename($staged, $target);
	});

	expect($seen)->toBe([false, 'old']);
});

it('puts the installed copy back when the new one cannot move in', function (): void {
	mkdir($this->dir . '/live');
	file_put_contents($this->dir . '/live/version.txt', 'old');
	$caught = null;

	try {
		DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/.backup', function (string $staged, string $target): void {
			mkdir($target);
			file_put_contents($target . '/half.txt', 'half a copy');

			throw new RuntimeException('disk full');
		});
	} catch (DirectorySwapException $e) {
		$caught = $e;
	}

	expect($caught?->getMessage())->toBe('disk full');
	expect($caught?->movedAside)->toBeTrue();
	expect($caught?->keptBackup)->toBeNull();
	expect(file_get_contents($this->dir . '/live/version.txt'))->toBe('old');
	expect(is_file($this->dir . '/live/half.txt'))->toBeFalse();
	expect(is_dir($this->dir . '/.backup'))->toBeFalse();
});

it('leaves nothing half-installed when there was no copy before', function (): void {
	$caught = null;

	try {
		DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/.backup', function (string $staged, string $target): void {
			mkdir($target);

			throw new RuntimeException('no');
		});
	} catch (DirectorySwapException $e) {
		$caught = $e;
	}

	expect($caught?->keptBackup)->toBeNull();
	expect(is_dir($this->dir . '/live'))->toBeFalse();
});

it('changes nothing when the installed copy cannot be moved aside', function (): void {
	mkdir($this->dir . '/live');
	file_put_contents($this->dir . '/live/version.txt', 'old');
	$caught = null;

	try {
		// The backup's folder does not exist, so the rename fails.
		DirectorySwap::replace($this->dir . '/staged', $this->dir . '/live', $this->dir . '/no-such-folder/.backup');
	} catch (DirectorySwapException $e) {
		$caught = $e;
	}

	expect($caught?->movedAside)->toBeFalse();
	expect(file_get_contents($this->dir . '/live/version.txt'))->toBe('old');
	expect(file_get_contents($this->dir . '/staged/version.txt'))->toBe('new');
});
