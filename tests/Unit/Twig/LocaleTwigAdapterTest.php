<?php

declare(strict_types=1);

use TotalCMS\Domain\Property\Data\LocalizedtextData;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Adapter\LocaleTwigAdapter;
use TotalCMS\Support\Config;

/**
 * Build a LocaleTwigAdapter with a Config containing the given locale list.
 *
 * Config::__construct expects a full settings array; using
 * newInstanceWithoutConstructor and assigning the few properties we touch
 * (per CLAUDE.md guidance) keeps the test isolated from the rest of the
 * config machinery. TranslationService is a real one: set() switches its
 * locale, which a bare instance cannot do.
 *
 * @param array<int,array<string,string>> $locales
 */
function makeLocaleAdapter(array $locales = []): LocaleTwigAdapter
{
	$configRef    = new ReflectionClass(Config::class);
	$config       = $configRef->newInstanceWithoutConstructor();
	$config->i18n = [
		'default'   => $locales[0]['code'] ?? '',
		'available' => $locales,
	];

	$configRef->getProperty('locale')->setValue($config, 'en_US');
	$translator = new TranslationService($config, dirname(__DIR__, 3) . '/resources/translations');

	return new LocaleTwigAdapter($translator, $config);
}

describe('LocaleTwigAdapter::canonicalizeLocale', function (): void {
	test('lowercases language, uppercases region', function (): void {
		expect(LocaleTwigAdapter::canonicalizeLocale('en_US'))->toBe('en_US');
		expect(LocaleTwigAdapter::canonicalizeLocale('en_us'))->toBe('en_US');
		expect(LocaleTwigAdapter::canonicalizeLocale('EN_US'))->toBe('en_US');
		expect(LocaleTwigAdapter::canonicalizeLocale('En_Us'))->toBe('en_US');
	});

	test('accepts dash separator and normalizes to underscore', function (): void {
		expect(LocaleTwigAdapter::canonicalizeLocale('en-US'))->toBe('en_US');
		expect(LocaleTwigAdapter::canonicalizeLocale('pt-br'))->toBe('pt_BR');
	});

	test('leaves bare language codes lowercase', function (): void {
		expect(LocaleTwigAdapter::canonicalizeLocale('de'))->toBe('de');
		expect(LocaleTwigAdapter::canonicalizeLocale('DE'))->toBe('de');
		expect(LocaleTwigAdapter::canonicalizeLocale('Fr'))->toBe('fr');
	});

	test('returns empty for empty input', function (): void {
		expect(LocaleTwigAdapter::canonicalizeLocale(''))->toBe('');
		expect(LocaleTwigAdapter::canonicalizeLocale('   '))->toBe('');
	});

	test('title-cases script subtag in language-script-region form', function (): void {
		// BCP-47 casing convention: script in title case (ISO 15924), region
		// upper. Same rule whether the caller passes underscores or dashes.
		expect(LocaleTwigAdapter::canonicalizeLocale('sr_Latn_RS'))->toBe('sr_Latn_RS');
		expect(LocaleTwigAdapter::canonicalizeLocale('sr-latn-rs'))->toBe('sr_Latn_RS');
		expect(LocaleTwigAdapter::canonicalizeLocale('SR_CYRL_RS'))->toBe('sr_Cyrl_RS');
		expect(LocaleTwigAdapter::canonicalizeLocale('zh-Hans-CN'))->toBe('zh_Hans_CN');
	});
});

describe('LocaleTwigAdapter::htmlLang', function (): void {
	test('returns the current locale as a BCP-47 tag (underscore → dash)', function (): void {
		if (!extension_loaded('intl')) {
			$this->markTestSkipped('intl extension required for set()/get()');
		}

		$adapter = makeLocaleAdapter();

		$adapter->set('de_DE');
		expect($adapter->htmlLang())->toBe('de-DE');

		$adapter->set('en_US');
		expect($adapter->htmlLang())->toBe('en-US');
	});

	test('leaves a bare language code unchanged', function (): void {
		if (!extension_loaded('intl')) {
			$this->markTestSkipped('intl extension required for set()/get()');
		}

		$adapter = makeLocaleAdapter();
		$adapter->set('fr');

		expect($adapter->htmlLang())->toBe('fr');
	});
});

