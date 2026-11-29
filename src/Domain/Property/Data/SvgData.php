<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

use TotalCMS\Domain\Security\Sanitization\SVGSanitizer;

/**
 * SVG type property data with sanitization.
 *
 * Automatically sanitizes SVG content to prevent XSS attacks while
 * preserving valid SVG functionality.
 */
class SvgData extends PropertyData implements \Stringable
{
	public function __construct(public string $svg = '', public array $settings = [])
	{
		if ($svg !== '') {
			if ($settings['svgclean'] ?? true) {
				// Sanitize the SVG content before validation
				$this->svg = SVGSanitizer::sanitizeAndValidate($svg);
			}
			if (!SVGSanitizer::isValidSvg($this->svg)) {
				throw new \InvalidArgumentException('Invalid SVG content');
			}
		}
	}

	#[\Override]
	public function transform(): string
	{
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->svg;
	}
}
