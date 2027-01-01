<?php

declare(strict_types=1);

namespace TotalCMS\Bundled\Stripe;

use TotalCMS\Domain\Commerce\Store\Data\PageSurface;
use TotalCMS\Utils\Color\Colors\HexRgb;

/**
 * The colors a store chose for Stripe's checkout. Stripe draws its fields
 * in frames of its own that the store's page cannot style: the colors it
 * is told are the one way to make them match the site. Empty means
 * Stripe's own: the branding of the Stripe account on Stripe's page, and
 * its light theme in the form on the store's page.
 *
 * The two places take them differently. Stripe's own page takes them with
 * the Checkout Session. The form on the store's page refuses them there
 * and takes an appearance when it is mounted: a theme, light or dark, and
 * the same two colors.
 *
 * That form has no background of its own: its labels and its total sit on
 * the page. So its theme has to suit the page, and the one color that says
 * what the page is, is the Checkout Background.
 */
final readonly class StripeBranding
{
	/** Stripe's themes for its form: its light one, its dark one, and a light one with flat fields. */
	public const array THEMES = ['stripe', 'night', 'flat'];

	private const string DARK_THEME = 'night';

	/** What a dark form sits on when the store chose the dark theme and no color. */
	private const string DARK_SURFACE = '#1a1a1a';

	/**
	 * @param string $background `#rrggbb`, or '' for Stripe's own
	 * @param string $button     `#rrggbb`, or '' for Stripe's own
	 * @param string $theme      one of {@see self::THEMES} for the form on the store's page, or '' to go by the background
	 */
	public function __construct(
		public string $background = '',
		public string $button = '',
		public string $theme = '',
	) {
	}

	/**
	 * From the extension's two settings. A color field saves the hex beside
	 * its OKLCH coordinates, and a cleared one saves nothing. Stripe refuses
	 * three digits, so a short color is written out.
	 */
	public static function fromSettings(mixed $background, mixed $button, mixed $theme = ''): self
	{
		return new self(HexRgb::fromSetting($background)?->hex() ?? '', HexRgb::fromSetting($button)?->hex() ?? '', in_array($theme, self::THEMES, true) ? $theme : '');
	}

	/**
	 * What a Checkout Session for Stripe's own page is sent. Nothing when
	 * the store chose no color: a key sent empty would not mean "the
	 * account's own" to Stripe.
	 *
	 * @return array{branding_settings?: array<string,string>}
	 */
	public function forSession(): array
	{
		$settings = array_filter(['background_color' => $this->background, 'button_color' => $this->button], static fn (string $color): bool => $color !== '');

		return $settings === [] ? [] : ['branding_settings' => $settings];
	}

	/**
	 * The theme of the form on the store's page: the one the store chose,
	 * or the one its Checkout Background calls for. A dark background is a
	 * dark page, by the rule the built-in pages are drawn by, and gets
	 * Stripe's dark theme; any other, and none, gets the light one.
	 */
	public function theme(): string
	{
		if ($this->theme !== '') {
			return $this->theme;
		}

		return $this->onDark() ? self::DARK_THEME : self::THEMES[0];
	}

	/**
	 * The color the form on the store's page sits on, '' for white: the
	 * Checkout Background. A store that chose the dark theme and no color
	 * still needs a dark page under the form's light labels, so it is
	 * given one.
	 */
	public function surface(): string
	{
		return $this->background === '' && $this->theme() === self::DARK_THEME ? self::DARK_SURFACE : $this->background;
	}

	/**
	 * What the form on the store's page is mounted with. Its fields take
	 * the Checkout Background only when that suits the theme: a light
	 * theme's dark text on a dark field could not be read.
	 *
	 * @return array{theme: string, variables?: array<string,string>}
	 */
	public function appearance(): array
	{
		$theme     = $this->theme();
		$suits     = $this->background !== '' && ($theme === self::DARK_THEME) === $this->onDark();
		$variables = array_filter(['colorBackground' => $suits ? $this->background : '', 'colorPrimary' => $this->button], static fn (string $color): bool => $color !== '');

		return ['theme' => $theme] + ($variables === [] ? [] : ['variables' => $variables]);
	}

	private function onDark(): bool
	{
		return $this->background !== '' && PageSurface::on($this->background)->dark;
	}
}
