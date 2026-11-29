<?php

declare(strict_types=1);

use TotalCMS\Domain\License\Service\LicenseKeyring;

// The keyring is the whole of what a site trusts: an answer about its license
// counts only when one of these public keys verifies its signature. So the
// tests that matter are that the set is exactly what the class holds, and that
// nothing outside the class can add to it.

describe('LicenseKeyring', function (): void {
	it('holds the offline license key and nothing a test did not ask for', function (): void {
		$keyring = new LicenseKeyring();

		expect($keyring->keyIds())->toBe(['tcms-offline-2025'])
			->and($keyring->legacyOfflineKid())->toBe('tcms-offline-2025')
			->and($keyring->publicKey('tcms-offline-2025'))->toStartWith('-----BEGIN PUBLIC KEY-----');
	});

	it('holds the production keys tcms-2026-a and tcms-2027-b', function (): void {
		expect((new LicenseKeyring())->keyIds())->toBe(['tcms-offline-2025', 'tcms-2026-a', 'tcms-2027-b']);
	})->skip('Joe has not generated the production key pairs yet (license manager spec, Open question 18). 3.7.0 cannot ship without them.');

	it('gives every key an id that starts tcms-', function (): void {
		foreach ((new LicenseKeyring())->keyIds() as $kid) {
			expect($kid)->toStartWith('tcms-');
		}
	});

	it('is built by the container with the keys in the class, no more', function (): void {
		$keyring = bootstrap()->getContainer()->get(LicenseKeyring::class);

		expect($keyring->keyIds())->toBe((new LicenseKeyring())->keyIds());
	});

	it('answers null for a key id it does not hold', function (): void {
		expect((new LicenseKeyring())->publicKey('nope'))->toBeNull()
			->and((new LicenseKeyring())->publicKey(''))->toBeNull();
	});

	it('replaces its keys with an override, and does not add to them', function (): void {
		$keyring = new LicenseKeyring(['test-kid' => 'PEM']);

		expect($keyring->keyIds())->toBe(['test-kid'])
			->and($keyring->publicKey('test-kid'))->toBe('PEM')
			->and($keyring->publicKey('tcms-offline-2025'))->toBeNull();
	});

	it('has no method that adds a key', function (): void {
		$methods = array_map(
			static fn (ReflectionMethod $method): string => $method->getName(),
			(new ReflectionClass(LicenseKeyring::class))->getMethods(ReflectionMethod::IS_PUBLIC),
		);
		sort($methods);

		expect($methods)->toBe(['__construct', 'keyIds', 'legacyOfflineKid', 'publicKey'])
			->and((new ReflectionClass(LicenseKeyring::class))->isFinal())->toBeTrue();
	});
});
