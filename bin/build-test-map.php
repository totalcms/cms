<?php

declare(strict_types=1);
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;

/**
 * Turn a coverage run into the test map that `bin/runtests.sh --affected` reads.
 *
 *   php bin/build-test-map.php COVERAGE_PHP_FILE TREE HEAD
 *
 * COVERAGE_PHP_FILE is what `pest --coverage-php=…` wrote. It records, for
 * every line of src/, which tests ran it. The map keeps only the file level:
 * for each source file, the test files that ran any line of it. Line numbers
 * move with every edit; which files a test touches mostly does not.
 *
 * TREE is the git tree of the working copy the run tested and HEAD the commit
 * it sat on; --affected reports the map's age from them. bin/runtests.sh --map
 * runs the coverage and then this. The map goes to build/test-map.json, which
 * is not in git: it describes this checkout.
 */
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

[, $coverageFile, $tree, $head] = $argv + [null, '', '', ''];
if (!is_file((string)$coverageFile)) {
	fwrite(STDERR, "Usage: php bin/build-test-map.php COVERAGE_PHP_FILE TREE HEAD\n");
	exit(1);
}

/** @var array{basePath: string, codeCoverage: ProcessedCodeCoverageData} $coverage */
$coverage = include $coverageFile;
$data     = $coverage['codeCoverage'];
$basePath = rtrim($coverage['basePath'], '/');
$testIds  = $data->testIds();

// A test id is "Class::method", or "P\Class::__pest_evaluable_…" for a Pest
// file. Both name the class, and the classes follow the folders under tests/.
$fileOfClass = [];
$testFileOf  = static function (string $testId) use ($root, &$fileOfClass): ?string {
	$class = explode('::', $testId, 2)[0];
	if (array_key_exists($class, $fileOfClass)) {
		return $fileOfClass[$class];
	}

	$path = preg_replace('/^(P\\\\)?(Tests|TotalCMS\\\\Test)\\\\/', '', $class);
	$file = 'tests/' . str_replace('\\', '/', (string)$path) . '.php';

	return $fileOfClass[$class] = is_file($root . '/' . $file) ? $file : null;
};

$testFiles   = [];   // test file => its index in the map
$sources     = [];   // source file => [test file index => true]
$unplaceable = [];

foreach ($data->lineCoverage() as $sourceFile => $lines) {
	// The file names are relative to the report's base path (src/).
	$absolute = str_starts_with((string)$sourceFile, '/') ? (string)$sourceFile : $basePath . '/' . $sourceFile;
	$relative = ltrim(substr($absolute, strlen($root)), '/');

	foreach ($lines as $hits) {
		foreach (array_keys($hits ?? []) as $index) {
			$testId = $testIds[$index] ?? null;
			if ($testId === null) {
				continue;
			}
			$testFile = $testFileOf($testId);
			if ($testFile === null) {
				$unplaceable[explode('::', $testId, 2)[0]] = true;
				continue;
			}
			$testFiles[$testFile] ??= count($testFiles);
			$sources[$relative][$testFiles[$testFile]] = true;
		}
	}
	$sources[$relative] ??= [];
}

ksort($sources);
$map = [
	'tree'      => (string)$tree,
	'head'      => (string)$head,
	'built'     => date(DATE_ATOM),
	'testFiles' => array_keys($testFiles),
	'sources'   => array_map(static fn (array $set): array => array_keys($set), $sources),
];

@mkdir($root . '/build', 0o755, true);
file_put_contents($root . '/build/test-map.json', json_encode($map, JSON_UNESCAPED_SLASHES));

$covered = count(array_filter($sources));
printf("Test map: %d source files (%d run by a test), %d test files\n", count($sources), $covered, count($testFiles));
if ($unplaceable !== []) {
	printf("No file found for %d test classes, left out: %s\n", count($unplaceable), implode(', ', array_slice(array_keys($unplaceable), 0, 5)));
}
