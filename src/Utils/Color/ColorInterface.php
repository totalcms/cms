<?php

declare(strict_types=1);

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
 */
interface ColorInterface extends \Stringable
{
	/* #region Magic Methods */
	/**
	 * Returns the color as a CSS string (examples: '#ff0000', 'rgb(100% 0% 0% / 100%)'...).
	 * This method is a shortcut to calling the stringify() method with its default parameters.
	 */
	#[\Override]
	public function __toString(): string;

	/* #endregion */

	/* #region Public Static Methods */

	/**
	 * Returns an array containing all supported aliases for the ColorSpace of the current color.
	 *
	 * @return array<int, string>
	 */
	public static function aliases(): array;

	/**
	 * Returns the ColorSpace instance corresponding to the current color.
	 */
	public static function space(): ColorSpace;

	/* #endregion */
	/* #region Public Methods */
	/**
	 * Returns a new ColorInterface instance of the same class, with modified coordinates.
	 * Each implementation of this method may add its own parameters, depending on the corresponding color space.
	 */
	public function change(): self;

	/**
	 * Returns an array containing all coordinates of the current color.
	 *
	 * @return array<int, float|int|string>
	 */
	public function coordinates(): array;

	/**
	 * The color as `#rrggbb` in lower case, without opacity.
	 */
	public function hex(): string;

	/**
	 * How light the color is to the eye, 0 (black) to 1 (white): WCAG's relative luminance.
	 */
	public function luminance(): float;

	/**
	 * WCAG's contrast ratio between the two colors, 1 (the same) to 21 (black on white).
	 */
	public function contrastWith(self $other): float;

	/**
	 * The one of the two that reads better as text on this color; the dark one when they tie.
	 */
	public function readable(self $dark, self $light): self;

	/**
	 * This color mixed into another in sRGB; $share (0 to 1) is how much of the result is this color.
	 */
	public function mixedInto(self $other, float $share): HexRgb;

	/**
	 * Returns the color as a CSS string (examples: '#ff0000', 'rgb(100% 0% 0% / 100%)'...)
	 * Each implementation of this method may add its own parameters, depending on the corresponding color space.
	 */
	public function stringify(): string;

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
	): ColorInterface;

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
	): HexRgb;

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
	): Hsl;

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
	): LinRgb;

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
	): OkLab;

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
	): OkLch;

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
	): Rgb;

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
	): XyzD65;

	/* #endregion */
}
