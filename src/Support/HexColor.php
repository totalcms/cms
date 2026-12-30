<?php

declare(strict_types=1);

namespace TotalCMS\Support;

/**
 * A color as six hex digits: what a color field saves, what an email client
 * reads and what a payment provider takes for its form.
 */
final readonly class HexColor
{
	private function __construct(private string $hex)
	{
	}

	/**
	 * The color a setting holds, or null when it holds none. A color field
	 * saves the hex beside its OKLCH coordinates; a setting typed by hand is
	 * the hex alone. Three digits are written out as six.
	 */
	public static function from(mixed $value): ?self
	{
		$text = is_array($value) ? ($value['hex'] ?? '') : $value;
		$hex  = is_string($text) ? strtolower(trim($text)) : '';
		if (preg_match('~^#(?:[0-9a-f]{3}|[0-9a-f]{6})$~', $hex) !== 1) {
			return null;
		}
		if (strlen($hex) === 4) {
			$hex = '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3];
		}

		return new self($hex);
	}

	/**
	 * A color the code itself names, as `#rgb` or `#rrggbb`.
	 *
	 * @throws \InvalidArgumentException when it is not a hex color
	 */
	public static function of(string $hex): self
	{
		return self::from($hex) ?? throw new \InvalidArgumentException("Not a hex color: {$hex}");
	}

	/** As `#rrggbb`, in lower case. */
	public function hex(): string
	{
		return $this->hex;
	}

	/**
	 * Red, green and blue, 0 to 255.
	 *
	 * @return array{int, int, int}
	 */
	public function channels(): array
	{
		return [(int)hexdec(substr($this->hex, 1, 2)), (int)hexdec(substr($this->hex, 3, 2)), (int)hexdec(substr($this->hex, 5, 2))];
	}

	/** How light the color is to the eye, 0 (black) to 1 (white): WCAG's relative luminance. */
	public function luminance(): float
	{
		$linear = static function (int $channel): float {
			$value = $channel / 255;

			return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
		};

		return array_sum(array_map(
			static fn (int $channel, float $weight): float => $linear($channel) * $weight,
			$this->channels(),
			[0.2126, 0.7152, 0.0722],
		));
	}

	/** WCAG's contrast ratio between the two colors, 1 (the same) to 21 (black on white). */
	public function contrastWith(self $other): float
	{
		$mine   = $this->luminance();
		$theirs = $other->luminance();

		return (max($mine, $theirs) + 0.05) / (min($mine, $theirs) + 0.05);
	}

	/** The one of the two that reads better as text on this color; the dark one when they tie. */
	public function readable(self $dark, self $light): self
	{
		return $this->contrastWith($dark) >= $this->contrastWith($light) ? $dark : $light;
	}

	/**
	 * This color mixed into another.
	 *
	 * @param float $share how much of the result is this color, 0 to 1; the rest is the other
	 */
	public function mixedInto(self $other, float $share): self
	{
		$share = max(0.0, min(1.0, $share));
		$mixed = array_map(
			static fn (int $mine, int $theirs): int => (int)round($theirs - ($theirs - $mine) * $share),
			$this->channels(),
			$other->channels(),
		);

		return new self(sprintf('#%02x%02x%02x', ...$mixed));
	}
}
