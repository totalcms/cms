<?php

declare(strict_types=1);

/*
 * Commerce is a group of small domains, one per feature: Order, Payment,
 * Subscription, Cart and so on. Each is laid out as every other domain is,
 * in Data, Repository and Service (and Listener or Exception where it has
 * one). Beside them sit `Contract`, for the interfaces an extension
 * implements, and `Exception`, for the store's own.
 *
 * So a new class has one obvious home, and nothing is left loose in a folder
 * that only means "the rest".
 */

const COMMERCE_LAYERS = ['Data', 'Repository', 'Service', 'Listener', 'Exception'];

/** @return list<string> every PHP file of Commerce, as a path under src/Domain/Commerce */
function commerceFiles(): array
{
	$root  = dirname(__DIR__, 4) . '/src/Domain/Commerce/';
	$files = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
		if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
			$files[] = substr($file->getPathname(), strlen($root));
		}
	}
	sort($files);

	return $files;
}

it('keeps every class in a feature, in the folder for what it is', function (): void {
	$misplaced = array_values(array_filter(commerceFiles(), static function (string $file): bool {
		$parts = explode('/', $file);

		return match (count($parts)) {
			// Contract/PaymentProvider.php, Exception/CommerceException.php
			2       => !in_array($parts[0], ['Contract', 'Exception'], true),
			// Order/Service/OrderAdmin.php
			3       => in_array($parts[0], ['Contract', 'Exception', ...COMMERCE_LAYERS], true) || !in_array($parts[1], COMMERCE_LAYERS, true),
			default => true,
		};
	}));

	expect($misplaced)->toBe([]);
});

it('declares in every file the class its path promises', function (): void {
	$wrong = [];
	foreach (commerceFiles() as $file) {
		$name = 'TotalCMS\\Domain\\Commerce\\' . str_replace('/', '\\', substr($file, 0, -4));
		if (!class_exists($name) && !interface_exists($name) && !enum_exists($name) && !trait_exists($name)) {
			$wrong[] = $file;
		}
	}

	expect($wrong)->toBe([]);
});

it('keeps only interfaces in Contract', function (): void {
	$notInterfaces = array_values(array_filter(
		commerceFiles(),
		static fn (string $file): bool => str_starts_with($file, 'Contract/')
			&& !interface_exists('TotalCMS\\Domain\\Commerce\\' . str_replace('/', '\\', substr($file, 0, -4))),
	));

	expect($notInterfaces)->toBe([]);
});

it('keeps a repository in Repository and an exception in Exception', function (): void {
	$wrong = array_values(array_filter(commerceFiles(), static function (string $file): bool {
		$layer = basename(dirname($file));
		$name  = basename($file, '.php');

		return (str_ends_with($name, 'Repository') && $layer !== 'Repository')
			|| (str_ends_with($name, 'Exception') && $layer !== 'Exception')
			|| (str_ends_with($name, 'Listener') && $layer !== 'Listener');
	}));

	expect($wrong)->toBe([]);
});
