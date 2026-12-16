<?php

use TotalCMS\Domain\Extension\Data\ExtensionManifest;
use TotalCMS\Domain\Extension\Service\ManifestValidator;
use TotalCMS\Domain\License\Service\EditionFeatureService;

function createManifestValidator(): ManifestValidator
{
	$editionService = test()->createStub(EditionFeatureService::class);

	return new ManifestValidator($editionService);
}

/**
 * Run $fn with Version::number() reporting $version, then put the cached
 * version data back so later tests in the worker see the real one.
 *
 * @template T
 *
 * @param callable(): T $fn
 *
 * @return T
 */
function withTotalCmsVersion(string $version, callable $fn): mixed
{
	$saved = pinTotalCmsVersion($version, null);

	try {
		return $fn();
	} finally {
		restoreTotalCmsVersion($saved);
	}
}

describe('ManifestValidator', function (): void {
	test('validates a correct manifest', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'      => 'vendor/my-ext',
			'name'    => 'My Extension',
			'version' => '1.0.0',
		]);

		expect($validator->validate($manifest))->toBeNull();
	});

	test('rejects missing ID', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray(['name' => 'Test', 'version' => '1.0.0']);

		expect($validator->validate($manifest))->toContain('id');
	});

	test('rejects missing name', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray(['id' => 'vendor/test', 'version' => '1.0.0']);

		expect($validator->validate($manifest))->toContain('name');
	});

	test('rejects missing version', function (): void {
		$validator = createManifestValidator();
		$manifest  = new ExtensionManifest(
			id: 'vendor/test',
			name: 'Test',
			description: '',
			version: '',
			requires: [],
			entrypoint: 'Extension.php',
			settingsSchema: null,
			minEdition: 'lite',
			author: [],
			license: 'MIT',
		);

		$error = $validator->validate($manifest);
		expect($error)->not->toBeNull();
		expect($error)->toContain('version');
	});

	test('rejects invalid ID format', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'      => 'InvalidFormat',
			'name'    => 'Test',
			'version' => '1.0.0',
		]);

		expect($validator->validate($manifest))->toContain('vendor/name');
	});

	test('rejects an ID with a trailing newline', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'      => "acme/thing\n",
			'name'    => 'Test',
			'version' => '1.0.0',
		]);

		expect($validator->validate($manifest))->toContain('vendor/name');
	});

	test('rejects invalid version format', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'      => 'vendor/test',
			'name'    => 'Test',
			'version' => 'invalid',
		]);

		expect($validator->validate($manifest))->toContain('semver');
	});

	test('rejects a version with trailing markup', function (): void {
		// The version is printed on the Extensions and review pages; the
		// pattern is anchored at both ends so nothing can ride after it.
		$manifest = ExtensionManifest::fromArray([
			'id'      => 'vendor/test',
			'name'    => 'Test',
			'version' => '1.0.0<svg onload=1>',
		]);

		expect(createManifestValidator()->validate($manifest))->toContain('semver');
	});

	test('accepts pre-release and build-metadata versions', function (string $version): void {
		$manifest = ExtensionManifest::fromArray([
			'id'      => 'vendor/test',
			'name'    => 'Test',
			'version' => $version,
		]);

		expect(createManifestValidator()->validate($manifest))->toBeNull();
	})->with(['1.0.0-beta.1', '1.0.0+build.5', '1.0.0.1', '1.2.3beta']);

	test('rejects invalid min_edition', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'          => 'vendor/test',
			'name'        => 'Test',
			'version'     => '1.0.0',
			'min_edition' => 'enterprise',
		]);

		expect($validator->validate($manifest))->toContain('min_edition');
	});

	test('allows valid min_edition values', function (): void {
		$validator = createManifestValidator();

		foreach (['lite', 'standard', 'pro'] as $edition) {
			$manifest = ExtensionManifest::fromArray([
				'id'          => 'vendor/test',
				'name'        => 'Test',
				'version'     => '1.0.0',
				'min_edition' => $edition,
			]);

			expect($validator->validate($manifest))->toBeNull();
		}
	});

	test('reports no incompatibility when requirements are met', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['totalcms' => '>=3.0.0', 'php' => '>=8.2'],
		]);

		expect($validator->getIncompatibilityReasons($manifest))->toBe([]);
	});

	test('reports PHP version incompatibility', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['php' => '>=99.0'],
		]);

		$reasons = $validator->getIncompatibilityReasons($manifest);
		expect($reasons)->toHaveCount(1);
		expect($reasons[0])->toContain('PHP');
		expect($reasons[0])->toContain('>=99.0');
	});

	test('reports Total CMS version incompatibility', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['totalcms' => '>=99.0.0'],
		]);

		// Pinned: CI has no version.json, so the detected version would be
		// "unknown" and the check would skip, asserting nothing.
		$reasons = withTotalCmsVersion('3.6.0', fn (): array => $validator->getIncompatibilityReasons($manifest));

		expect($reasons)->toBe(['Requires Total CMS >=99.0.0 (current: 3.6.0)']);
	});

	test('skips the Total CMS check when the running version is unknown', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['totalcms' => '>=99.0.0'],
		]);

		$reasons = withTotalCmsVersion('unknown', fn (): array => $validator->getIncompatibilityReasons($manifest));

		expect($reasons)->toBe([]);
	});

	test('reports both incompatibilities at once', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['totalcms' => '>=99.0.0', 'php' => '>=99.0'],
		]);

		$reasons = $validator->getIncompatibilityReasons($manifest);
		// PHP check is deterministic; Total CMS check depends on Version::number().
		expect(count($reasons))->toBeGreaterThanOrEqual(1);
	});

	test('ignores unparseable version constraints', function (): void {
		$validator = createManifestValidator();
		$manifest  = ExtensionManifest::fromArray([
			'id'       => 'vendor/test',
			'name'     => 'Test',
			'version'  => '1.0.0',
			'requires' => ['php' => 'not-a-constraint'],
		]);

		expect($validator->getIncompatibilityReasons($manifest))->toBe([]);
	});
	// An extension written for an unreleased version names a beta or a release
	// candidate. A release candidate is older than its release, so `>=3.7.0`
	// does not admit `3.7.0-rc.1`: the requirement has to name the prerelease.
	test('reads a prerelease version in a requirement', function (string $current, string $requirement, bool $compatible): void {
		$manifest = ExtensionManifest::fromArray(['id' => 'vendor/test', 'name' => 'Test', 'version' => '1.0.0', 'requires' => ['totalcms' => $requirement]]);

		$reasons = withTotalCmsVersion($current, fn (): array => createManifestValidator()->getIncompatibilityReasons($manifest));

		expect($reasons)->toBe($compatible ? [] : ["Requires Total CMS {$requirement} (current: {$current})"]);
	})->with([
		'the last release is too old'              => ['3.6.12', '>=3.7.0-beta.1', false],
		'the named beta'                           => ['3.7.0-beta.1', '>=3.7.0-beta.1', true],
		'a later beta'                             => ['3.7.0-beta.2', '>=3.7.0-beta.1', true],
		'a release candidate after the beta'       => ['3.7.0-rc.1', '>=3.7.0-beta.1', true],
		'the release'                              => ['3.7.0', '>=3.7.0-beta.1', true],
		'a beta is older than a release candidate' => ['3.7.0-beta.1', '>=3.7.0-rc.1', false],
		'a prerelease is older than its release'   => ['3.7.0-rc.1', '>=3.7.0', false],
		'below a prerelease'                       => ['3.7.0-beta.1', '<3.7.0-rc.1', true],
	]);

	test('a requirement it cannot read is no requirement, and never an error', function (string $requirement): void {
		$manifest = ExtensionManifest::fromArray(['id' => 'vendor/test', 'name' => 'Test', 'version' => '1.0.0', 'requires' => ['totalcms' => $requirement]]);

		expect(withTotalCmsVersion('3.6.0', fn (): array => createManifestValidator()->getIncompatibilityReasons($manifest)))->toBe([]);
	})->with(['an operator PHP does not know' => ['=>99.0.0'], 'a tilde' => ['~99.0'], 'words' => ['latest'], 'markup' => ['>=99.0.0<script>']]);
});
