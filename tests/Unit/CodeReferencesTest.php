<?php

declare(strict_types=1);

/*
 * A class that moves leaves its old name behind wherever the name was written
 * as text. PHPStan follows the names in `src/`, `config/` and the bundled
 * extensions. Nothing follows the rest: a test's unused import, a class named
 * in the documentation an extension author copies from, a Composer script.
 * These tests do.
 */

/**
 * Names a release before this one used, which a page gives on purpose so an
 * extension author can find what theirs became. Each is tied to the one file
 * that may say it: the same name anywhere else is still a leftover.
 */
const FORMER_NAMES = [
	// 3.6.10 to 3.6.x, under "Moving a filter to Intervention Image 4".
	'resources/docs/extensions/extension-points.md' => [
		'TotalCMS\\Domain\\ImageWorks\\Filter\\ImageFilter',
		'TotalCMS\\Domain\\ImageWorks\\Filter\\FilterContext',
	],
];

/**
 * Whether `$name` is something PHP can load, or a namespace that holds such
 * things. A bundled extension's classes are loaded by the extension system,
 * not by Composer, and PHPStan reads them: they are not judged here.
 */
function namesSomethingReal(string $name): bool
{
	return str_starts_with($name, 'TotalCMS\\Bundled\\') || class_exists($name) || interface_exists($name) || enum_exists($name) || trait_exists($name)
		|| is_dir(dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', (string)preg_replace('/^TotalCMS\\\\/', '', $name)));
}

/**
 * @param list<string> $extensions
 *
 * @return list<string> the files under $dir with one of the extensions
 */
function filesUnder(string $dir, array $extensions): array
{
	$files = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file instanceof SplFileInfo && in_array($file->getExtension(), $extensions, true)) {
			$files[] = $file->getPathname();
		}
	}
	sort($files);

	return $files;
}

it('imports only classes that exist, in every test', function (): void {
	$root    = dirname(__DIR__, 2);
	$missing = [];

	foreach (filesUnder($root . '/tests', ['php']) as $file) {
		if (str_contains($file, '/tests/.pest/') || str_contains($file, '/tests/fixtures/') || str_contains($file, '/tests/test-data/')) {
			continue;
		}
		preg_match_all('/^use ((?:TotalCMS|Tests)\\\\[A-Za-z0-9_\\\\]+)(?: as \w+)?;/m', (string)file_get_contents($file), $found);
		foreach ($found[1] as $name) {
			if (!namesSomethingReal($name)) {
				$missing[] = substr($file, strlen($root) + 1) . ': ' . $name;
			}
		}
	}

	expect($missing)->toBe([]);
});

it('names only classes that exist, wherever a class is written as text', function (): void {
	$root  = dirname(__DIR__, 2);
	$files = [
		...filesUnder($root . '/resources/docs', ['md']),
		...filesUnder($root . '/resources/skill', ['md']),
		...filesUnder($root . '/resources/templates', ['twig']),
		...filesUnder($root . '/resources/schemas', ['json']),
		$root . '/composer.json',
		$root . '/CLAUDE.md',
	];
	$composer = (array)json_decode((string)file_get_contents($root . '/composer.json'), true);
	$prefixes = [...array_keys($composer['autoload']['psr-4'] ?? []), ...array_keys($composer['autoload-dev']['psr-4'] ?? [])];
	$missing  = [];

	foreach ($files as $file) {
		// One backslash between the parts, or two where the file escapes them.
		preg_match_all('/\bTotalCMS(?:\\\\{1,2}[A-Za-z_][A-Za-z0-9_]*)+/', (string)file_get_contents($file), $found);
		foreach (array_unique($found[0]) as $written) {
			$name = str_replace('\\\\', '\\', $written);
			// Composer's own table of where each namespace lives names prefixes, not classes.
			$path = substr($file, strlen($root) + 1);
			if (!namesSomethingReal($name) && !in_array($name . '\\', $prefixes, true) && !in_array($name, FORMER_NAMES[$path] ?? [], true)) {
				$missing[] = $path . ': ' . $name;
			}
		}
	}

	expect($missing)->toBe([]);
});

it('lists a former name only while it is gone and a page still gives it', function (): void {
	$root  = dirname(__DIR__, 2);
	$stale = [];

	foreach (FORMER_NAMES as $path => $names) {
		$text = (string)file_get_contents($root . '/' . $path);
		foreach ($names as $name) {
			if (namesSomethingReal($name) || !str_contains($text, $name)) {
				$stale[] = $path . ': ' . $name;
			}
		}
	}

	expect($stale)->toBe([]);
});
