<?php

declare(strict_types=1);

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Interfaces\DriverInterface;
use Intervention\Image\Interfaces\ImageInterface;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use TotalCMS\Domain\ImageWorks\Watermark\Data\TextWatermarkStyle;
use TotalCMS\Domain\ImageWorks\Watermark\Service\MarkLayersManipulator;
use TotalCMS\Domain\ImageWorks\Watermark\Service\TextWatermarkFactory;

/*
 * How solid a mark is drawn, as numbers.
 *
 * The other mark tests compare one render with another, which says a mark
 * is there and says nothing of how strongly. These say it: the opacity a
 * layer asks for, the fade of a gradient fill, the shadow under text and the
 * clear corners of a turned mark, read as pixels, on both drivers.
 *
 * They are what holds a change of image library to account. The library
 * takes these values on scales of its own (a color's alpha, the opacity of
 * one image placed on another), and a scale that changes still runs and
 * draws the wrong thing.
 */

const MARK_OPACITY_GRAY = [128, 128, 128];
const MARK_OPACITY_RED  = [255, 0, 0];
/** Half red over the gray. */
const MARK_OPACITY_HALF = [192, 64, 64];

dataset('image drivers', [
	'gd'      => [fn (): DriverInterface => new GdDriver()],
	'imagick' => [function (): DriverInterface {
		if (!extension_loaded('imagick')) {
			test()->markTestSkipped('Imagick is not installed');
		}

		return new ImagickDriver();
	}],
]);

/** A 400×400 gray image with the layers drawn on it. */
function markOpacityDraw(DriverInterface $driver, string $root, array $layers): ImageInterface
{
	$files       = new Filesystem(new LocalFilesystemAdapter($root));
	$textFactory = (new ReflectionClass(TextWatermarkFactory::class))->newInstanceWithoutConstructor();
	$marks       = new MarkLayersManipulator($files, $textFactory);
	$marks->setParams(['marks' => $layers]);

	return $marks->run($driver->createImage(400, 400)->fill('808080'));
}

/** @param array{int,int,int} $expected */
function expectMarkColor(ImageInterface $image, int $x, int $y, array $expected, string $what, int $tolerance = 4): void
{
	$actual = array_slice(pixelAt($image, $x, $y), 0, 3);
	foreach ($expected as $i => $value) {
		expect(abs($actual[$i] - $value))->toBeLessThanOrEqual($tolerance, sprintf('%s at %d,%d: got %s, expected %s', $what, $x, $y, implode(',', $actual), implode(',', $expected)));
	}
}

beforeEach(function (): void {
	$this->root = sys_get_temp_dir() . '/tcms-mark-opacity-' . uniqid('', true);
	mkdir($this->root, 0700, true);

	$red = imagecreatetruecolor(200, 200);
	imagefill($red, 0, 0, imagecolorallocate($red, 255, 0, 0));
	imagepng($red, $this->root . '/red.png');
});

afterEach(function (): void {
	exec('/bin/rm -rf ' . escapeshellarg($this->root));
});

describe('an image layer', function (): void {
	it('is drawn as solid as markalpha says', function (DriverInterface $driver, int $alpha, array $expected): void {
		$image = markOpacityDraw($driver, $this->root, [['src' => 'red.png', 'markpos' => 'center', 'markalpha' => $alpha]]);

		expectMarkColor($image, 200, 200, $expected, "markalpha {$alpha}");
		// Outside the 200×200 mark the image is as it was.
		expectMarkColor($image, 20, 20, MARK_OPACITY_GRAY, 'outside the mark');
	})->with('image drivers')->with([
		'solid'  => [100, MARK_OPACITY_RED],
		'half'   => [50, MARK_OPACITY_HALF],
		'unseen' => [0, MARK_OPACITY_GRAY],
	]);

	it('is solid when no markalpha is given', function (DriverInterface $driver): void {
		$image = markOpacityDraw($driver, $this->root, [['src' => 'red.png', 'markpos' => 'center']]);

		expectMarkColor($image, 200, 200, MARK_OPACITY_RED, 'no markalpha');
	})->with('image drivers');

	it('is placed where markpos and the offsets say', function (DriverInterface $driver): void {
		$image = markOpacityDraw($driver, $this->root, [['src' => 'red.png', 'markpos' => 'bottom-right', 'markx' => 10, 'marky' => 30, 'markw' => 100]]);

		// A 100×100 mark, 10 in from the right edge and 30 up from the bottom.
		expectMarkColor($image, 340, 320, MARK_OPACITY_RED, 'inside the mark');
		expectMarkColor($image, 395, 320, MARK_OPACITY_GRAY, 'right of the mark');
		expectMarkColor($image, 340, 385, MARK_OPACITY_GRAY, 'below the mark');
		expectMarkColor($image, 280, 320, MARK_OPACITY_GRAY, 'left of the mark');
	})->with('image drivers');
});

