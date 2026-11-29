<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Service;

use TotalCMS\Domain\Builder\Service\BuilderTemplatePaths;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatKind;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Support\Version;
use Twig\Error\Error as TwigError;

/**
 * Compiles every template the site owns, fresh, to find what Twig 4 will
 * refuse: operator precedence, `spaceless`, a macro outside the template root.
 * Twig gives those notices only when a template compiles, and production
 * serves compiled templates from its cache, so a render alone shows them once
 * at most.
 *
 * "The site's own" means the builder folders (project root and tcms-data) and
 * extension template folders. The admin's templates and the built-in builder
 * defaults ship with Total CMS, which keeps them clean.
 *
 * A compile cannot catch what only shows when a template runs — a macro called
 * with the wrong arguments — so renders record those as they happen
 * ({@see TwigCompatCollector}).
 */
final readonly class TwigCompatScanner
{
	public function __construct(
		private TwigEngine $engine,
		private TwigCompatCollector $collector,
		private TwigCompatStore $store,
		private BuilderTemplatePaths $builderPaths,
	) {
	}

	/**
	 * Check every template and keep what was found.
	 *
	 * @return array{issues:list<TwigCompatIssue>,scanned:int}
	 */
	public function scan(): array
	{
		$names  = $this->templateNames();
		$issues = [];
		foreach ($names as $name) {
			array_push($issues, ...$this->check($name));
		}
		$this->store->replaceScan($issues, count($names), Version::number());

		return ['issues' => $issues, 'scanned' => count($names)];
	}

	/**
	 * Scan once per Total CMS version, so an update (whose admin may be the
	 * first to see templates it now flags) and a first install both get one.
	 * Returns whether it scanned.
	 */
	public function scanIfStale(): bool
	{
		if ($this->store->lastScan()['version'] === Version::number()) {
			return false;
		}
		$this->scan();

		return true;
	}

	/**
	 * Re-check one saved template and replace what was known about it.
	 *
	 * @return list<TwigCompatIssue>
	 */
	public function rescanTemplate(string $name): array
	{
		$issues = $this->check($name);
		$this->store->replaceTemplate($name, $issues);

		return $issues;
	}

	/**
	 * Check one template, from the loader or, with $content, as given (an
	 * unsaved edit). Nothing is kept.
	 *
	 * @return list<TwigCompatIssue>
	 */
	public function check(string $name, ?string $content = null): array
	{
		try {
			[, $raised] = $this->collector->capture(function () use ($name, $content): void {
				$this->engine->compileTemplate($name, $content);
			}, record: false);
		} catch (TwigError $e) {
			return [new TwigCompatIssue(
				TwigCompatKind::SyntaxError,
				$e->getRawMessage(),
				$name,
				$e->getTemplateLine(),
				TwigCompatIssue::SOURCE_SCAN,
			)];
		}

		return array_map(static fn (TwigCompatIssue $issue): TwigCompatIssue => new TwigCompatIssue(
			$issue->kind,
			$issue->message,
			// An include compiled along the way can raise one for itself;
			// a notice that names no template is this one's.
			$issue->template !== '' ? $issue->template : $name,
			$issue->line,
			TwigCompatIssue::SOURCE_SCAN,
		), $raised);
	}

	/**
	 * What an editor shows for one template: a fresh check of the saved file
	 * (or of $content, an unsaved edit) plus what renders of the saved file
	 * recorded — which a compile cannot find. $raised adds what a preview
	 * render just raised. $name may leave off `.twig`.
	 *
	 * @param list<TwigCompatIssue> $raised
	 *
	 * @return list<TwigCompatIssue>
	 */
	public function editorIssues(string $name, ?string $content = null, array $raised = []): array
	{
		// The builder's URLs leave the extension off (`pages/about`); the scan
		// stores what is on disk (`pages/about.twig`).
		$name   = self::withExtension($name);
		$issues = [];
		$found  = [...$this->check($name, $content), ...$raised];
		if ($content === null) {
			array_push($found, ...$this->store->issuesFor($name));
		}
		foreach ($found as $issue) {
			// A preview raises notices for the layouts and partials it pulls
			// in too; the editor is about this template.
			if (self::withExtension($issue->template) === $name) {
				$issue                   = $issue->withTemplate($name);
				$issues[$issue->key()] ??= $issue;
			}
		}
		$issues = array_values($issues);
		usort($issues, static fn (TwigCompatIssue $a, TwigCompatIssue $b): int => $a->line <=> $b->line);

		return $issues;
	}

	private static function withExtension(string $name): string
	{
		return str_ends_with($name, '.twig') ? $name : $name . '.twig';
	}

	/**
	 * Loader names of every template the site owns: builder-relative paths
	 * (`pages/about.twig`) and `@namespace/…` for extension folders.
	 *
	 * @return list<string>
	 */
	public function templateNames(): array
	{
		$names = [];
		foreach ([$this->builderPaths->projectDir(), $this->builderPaths->dataDir()] as $dir) {
			foreach (self::twigFiles($dir) as $relative) {
				$names[$relative] = true;
			}
		}
		foreach ($this->engine->namespacedTemplatePaths() as $namespace => $dirs) {
			foreach ($dirs as $dir) {
				foreach (self::twigFiles($dir) as $relative) {
					$names['@' . $namespace . '/' . $relative] = true;
				}
			}
		}
		$names = array_keys($names);
		sort($names);

		return $names;
	}

	/**
	 * `.twig` files under $dir, relative to it, skipping hidden folders (the
	 * builder's `.history` snapshots) and dependency folders.
	 *
	 * @return list<string>
	 */
	private static function twigFiles(string $dir): array
	{
		if (!is_dir($dir)) {
			return [];
		}

		$filter = new \RecursiveCallbackFilterIterator(
			new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
			static fn (\SplFileInfo $file): bool => $file->isDir()
				? !str_starts_with($file->getFilename(), '.') && !in_array($file->getFilename(), ['node_modules', 'vendor'], true)
				: str_ends_with($file->getFilename(), '.twig'),
		);

		$files = [];
		$base  = rtrim($dir, '/') . '/';
		foreach (new \RecursiveIteratorIterator($filter) as $file) {
			if ($file instanceof \SplFileInfo && $file->isFile()) {
				$files[] = substr($file->getPathname(), strlen($base));
			}
		}

		return $files;
	}
}
