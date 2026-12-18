<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

use TotalCMS\Domain\RewriteRules\Data\RewriteBlock;

/**
 * The text of an .htaccess file, and Total CMS's block inside it.
 *
 * The file is the site owner's. Total CMS only ever touches the lines from
 * its BEGIN marker to its END marker; everything else comes back as it was.
 */
final class HtaccessFile
{
	public const string BEGIN = '# BEGIN Total CMS';
	public const string END   = '# END Total CMS';

	/** Starts the comment above each part of the site rules. */
	public const string SITE_RULES = '# Site rules';

	/** Starts the comment above a collection's pretty-URL rule: `# Pretty URLs: blog (/blog/post.php)`. */
	public const string PRETTY_URLS = '# Pretty URLs: ';

	/** Rule patterns that match every request. */
	private const array EVERY_REQUEST = ['^', '.', '.*', '.+', '^.*', '^.+', '^.*$', '^.+$', '(.*)', '(.+)', '^(.*)', '^(.+)', '^(.*)$', '^(.+)$'];

	/** The block, markers included, with plain newlines; null when the file has none (or a damaged one). */
	public static function block(string $contents): ?string
	{
		$lines = self::lines($contents);
		$span  = self::span($lines);

		return $span === null ? null : implode("\n", array_slice($lines, $span[0], $span[1] - $span[0] + 1));
	}

	/**
	 * One marker without the other, the two in the wrong order, or more than
	 * one block: nothing here can say which lines are Total CMS's.
	 */
	public static function isDamaged(string $contents): bool
	{
		$lines = self::lines($contents);

		return self::markers($lines, self::BEGIN) + self::markers($lines, self::END) !== []
			&& self::span($lines) === null;
	}

	/** What the block holds; null when the file has no block. */
	public static function read(string $contents): ?RewriteBlock
	{
		$block = self::block($contents);
		if ($block === null) {
			return null;
		}

		$siteRules  = false;
		$prettyUrls = [];
		foreach (explode("\n", $block) as $line) {
			if (str_starts_with($line, self::SITE_RULES)) {
				$siteRules = true;
			} elseif (preg_match('/^' . preg_quote(self::PRETTY_URLS, '/') . '(\S+) \((\S+)\)$/D', $line, $match) === 1) {
				$prettyUrls[$match[1]] = $match[2];
			}
		}

		return new RewriteBlock($siteRules, $prettyUrls);
	}

	/**
	 * The file with $block in place of the block it has, or after everything
	 * else when it has none. An empty $block takes the block out.
	 */
	public static function replace(string $contents, string $block): string
	{
		$eol   = str_contains($contents, "\r\n") ? "\r\n" : "\n";
		$lines = self::lines($contents);
		$span  = self::span($lines);
		$new   = $block === '' ? [] : explode("\n", $block);

		if ($span === null) {
			if ($new === []) {
				return $contents;
			}
			$body = rtrim($contents, "\r\n");

			return ($body === '' ? '' : $body . $eol . $eol) . implode($eol, $new) . $eol;
		}

		$head = array_slice($lines, 0, $span[0]);
		$tail = array_slice($lines, $span[1] + 1);
		// The empty line that was put above the block goes with it.
		if ($new === [] && $head !== [] && trim($head[count($head) - 1]) === '') {
			array_pop($head);
		}

		return implode($eol, [...$head, ...$new, ...$tail]);
	}

	/**
	 * Where a rule above the block already sends every request, or null.
	 * After such a rule, Total CMS's rules are not reached.
	 *
	 * A redirect does not count (the browser asks again and the rules run
	 * again), nor does a rule that only sets a variable.
	 */
	public static function catchAllBefore(string $contents): ?string
	{
		$lines = self::lines($contents);
		$span  = self::span($lines);
		$above = $span === null ? $lines : array_slice($lines, 0, $span[0]);

		foreach ($above as $line) {
			if (preg_match('/^\s*RewriteRule\s+(\S+)\s+(\S+)(?:\s+\[([^\]]*)\])?/i', $line, $match) !== 1) {
				continue;
			}
			[, $pattern, $target] = $match;
			if (!in_array($pattern, self::EVERY_REQUEST, true) || $target === '-' || preg_match('#^https?://#i', $target) === 1) {
				continue;
			}
			$flags = array_map(trim(...), explode(',', strtoupper($match[3] ?? '')));
			if (array_filter($flags, static fn (string $flag): bool => $flag === 'R' || str_starts_with($flag, 'R=') || $flag === 'REDIRECT' || str_starts_with($flag, 'REDIRECT=')) !== []) {
				continue;
			}

			return $target;
		}

		return null;
	}

	/** @return list<string> */
	private static function lines(string $contents): array
	{
		return preg_split('/\r\n|\n|\r/', $contents) ?: [''];
	}

	/**
	 * @param list<string> $lines
	 *
	 * @return list<int> The line numbers that are exactly this marker
	 */
	private static function markers(array $lines, string $marker): array
	{
		return array_keys(array_filter($lines, static fn (string $line): bool => trim($line) === $marker));
	}

	/**
	 * @param list<string> $lines
	 *
	 * @return array{0:int,1:int}|null The block's first and last line
	 */
	private static function span(array $lines): ?array
	{
		$begin = self::markers($lines, self::BEGIN);
		$end   = self::markers($lines, self::END);

		return count($begin) === 1 && count($end) === 1 && $begin[0] < $end[0] ? [$begin[0], $end[0]] : null;
	}
}