describe('LocaleTwigAdapter::text — exact match', function (): void {
	test('returns exact match for canonical locale', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About', 'de' => 'Über'];

		expect($adapter->text($value, 'en_US'))->toBe('About');
		expect($adapter->text($value, 'de'))->toBe('Über');
	});

	test('case-insensitive on locale arg', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About'];

		expect($adapter->text($value, 'en_us'))->toBe('About');
		expect($adapter->text($value, 'EN_US'))->toBe('About');
		expect($adapter->text($value, 'En_Us'))->toBe('About');
	});

	test('accepts dashed input form', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About'];

		expect($adapter->text($value, 'en-US'))->toBe('About');
	});
});

describe('LocaleTwigAdapter::text — fallback chain', function (): void {
	test('region fall-up: de_DE → de', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About', 'de' => 'Über'];

		expect($adapter->text($value, 'de_DE'))->toBe('Über');
	});

	test('region fall-down: en → first matching en_* in configured order', function (): void {
		$adapter = makeLocaleAdapter([
			['code' => 'en_US', 'label' => 'English (US)', 'dir' => 'ltr'],
			['code' => 'en_GB', 'label' => 'English (UK)', 'dir' => 'ltr'],
		]);
		$value = ['en_US' => 'About US', 'en_GB' => 'About UK'];

		expect($adapter->text($value, 'en'))->toBe('About US');
	});

	test('region fall-down respects configured order', function (): void {
		$adapter = makeLocaleAdapter([
			['code' => 'en_GB', 'label' => 'English (UK)', 'dir' => 'ltr'],
			['code' => 'en_US', 'label' => 'English (US)', 'dir' => 'ltr'],
		]);
		$value = ['en_US' => 'About US', 'en_GB' => 'About UK'];

		expect($adapter->text($value, 'en'))->toBe('About UK');
	});

	test('region fall-down falls back to dict insertion order when no configured locales', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_GB' => 'About UK', 'en_US' => 'About US'];

		expect($adapter->text($value, 'en'))->toBe('About UK');
	});

	test('returns empty string when no fallback can be found', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About'];

		expect($adapter->text($value, 'fr'))->toBe('');
		expect($adapter->text($value, 'ja_JP'))->toBe('');
	});
});

describe('LocaleTwigAdapter::text — defensive input', function (): void {
	test('returns empty for non-array value', function (): void {
		$adapter = makeLocaleAdapter();

		expect($adapter->text('plain string', 'de'))->toBe('');
		expect($adapter->text(null, 'de'))->toBe('');
		expect($adapter->text(42, 'de'))->toBe('');
	});

	test('returns empty for empty dict', function (): void {
		$adapter = makeLocaleAdapter();

		expect($adapter->text([], 'de'))->toBe('');
	});

	test('returns empty for empty locale arg', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About'];

		expect($adapter->text($value, ''))->toBe('');
	});
});

describe('LocaleTwigAdapter::styledtext', function (): void {
	test('mirrors text() behavior', function (): void {
		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => '<p>About</p>', 'de' => '<p>Über</p>'];

		expect($adapter->styledtext($value, 'de'))->toBe('<p>Über</p>');
		expect($adapter->styledtext($value, 'fr'))->toBe('');
	});
});

describe('LocaleTwigAdapter::text — null locale defaults to current locale', function (): void {
	test('uses cms.locale.get() when locale arg is omitted', function (): void {
		if (!extension_loaded('intl')) {
			$this->markTestSkipped('intl extension required for set()/get()');
		}

		$adapter = makeLocaleAdapter();
		$value   = ['en_US' => 'About', 'de' => 'Über'];

		// Sequence mirrors the documented page pattern: set once at the top,
		// then call text() with no locale across the page.
		$adapter->set('de');
		expect($adapter->text($value))->toBe('Über');
		expect($adapter->styledtext($value))->toBe('Über');

		$adapter->set('en_US');
		expect($adapter->text($value))->toBe('About');
	});

	test('customer case: set(en_US) but data authored under bare en — fall-up resolves it', function (): void {
		// Repro of a real support case. Operator set the page locale to the full
		// `en_US` but saved every localizedtext value under the bare `en` key.
		// With no locale passed to the macro, text() reads the current locale
		// (en_US), misses on exact match, then region fall-up (en_US → en) must
		// find the authored content. If THIS fails, the helper has a bug; if it
		// passes, the customer's template was using direct array access
		// (post.title['en_US']) which bypasses the fallback chain entirely.
		if (!extension_loaded('intl')) {
			$this->markTestSkipped('intl extension required for set()/get()');
		}

		$adapter = makeLocaleAdapter();
		$value   = ['en' => 'About', 'de' => 'Über'];

		$adapter->set('en_US');
		expect($adapter->text($value))->toBe('About');
		expect($adapter->styledtext($value))->toBe('About');

		// Same thing with the locale passed explicitly — must match the
		// no-arg behavior above.
		expect($adapter->text($value, 'en_US'))->toBe('About');
	});
});

