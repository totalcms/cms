<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Data;

use TotalCMS\Support\HexColor;

/**
 * The colors of the built-in pay page, worked out from the one color the
 * payment provider draws its form on. The provider's form is a frame the
 * page cannot style, so the page takes the form's color and never the
 * other way round: a page that followed the browser's dark mode by itself
 * would put a white form in a dark card.
 */
final readonly class PaySurface
{
	/** The form's color when the provider names none: every provider's own default is a white form. */
	private const string WHITE = '#ffffff';

	private const string DARK_TEXT = '#1c1c1c';

	private const string LIGHT_TEXT = '#ececec';

	/** How much of the card's color the page behind it keeps; the rest is black. */
	private const float BEHIND_LIGHT = 0.96;

	private const float BEHIND_DARK = 0.65;

	/** How much of the text color is in a rule between two lines; the rest is the card. */
	private const float RULE = 0.12;

	private function __construct(
		public string $background,
		public string $behind,
		public string $text,
		public string $rule,
		public bool $dark,
	) {
	}

	/** @param string $background the provider's form color as a hex; anything else is white */
	public static function on(string $background): self
	{
		$card  = HexColor::from($background) ?? HexColor::of(self::WHITE);
		$light = HexColor::of(self::LIGHT_TEXT);
		$text  = $card->readable(HexColor::of(self::DARK_TEXT), $light);
		$dark  = $text->hex() === $light->hex();

		return new self(
			$card->hex(),
			$card->mixedInto(HexColor::of('#000000'), $dark ? self::BEHIND_DARK : self::BEHIND_LIGHT)->hex(),
			$text->hex(),
			$text->mixedInto($card, self::RULE)->hex(),
			$dark,
		);
	}
}
