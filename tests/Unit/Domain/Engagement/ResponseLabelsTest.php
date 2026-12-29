<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Service\ResponseLabels;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Support\Config;

/*
 * The words on the rating and comments widgets: what the page passed, else
 * the admin catalog in the site's language.
 */

function responseLabels(string $locale = 'en_US'): ResponseLabels
{
	$config         = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
	$config->locale = $locale;

	return new ResponseLabels(new TranslationService($config, dirname(__DIR__, 4) . '/resources/translations'));
}

test('only the labels of the widget that hold text are taken', function (): void {
	$given = responseLabels()->given([
		'submitLabel' => '  Send  ',
		'updateLabel' => '',
		'removeLabel' => ['a list'],
		'likeLabel'   => 7,
		'nameLabel'   => 'A comment label',
		'value'       => '4',
	], ResponseLabels::RATING);

	expect($given)->toBe(['submitLabel' => 'Send']);
});

test('a label is cut to a few words\' length', function (): void {
	$given = responseLabels()->given(['submitLabel' => str_repeat('é', 500)], ResponseLabels::RATING);

	expect(mb_strlen($given['submitLabel']))->toBe(200);
});

test('a label not given is the site\'s language', function (string $locale, string $submit, string $more): void {
	$labels = responseLabels($locale);

	expect($labels->resolve([], ResponseLabels::RATING)['submitLabel'])->toBe($submit)
		->and($labels->resolve([], ResponseLabels::COMMENTS)['buttonLabel'])->toBe($more)
		->and($labels->resolve(['submitLabel' => 'Mine'], ResponseLabels::RATING)['submitLabel'])->toBe('Mine');
})->with([
	['en_US', 'Submit', 'More'],
	['de_DE', 'Absenden', 'Mehr'],
	// A locale with no file of its own reads the English.
	['sv_SE', 'Submit', 'More'],
]);

test('every label has text in the catalog', function (array $map): void {
	$catalog = require dirname(__DIR__, 4) . '/resources/translations/admin.en_US.php';

	expect(array_diff(array_values($map), array_keys($catalog)))->toBe([]);
})->with([[ResponseLabels::RATING], [ResponseLabels::COMMENTS]]);
