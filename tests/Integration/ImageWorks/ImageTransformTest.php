<?php

declare(strict_types=1);

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Log\NullLogger;
use TotalCMS\Domain\ImageWorks\Service\GlideFactory;
use TotalCMS\Domain\ImageWorks\Service\ImageGenerator;
use TotalCMS\Domain\ImageWorks\Service\ImageRenderParams;
use TotalCMS\Domain\ImageWorks\Service\ImageResponder;
use TotalCMS\Domain\ImageWorks\Service\ImageSourceResolver;
use TotalCMS\Domain\ImageWorks\Service\WatermarkFactory;
use TotalCMS\Domain\Property\Data\ImageData;
use TotalCMS\Domain\Property\Service\PropertyFetcher;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Storage\StorageFilesystemAdapter;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

// The real Glide pipeline, end to end: a genuine Flysystem over a temp
// directory, a real GlideFactory, and tests/test-data/test-image.jpg as the
// source. The unit tests alongside this cover which image gets picked; this
// covers what actually comes back out of the transform.
//
// Every transform also writes its result to build/imageworks-review/ so the
// output can be looked at rather than only asserted on. That directory is
// gitignored and rebuilt on each run — see the manifest written beside it.

const IMAGEWORKS_REVIEW_DIR = 'build/imageworks-review';
const IMAGEWORKS_SOURCE_W   = 2224;
const IMAGEWORKS_SOURCE_H   = 1245;

/**
 * Build the generator over a real filesystem rooted at $root, with the fixture
 * already in place at blog/post-1/image/photo.jpg.
 *
 * @param array<string,mixed> $imageworks config: defaults, presets
 */
function imageTransformGenerator(string $root, array $imageworks = []): ImageGenerator
{
	$storage = new StorageFilesystemAdapter(new Filesystem(new LocalFilesystemAdapter($root)));

	$config             = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	// GlideFactory::presets() reads imageworks['presets'] unguarded, so the
	// key must always exist — production config always supplies it.
	$config->imageworks = $imageworks + ['presets' => [], 'defaults' => []];
	$config->presets    = [];

	$fetcher = test()->createStub(PropertyFetcher::class);
	$fetcher->method('fetchProperty')->willReturn(new ImageData([
		'name'   => 'photo.jpg',
		'width'  => IMAGEWORKS_SOURCE_W,
		'height' => IMAGEWORKS_SOURCE_H,
		'mime'   => 'image/jpeg',
	]));

	$meta = test()->createStub(PropertyMetaResolver::class);
	$meta->method('resolveSettings')->willReturn([]);

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

	// Watermarking is its own pipeline with its own edition gate; these
	// tests are about the transform. Null from both factories is the
	// "no watermark configured" path.
	$watermarks = test()->createStub(WatermarkFactory::class);
	$watermarks->method('prepare')->willReturn([]);

	$glide = new GlideFactory($storage, $config, imageFilterRegistry($config), $loggerFactory);

	return new ImageGenerator(
		new ImageSourceResolver($fetcher),
		new ImageRenderParams($meta, $config, editionsFor(), imageFilterRegistry($config)),
		new ImageResponder($storage, $glide),
		$glide,
		$watermarks,
		$config,
	);
}

/**
 * Run a transform, save the result for human review, and hand back the decoded
 * size so the test can assert on it.
 *
 * @param array<string,mixed> $params
 *
 * @return array{width:int,height:int,mime:string,bytes:int,file:string}
 */
function imageTransformRun(string $root, array $params, string $label, array $imageworks = []): array
{
	$response = imageTransformGenerator($root, $imageworks)
		->generateImage('blog', 'post-1', 'image', $params);

	$body = (string)$response->getBody();
	$info = getimagesizefromstring($body);
	expect($info)->not->toBeFalse("transform '$label' did not return a decodable image");

	$ext = match ($info['mime']) {
		'image/webp' => 'webp',
		'image/png'  => 'png',
		'image/gif'  => 'gif',
		default      => 'jpg',
	};
	$file = IMAGEWORKS_REVIEW_DIR . "/{$label}.{$ext}";
	file_put_contents($file, $body);

	// A manifest so the images can be reviewed without reading the test:
	// what was asked for, and what came back.
	file_put_contents(
		IMAGEWORKS_REVIEW_DIR . '/MANIFEST.txt',
		sprintf(
			"%-24s %-38s %5dx%-5d %-11s %7.1f KB\n",
			basename($file),
			$params === [] ? '(no params)' : http_build_query($params),
			$info[0],
			$info[1],
			$info['mime'],
			strlen($body) / 1024,
		),
		FILE_APPEND
	);

	return [
		'width'  => $info[0],
		'height' => $info[1],
		'mime'   => $info['mime'],
		'bytes'  => strlen($body),
		'file'   => $file,
	];
}

