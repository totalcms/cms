<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Service\EngagementLabels;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Support\Config;

/*
 * The words on the rating and comments widgets: what the page passed, else
 * the admin catalog in the site's language.
 */

function engagementLabels(string $locale = 'en_US'): EngagementLabels
{
	$config         = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
	$config->locale = $locale;

	return new EngagementLabels(new TranslationService($config, dirname(__DIR__, 4) . '/resources/translations'));
}

test('only the labels of the widget that hold text are taken', function (): void {
	$given = engagementLabels()->given([
		'submitLabel' => '  Send  ',
		'updateLabel' => '',
		'removeLabel' => ['a list'],
		'likeLabel'   => 7,
		'nameLabel'   => 'A comment label',
		'value'       => '4',
	], EngagementLabels::RATING);

	expect($given)->toBe(['submitLabel' => 'Send']);
});

test('a label is cut to a few words\' length', function (): void {
	$given = engagementLabels()->given(['submitLabel' => str_repeat('é', 500)], EngagementLabels::RATING);

	expect(mb_strlen($given['submitLabel']))->toBe(200);
});

test('a label not given is the site\'s language', function (string $locale, string $submit, string $more): void {
	$labels = engagementLabels($locale);

	expect($labels->resolve([], EngagementLabels::RATING)['submitLabel'])->toBe($submit)
		->and($labels->resolve([], EngagementLabels::COMMENTS)['buttonLabel'])->toBe($more)
		->and($labels->resolve(['submitLabel' => 'Mine'], EngagementLabels::RATING)['submitLabel'])->toBe('Mine');
})->with([
	['en_US', 'Submit', 'More'],
	['de_DE', 'Absenden', 'Mehr'],
	// A locale with no file of its own reads the English.
	['sv_SE', 'Submit', 'More'],
]);

test('every label has text in the catalog', function (array $map): void {
	$catalog = require dirname(__DIR__, 4) . '/resources/translations/admin.en_US.php';

	expect(array_diff(array_values($map), array_keys($catalog)))->toBe([]);
})->with([[EngagementLabels::RATING], [EngagementLabels::COMMENTS]]);