describe('LocaleTwigAdapter::text — site-default fallback', function (): void {
	test('falls back to i18n.default when the requested locale is missing', function (): void {
		// Site default is en_US (the first in the configured list — see
		// makeLocaleAdapter()). A French request that the dict can\'t satisfy
		// should reach for en_US as the last-resort step before empty.
		$adapter = makeLocaleAdapter([
			['code' => 'en_US', 'label' => 'English (US)', 'dir' => 'ltr'],
			['code' => 'de',    'label' => 'Deutsch',      'dir' => 'ltr'],
		]);
		$value = ['en_US' => 'Hello'];

		expect($adapter->text($value, 'fr'))->toBe('Hello');
		expect($adapter->text($value, 'ja_JP'))->toBe('Hello');
	});

	test('site-default fallback does not loop when the request is the default', function (): void {
		$adapter = makeLocaleAdapter([
			['code' => 'en_US', 'label' => 'English (US)', 'dir' => 'ltr'],
		]);
		// dict has no en_US, no en, nothing. Requesting en_US (which IS the
		// site default) should NOT recurse back into the default — it should
		// give up and return empty.
		expect($adapter->text(['xx_XX' => 'orphan'], 'en_US'))->toBe('');
	});

	test('returns empty when no site default is configured and no fallback path matches', function (): void {
		$adapter = makeLocaleAdapter();  // no available locales, no default
		$value   = ['en_US' => 'Hello'];

		expect($adapter->text($value, 'fr'))->toBe('');
	});

	test('region fall-up still runs before site-default fallback', function (): void {
		// Make sure adding step 5 didn\'t short-circuit step 3.
		$adapter = makeLocaleAdapter([
			['code' => 'en_US', 'label' => 'English (US)', 'dir' => 'ltr'],
			['code' => 'de',    'label' => 'Deutsch',      'dir' => 'ltr'],
		]);
		$value = ['en_US' => 'Hello', 'de' => 'Hallo'];

		// Request `de_DE` — should fall UP to `de` (Hallo), not to the
		// site default (en_US's Hello).
		expect($adapter->text($value, 'de_DE'))->toBe('Hallo');
	});
});

describe('LocalizedtextData REST serialization shape', function (): void {
	test('transform() returns the full locale-keyed dict (no resolution)', function (): void {
		// The REST API path uses `ObjectData::toArray()` which calls
		// `transform()` on every PropertyData object. For localized fields
		// the contract is "always return the full multi-locale object" —
		// no server-side resolution to a single locale in 3.5. This test
		// is the contract guard.
		$data = new LocalizedtextData([
			'en_US' => 'Welcome',
			'de'    => 'Willkommen',
			'ar'    => 'أهلا بك',
		]);

		$out = $data->transform();
		expect($out)->toBe([
			'en_US' => 'Welcome',
			'de'    => 'Willkommen',
			'ar'    => 'أهلا بك',
		]);

		// json_encode round-trip = what the REST response body looks like.
		$json = (string)json_encode($out, JSON_UNESCAPED_UNICODE);
		expect($json)->toContain('"en_US":"Welcome"');
		expect($json)->toContain('"de":"Willkommen"');
		expect($json)->toContain('"ar":"أهلا بك"');
	});

	test('transform() preserves empty-string locales (no value dropping)', function (): void {
		// A locale that's been authored as empty should round-trip as empty —
		// downstream callers may treat "" differently from "key absent",
		// and the REST shape must distinguish them.
		$data = new LocalizedtextData([
			'en_US' => 'Welcome',
			'de'    => '',
			'ar'    => '',
		]);

		expect($data->transform())->toBe([
			'en_US' => 'Welcome',
			'de'    => '',
			'ar'    => '',
		]);
	});
});