beforeAll(function (): void {
	// Start clean so the directory only ever shows the current run —
	// a renamed test would otherwise leave a stale image behind to be
	// reviewed as though it were current.
	if (is_dir(IMAGEWORKS_REVIEW_DIR)) {
		foreach (array_diff(scandir(IMAGEWORKS_REVIEW_DIR) ?: [], ['.', '..']) as $entry) {
			unlink(IMAGEWORKS_REVIEW_DIR . '/' . $entry);
		}
	} else {
		mkdir(IMAGEWORKS_REVIEW_DIR, 0755, true);
	}
});

beforeEach(function (): void {
	$this->root = sys_get_temp_dir() . '/tcms-imageworks-' . uniqid('', true);
	mkdir($this->root . '/blog/post-1/image', 0700, true);
	copy(
		dirname(__DIR__, 2) . '/test-data/test-image.jpg',
		$this->root . '/blog/post-1/image/photo.jpg'
	);

	if (!is_dir(IMAGEWORKS_REVIEW_DIR)) {
		mkdir(IMAGEWORKS_REVIEW_DIR, 0755, true);
	}
});

afterEach(function (): void {
	exec('rm -rf ' . escapeshellarg($this->root));
});

describe('ImageWorks transforms', function (): void {
	it('resizes by width and keeps the aspect ratio', function (): void {
		$out = imageTransformRun($this->root, ['w' => 400], 'resize-w400');

		expect($out['width'])->toBe(400);
		// 2224x1245 scaled to 400 wide is 224 high (ratio preserved, rounded).
		expect($out['height'])->toBe((int)round(400 * IMAGEWORKS_SOURCE_H / IMAGEWORKS_SOURCE_W));
		expect($out['mime'])->toBe('image/jpeg');
	});

	it('resizes by height and keeps the aspect ratio', function (): void {
		$out = imageTransformRun($this->root, ['h' => 300], 'resize-h300');

		expect($out['height'])->toBe(300);
		expect($out['width'])->toBe((int)round(300 * IMAGEWORKS_SOURCE_W / IMAGEWORKS_SOURCE_H));
	});

	it('crops to an exact square when asked to fit', function (): void {
		$out = imageTransformRun($this->root, ['w' => 300, 'h' => 300, 'fit' => 'crop'], 'crop-300x300');

		expect($out['width'])->toBe(300);
		expect($out['height'])->toBe(300);
	});

	it('will not upscale past the original width', function (): void {
		// cleanupParams caps w at the source width — asking for more must not
		// produce a blurry enlargement.
		$out = imageTransformRun($this->root, ['w' => 5000], 'no-upscale');

		expect($out['width'])->toBe(IMAGEWORKS_SOURCE_W);
	});

	it('converts to webp', function (): void {
		$out = imageTransformRun($this->root, ['w' => 400, 'fm' => 'webp'], 'format-webp');

		expect($out['mime'])->toBe('image/webp');
		expect($out['width'])->toBe(400);
	});

	it('converts to png', function (): void {
		$out = imageTransformRun($this->root, ['w' => 400, 'fm' => 'png'], 'format-png');

		expect($out['mime'])->toBe('image/png');
		expect($out['width'])->toBe(400);
	});

	it('makes a smaller file at a lower quality', function (): void {
		$high = imageTransformRun($this->root, ['w' => 800, 'q' => 95], 'quality-95');
		$low  = imageTransformRun($this->root, ['w' => 800, 'q' => 20], 'quality-20');

		expect($low['bytes'])->toBeLessThan($high['bytes']);
		expect($low['width'])->toBe(800);
	});

	it('applies a configured preset', function (): void {
		$out = imageTransformRun($this->root, ['p' => 'thumb'], 'preset-thumb', [
			'presets' => ['thumb' => ['w' => 150, 'h' => 150, 'fit' => 'crop']],
		]);

		expect($out['width'])->toBe(150);
		expect($out['height'])->toBe(150);
	});

	it('lets an explicit param win over the preset it came with', function (): void {
		// resolvePreset merges the preset first and overlays the request, so a
		// caller can lean on a preset and still override one dimension.
		$out = imageTransformRun($this->root, ['p' => 'thumb', 'w' => 250], 'preset-overridden', [
			'presets' => ['thumb' => ['w' => 150, 'h' => 150, 'fit' => 'crop']],
		]);

		expect($out['width'])->toBe(250);
	});

	it('applies configured defaults once any param is present', function (): void {
		// imageworks.defaults reaches the Glide server itself
		// (GlideFactory: 'defaults' => config->imageworks['defaults']), so it
		// applies to anything Glide actually renders.
		$out = imageTransformRun($this->root, ['q' => 80], 'defaults-with-param', [
			'defaults' => ['w' => 500],
		]);

		expect($out['width'])->toBe(500);
	});

	it('serves the untouched original for an unparameterised URL, defaults or not', function (): void {
		// Intended behaviour: a URL with no params is how you ask for the
		// original file, and configured defaults must not quietly override
		// that. responseFromImageData() short-circuits on an empty param array
		// straight to returnOriginalImage(), so Glide never runs.
		//
		// Defaults still apply to anything Glide does render — see
		// 'applies configured defaults once any param is present' above.
		$out = imageTransformRun($this->root, [], 'original-with-defaults-configured', [
			'defaults' => ['w' => 500],
		]);

		expect($out['width'])->toBe(IMAGEWORKS_SOURCE_W);
	});

	it('serves the untouched original when nothing is configured or requested', function (): void {
		$out = imageTransformRun($this->root, [], 'original-untouched');

		expect($out['width'])->toBe(IMAGEWORKS_SOURCE_W);
		expect($out['height'])->toBe(IMAGEWORKS_SOURCE_H);
	});
});

