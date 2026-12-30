<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Store\Data\PaySurface;

/*
 * The built-in pay page is the color of the provider's form, which sits in
 * a frame the page cannot style. These hold what the page draws for a form
 * of each kind: readable text, a page behind the card that is a little
 * darker, and a rule that shows on the card.
 */

it('is a light page for a provider that names no color', function (string $background): void {
	$surface = PaySurface::on($background);

	expect($surface->background)->toBe('#ffffff')
		->and($surface->behind)->toBe('#f5f5f5')
		->and($surface->text)->toBe('#1c1c1c')
		->and($surface->rule)->toBe('#e4e4e4')
		->and($surface->dark)->toBeFalse();
})->with([
	'none'         => [''],
	'not a color'  => ['dark'],
	'CSS, not hex' => ['#fff; } body { display: none'],
]);

it('is a dark page with light text for a dark form', function (): void {
	$surface = PaySurface::on('#161616');

	expect($surface->background)->toBe('#161616')
		->and($surface->behind)->toBe('#0e0e0e')
		->and($surface->text)->toBe('#ececec')
		->and($surface->rule)->toBe('#303030')
		->and($surface->dark)->toBeTrue();
});

it('keeps dark text on a light color of the store\'s own', function (): void {
	$surface = PaySurface::on('#FEF3C7');

	expect($surface->background)->toBe('#fef3c7')
		->and($surface->text)->toBe('#1c1c1c')
		->and($surface->dark)->toBeFalse()
		->and($surface->behind)->toBe('#f4e9bf');
});

it('writes a short color out, as it is given to the page', function (): void {
	expect(PaySurface::on('#123')->background)->toBe('#112233')
		->and(PaySurface::on('#123')->dark)->toBeTrue();
});
