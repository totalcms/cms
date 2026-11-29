<?php

declare(strict_types=1);

/**
 * Decide which PHP test files a change needs, for `bin/runtests.sh --affected`.
 *
 *   git diff --name-only BASE TREE | php bin/affected-tests.php
 *
 * Reads the changed paths on stdin and build/test-map.json (bin/runtests.sh
 * --map), and prints one decision per line:
 *
 *   full <reason>     run the whole PHP suite
 *   test <path>       run this test file (one line per file)
 *   js                the JavaScript changed: run the JS tests
 *   docs              the docs changed: run docs:validate
 *
 * No `full` and no `test` line means no PHP test covers what changed.
 *
 * A source file under src/ runs the test files the map says ran any of its
 * lines. Anything the map cannot answer runs everything: config, schemas,
 * templates, test helpers, Composer, a source file the map has never seen.
 * The rules are the PATH_RULES table below, first match wins.
 */

$root = dirname(__DIR__);

/** Paths no PHP test reads: tool configs, docs outside resources/, built assets. */
const NO_PHP_TESTS = '#^(\.github/|\.githooks/|\.vscode/|\.claude/|graphify-out/|docs/|demo/|logs/|tmp/|phpstan-stubs/|resources/bundle$'
	. '|tests/\.pest/shards\.json$|public/(?!.*\.php$)|[^/]+\.md$'
	. '|(phpstan\.neon|phpmd\.yml|phpmd\.baseline\.xml|phpcs\.xml|phpcbf\.xml|phpdoc\.xml|phpDocumentor\.phar|phpbench\.json|pdepend\.yml\.dist'
	. '|rector\.php|\.php-cs-fixer\.php|\.oxlintrc\.json|\.eslintrc\.json|\.gitignore|\.gitignore-dist|\.gitattributes|\.graphifyignore|\.gitmodules'
	. '|code-report\.txt|checksums\.txt|glama\.json|nginx\.sample\.conf)$)#';

/** The JavaScript side: its own tests (Vitest), none of them PHP. */
const JS_PATHS = '#^(javascript/|css/|tests/js/|package\.json$|pnpm-lock\.yaml$|pnpm-workspace\.yaml$|vite\.config\.mjs$|esbuild\.config\.js$)#';

$map = is_file($root . '/build/test-map.json')
	? json_decode((string)file_get_contents($root . '/build/test-map.json'), true)
	: null;
if (!is_array($map)) {
	echo "full there is no test map yet\n";
	exit(0);
}

/** @var list<string> $testFiles */
$testFiles = $map['testFiles'];
/** @var array<string,list<int>> $sources */
$sources = $map['sources'];

$selected = [];
$flags    = [];
$full     = static function (string $reason): never {
	echo "full {$reason}\n";
	exit(0);
};

$changed = array_filter(array_map('trim', explode("\n", (string)stream_get_contents(STDIN))));
foreach ($changed as $path) {
	if (preg_match(NO_PHP_TESTS, $path) === 1) {
		continue;
	}
	if (preg_match(JS_PATHS, $path) === 1) {
		$flags['js'] = true;
		continue;
	}
	if (str_starts_with($path, 'resources/docs/')) {
		$flags['docs'] = true;
		foreach (glob($root . '/tests/Unit/Docs/*Test.php') ?: [] as $file) {
			$selected[substr($file, strlen($root) + 1)] = true;
		}
		continue;
	}
	if (str_starts_with($path, 'tests/.pest/snapshots/')) {
		$selected['tests/Feature/FormGoldenTest.php'] = true;
		continue;
	}
	if (preg_match('#^tests/.+Test\.php$#', $path) === 1) {
		// A deleted test file has nothing left to run.
		if (is_file($root . '/' . $path)) {
			$selected[$path] = true;
		}
		continue;
	}
	if (str_starts_with($path, 'bin/') || str_starts_with($path, 'resources/skill/')) {
		// A dev script or the agent skill: the tests that name it, if any.
		$path = str_starts_with($path, 'resources/skill/') ? 'resources/skill' : $path;
		foreach (testsMentioning($root, $path) as $file) {
			$selected[$file] = true;
		}
		continue;
	}
	if (preg_match('#^src/.+\.php$#', $path) === 1) {
		if (!array_key_exists($path, $sources)) {
			// New since the map was built, or deleted: who calls it is unknown.
			if (is_file($root . '/' . $path)) {
				$full("{$path} is not in the test map");
			}
			continue;
		}
		foreach ($sources[$path] as $index) {
			$selected[$testFiles[$index]] = true;
		}
		// No test ran a line of it. That is either code no test reaches, or a
		// class of constants, interfaces and enum cases, which coverage never
		// marks as run even when every test reads them. The tests that name
		// the class, then; if none do, everything.
		if ($sources[$path] === []) {
			$named = testsMentioning($root, basename($path, '.php'));
			if ($named === []) {
				$full("no test runs or names {$path}");
			}
			foreach ($named as $file) {
				$selected[$file] = true;
			}
		}
		continue;
	}
	// config/, resources/ (schemas, templates, extensions, …), tests/ helpers
	// and fixtures, composer.json, phpunit.xml: read by tests the map cannot name.
	$full("{$path} changed");
}

// Most of the suite is the suite: run it whole, spread across every worker.
$selected = array_filter(array_keys($selected), static fn (string $file): bool => is_file($root . '/' . $file));
if (count($selected) > 0.6 * count($testFiles)) {
	$full(count($selected) . ' of ' . count($testFiles) . ' test files cover what changed');
}

sort($selected);
foreach ($selected as $file) {
	echo "test {$file}\n";
}
foreach (array_keys($flags) as $flag) {
	echo "{$flag}\n";
}

/**
 * Test files whose source names $path.
 *
 * @return list<string>
 */
function testsMentioning(string $root, string $path): array
{
	$found    = [];
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS));
	foreach ($iterator as $file) {
		$name = $file->getPathname();
		if (str_ends_with($name, 'Test.php') && str_contains((string)file_get_contents($name), $path)) {
			$found[] = substr($name, strlen($root) + 1);
		}
	}

	return $found;
}