/**
 * Which quarter of a rendered image is red: 'top-left', 'top-right',
 * 'bottom-left' or 'bottom-right'. For a render of jpegWithOrientation().
 */
function imageTransformRedQuarter(string $file): string
{
	$image = imagecreatefromstring((string)file_get_contents($file));
	$w     = imagesx($image);
	$h     = imagesy($image);
	$found = [];

	foreach (['top-left' => [0.25, 0.25], 'top-right' => [0.75, 0.25], 'bottom-left' => [0.25, 0.75], 'bottom-right' => [0.75, 0.75]] as $name => [$fx, $fy]) {
		$p = imagecolorat($image, (int)($w * $fx), (int)($h * $fy));
		if ((($p >> 16) & 0xFF) > 200 && (($p >> 8) & 0xFF) < 80) {
			$found[] = $name;
		}
	}

	return implode('+', $found);
}

describe('ImageWorks rotation', function (): void {
	// The source for these is 600×400 with its top-left quarter red.
	$source = function (int $orientation): void {
		file_put_contents($this->root . '/blog/post-1/image/photo.jpg', jpegWithOrientation($orientation));
	};

	it('shows a phone photo the way its EXIF orientation says', function (int $orientation, array $size, string $red) use ($source): void {
		$source->call($this, $orientation);
		$out = imageTransformRun($this->root, ['w' => $size[0]], "exif-{$orientation}");

		expect([$out['width'], $out['height']])->toBe($size)
			->and(imageTransformRedQuarter($out['file']))->toBe($red);
	})->with([
		'upright'                         => [1, [300, 200], 'top-left'],
		'upside down'                     => [3, [300, 200], 'bottom-right'],
		'camera turned, quarter clockwise' => [6, [200, 300], 'top-right'],
		'camera turned the other way'     => [8, [200, 300], 'bottom-left'],
	]);

	it('keeps that orientation in another format and in a crop', function () use ($source): void {
		$source->call($this, 6);
		$webp = imageTransformRun($this->root, ['w' => 200, 'fm' => 'webp'], 'exif-6-webp');
		$crop = imageTransformRun($this->root, ['w' => 200, 'h' => 200, 'fit' => 'crop-100-0'], 'exif-6-crop');

		expect([$webp['width'], $webp['height']])->toBe([200, 300])
			->and(imageTransformRedQuarter($webp['file']))->toBe('top-right')
			// The crop is the top of the upright photo, whose right half is red.
			->and(imageTransformRedQuarter($crop['file']))->toBe('top-right');
	});

	it('turns the image counter-clockwise by `or`, as it always has', function (int $or, array $size, string $red) use ($source): void {
		$source->call($this, 1);
		$out = imageTransformRun($this->root, ['w' => $size[0], 'or' => $or], "or-{$or}");

		expect([$out['width'], $out['height']])->toBe($size)
			->and(imageTransformRedQuarter($out['file']))->toBe($red);
	})->with([
		'90'  => [90, [200, 300], 'bottom-left'],
		'180' => [180, [300, 200], 'bottom-right'],
		'270' => [270, [200, 300], 'top-right'],
	]);

	it('renders a turned phone photo with `or=0`', function () use ($source): void {
		// On Intervention Image 3 with GD this request ended the PHP process.
		$source->call($this, 6);
		$out = imageTransformRun($this->root, ['w' => 200, 'or' => 0], 'exif-6-or-0');

		expect($out['width'])->toBe(200);
	});
});

