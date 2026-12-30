<?php

namespace TotalCMS\Utils\Color;

use TotalCMS\Utils\Color\Colors\HexRgb;
use TotalCMS\Utils\Color\Colors\Hsl;
use TotalCMS\Utils\Color\Colors\LinRgb;
use TotalCMS\Utils\Color\Colors\OkLab;
use TotalCMS\Utils\Color\Colors\OkLch;
use TotalCMS\Utils\Color\Colors\Rgb;
use TotalCMS\Utils\Color\Colors\XyzD65;

/**
 * An immutable object representing a color expressed in a precise and supported color space.
 *
 * It can be converted to another supported color space using one of the to...() methods.
 * Variant instances can be created with the change() method.
 *
 * This class is abstract so it can not be instanciated directly.
 * It is inherited by all classes in the TotalCMS\Utils\Color\Colors namespace.
 */
abstract class Color implements \Stringable
{
	/* #region Magic Methods */
	/**
	 * Returns the color as a CSS string (examples: '#ff0000', 'rgb(100% 0% 0% / 100%)'...).
	 * This method is a shortcut to calling the stringify() method with its default parameters.
	 */
	#[\Override]
	public function __toString(): string
	{
		return $this->stringify();
	}

	/* #endregion */
	/* #region Public Static Methods */
	/**
	 * Returns the ColorSpace instance corresponding to the current color.
	 */
	public static function space(): ColorSpace
	{
		return ColorSpace::from(static::class);
	}

	/* #endregion */

	/* #region Public Methods */

	/**
	 * Returns an array containing all coordinates of the current color.
	 *
	 * @return array<int, float|int|string>
	 */
	public function coordinates(): array
	{
		/** @var array<int, float|int|string> $coords */
		$coords = \array_values(\get_object_vars($this));

		return $coords;
	}

	/**
	 * Returns the color as a CSS string (examples: '#ff0000', 'rgb(100% 0% 0% / 100%)'...)
	 * Each implementation of this method may add its own parameters, depending on the corresponding color space.
	 */
	public function stringify(): string
	{
		return \implode(', ', $this->coordinates());
	}