describe('LocaleTwigAdapter::set', function (): void {
	/**
	 * An adapter backed by a real TranslationService on the site locale en_US.
	 */
	function makeTranslatingAdapter(): array
	{
		$configRc = new ReflectionClass(Config::class);
		$config   = $configRc->newInstanceWithoutConstructor();
		$configRc->getProperty('locale')->setValue($config, 'en_US');
		$translator = new TranslationService($config, dirname(__DIR__, 3) . '/resources/translations');

		return [new LocaleTwigAdapter($translator, $config), $translator];
	}

	test('set() switches the core translation catalog', function (): void {
		[$adapter, $translator] = makeTranslatingAdapter();

		try {
			$adapter->set('es');
			expect($translator->trans('confirm.delete_image', [], 'js'))->toBe('¿Está seguro de que desea eliminar esta imagen?')
				->and($adapter->jsTranslations()['confirm.delete_image'])->toBe('¿Está seguro de que desea eliminar esta imagen?');

			$adapter->set('en_US');
			expect($translator->trans('confirm.delete_image', [], 'js'))->toBe('Are you sure that you want to delete this image?')
				->and($adapter->jsTranslations()['confirm.delete_image'])->toBe('Are you sure that you want to delete this image?');
		} finally {
			$adapter->set('en_US');
		}
	});

	test('set() with an unknown locale keeps English', function (): void {
		[$adapter, $translator] = makeTranslatingAdapter();

		try {
			$adapter->set('xx');
			expect($translator->trans('confirm.delete_image', [], 'js'))->toBe('Are you sure that you want to delete this image?');
		} finally {
			$adapter->set('en_US');
		}
	});
});

describe('LocaleTwigAdapter::set', function (): void {
	test('a region with no file of its own still gives the language catalog', function (): void {
		$adapter = makeLocaleAdapter();
		$adapter->set('es-MX');

		expect($adapter->t('demo.refused'))->toBe('Este sitio está en modo de demostración, por lo que no se puede guardar.');
	});

	test('a malformed value is ignored and does not throw', function (): void {
		$adapter = makeLocaleAdapter();
		$before  = $adapter->translatorLocale();

		expect($adapter->set('zh Hant'))->toBe('');
		expect($adapter->set('xx'))->toBe('');
		expect($adapter->translatorLocale())->toBe($before);
	});
});

/*
 * `|date` always writes English month names, so a page in another language
 * had no way to write "30. Dezember 2026". cms.locale.date() writes a date
 * in the language the page's own text is in.
 */
describe('LocaleTwigAdapter::date', function (): void {
	/** An adapter on $locale, in the timezone a site would set. */
	function makeDatingAdapter(string $locale, string $timezone = 'UTC'): LocaleTwigAdapter
	{
		$configRc = new ReflectionClass(Config::class);
		$config   = $configRc->newInstanceWithoutConstructor();
		$configRc->getProperty('locale')->setValue($config, $locale);
		$config->timezone = $timezone;

		return new LocaleTwigAdapter(new TranslationService($config, dirname(__DIR__, 3) . '/resources/translations'), $config);
	}

	test('writes a date as the |date filter did, in English', function (): void {
		$adapter = makeDatingAdapter('en_US');

		expect($adapter->date('2026-12-30T10:00:00+00:00'))->toBe('December 30, 2026')
			->and($adapter->date('2026-12-30T10:00:00+00:00', 'medium'))->toBe('Dec 30, 2026')
			->and($adapter->date(new DateTimeImmutable('2026-03-05 12:00:00 UTC')))->toBe('March 5, 2026')
			->and($adapter->date(1798624800))->toBe('December 30, 2026');
	});

	test('writes the month in the language of the page', function (): void {
		expect(makeDatingAdapter('de_DE')->date('2026-12-30T10:00:00+00:00'))->toBe('30. Dezember 2026')
			->and(makeDatingAdapter('es_ES')->date('2026-12-30T10:00:00+00:00'))->toContain('diciembre')
			->and(makeDatingAdapter('pl_PL')->date('2026-12-30T10:00:00+00:00'))->toContain('grudnia');
	})->skip(!extension_loaded('intl'), 'month names in other languages need the intl extension');

	test('writes the day it is in the site\'s timezone', function (): void {
		expect(makeDatingAdapter('en_US', 'America/Los_Angeles')->date('2026-12-31T03:00:00+00:00'))->toBe('December 30, 2026')
			->and(makeDatingAdapter('en_US', 'Asia/Tokyo')->date('2026-12-30T20:00:00+00:00'))->toBe('December 31, 2026');
	});

	test('gives nothing for a value that is not a date, and never throws into a page', function (): void {
		$adapter = makeDatingAdapter('en_US');

		expect($adapter->date(''))->toBe('')
			->and($adapter->date(null))->toBe('')
			->and($adapter->date('the day after the fair'))->toBe('')
			->and($adapter->date(['2026']))->toBe('')
			->and($adapter->date('2026-12-30', 'sideways'))->toBe('December 30, 2026');
	});

	test('falls back to the server timezone when the site names one PHP does not know', function (): void {
		expect(makeDatingAdapter('en_US', 'Mars/Olympus')->date('2026-12-30T12:00:00+00:00'))->not->toBe('');
	});
});
