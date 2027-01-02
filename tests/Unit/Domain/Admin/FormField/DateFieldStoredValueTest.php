<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\FormField\DateField;
use TotalCMS\Domain\Admin\FormField\DatetimeField;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Support\Config;

/*
 * A date input holds less than the object does: a day, or a minute with no
 * offset. Sending the input back rewrote every date on every admin save: the
 * seconds went, and a date stored with another offset than the site's (an
 * import's UTC, a date from before the site moved timezone) moved by the
 * difference. A read-only Creation Date stored as 07:43:14+00:00 came back
 * as 07:43:00-07:00. The field now shows a time on the site's clock and
 * carries the stored date beside it, which date.js sends back when nobody
 * changed the input.
 */
describe('a date field and the date as it is stored', function (): void {
	beforeEach(function (): void {
		$this->form     = $this->createStub(TotalForm::class);
		$this->form->id = '';
		$this->form->method('isEditMode')->willReturn(true);

		// The tests' site keeps UTC time, so a date stored seven hours behind is the foreign one here.
		expect(Config::init()->timezone)->toBe('UTC');
	});

	test('a datetime stored with another offset is shown on the site\'s clock, with the stored date beside it', function (): void {
		$html = (new DatetimeField(form: $this->form, name: 'created', value: '2026-12-17T23:43:14-08:00', settings: ['onCreate' => true]))->build();

		expect($html)->toContain('value="2026-12-18T07:43"', 'data-stored="2026-12-17T23:43:14-08:00"', 'readonly');
	});

	test('a datetime stored in the site\'s own time is shown as it is', function (): void {
		$html = (new DatetimeField(form: $this->form, name: 'date', value: '2026-07-04T09:15:30+00:00'))->build();

		expect($html)->toContain('value="2026-07-04T09:15"', 'data-stored="2026-07-04T09:15:30+00:00"');
	});

	test('a date keeps the day it was written on, whatever its offset', function (): void {
		// Midnight seven hours behind is the next morning in UTC, and still the 18th to whoever wrote it.
		$html = (new DateField(form: $this->form, name: 'day', value: '2026-12-18T20:00:00-08:00'))->build();

		expect($html)->toContain('value="2026-12-18"', 'data-stored="2026-12-18T20:00:00-08:00"');
	});

	test('a default, a day or an empty value has nothing to carry', function (mixed $value, string $default): void {
		$html = (new DatetimeField(form: $this->form, name: 'date', value: $value, default: $default))->build();

		expect($html)->not->toContain('data-stored');
	})->with([
		'a default of now'  => ['', 'now'],
		'to the minute'     => ['2026-07-04T09:15', ''],
		'empty'             => ['', ''],
		'not a date at all' => ['2026-99-99T99:99:99', ''],
	]);
});