	/**
	 * Returns a new ColorInterface instance corresponding to the current color converted into the $to color space.
	 *
	 * @param  ColorSpace|\Stringable|string|null $to       The desired output color space (can be an instance of the ColorSpace enum or a stringable alias)
	 * @param  ColorInterface|null                $fallback A ColorInterface instance used as a fallback in case of failure
	 * @param  bool|null                       $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return ColorInterface                               The converted color object
	 */
	public function to(
		ColorSpace|\Stringable|string|null $to       = null,
		?ColorInterface $fallback = null,
		?bool $throw    = null,
	): ColorInterface {
		/** @var ColorInterface $result */
		$result = ColorFactory::new(
			value    : $this->coordinates(),
			to       : $to,
			from     : $this::space(),
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\HexRgb instance corresponding to the current color converted into the HexRgb color space.
	 *
	 * @param  HexRgb|null  $fallback A Colors\HexRgb instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return HexRgb                 The converted color object
	 */
	public function toHexRgb(
		?HexRgb $fallback = null,
		?bool $throw    = null,
	): HexRgb {
		/** @var HexRgb $result */
		$result = $this->to(
			to       : ColorSpace::HexRgb,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\Hsl instance corresponding to the current color converted into the Hsl color space.
	 *
	 * @param  Hsl|null     $fallback A Colors\Hsl instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return Hsl                    The converted color object
	 */
	public function toHsl(
		?Hsl $fallback = null,
		?bool $throw    = null,
	): Hsl {
		/** @var Hsl $result */
		$result = $this->to(
			to       : ColorSpace::Hsl,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\LinRgb instance corresponding to the current color converted into the LinRgb color space.
	 *
	 * @param  LinRgb|null  $fallback A Colors\LinRgb instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return LinRgb                 The converted color object
	 */
	public function toLinRgb(
		?LinRgb $fallback = null,
		?bool $throw    = null,
	): LinRgb {
		/** @var LinRgb $result */
		$result = $this->to(
			to       : ColorSpace::LinRgb,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\OkLab instance corresponding to the current color converted into the OkLab color space.
	 *
	 * @param  OkLab|null   $fallback A Colors\OkLab instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return OkLab                  The converted color object
	 */
	public function toOkLab(
		?OkLab $fallback = null,
		?bool $throw    = null,
	): OkLab {
		/** @var OkLab $result */
		$result = $this->to(
			to       : ColorSpace::OkLab,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\OkLch instance corresponding to the current color converted into the OkLch color space.
	 *
	 * @param  OkLch|null   $fallback A Colors\OkLch instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return OkLch                  The converted color object
	 */
	public function toOkLch(
		?OkLch $fallback = null,
		?bool $throw    = null,
	): OkLch {
		/** @var OkLch $result */
		$result = $this->to(
			to       : ColorSpace::OkLch,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\Rgb instance corresponding to the current color converted into the Rgb color space.
	 *
	 * @param  Rgb|null     $fallback A Colors\Rgb instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return Rgb                    The converted color object
	 */
	public function toRgb(
		?Rgb $fallback = null,
		?bool $throw    = null,
	): Rgb {
		/** @var Rgb $result */
		$result = $this->to(
			to       : ColorSpace::Rgb,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * Returns a new Colors\XyzD65 instance corresponding to the current color converted into the XyzD65 color space.
	 *
	 * @param  XyzD65|null  $fallback A Colors\XyzD65 instance used as a fallback in case of failure
	 * @param  bool|null $throw    If false the method will not throw exceptions, $fallback will be returned instead
	 *
	 * @return XyzD65                 The converted color object
	 */
	public function toXyzD65(
		?XyzD65 $fallback = null,
		?bool $throw    = null,
	): XyzD65 {
		/** @var XyzD65 $result */
		$result = $this->to(
			to       : ColorSpace::XyzD65,
			fallback : $fallback,
			throw    : $throw,
		);

		return $result;
	}

	/**
	 * The color as `#rrggbb` in lower case, whatever space it is in: what a
	 * color field saves, an email client reads and a payment provider takes.
	 * Opacity is left out, and three digits are never used.
	 */
	public function hex(): string
	{
		return $this->toHexRgb()->stringify(alpha: false, short: false, uppercase: false);
	}

	/**
	 * How light the color is to the eye, 0 (black) to 1 (white): WCAG's
	 * relative luminance.
	 */
	public function luminance(): float
	{
		$linear = $this->toLinRgb();

		return max(0.0, min(1.0, 0.2126 * $linear->red + 0.7152 * $linear->green + 0.0722 * $linear->blue));
	}

	/**
	 * WCAG's contrast ratio between the two colors, 1 (the same) to 21
	 * (black on white).
	 */
	public function contrastWith(ColorInterface $other): float
	{
		$mine   = $this->luminance();
		$theirs = $other->luminance();

		return (max($mine, $theirs) + 0.05) / (min($mine, $theirs) + 0.05);
	}

	/**
	 * The one of the two that reads better as text on this color; the dark
	 * one when they tie.
	 */
	public function readable(ColorInterface $dark, ColorInterface $light): ColorInterface
	{
		return $this->contrastWith($dark) >= $this->contrastWith($light) ? $dark : $light;
	}

	/**
	 * This color mixed into another, channel by channel in sRGB, as a
	 * translucent layer of it over the other would look.
	 *
	 * @param float $share how much of the result is this color, 0 to 1; the rest is the other
	 */
	public function mixedInto(ColorInterface $other, float $share): HexRgb
	{
		$share    = max(0.0, min(1.0, $share));
		$channels = static fn (string $hex): array => array_map(hexdec(...), str_split(substr($hex, 1), 2));
		$mixed    = array_map(
			static fn (int|float $mine, int|float $theirs): int => (int)round($theirs - ($theirs - $mine) * $share),
			$channels($this->hex()),
			$channels($other->hex()),
		);

		return HexRgb::of(sprintf('#%02x%02x%02x', ...$mixed));
	}

	/* #endregion */
}
