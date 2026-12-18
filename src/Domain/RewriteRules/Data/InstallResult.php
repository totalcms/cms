<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Data;

/**
 * How a save of the rewrite rules ended.
 *
 * Codes when it went through: `installed` (the block is new), `updated`,
 * `removed`, `unchanged`. When it did not: `nginx`, `layout`, `not_readable`,
 * `damaged`, `not_writable` ({@see RewriteStatus::$reason}), `invalid` (a page path or
 * collection id that cannot go in a rule), `test_error`, `test_ignored`,
 * `test_unknown` (the test before the first write), `rolled_back` (the site
 * stopped answering after the write, and the file was put back).
 */
final readonly class InstallResult
{
	public function __construct(
		public bool $ok,
		public string $code,
		/** File name of the copy made of the .htaccess before its first change. */
		public ?string $backup = null,
	) {
	}
}
