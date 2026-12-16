<?php

declare(strict_types=1);

use Intervention\Image\Drivers\Vips\Driver;
use TotalCMS\Domain\Media\Service\VipsSupport;

/*
 * libvips is loaded through FFI, and what goes wrong inside it is not an
 * error to catch. The one known case: with no language in the environment,
 * its message lookup asks macOS for the user's, and macOS ends a forked
 * process that does. Apache and PHP-FPM workers are forks with an empty
 * environment, so every request that loaded libvips got no response.
 */

beforeEach(function (): void {
	$this->saved = array_map(getenv(...), ['LC_ALL' => 'LC_ALL', 'LC_MESSAGES' => 'LC_MESSAGES', 'LANG' => 'LANG']);
});

afterEach(function (): void {
	foreach ($this->saved as $name => $value) {
		putenv($value === false ? $name : "{$name}={$value}");
	}
	VipsSupport::reset();
});

it('gives a process with no language one before libvips loads', function (): void {
	foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $name) {
		putenv($name);
	}

	VipsSupport::nameTheLanguage();

	// C is what a process with no language already is.
	expect(getenv('LANG'))->toBe('C');
});

it('leaves the language of a process that has one', function (string $name): void {
	foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $other) {
		putenv($other);
	}
	putenv("{$name}=de_DE.UTF-8");

	VipsSupport::nameTheLanguage();

	expect(getenv($name))->toBe('de_DE.UTF-8')
		->and($name === 'LANG' || getenv('LANG') === false)->toBeTrue();
})->with(['LC_ALL', 'LC_MESSAGES', 'LANG']);

it('names the language before it asks libvips anything', function (): void {
	foreach (['LC_ALL', 'LC_MESSAGES', 'LANG'] as $name) {
		putenv($name);
	}

	VipsSupport::isUsable();

	// Whether libvips is here or not, the process is safe to load it in. The
	// probe stops before this only where the extension or the driver is missing.
	if (extension_loaded('ffi') && class_exists(Driver::class)) {
		expect(getenv('LANG'))->toBe('C');
	} else {
		expect(VipsSupport::isUsable())->toBeFalse();
	}
});

it('writes nothing where libvips is not usable', function (): void {
	pretendVipsWrites(null);

	expect(VipsSupport::isUsable())->toBeFalse()
		->and(VipsSupport::canWrite('jxl'))->toBeFalse()
		->and(VipsSupport::canWrite('webp'))->toBeFalse();
});
