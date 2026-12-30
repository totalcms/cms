<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Adapter;

use Cake\I18n\I18n;
use TotalCMS\Domain\Locale\LocaleRegistry;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Support\Config;

/**
 * Twig sub-adapter for locale and internationalization.
 *
 * Accessed in Twig as `cms.locale.*`.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") each public method is a
 *                                                 `cms.locale.…` call a template makes
 */
readonly class LocaleTwigAdapter
{
	/** Style => how PHP writes it when the intl extension is missing. */
	private const array PLAIN_DATES = ['full' => 'l, F j, Y', 'long' => 'F j, Y', 'medium' => 'M j, Y', 'short' => 'n/j/y'];

	/** Style => IntlDateFormatter's constant for it (FULL, LONG, MEDIUM, SHORT). */
	private const array DATE_STYLES = ['full' => 0, 'long' => 1, 'medium' => 2, 'short' => 3];

	public function __construct(
		private TranslationService $translator,
		private Config $config,
	) {
	}

	/**
	 * Return a `{label => code}` map for use in language pickers.
	 *
	 * Reads from `LocaleRegistry` so the locale table has a single source of
	 * truth across the settings UI, FormFields, Twig helper, and this method.
	 * Labels are the registry's native-language strings (Deutsch, 日本語,
	 * العربية, etc.) — same convention as the locale-picker dropdowns.
	 *
	 * @return array<string,string>
	 */
	public function languages(): array
	{
		$out = [];
		foreach (LocaleRegistry::all() as $code => $meta) {
			$out[$meta['label']] = $code;
		}

		return $out;
	}

	/**
	 * Set the locale for internationalization (dates, numbers, relative time)
	 * and the language of Total CMS's own text (form messages, errors) for the
	 * rest of the request. Useful for multilingual sites to switch locale per page.
	 * Dates and numbers need the PHP intl extension; the translations do not.
	 *
	 * Usage in Twig: {{ cms.locale.set('de_DE') }}
	 *
	 * @param string $locale The locale code (e.g., 'de_DE', 'fr_FR', 'ja_JP')
	 *
	 * @return string Empty string (no output in template)
	 */
	public function set(string $locale): string
	{
		// Unknown or malformed values leave Total CMS's text alone; set() never throws.
		$resolved = $this->translator->resolveLocale($locale);
		if ($resolved !== null) {
			$this->translator->setLocale($resolved);
		}

		if (extension_loaded('intl')) {
			\Locale::setDefault($locale);
			I18n::setLocale($locale);
		}

		return '';
	}

	/**
	 * The language Total CMS's own text is rendered in right now. Unlike get(),
	 * it needs no intl and follows set() and the signed-in user's language.
	 */
	public function translatorLocale(): string
	{
		return $this->translator->getLocale();
	}

	/**
	 * Get the current locale.
	 * Requires the PHP intl extension to be installed.
	 *
	 * Usage in Twig: {{ cms.locale.get() }}
	 *
	 * @return string The current locale code (defaults to 'en_US' if intl not available)
	 */
	public function get(): string
	{
		if (!extension_loaded('intl')) {
			return 'en_US';
		}

		return I18n::getLocale();
	}

	/**
	 * The current locale as a BCP-47 language tag for the HTML `lang` attribute
	 * (e.g. 'en_US' → 'en-US'). Put on the <html> tag so screen readers,
	 * hyphenation, and spellcheck match the admin's rendered language.
	 *
	 * Usage in Twig: <html lang="{{ cms.locale.htmlLang() }}">
	 */
	public function htmlLang(): string
	{
		return str_replace('_', '-', $this->get());
	}

	/**
	 * A date written out in the language the page's own text is in, where
	 * the `|date` filter always writes English month names.
	 *
	 * Usage in Twig: {{ cms.locale.date(order.created) }}
	 *
	 * @param mixed  $value a date string, a timestamp or a DateTime; anything else gives ''
	 * @param string $style `long` (December 30, 2026), `medium` (Dec 30, 2026), `short` (12/30/26) or `full` (with the weekday)
	 */
	public function date(mixed $value, string $style = 'long'): string
	{
		$date = $this->dateOf($value);
		if (!$date instanceof \DateTimeImmutable) {
			return '';
		}

		$zone = $this->config->timezone !== '' ? $this->config->timezone : date_default_timezone_get();
		try {
			$date = $date->setTimezone(new \DateTimeZone($zone));
		} catch (\Exception) {
			$zone = $date->getTimezone()->getName();
		}

		// Without the intl extension there are no month names but English ones.
		if (class_exists(\IntlDateFormatter::class)) {
			try {
				$written = new \IntlDateFormatter($this->translator->getLocale(), self::DATE_STYLES[$style] ?? \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, $zone)->format($date);
			} catch (\Throwable) {
				$written = false;
			}
			if (is_string($written)) {
				return $written;
			}
		}

		return $date->format(self::PLAIN_DATES[$style] ?? self::PLAIN_DATES['long']);
	}

	private function dateOf(mixed $value): ?\DateTimeImmutable
	{
		if ($value instanceof \DateTimeInterface) {
			return \DateTimeImmutable::createFromInterface($value);
		}
		if (is_int($value) || (is_string($value) && preg_match('/^-?\d+\z/', $value) === 1)) {
			return new \DateTimeImmutable('@' . $value);
		}
		if (!is_string($value) || trim($value) === '') {
			return null;
		}

		try {
			return new \DateTimeImmutable($value);
		} catch (\Exception) {
			return null;
		}
	}

	/**
	 * Translate a key from the admin domain.
	 *
	 * Usage in Twig: {{ cms.locale.t('nav.collections') }}
	 *
	 * @param array<string,string> $params
	 */
	public function t(string $key, array $params = []): string
	{
		// Bare-name parameter normalization ({user: id} → {user}/%user%)
		// happens in TranslationService::trans() — the choke point every
		// t() entry route shares.
		return $this->translator->trans($key, $params, 'admin');
	}

	/**
	 * Translate a key (alias for t()).
	 *
	 * @param array<string,string> $params
	 */
	public function translate(string $key, array $params = []): string
	{
		return $this->t($key, $params);
	}

	/**
	 * Get JavaScript translations as an array.
	 * Used to inject translations into the page for JS consumption.
	 *
	 * Usage in Twig: {{ cms.locale.jsTranslations()|json_encode|raw }}
	 *
	 * @return array<string,string>
	 */
	public function jsTranslations(): array
	{
		return $this->translator->getCatalog('js');
	}

	// -------------------------------------------------------------------
	// Localized field-value helpers (Pro). Operate on the locale-keyed
	// dict stored by `localizedtext` / `localizedstyledtext` field types.
	// Direct array access (post.title.de, post.title['en_US']) bypasses
	// these helpers and gives you the raw value with no fallback chain.
	// -------------------------------------------------------------------

	/**
	 * Look up a localized text value from a locale-keyed dict, applying the
	 * deterministic fallback chain:
	 *   1. Canonicalize the requested locale (case-insensitive input).
	 *   2. Exact match on the dict.
	 *   3. Region fall-up: `de_DE` → bare `de`.
	 *   4. Region fall-down: bare `en` → first matching `en_*` in the order
	 *      of the site's configured locales.
	 *   5. Site default — try `$config->i18n['default']` as the last resort
	 *      before giving up. Sparse-data templates (object has only an
	 *      English value but a German request comes in) get the English
	 *      value instead of an empty cell.
	 *   6. Empty string.
	 *
	 * Usage in Twig:
	 *   {{ cms.locale.text(post.title, 'de') }}    {# explicit locale #}
	 *   {{ cms.locale.text(post.title) }}          {# current locale (cms.locale.get()) #}
	 *
	 * When the locale is omitted, it defaults to the current intl/Cake locale
	 * — the same value returned by `cms.locale.get()`. Set it once per page
	 * with `cms.locale.set('de_DE')` and all subsequent `text()` calls follow.
	 *
	 * @param mixed       $value  Expected: array<string,string>. Other shapes return ''.
	 * @param string|null $locale requested locale (case-insensitive); null = current locale
	 */
	public function text(mixed $value, ?string $locale = null): string
	{
		if (!is_array($value) || $value === []) {
			return '';
		}

		$canonical = self::canonicalizeLocale($locale ?? $this->get());
		if ($canonical === '') {
			return '';
		}

		// 1. Exact match
		if (isset($value[$canonical]) && is_scalar($value[$canonical])) {
			return (string)$value[$canonical];
		}

		// 2. Region fall-up: `de_DE` → `de`
		if (str_contains($canonical, '_')) {
			$bare = explode('_', $canonical, 2)[0];
			if (isset($value[$bare]) && is_scalar($value[$bare])) {
				return (string)$value[$bare];
			}
		}

		// 3. Region fall-down: bare `en` → first matching `en_*` in
		//    configured locales order. Falls back to alphabetical dict
		//    order if no site locales are configured.
		if (!str_contains($canonical, '_')) {
			$prefix = $canonical . '_';

			foreach ($this->config->i18n['available'] as $configured) {
				$code = (string)($configured['code'] ?? '');
				if ($code !== '' && str_starts_with($code, $prefix) && isset($value[$code]) && is_scalar($value[$code])) {
					return (string)$value[$code];
				}
			}

			// Fallback: scan the value dict directly in insertion order.
			foreach ($value as $key => $val) {
				if (is_string($key) && str_starts_with($key, $prefix) && is_scalar($val)) {
					return (string)$val;
				}
			}
		}

		// 4. Site-default fallback. When the requested locale yields nothing,
		//    try the site's `i18n.default` as a last resort before giving up.
		//    Skip when the default IS the requested code (already tried in
		//    step 1) to avoid redundant work.
		$siteDefault = self::canonicalizeLocale($this->config->i18n['default']);
		if ($siteDefault !== '' && $siteDefault !== $canonical && isset($value[$siteDefault]) && is_scalar($value[$siteDefault])) {
			return (string)$value[$siteDefault];
		}

		return '';
	}

	/**
	 * Same as text() but reserved for `localizedstyledtext` content. Returned
	 * value is HTML — pipe through `|raw` in templates to render unescaped.
	 *
	 * Usage in Twig:
	 *   {{ cms.locale.styledtext(post.body, 'de')|raw }}    {# explicit locale #}
	 *   {{ cms.locale.styledtext(post.body)|raw }}          {# current locale #}
	 */
	public function styledtext(mixed $value, ?string $locale = null): string
	{
		return $this->text($value, $locale);
	}

	/**
	 * Normalize a locale code to the canonical BCP-47-shaped form, written
	 * with underscores so it matches our registry keys:
	 *
	 *   - Language: lowercase (`de`, `sr`).
	 *   - Region:   uppercase (`DE`, `RS`).
	 *   - Script:   title case (`Latn`, `Cyrl`, `Hans`).
	 *
	 * Accepted shapes (input may use `_` or `-`):
	 *   `de`               → `de`
	 *   `en-us`            → `en_US`
	 *   `sr-latn-rs`       → `sr_Latn_RS`
	 *   `sr_CYRL_rs`       → `sr_Cyrl_RS`
	 *
	 * Empty input returns empty string. Extra subtags beyond language/script/region
	 * are dropped — we don't carry variant or extension subtags in the registry.
	 */
	public static function canonicalizeLocale(string $locale): string
	{
		$locale = trim($locale);
		if ($locale === '') {
			return '';
		}

		// Accept either `en_US` or `en-US` style on input; canonical is underscore.
		$locale = str_replace('-', '_', $locale);
		$parts  = array_values(array_filter(explode('_', $locale), fn (string $p): bool => $p !== ''));

		$lang = strtolower($parts[0] ?? '');
		if ($lang === '') {
			return '';
		}

		// Two subtags: `lang_REGION`. Three: `lang_Script_REGION` (BCP-47 shape
		// for languages with multiple scripts in active use, like Serbian).
		// A 4-char second subtag (`Latn`, `Cyrl`, `Hans`, `Hant`) is ISO 15924
		// — title-case it. Anything 2-3 chars is a region — uppercase it.
		$out = $lang;

		if (isset($parts[1])) {
			$out .= '_' . self::canonicalizeSubtag($parts[1]);
		}

		if (isset($parts[2])) {
			$out .= '_' . self::canonicalizeSubtag($parts[2]);
		}

		return $out;
	}

	/**
	 * Casing rule per ISO 15924 / ISO 3166-1: 4-letter subtag is a script
	 * (title case), 2-3 letters / digits is a region (upper case).
	 */
	private static function canonicalizeSubtag(string $subtag): string
	{
		if (strlen($subtag) === 4) {
			return ucfirst(strtolower($subtag));
		}

		return strtoupper($subtag);
	}
}
