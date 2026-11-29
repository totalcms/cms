<?php

namespace TotalCMS\Domain\Property\Data;

use TotalCMS\Utils\Color\ColorFactory;
use TotalCMS\Utils\Color\Colors\Hsl;
use TotalCMS\Utils\Color\Colors\OkLch;
use TotalCMS\Utils\Color\Colors\Rgb;
use TotalCMS\Utils\Color\ColorSpace;
use TotalCMS\Utils\Color\Converters\OkLch as OkLchConverter;

/**
 * Color property data.
 */
class ColorData extends PropertyData implements \Stringable
{
	public string $hex;
	/** @var array<string,float> */
	public array $oklch;

	/** @param string|array<string,mixed> $color */
	public function __construct(string|array $color = '', public array $settings = [])
	{
		// A native color input can never be empty, so an optional color was
		// always stored as black. With the `clearable` setting an empty value
		// is a value of its own: no hex, no coordinates, serialised as ''.
		// Off by default, so a field that never asked for it keeps its black.
		if ($this->clearable() && (is_string($color) ? trim($color) === '' : trim((string)($color['hex'] ?? '')) === '' && !isset($color['oklch']))) {
			$this->hex   = '';
			$this->oklch = [];

			return;
		}

		if (is_string($color)) {
			// Handle empty string with default black color
			if ($color === '') {
				$this->hex   = '#000000';
				$this->oklch = self::hexToOklch($this->hex);

				return;
			}

			// If it's an OKLCH string, preserve the color space by extracting OKLCH directly
			if (str_starts_with($color, 'oklch')) {
				$this->oklch = $this->oklchStringToArray($color);
				$this->hex   = self::oklchToHex($this->oklch);

				return;
			}

			// For other color formats, convert to hex then derive OKLCH
			$this->hex   = $this->stringToHex($color);
			$this->oklch = self::hexToOklch($this->hex);

			return;
		}

		// A stored color carries both. The hex is the source of truth: it is
		// what was typed or picked, exact to the channel, while the OKLCH
		// coordinates are rounded to three decimals for display and cannot
		// always land back on the same 8-bit value — rebuilding the hex from
		// them shifted #F17724 to #f17723 on every read. The coordinates are
		// kept as stored; they still describe the color to display precision.
		$hex = trim((string)($color['hex'] ?? ''));
		if ($hex !== '' && isset($color['oklch']) && is_array($color['oklch'])) {
			$this->hex   = $hex;
			$this->oklch = $color['oklch'];

			return;
		}

		// Only OKLCH given (a color authored in that space): derive the hex once.
		if (isset($color['oklch']) && is_array($color['oklch'])) {
			$this->oklch = $color['oklch'];
			$this->hex   = self::oklchToHex($this->oklch);

			return;
		}

		// Fallback to hex-first approach
		$this->hex   = $hex !== '' ? $hex : '#000000';
		$this->oklch = self::hexToOklch($this->hex);
	}

	private function rgbToHex(string $color): ?string
	{
		$rgb = preg_replace('/[^0-9,]/', '', $color);
		if (is_string($rgb)) {
			$rgb = explode(',', $rgb);

			return sprintf('#%02x%02x%02x', ...$rgb);
		}

		return null;
	}

	private function hslToHex(string $color): ?string
	{
		$hsl = preg_replace('/[^0-9,]/', '', $color);
		if (is_string($hsl)) {
			$hsl = explode(',', $hsl);
			$rgb = ColorFactory::newRgb($hsl, ColorSpace::Hsl);
			if (!$rgb instanceof Rgb) {
				return '#000000'; // black
			}
			$coordinates = $rgb->coordinates();

			return sprintf('#%02x%02x%02x', ...$coordinates);
		}

		return null;
	}

	/**
	 * Extract OKLCH values from string to array format, preserving color space.
	 * Supports both modern (space-separated) and legacy (comma-separated) syntax.
	 *
	 * @return array<string,float>
	 */
	private function oklchStringToArray(string $color): array
	{
		// Remove oklch() wrapper and trim
		$values = preg_replace('/oklch\s*\(\s*|\s*\)/', '', $color);
		if (!is_string($values)) {
			return ['l' => 0, 'c' => 0, 'h' => 0]; // fallback
		}

		// Handle both modern (space/percentage) and legacy (comma) syntax
		// Modern: "54.319% 0.098 153.311"
		// Legacy: "54.319, 0.098, 153.311"
		$parts = str_contains($values, ',') ? explode(',', $values) : preg_split('/\s+/', trim($values));

		if (!is_array($parts) || count($parts) < 3) {
			return ['l' => 0, 'c' => 0, 'h' => 0]; // fallback
		}

		// Parse values, handling percentages
		$lightness = (float)str_replace('%', '', trim($parts[0]));
		$chroma    = (float)trim($parts[1]);
		$hue       = (float)trim($parts[2]);

		// Keep lightness in 0-100 range for external library compatibility
		// Don't convert percentages to 0-1 range - the library expects 0-100

		return [
			'l' => $lightness,
			'c' => $chroma,
			'h' => $hue,
		];
	}

