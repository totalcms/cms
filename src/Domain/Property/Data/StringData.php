<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Property\Data;

use TotalCMS\Domain\Security\Sanitization\HTMLSanitizer;
use TotalCMS\Support\Config;

class StringData extends PropertyData implements \Stringable
{
	public function __construct(public string $text = '', public array $settings = [])
	{
		$this->normalize();
	}

	/**
	 * Clean the value on the way in: sanitize HTML, trim empty paragraphs,
	 * apply the text transform. MarkdownData stores its value as written.
	 */
	protected function normalize(): void
	{
		// Sanitize HTML content unless explicitly disabled
		$config        = Config::init();
		$globalEnabled = $config->htmlclean['enabled'] ?? true;
		$fieldEnabled  = $this->settings['htmlclean'] ?? true;

		if ($this->containsHTML() && $globalEnabled && $fieldEnabled !== false) {
			// Use HTML sanitizer to clean the text
			$this->text = HTMLSanitizer::sanitizeRichContent($this->text, $config->htmlclean);
		}

		// Trim empty paragraphs from the beginning and end of HTML content
		if ($this->containsHTML()) {
			$this->text = $this->trimEmptyParagraphs($this->text);
		}

		// Apply text transform if configured (only on non-HTML plain text)
		$textTransform = (string)($this->settings['textTransform'] ?? '');
		if ($textTransform !== '' && !$this->containsHTML()) {
			$this->text = $this->applyTextTransform($this->text, $textTransform);
		}
	}

	/**
	 * Apply a text transform to a string.
	 */
	private function applyTextTransform(string $text, string $transform): string
	{
		return match ($transform) {
			'lowercase'          => mb_strtolower($text),
			'uppercase'          => mb_strtoupper($text),
			'titlecase'          => mb_convert_case($text, MB_CASE_TITLE),
			'sentencecase'       => $this->sentenceCase($text),
			'smart-titlecase'    => $this->isUniformCase($text) ? mb_convert_case($text, MB_CASE_TITLE) : $text,
			'smart-sentencecase' => $this->isUniformCase($text) ? $this->sentenceCase($text) : $text,
			default              => $text,
		};
	}

	/**
	 * The first letter in title case and the rest in lowercase. Title case,
	 * not uppercase, is what a letter takes at the start of a sentence: German
	 * ß becomes Ss, not SS. The first letter is not lowered first, which would
	 * split Turkish İ into I and a separate dot.
	 */
	private function sentenceCase(string $text): string
	{
		return mb_ucfirst(mb_substr($text, 0, 1)) . mb_strtolower(mb_substr($text, 1));
	}

	/**
	 * Check if a string is entirely uppercase or entirely lowercase.
	 */
	private function isUniformCase(string $text): bool
	{
		return $text === mb_strtoupper($text) || $text === mb_strtolower($text);
	}

	/**
	 * Remove empty paragraphs from the beginning and end of HTML content.
	 */
	private function trimEmptyParagraphs(string $html): string
	{
		$pattern = '<p></p>';
		while (str_starts_with($html, $pattern)) {
			$html = substr($html, strlen($pattern));
		}
		while (str_ends_with($html, $pattern)) {
			$html = substr($html, 0, -strlen($pattern));
		}

		return trim($html);
	}

	#[\Override]
	public function transform(): string
	{
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->text;
	}

	public function containsHTML(): bool
	{
		return $this->text !== strip_tags($this->text);
	}
}
