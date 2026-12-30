<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use TotalCMS\Support\HexColor;

it('reads the color a setting holds, however it was saved', function (mixed $saved, string $hex): void {
	expect(HexColor::from($saved)?->hex())->toBe($hex);
})->with([
	'a hex'                         => ['#1e3a8a', '#1e3a8a'],
	'upper case with spaces'        => ['  #0F766E ', '#0f766e'],
	'three digits, written out'     => ['#1aF', '#11aaff'],
	'what a color field saves'      => [['hex' => '#F97318', 'oklch' => ['l' => 70, 'c' => 0.19, 'h' => 47]], '#f97318'],
]);

it('reads no color from a setting that holds none', function (mixed $saved): void {
	expect(HexColor::from($saved))->toBeNull();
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
	expect(fn () => HexColor::of('blue'))->toThrow(\InvalidArgumentException::class, 'Not a hex color: blue');
});

it('knows how light a color is, as WCAG measures it', function (): void {
	expect(HexColor::of('#000000')->luminance())->toBe(0.0)
		->and(round(HexColor::of('#ffffff')->luminance(), 4))->toBe(1.0)
		->and(round(HexColor::of('#808080')->luminance(), 3))->toBe(0.216)
		->and(round(HexColor::of('#ffffff')->contrastWith(HexColor::of('#000000')), 1))->toBe(21.0)
		->and(round(HexColor::of('#000000')->contrastWith(HexColor::of('#ffffff')), 1))->toBe(21.0)
		->and(HexColor::of('#336699')->contrastWith(HexColor::of('#336699')))->toBe(1.0)
		// #767676 on white is the well-known lightest gray that passes AA.
		->and(round(HexColor::of('#767676')->contrastWith(HexColor::of('#fff')), 2))->toBe(4.54);
});

it('picks the text that reads better on a color', function (string $on, string $text): void {
	expect(HexColor::of($on)->readable(HexColor::of('#1c1c1c'), HexColor::of('#ececec'))->hex())->toBe($text);
})->with([
	'white'        => ['#ffffff', '#1c1c1c'],
	'pale yellow'  => ['#fefce8', '#1c1c1c'],
	'orange'       => ['#f97318', '#1c1c1c'],
	'mid blue'     => ['#2563eb', '#ececec'],
	'near black'   => ['#161616', '#ececec'],
	'black'        => ['#000000', '#ececec'],
]);

it('mixes one color into another by a share', function (): void {
	$blue = HexColor::of('#2563eb');

	expect($blue->mixedInto(HexColor::of('#ffffff'), 0.08)->hex())->toBe('#eef3fd')
		->and($blue->mixedInto(HexColor::of('#ffffff'), 1.0)->hex())->toBe('#2563eb')
		->and($blue->mixedInto(HexColor::of('#ffffff'), 0.0)->hex())->toBe('#ffffff')
		->and(HexColor::of('#ffffff')->mixedInto(HexColor::of('#000000'), 0.5)->hex())->toBe('#808080')
		// A share outside 0 to 1 is held to it, so the result is always a color.
		->and($blue->mixedInto(HexColor::of('#000000'), 7.0)->hex())->toBe('#2563eb')
		->and($blue->mixedInto(HexColor::of('#000000'), -1.0)->hex())->toBe('#000000');
});