	private function oklchStringToHex(string $color): string
	{
		$oklchArray = $this->oklchStringToArray($color);

		return self::oklchToHex($oklchArray);
	}

	private function stringToHex(string $color): string
	{
		if (preg_match('/^#?([a-f0-9]{3}|[a-f0-9]{6})$/i', $color)) {
			return $color;
		}
		if (str_starts_with($color, 'rgb')) {
			$hex = $this->rgbToHex($color);
			if ($hex !== null) {
				return $hex;
			}
		}
		if (str_starts_with($color, 'hsl')) {
			$hex = $this->hslToHex($color);
			if ($hex !== null) {
				return $hex;
			}
		}
		if (str_starts_with($color, 'oklch')) {
			return $this->oklchStringToHex($color);
		}
		throw new \InvalidArgumentException('Invalid color format');
	}

	/** @param array<string,float> $oklch */
	public static function oklchToHex(array $oklch): string
	{
		return OkLchConverter::oklchToHex($oklch);
	}

	/**
	 * @param array<string,float> $oklch
	 * @param array<string,mixed> $change
	 *
	 * @return array<string,float>
	 */
	public static function oklchChange(array $oklch, array $change): array
	{
		return OkLchConverter::oklchChange($oklch, $change);
	}

	/** @return array<string,float> */
	public static function hexToOklch(string $hex): array
	{
		$oklch = ColorFactory::newOkLch($hex, ColorSpace::HexRgb);
		if (!$oklch instanceof OkLch) {
			return ['l' => 0, 'c' => 0, 'h' => 0]; // black
		}
		$coordinates = array_map(fn (float|int|string $c): float => round((float)$c, 3), $oklch->coordinates());

		return [
			'l' => $coordinates[0],
			'c' => $coordinates[1],
			'h' => $coordinates[2],
		];
	}

	/** @return array<string,int> */
	public static function hexToRgb(string $hex): array
	{
		$rgb = ColorFactory::newRgb($hex, ColorSpace::HexRgb);
		if (!$rgb instanceof Rgb) {
			return ['r' => 0, 'g' => 0, 'b' => 0]; // black
		}
		$coordinates = $rgb->coordinates();

		return [
			'r' => (int)$coordinates[0],
			'g' => (int)$coordinates[1],
			'b' => (int)$coordinates[2],
		];
	}

	/** @return array<string,float> */
	public static function hexToHsl(string $hex): array
	{
		$hsl = ColorFactory::newHsl($hex, ColorSpace::HexRgb);
		if (!$hsl instanceof Hsl) {
			return ['h' => 0, 's' => 0, 'l' => 0]; // black
		}
		$coordinates = array_map(fn (float|int|string $c): float => round((float)$c, 3), $hsl->coordinates());

		return [
			'h' => $coordinates[0],
			's' => $coordinates[1],
			'l' => $coordinates[2],
		];
	}

	/** @return array<string,mixed> */
	/** Whether the field is allowed to hold no color at all (the `clearable` setting). */
	private function clearable(): bool
	{
		return filter_var($this->settings['clearable'] ?? false, FILTER_VALIDATE_BOOL);
	}

	/** True only for a clearable color that holds nothing. */
	public function isEmpty(): bool
	{
		return $this->hex === '';
	}

	/** @return array<string,mixed>|string The stored shape, or '' when empty (the schema's empty branch) */
	#[\Override]
	public function transform(): array|string
	{
		if ($this->isEmpty()) {
			return '';
		}

		return [
			'hex'   => $this->hex,
			'oklch' => $this->oklch,
		];
	}

	#[\Override]
	public function __toString(): string
	{
		if ($this->isEmpty()) {
			return '';
		}

		return sprintf('oklch(%s%% %s %s)', $this->oklch['l'], $this->oklch['c'], $this->oklch['h']);
	}
}
