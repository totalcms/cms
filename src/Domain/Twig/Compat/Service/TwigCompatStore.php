<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Storage\AtomicJsonStore;
use TotalCMS\Domain\Storage\CorruptPolicy;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;

/**
 * The site's Twig 4 issues, in `.system/twig4-issues.json`: what the last
 * scan found, and what renders have raised since.
 *
 * In `.system` rather than the cache so a cache clear does not hide them, and
 * so the CLI and the web server read the same file.
 *
 * Renders record often — a macro called with an extra argument raises its
 * notice on every page view — so record() reads first and writes only for a
 * new issue, or to refresh a "last seen" more than an hour old.
 */
final readonly class TwigCompatStore
{
	public const string FILE = '.system/twig4-issues.json';

	/** Most issues kept; the oldest-seen go first. */
	private const int MAX_ISSUES = 500;

	/** Seconds before a repeat sighting refreshes "last seen". */
	private const int REFRESH_AFTER = 3600;

	/** Seconds a render issue is kept without being seen again. */
	private const int FORGET_AFTER = 30 * 86400;

	public function __construct(
		private AtomicJsonStore $store,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Keep issues raised by renders.
	 *
	 * @param list<TwigCompatIssue> $issues
	 *
	 * @SuppressWarnings("PHPMD.EmptyCatchBlock") recording feeds a report; an unwritable .system folder must not break the page being rendered
	 */
	public function record(array $issues): void
	{
		try {
			$known = $this->load()['issues'];
			$now   = time();
			$fresh = array_filter($issues, static function (TwigCompatIssue $issue) use ($known, $now): bool {
				$seen = $known[$issue->key()] ?? null;

				return $seen === null || (strtotime($seen->lastSeen) ?: 0) < $now - self::REFRESH_AFTER;
			});
			if ($fresh === []) {
				return;
			}

			$new = [];
			$this->mutate(static function (array $data) use ($fresh, &$new): array {
				$stamp = gmdate('c');
				foreach ($fresh as $issue) {
					$key  = $issue->key();
					$seen = $data['issues'][$key] ?? null;
					if ($seen === null) {
						$new[]                = $issue;
						$data['issues'][$key] = $issue->withSeen(1, $stamp, $stamp);
					} else {
						$data['issues'][$key] = $seen->withSeen($seen->count + 1, $seen->firstSeen, $stamp);
					}
				}

				return $data;
			});

			foreach ($new as $issue) {
				$this->logger->warning('Twig 4 will not accept this template: ' . $issue->message, [
					'template' => $issue->template,
					'line'     => $issue->line,
					'path'     => $issue->path,
				]);
			}
		} catch (\Throwable) {
		}
	}

	/**
	 * Replace everything a full scan found. Render issues are kept: a scan
	 * cannot see a macro called with the wrong arguments, which only shows
	 * when the page renders.
	 *
	 * @param list<TwigCompatIssue> $issues
	 */
	public function replaceScan(array $issues, int $scanned, string $version): void
	{
		$this->mutate(static function (array $data) use ($issues, $scanned, $version): array {
			$data['issues'] = array_filter(
				$data['issues'],
				static fn (TwigCompatIssue $issue): bool => $issue->source !== TwigCompatIssue::SOURCE_SCAN,
			);
			$data['issues']    = self::withScanIssues($data['issues'], $issues);
			$data['scannedAt'] = gmdate('c');
			$data['scanned']   = $scanned;
			$data['version']   = $version;

			return $data;
		});
	}

	/**
	 * Replace what is known about one template after it was saved: its old
	 * issues may be fixed, so drop them all and keep what a fresh check found.
	 *
	 * @param list<TwigCompatIssue> $issues
	 */
	public function replaceTemplate(string $template, array $issues): void
	{
		$this->mutate(static function (array $data) use ($template, $issues): array {
			$data['issues'] = array_filter(
				$data['issues'],
				static fn (TwigCompatIssue $issue): bool => $issue->template !== $template,
			);
			$data['issues'] = self::withScanIssues($data['issues'], $issues);

			return $data;
		});
	}

	/** Forget what renders recorded, once the templates have been fixed. */
	public function clearRendered(): void
	{
		$this->mutate(static function (array $data): array {
			$data['issues'] = array_filter(
				$data['issues'],
				static fn (TwigCompatIssue $issue): bool => $issue->source === TwigCompatIssue::SOURCE_SCAN,
			);

			return $data;
		});
	}

	/**
	 * Every issue, by template then line.
	 *
	 * @return list<TwigCompatIssue>
	 */
	public function issues(): array
	{
		$issues = array_values($this->load()['issues']);
		usort($issues, static fn (TwigCompatIssue $a, TwigCompatIssue $b): int => [$a->template, $a->line, $a->message] <=> [$b->template, $b->line, $b->message]);

		return $issues;
	}

	/**
	 * The issues of one template.
	 *
	 * @return list<TwigCompatIssue>
	 */
	public function issuesFor(string $template): array
	{
		return array_values(array_filter($this->issues(), static fn (TwigCompatIssue $issue): bool => $issue->template === $template));
	}

	/** How many templates have at least one issue. */
	public function templateCount(): int
	{
		return count(array_unique(array_map(static fn (TwigCompatIssue $issue): string => $issue->template, $this->issues())));
	}

	/** @return array{scannedAt:string,scanned:int,version:string} */
	public function lastScan(): array
	{
		$data = $this->load();

		return ['scannedAt' => $data['scannedAt'], 'scanned' => $data['scanned'], 'version' => $data['version']];
	}

	/**
	 * @param array<string,TwigCompatIssue> $kept
	 * @param list<TwigCompatIssue>         $scanned
	 *
	 * @return array<string,TwigCompatIssue>
	 */
	private static function withScanIssues(array $kept, array $scanned): array
	{
		$stamp = gmdate('c');
		foreach ($scanned as $issue) {
			$kept[$issue->key()] = $issue->withSeen(1, $stamp, $stamp);
		}

		return $kept;
	}

	/** @param \Closure(array{issues:array<string,TwigCompatIssue>,scannedAt:string,scanned:int,version:string}): array{issues:array<string,TwigCompatIssue>,scannedAt:string,scanned:int,version:string} $fn */
	private function mutate(\Closure $fn): void
	{
		$this->store->mutate(self::FILE, static function (array $raw) use ($fn): array {
			$data = $fn(self::decode($raw));

			return self::encode(self::prune($data['issues']), $data);
		}, CorruptPolicy::TreatAsEmpty, lock: true);
	}

	/** @return array{issues:array<string,TwigCompatIssue>,scannedAt:string,scanned:int,version:string} */
	private function load(): array
	{
		// TreatAsEmpty: the file is a report; the next scan rewrites it.
		return self::decode($this->store->load(self::FILE, CorruptPolicy::TreatAsEmpty));
	}

	/**
	 * @param array<mixed> $raw
	 *
	 * @return array{issues:array<string,TwigCompatIssue>,scannedAt:string,scanned:int,version:string}
	 */
	private static function decode(array $raw): array
	{
		$issues = [];
		foreach (is_array($raw['issues'] ?? null) ? $raw['issues'] : [] as $row) {
			if (is_array($row)) {
				$issue                 = TwigCompatIssue::fromArray($row);
				$issues[$issue->key()] = $issue;
			}
		}

		return [
			'issues'    => $issues,
			'scannedAt' => is_string($raw['scannedAt'] ?? null) ? $raw['scannedAt'] : '',
			'scanned'   => is_int($raw['scanned'] ?? null) ? $raw['scanned'] : 0,
			'version'   => is_string($raw['version'] ?? null) ? $raw['version'] : '',
		];
	}

	/**
	 * @param array<string,TwigCompatIssue>                      $issues
	 * @param array{scannedAt:string,scanned:int,version:string} $meta
	 *
	 * @return array<string,mixed>
	 */
	private static function encode(array $issues, array $meta): array
	{
		return [
			'version'   => $meta['version'],
			'scannedAt' => $meta['scannedAt'],
			'scanned'   => $meta['scanned'],
			'issues'    => array_values(array_map(static fn (TwigCompatIssue $issue): array => $issue->toArray(), $issues)),
		];
	}

	/**
	 * Drop render issues not seen for a month, then the oldest-seen past the cap.
	 *
	 * @param array<string,TwigCompatIssue> $issues
	 *
	 * @return array<string,TwigCompatIssue>
	 */
	private static function prune(array $issues): array
	{
		$cutoff = time() - self::FORGET_AFTER;
		$issues = array_filter($issues, static fn (TwigCompatIssue $issue): bool => $issue->source === TwigCompatIssue::SOURCE_SCAN
			|| (strtotime($issue->lastSeen) ?: 0) >= $cutoff);

		if (count($issues) > self::MAX_ISSUES) {
			uasort($issues, static fn (TwigCompatIssue $a, TwigCompatIssue $b): int => strcmp($b->lastSeen, $a->lastSeen));
			$issues = array_slice($issues, 0, self::MAX_ISSUES, true);
		}

		return $issues;
	}
}
