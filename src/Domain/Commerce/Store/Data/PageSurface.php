<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Data;

use TotalCMS\Utils\Color\ColorInterface;
use TotalCMS\Utils\Color\Colors\HexRgb;

/**
 * The colors of the store's built-in pages (pay, order, subscription,
 * download), worked out from the one color the payment provider draws its
 * form on. The provider's form is a frame the pay page cannot style, so
 * the page takes the form's color and never the other way round: a page
 * that followed the browser's dark mode by itself would put a white form
 * in a dark card. The pages a buyer sees after it keep the same colors.
 */
final readonly class PageSurface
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

	/** How much of the text color is in secondary text, and in the tint behind a message. */
	private const float MUTED = 0.68;

	private const float TINT = 0.06;

	/** What secondary text must still reach against the card: WCAG's ratio for body text. */
	private const float READABLE = 4.5;

	/** What a mark must reach against the card: WCAG's ratio for a drawn thing. */
	private const float VISIBLE = 3.0;

	/** Good news and bad news, each as a color for a light card and one for a dark card. */
	private const array GOOD = ['#1a7f37', '#4ac26b'];

	private const array BAD = ['#c62828', '#ff8182'];

	/**
	 * @param string $background the card every page's content sits on
	 * @param string $behind     the page around the card
	 * @param string $text       body text on the card
	 * @param string $muted      secondary text on the card: a date, a file size
	 * @param string $rule       a line between two rows
	 * @param string $tint       the background of a message on the card
	 * @param string $good       the mark beside good news: a payment received
	 * @param string $bad        the mark beside bad news: a payment that failed
	 * @param bool   $dark       whether the card is dark, so that the browser draws its own parts to match
	 */
	private function __construct(
		public string $background,
		public string $behind,
		public string $text,
		public string $muted,
		public string $rule,
		public string $tint,
		public string $good,
		public string $bad,
		public bool $dark,
	) {
	}

	/** @param string $background the provider's form color as a hex; anything else is white */
	public static function on(string $background): self
	{
		$card  = HexRgb::fromSetting($background) ?? HexRgb::of(self::WHITE);
		$light = HexRgb::of(self::LIGHT_TEXT);
		$text  = $card->readable(HexRgb::of(self::DARK_TEXT), $light);
		$dark  = $text->hex() === $light->hex();
		$muted = $text->mixedInto($card, self::MUTED);

		return new self(
			$card->hex(),
			$card->mixedInto(HexRgb::of('#000000'), $dark ? self::BEHIND_DARK : self::BEHIND_LIGHT)->hex(),
			$text->hex(),
			// On a mid-tone card softened text stops being readable: there it is the body text.
			($muted->contrastWith($card) >= self::READABLE ? $muted : $text)->hex(),
			$text->mixedInto($card, self::RULE)->hex(),
			$text->mixedInto($card, self::TINT)->hex(),
			self::mark($card, self::GOOD, $text),
			self::mark($card, self::BAD, $text),
			$dark,
		);
	}

	/**
	 * The color of a mark on the card: the one of the two that shows
	 * better, or the text color on a card where neither shows well enough
	 * (a mid green swallows both greens).
	 *
	 * @param array{string, string} $pair the mark for a light card, and for a dark one
	 */
	private static function mark(HexRgb $card, array $pair, ColorInterface $text): string
	{
		$mark = $card->readable(HexRgb::of($pair[0]), HexRgb::of($pair[1]));

		return ($mark->contrastWith($card) >= self::VISIBLE ? $mark : $text)->hex();
	}
}
