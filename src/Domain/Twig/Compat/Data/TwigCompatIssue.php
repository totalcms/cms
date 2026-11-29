<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Data;

/**
 * One thing in a template that Twig 3 accepts and Twig 4 (Total CMS 3.8) will
 * not: a deprecation notice Twig raised while compiling or rendering it.
 *
 * `template` is the loader name (`pages/about.twig`, `@vendor/x.twig`) or
 * `__string_template__…` for a string rendered with renderString() — a Stacks
 * page, a mailer body, the playground. `path` is the request path it was seen
 * on, which is the only way to find a string template again.
 */
final readonly class TwigCompatIssue
{
	public const string SOURCE_SCAN   = 'scan';
	public const string SOURCE_RENDER = 'render';

	public function __construct(
		public TwigCompatKind $kind,
		public string $message,
		public string $template,
		public int $line,
		public string $source,
		public string $path = '',
		public int $count = 1,
		public string $firstSeen = '',
		public string $lastSeen = '',
	) {
	}

	/** Same problem at the same place: the template, line and Twig's message. */
	public function key(): string
	{
		return hash('xxh128', $this->template . "\0" . $this->line . "\0" . $this->message);
	}

	/** True for a string template, which has no file to open. */
	public function isStringTemplate(): bool
	{
		return str_starts_with($this->template, '__string_template__');
	}

	public function withSeen(int $count, string $firstSeen, string $lastSeen): self
	{
		return new self($this->kind, $this->message, $this->template, $this->line, $this->source, $this->path, $count, $firstSeen, $lastSeen);
	}

	public function withTemplate(string $template): self
	{
		return new self($this->kind, $this->message, $template, $this->line, $this->source, $this->path, $this->count, $this->firstSeen, $this->lastSeen);
	}

	/**
	 * What `admin/partials/twig4-issues.twig` shows for this issue.
	 *
	 * @return array<string,mixed>
	 */
	public function toView(): array
	{
		return [
			...$this->toArray(),
			'stringTemplate' => $this->isStringTemplate(),
			// Builder templates open in the builder editor; extension and
			// string templates have no editor of their own.
			'editable'       => !$this->isStringTemplate() && !str_starts_with($this->template, '@'),
		];
	}

	/** @return array{kind:string,message:string,template:string,line:int,source:string,path:string,count:int,firstSeen:string,lastSeen:string} */
	public function toArray(): array
	{
		return [
			'kind'      => $this->kind->value,
			'message'   => $this->message,
			'template'  => $this->template,
			'line'      => $this->line,
			'source'    => $this->source,
			'path'      => $this->path,
			'count'     => $this->count,
			'firstSeen' => $this->firstSeen,
			'lastSeen'  => $this->lastSeen,
		];
	}

	/** @param array<mixed> $data */
	public static function fromArray(array $data): self
	{
		return new self(
			TwigCompatKind::tryFrom(self::str($data, 'kind')) ?? TwigCompatKind::Other,
			self::str($data, 'message'),
			self::str($data, 'template'),
			is_numeric($data['line'] ?? null) ? (int)$data['line'] : 0,
			self::str($data, 'source') === self::SOURCE_SCAN ? self::SOURCE_SCAN : self::SOURCE_RENDER,
			self::str($data, 'path'),
			is_numeric($data['count'] ?? null) ? max(1, (int)$data['count']) : 1,
			self::str($data, 'firstSeen'),
			self::str($data, 'lastSeen'),
		);
	}

	/** @param array<mixed> $data */
	private static function str(array $data, string $key): string
	{
		$value = $data[$key] ?? '';

		return is_string($value) ? $value : '';
	}
}
