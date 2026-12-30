<?php

declare(strict_types=1);

namespace TotalCMS\Bundled\Stripe;

use TotalCMS\Utils\Color\Colors\HexRgb;

/**
 * The colors a store chose for Stripe's checkout. Stripe draws its form in
 * a frame of its own that the store's page cannot style, and it has no
 * dark mode to switch on: the colors sent with a checkout are the one way
 * to make its form match the site. Empty means the branding of the Stripe
 * account, as Stripe does when nothing is sent.
 */
final readonly class StripeBranding
{
	/**
	 * @param string $background `#rrggbb`, or '' for the account's own
	 * @param string $button     `#rrggbb`, or '' for the account's own
	 */
	public function __construct(
		public string $background = '',
		public string $button = '',
	) {
	}

	/**
	 * From the extension's two settings. A color field saves the hex beside
	 * its OKLCH coordinates, and a cleared one saves nothing. Stripe refuses
	 * three digits, so a short color is written out.
	 */
	public static function fromSettings(mixed $background, mixed $button): self
	{
		return new self(HexRgb::fromSetting($background)?->hex() ?? '', HexRgb::fromSetting($button)?->hex() ?? '');
	}

	/**
	 * What a Checkout Session is sent, on Stripe's page and on the store's.
	 * Nothing when the store chose no color: a key sent empty would not
	 * mean "the account's own" to Stripe.
	 *
	 * @return array{branding_settings?: array<string,string>}
	 */
	public function forSession(): array
	{
		$settings = array_filter(['background_color' => $this->background, 'button_color' => $this->button], static fn (string $color): bool => $color !== '');

		return $settings === [] ? [] : ['branding_settings' => $settings];
	}
}
