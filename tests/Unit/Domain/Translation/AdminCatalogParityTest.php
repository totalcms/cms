<?php

declare(strict_types=1);

/**
 * Every shipped admin catalog carries exactly the keys en_US does. A key
 * added to one file and not the others renders its English default on every
 * other locale, which is how the file-field dialogs stayed English for two
 * releases while the depot dialogs were translated.
 */
$catalogs = array_map(
	fn (string $path): array => [basename($path, '.php')],
	glob(dirname(__DIR__, 4) . '/resources/translations/admin.*.php') ?: []
);

test('{0} carries the same keys as en_US', function (string $catalog): void {
	$dir  = dirname(__DIR__, 4) . '/resources/translations/';
	$en   = array_keys(require $dir . 'admin.en_US.php');
	$keys = array_keys(require $dir . $catalog . '.php');

	expect(array_values(array_diff($en, $keys)))->toBe([], "$catalog is missing keys")
		->and(array_values(array_diff($keys, $en)))->toBe([], "$catalog has keys en_US does not");
})->with($catalogs);

/*
 * PHP keeps the last of two array entries with one key and says nothing, so
 * a key added at the foot of a catalog replaces the text an earlier line
 * gave it, in every place that already used it.
 */
test('{0} writes no key twice', function (string $catalog): void {
	$source = (string)file_get_contents(dirname(__DIR__, 4) . '/resources/translations/' . $catalog . '.php');
	preg_match_all("/^\\s*'([^']+)'\\s*=>/m", $source, $found);

	$twice = array_keys(array_filter(array_count_values($found[1]), fn (int $times): bool => $times > 1));

	expect($twice)->toBe([], "$catalog writes these keys more than once");
})->with($catalogs);
