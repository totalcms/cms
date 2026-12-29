<?php

declare(strict_types=1);

use TotalCMS\Domain\ImageWorks\Render\Service\PictureCandidates;
use TotalCMS\Domain\Media\Service\ImagickSupport;
use TotalCMS\Domain\Media\Service\VipsSupport;
use TotalCMS\Support\Config;

function pictureCandidatesConfig(array $imageworks): Config
{
	$config             = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->imageworks = $imageworks;

	return $config;
}

test('widths drop sizes wider than the image and add the image width', function (): void {
	$list = [480, 768, 1024, 1440, 1920];

	expect(PictureCandidates::widths($list, ['width' => 1600, 'height' => 900], []))->toBe([480, 768, 1024, 1440, 1600]);
	expect(PictureCandidates::widths($list, ['width' => 1000, 'height' => 900], []))->toBe([480, 768, 1000]);
});

test('a base w caps the widths', function (): void {
	expect(PictureCandidates::widths([480, 768, 1024], ['width' => 1600, 'height' => 900], ['w' => 800]))->toBe([480, 768]);
});

test('an unknown source width uses the list as given', function (): void {
	expect(PictureCandidates::widths([768, 480], ['width' => 0], []))->toBe([480, 768]);
});

test('formats add native once', function (): void {
	expect(PictureCandidates::formats(['avif', 'webp'], ['name' => 'a.jpg']))->toBe(['avif', 'webp', 'jpg']);
	expect(PictureCandidates::formats(['avif', 'webp', 'jpg'], ['name' => 'a.jpg']))->toBe(['avif', 'webp', 'jpg']);
});

test('gif images get only their own format', function (): void {
	expect(PictureCandidates::formats(['avif', 'webp'], ['name' => 'a.gif']))->toBe(['gif']);
});

test('nativeFormat falls back to jpg', function (): void {
	expect(PictureCandidates::nativeFormat(['name' => 'a.PNG']))->toBe('png');
	expect(PictureCandidates::nativeFormat(['name' => 'a.tiff']))->toBe('jpg');
});

test('settings merge options over imageworks.picture over defaults', function (): void {
	expect(PictureCandidates::settings(null))->toBe(PictureCandidates::DEFAULTS);

	$config = pictureCandidatesConfig(['picture' => ['widths' => [300, 600], 'sizes' => '50vw']]);
	expect(PictureCandidates::settings($config, ['formats' => ['WEBP', 'bogus'], 'sizes' => '10vw']))->toBe([
		'widths'  => [300, 600],
		'formats' => ['webp'],
		'sizes'   => '10vw',
	]);
});

describe('JPEG XL in picture()', function (): void {
	afterEach(function (): void {
		ImagickSupport::reset();
		VipsSupport::reset();
	});

	test('is offered when the server can write it', function (array $imagick, ?array $vips): void {
		pretendImagickWrites($imagick);
		pretendVipsWrites($vips);

		expect(PictureCandidates::formats(['jxl', 'avif', 'webp'], ['name' => 'a.jpg']))->toBe(['jxl', 'avif', 'webp', 'jpg'])
			->and(PictureCandidates::MIME['jxl'])->toBe('image/jxl');
	})->with([
		'through Imagick'                   => [['JPEG', 'PNG', 'JXL'], null],
		'through libvips, Imagick without'  => [['JPEG', 'PNG'], ['jxl']],
		'through libvips, on a GD server'   => [[], ['jxl']],
	]);

	test('is left out when the server cannot, so no browser is sent to a file that cannot be made', function (array $imagick, ?array $vips): void {
		pretendImagickWrites($imagick);
		pretendVipsWrites($vips);

		expect(PictureCandidates::formats(['jxl', 'avif', 'webp'], ['name' => 'a.jpg']))->toBe(['avif', 'webp', 'jpg']);
	})->with([
		'Imagick without the coder'       => [['JPEG', 'PNG', 'WEBP'], null],
		'no usable Imagick (GD)'          => [[], null],
		'a libvips built without JPEG XL' => [['JPEG', 'PNG'], ['webp']],
	]);
});
