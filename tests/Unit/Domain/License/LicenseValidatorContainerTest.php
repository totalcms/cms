<?php

declare(strict_types=1);

use DI\Definition\Source\ReflectionBasedAutowiring;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\License\Service\OfflineLicenseValidator;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Support\Config;

describe('LicenseValidator in the container', function (): void {
	// PHP-DI fills no optional constructor parameter. From 3.5.0 until this
	// test, the offline validator and the logger were optional here, so the
	// container built every site's LicenseValidator without them: an offline
	// license file was never read, and nothing was written to the license log.
	it('is given every dependency, the offline validator among them', function (): void {
		$constructor = (new ReflectionBasedAutowiring())->autowire(LicenseValidator::class)?->getConstructorInjection();
		$declared    = (new ReflectionClass(LicenseValidator::class))->getConstructor()?->getParameters() ?? [];

		expect(array_keys($constructor?->getParameters() ?? []))->toBe(array_keys($declared))
			->and(array_map(static fn (ReflectionParameter $p): string => (string)$p->getType(), $declared))->toContain(OfflineLicenseValidator::class);
	});

	// The same thing seen from outside: a file in the data folder reaches the
	// validator the container builds. The file is not a license, so it is found
	// and refused, which is all this needs: before the fix it was not found.
	it('finds an offline license file through the validator the container builds', function (): void {
		$container = bootstrap()->getContainer();
		$storage   = $container->get(StorageAdapterInterface::class);
		$path      = '.system/' . $container->get(Config::class)->domain . '-offline-license.key';
		$storage->write($path, 'not-a-license');

		try {
			$validator = $container->get(LicenseValidator::class);

			expect($validator->hasOfflineLicense())->toBeTrue()
				->and($validator->getOfflineLicenseError())->not->toBeNull()
				->and($validator->getOfflineLicenseFilename())->toEndWith('-offline-license.key');
		} finally {
			$storage->delete($path);
		}
	});
});