describe('a fill layer', function (): void {
	it('covers the image in its color', function (DriverInterface $driver): void {
		$image = markOpacityDraw($driver, $this->root, [['fill' => 'ff0000']]);

		expectMarkColor($image, 0, 0, MARK_OPACITY_RED, 'fill');
		expectMarkColor($image, 399, 399, MARK_OPACITY_RED, 'fill');
	})->with('image drivers');

	it('is as solid as markalpha says', function (DriverInterface $driver): void {
		$image = markOpacityDraw($driver, $this->root, [['fill' => 'ff0000', 'markalpha' => 50]]);

		expectMarkColor($image, 200, 200, MARK_OPACITY_HALF, 'fill at markalpha 50');
	})->with('image drivers');

	it('fades from its solid edge to nothing at the other', function (DriverInterface $driver, string $edge, array $solid, array $middle, array $clear): void {
		$image = markOpacityDraw($driver, $this->root, [['fill' => 'ff0000', 'gradient' => $edge]]);

		expectMarkColor($image, ...[...$solid, MARK_OPACITY_RED, "{$edge}: solid edge"]);
		// Even on both drivers: half way along it is half solid, and a quarter
		// of the way from the clear edge it is a quarter solid.
		expectMarkColor($image, ...[...$middle, MARK_OPACITY_HALF, "{$edge}: middle"]);
		$quarter = [(int)round(($middle[0] + $clear[0]) / 2), (int)round(($middle[1] + $clear[1]) / 2)];
		expectMarkColor($image, ...[...$quarter, [160, 96, 96], "{$edge}: a quarter from the clear edge"]);
		expectMarkColor($image, ...[...$clear, MARK_OPACITY_GRAY, "{$edge}: clear edge"]);
	})->with('image drivers')->with([
		'left'   => ['left', [0, 200], [200, 200], [399, 200]],
		'right'  => ['right', [399, 200], [200, 200], [0, 200]],
		'top'    => ['top', [200, 0], [200, 200], [200, 399]],
		'bottom' => ['bottom', [200, 399], [200, 200], [200, 0]],
	]);
});

describe('a text mark', function (): void {
	/** The mark, drawn with no plate behind it. */
	$draw = static function (DriverInterface $driver, array $params): ImageInterface {
		$factory = (new ReflectionClass(TextWatermarkFactory::class))->newInstanceWithoutConstructor();

		return $factory->draw(new TextWatermarkStyle($params + ['marktext' => 'MMMM', 'marktextsize' => 120]), $driver);
	};

	it('draws its text solid', function (DriverInterface $driver) use ($draw): void {
		$mark  = $draw($driver, ['marktextcolor' => 'ffffff']);
		$solid = 0;
		for ($x = 0; $x < $mark->width(); $x += 3) {
			$solid = max($solid, pixelAt($mark, $x, intdiv($mark->height(), 2))[3]);
		}

		expect($solid)->toBeGreaterThanOrEqual(250);
	})->with('image drivers');

	it('draws its shadow less than half solid', function (DriverInterface $driver) use ($draw): void {
		// White text with a red shadow pushed well clear of it: a red pixel
		// is shadow and nothing else. Its edges are softer, so the alpha most
		// of its pixels have is the one it was drawn at.
		$mark   = $draw($driver, ['marktextcolor' => 'ffffff', 'marktextshadow' => 60, 'marktextshadowcolor' => 'ff0000']);
		$alphas = [];
		for ($y = 0; $y < $mark->height(); $y += 2) {
			for ($x = 0; $x < $mark->width(); $x += 2) {
				[$r, $g, $b, $a] = pixelAt($mark, $x, $y);
				if ($r > 200 && $g < 40 && $b < 40) {
					$alphas[$a] = ($alphas[$a] ?? 0) + 1;
				}
			}
		}
		arsort($alphas);

		// 115 of 255, on both drivers. (Until Intervention Image 4, Imagick was
		// handed that rounded to one decimal and drew 128.)
		expect(abs((int)array_key_first($alphas) - 115))->toBeLessThanOrEqual(2, 'the shadow is drawn at alpha ' . array_key_first($alphas));
	})->with('image drivers');

	it('leaves the corners clear when it is turned', function (DriverInterface $driver) use ($draw): void {
		$mark = $draw($driver, ['marktextcolor' => 'ffffff', 'marktextangle' => 30, 'marktextbg' => '0b0f1a']);

		expect(pixelAt($mark, 0, 0)[3])->toBe(0)
			->and(pixelAt($mark, $mark->width() - 1, $mark->height() - 1)[3])->toBe(0)
			// The plate itself is solid.
			->and(pixelAt($mark, intdiv($mark->width(), 2), intdiv($mark->height(), 2))[3])->toBeGreaterThanOrEqual(250);
	})->with('image drivers');

	it('turns counter-clockwise for a positive angle', function (DriverInterface $driver, int $angle, string $rises) use ($draw): void {
		// A long line of text: turned counter-clockwise its right end rises,
		// so the ink is in the top right and the bottom left.
		$mark = $draw($driver, ['marktext' => 'IIIIIIIIIIII', 'marktextcolor' => 'ffffff', 'marktextangle' => $angle]);
		$w    = $mark->width();
		$h    = $mark->height();
		$ink  = ['left' => 0, 'right' => 0];
		for ($y = 0; $y < intdiv($h, 4); $y++) {
			for ($x = 0; $x < $w; $x += 2) {
				if (pixelAt($mark, $x, $y)[3] > 128) {
					$ink[$x < intdiv($w, 2) ? 'left' : 'right']++;
				}
			}
		}

		$other = $rises === 'right' ? 'left' : 'right';
		expect($ink[$rises])->toBeGreaterThan(50)
			->and($ink[$other])->toBe(0);
	})->with('image drivers')->with([
		'30'  => [30, 'right'],
		'-20' => [-20, 'left'],
	]);

	it('has a clear ground when it has no plate', function (DriverInterface $driver) use ($draw): void {
		$mark = $draw($driver, ['marktextcolor' => 'ffffff']);

		expect(pixelAt($mark, 0, 0)[3])->toBe(0);
	})->with('image drivers');
});
