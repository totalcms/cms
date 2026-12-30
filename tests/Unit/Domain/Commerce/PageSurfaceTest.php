<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Store\Data\PageSurface;
use TotalCMS\Utils\Color\Colors\HexRgb;

/*
 * The store's built-in pages are the color of the provider's form, which
 * sits in a frame the pay page cannot style. These hold what a page draws
 * for a form of each kind: readable text, a page behind the card that is a
 * little darker, a rule that shows on the card, and marks for good and bad
 * news that show on it too.
 */

it('is a light page for a provider that names no color', function (string $background): void {
	$surface = PageSurface::on($background);

	expect($surface->background)->toBe('#ffffff')
		->and($surface->behind)->toBe('#f5f5f5')
		->and($surface->text)->toBe('#1c1c1c')
		->and($surface->rule)->toBe('#e4e4e4')
		->and($surface->muted)->toBe('#656565')
		->and($surface->tint)->toBe('#f1f1f1')
		->and($surface->good)->toBe('#1a7f37')
		->and($surface->bad)->toBe('#c62828')
		->and($surface->dark)->toBeFalse();
})->with([
	'none'         => [''],
	'not a color'  => ['dark'],
	'CSS, not hex' => ['#fff; } body { display: none'],
]);

it('is a dark page with light text for a dark form', function (): void {
	$surface = PageSurface::on('#161616');

	expect($surface->background)->toBe('#161616')
		->and($surface->behind)->toBe('#0e0e0e')
		->and($surface->text)->toBe('#ececec')
		->and($surface->rule)->toBe('#303030')
		->and($surface->good)->toBe('#4ac26b')
		->and($surface->bad)->toBe('#ff8182')
		->and($surface->dark)->toBeTrue();
});

it('keeps dark text on a light color of the store\'s own', function (): void {
	$surface = PageSurface::on('#FEF3C7');

	expect($surface->background)->toBe('#fef3c7')
		->and($surface->text)->toBe('#1c1c1c')
		->and($surface->dark)->toBeFalse()
		->and($surface->behind)->toBe('#f4e9bf');
});

it('writes a short color out, as it is given to the page', function (): void {
	expect(PageSurface::on('#123')->background)->toBe('#112233')
		->and(PageSurface::on('#123')->dark)->toBeTrue();
});

it('keeps every color readable on the card, whatever color the store chose', function (string $background): void {
	$surface  = PageSurface::on($background);
	$card     = HexRgb::of($surface->background);
	$contrast = static fn (string $color): float => HexRgb::of($color)->contrastWith($card);

	expect($contrast($surface->text))->toBeGreaterThanOrEqual(4.5)
		->and($contrast($surface->muted))->toBeGreaterThanOrEqual(4.5)
		// The marks are drawn, not read: WCAG asks 3 of them.
		->and($contrast($surface->good))->toBeGreaterThanOrEqual(3.0)
		->and($contrast($surface->bad))->toBeGreaterThanOrEqual(3.0);
})->with(['#ffffff', '#161616', '#000000', '#0b1d3a', '#fef3c7', '#ffd400', '#f28b30', '#2d6a4f', '#7b2d8b', '#e8e8e8']);

it('uses the body text for secondary text on a card where softened text would not read', function (): void {
	// On a mid red the softened text falls under WCAG's 4.5.
	$surface = PageSurface::on('#c0392b');

	expect($surface->muted)->toBe($surface->text);
});

it('draws the marks in the text color on a card that would swallow them', function (): void {
	$surface = PageSurface::on('#2d6a4f');

	expect($surface->good)->toBe($surface->text);
});
