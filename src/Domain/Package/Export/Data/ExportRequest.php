<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Data;

use TotalCMS\Domain\JumpStart\Data\CollectionChoice;

/**
 * What somebody asked the JumpStart page to export: the collections and
 * what to take from each, schemas beyond the ones those collections use,
 * templates, and whether the file is for somebody else.
 */
final readonly class ExportRequest
{
	/**
	 * @param array<string,CollectionChoice> $choices   the collections to export, by id, and what to take from each
	 * @param list<string>                   $schemas   schemas to add to the ones the collections bring
	 * @param list<string>|null              $templates null for all, [] for none, or the ones named
	 * @param bool                           $share     hold the export to what is safe to hand to anyone
	 * @param string                         $id        `vendor/name`, for a share that will be listed in the store
	 */
	public function __construct(
		public array $choices = [],
		public array $schemas = [],
		public ?array $templates = [],
		public bool $share = false,
		public string $name = '',
		public string $description = '',
		public string $id = '',
		public string $version = '',
	) {
	}

	/**
	 * Read the export form. A collection counts only when its row is ticked;
	 * the rest of its row is then read.
	 *
	 * @param array<mixed> $body
	 */
	public static function fromForm(array $body): self
	{
		$content = self::map($body['content'] ?? null);
		$count   = self::map($body['count'] ?? null);
		$files   = self::map($body['files'] ?? null);
		$pick    = self::map($body['pick'] ?? null);
		$modes   = [CollectionChoice::ALL, CollectionChoice::PICK, CollectionChoice::SAMPLE];

		$choices = [];
		foreach (self::strings($body['collections'] ?? null) as $id) {
			$mode         = $content[$id] ?? '';
			$choices[$id] = new CollectionChoice(
				in_array($mode, $modes, true) ? $mode : CollectionChoice::NONE,
				self::strings($pick[$id] ?? null),
				is_numeric($count[$id] ?? null) ? (int)$count[$id] : 0,
				($files[$id] ?? '') === '1',
			);
		}

		$templates = match ($body['templates'] ?? '') {
			'all'   => null,
			'pick'  => self::strings($body['template'] ?? null),
			default => [],
		};

		return new self(
			$choices,
			self::strings($body['schemas'] ?? null),
			$templates,
			($body['share'] ?? '') === '1',
			self::text($body, 'name'),
			self::text($body, 'description'),
			self::text($body, 'id'),
			self::text($body, 'version'),
		);
	}

	/** Whether nothing at all was chosen. */
	public function isEmpty(): bool
	{
		return $this->choices === [] && $this->schemas === [] && $this->templates === [];
	}

	/** @return list<string> */
	private static function strings(mixed $value): array
	{
		return is_array($value) ? array_values(array_filter($value, static fn (mixed $entry): bool => is_string($entry) && $entry !== '')) : [];
	}

	/** @return array<string,mixed> */
	private static function map(mixed $value): array
	{
		return is_array($value) ? $value : [];
	}

	/** @param array<mixed> $from */
	private static function text(array $from, string $key): string
	{
		return is_string($from[$key] ?? null) ? trim($from[$key]) : '';
	}
}
