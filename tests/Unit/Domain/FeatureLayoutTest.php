<?php

declare(strict_types=1);

/*
 * A domain keeps its classes in Data, Repository and Service. One too big
 * for that is a group of features, each laid out the same way one level
 * down: Commerce/Order/Service, Package/Theme/Data. So a new class has one
 * obvious home, and nothing is left loose in a folder that only means
 * "the rest".
 *
 * Each domain held to that layout is a line of the dataset at the foot of
 * this file: the folders that sit beside its features, and any folder of its
 * own a feature may have besides the usual ones.
 */

const FEATURE_LAYERS = ['Data', 'Repository', 'Service', 'Listener', 'Exception'];

/** @return list<string> every PHP file of a domain, as a path under its folder */
function domainFiles(string $domain): array
{
	$root  = dirname(__DIR__, 3) . "/src/Domain/{$domain}/";
	$files = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
			$files[] = substr($file->getPathname(), strlen($root));
		}
	}
	sort($files);

	return $files;
}

function domainClass(string $domain, string $file): string
{
	return "TotalCMS\\Domain\\{$domain}\\" . str_replace('/', '\\', substr($file, 0, -4));
}

it('keeps every class in a feature, in the folder for what it is', function (string $domain, array $beside, array $own): void {
	$misplaced = array_values(array_filter(domainFiles($domain), static function (string $file) use ($beside, $own): bool {
		$parts = explode('/', $file);

		return match (count($parts)) {
			// Contract/PaymentProvider.php, Exception/CommerceException.php
			2       => !in_array($parts[0], $beside, true),
			// Order/Service/OrderAdmin.php
			3       => in_array($parts[0], [...$beside, ...FEATURE_LAYERS], true)
				|| !in_array($parts[1], [...FEATURE_LAYERS, ...($own['*'] ?? []), ...($own[$parts[0]] ?? [])], true),
			default => true,
		};
	}));

	expect($misplaced)->toBe([]);
})->with('feature domains');

it('declares in every file the class its path promises', function (string $domain): void {
	$wrong = array_values(array_filter(domainFiles($domain), static function (string $file) use ($domain): bool {
		$name = domainClass($domain, $file);

		return !class_exists($name) && !interface_exists($name) && !enum_exists($name) && !trait_exists($name);
	}));

	expect($wrong)->toBe([]);
})->with('feature domains');

it('keeps only interfaces in Contract', function (string $domain): void {
	$notInterfaces = array_values(array_filter(
		domainFiles($domain),
		static fn (string $file): bool => str_starts_with($file, 'Contract/') && !interface_exists(domainClass($domain, $file)),
	));

	expect($notInterfaces)->toBe([]);
})->with('feature domains');

it('keeps a repository in Repository, an exception in Exception and a listener in Listener', function (string $domain): void {
	$wrong = array_values(array_filter(domainFiles($domain), static function (string $file): bool {
		$layer = basename(dirname($file));
		$name  = basename($file, '.php');

		return (str_ends_with($name, 'Repository') && $layer !== 'Repository')
			|| (str_ends_with($name, 'Exception') && $layer !== 'Exception')
			|| (str_ends_with($name, 'Listener') && $layer !== 'Listener');
	}));

	expect($wrong)->toBe([]);
})->with('feature domains');

// domain => [the folders beside its features, the folders of its own a feature may have]
dataset('feature domains', [
	'Commerce' => ['Commerce', ['Contract', 'Exception'], []],
	'Package'  => ['Package', ['Exception'], []],
	'Auth'     => ['Auth', [], []],
	'ImageWorks' => ['ImageWorks', ['Contract'], []],
	// Handler: what the MCP SDK calls. A tool is filed by who it is for, not by layer.
	'Mcp'      => ['Mcp', [], ['*' => ['Handler'], 'Tool' => ['Admin', 'Compat', 'Content', 'Discovery', 'SavedQuery']]],
]);
