<?php

declare(strict_types=1);

namespace Tests\Unit\Utils\Color;

use TotalCMS\Utils\Color\ColorFactory;
use TotalCMS\Utils\Color\Colors\HexRgb;

it('reads the color a setting holds, however it was saved', function (mixed $saved, string $hex): void {
	expect(HexRgb::fromSetting($saved)?->hex())->toBe($hex);
})->with([
	'a hex'                         => ['#1e3a8a', '#1e3a8a'],
	'upper case with spaces'        => ['  #0F766E ', '#0f766e'],
	'three digits, written out'     => ['#1aF', '#11aaff'],
	'what a color field saves'      => [['hex' => '#F97318', 'oklch' => ['l' => 70, 'c' => 0.19, 'h' => 47]], '#f97318'],
]);

it('reads no color from a setting that holds none', function (mixed $saved): void {
	expect(HexRgb::fromSetting($saved))->toBeNull();
})->with([
	'empty'                    => [''],
	'null'                     => [null],
	'a color name'             => ['red'],
	'no hash'                  => ['1e3a8a'],
	'four digits'              => ['#1e3a'],
	'a CSS function'           => ['rgb(0 0 0)'],
	'more than a color'        => ['#1e3a8a; color: red'],
	'a color field cleared'    => [['hex' => '']],
	'a list'                   => [['#1e3a8a']],
	'a number'                 => [123456],
]);

it('refuses a color the code names wrongly', function (): void {
	expect(fn () => HexRgb::of('blue'))->toThrow(\InvalidArgumentException::class, 'Not a hex color: blue');
});

it('knows how light a color is, as WCAG measures it', function (): void {
	expect(HexRgb::of('#000000')->luminance())->toBe(0.0)
		->and(round(HexRgb::of('#ffffff')->luminance(), 4))->toBe(1.0)
		->and(round(HexRgb::of('#808080')->luminance(), 3))->toBe(0.216)
		->and(round(HexRgb::of('#ffffff')->contrastWith(HexRgb::of('#000000')), 1))->toBe(21.0)
		->and(round(HexRgb::of('#000000')->contrastWith(HexRgb::of('#ffffff')), 1))->toBe(21.0)
		->and(HexRgb::of('#336699')->contrastWith(HexRgb::of('#336699')))->toBe(1.0)
		// #767676 on white is the well-known lightest gray that passes AA.
		->and(round(HexRgb::of('#767676')->contrastWith(HexRgb::of('#fff')), 2))->toBe(4.54);
});

it('picks the text that reads better on a color', function (string $on, string $text): void {
	expect(HexRgb::of($on)->readable(HexRgb::of('#1c1c1c'), HexRgb::of('#ececec'))->hex())->toBe($text);
})->with([
	'white'        => ['#ffffff', '#1c1c1c'],
	'pale yellow'  => ['#fefce8', '#1c1c1c'],
	'orange'       => ['#f97318', '#1c1c1c'],
	'mid blue'     => ['#2563eb', '#ececec'],
	'near black'   => ['#161616', '#ececec'],
	'black'        => ['#000000', '#ececec'],
]);

it('mixes one color into another by a share', function (): void {
	$blue = HexRgb::of('#2563eb');

	expect($blue->mixedInto(HexRgb::of('#ffffff'), 0.08)->hex())->toBe('#eef3fd')
		->and($blue->mixedInto(HexRgb::of('#ffffff'), 1.0)->hex())->toBe('#2563eb')
		->and($blue->mixedInto(HexRgb::of('#ffffff'), 0.0)->hex())->toBe('#ffffff')
		->and(HexRgb::of('#ffffff')->mixedInto(HexRgb::of('#000000'), 0.5)->hex())->toBe('#808080')
		// A share outside 0 to 1 is held to it, so the result is always a color.
		->and($blue->mixedInto(HexRgb::of('#000000'), 7.0)->hex())->toBe('#2563eb')
		->and($blue->mixedInto(HexRgb::of('#000000'), -1.0)->hex())->toBe('#000000');
});

it('answers the same for a color in any space', function (): void {
	$blue = ColorFactory::newOkLch('#2563eb');

	expect($blue?->hex())->toBe('#2563eb')
		->and(round((float)$blue?->contrastWith(HexRgb::of('#ffffff')), 2))->toBe(round(HexRgb::of('#2563eb')->contrastWith(HexRgb::of('#ffffff')), 2))
		->and($blue?->readable(HexRgb::of('#1c1c1c'), HexRgb::of('#ececec'))->hex())->toBe('#ececec')
		->and($blue?->mixedInto(HexRgb::of('#ffffff'), 0.08)->hex())->toBe('#eef3fd');
});

it('writes a hex in full and without opacity', function (): void {
	expect(HexRgb::of('#fff')->hex())->toBe('#ffffff')
		->and(ColorFactory::newHexRgb('#AABBCC80')?->hex())->toBe('#aabbcc');
});
