<?php

declare(strict_types=1);

use TotalCMS\Domain\License\Service\LicenseKeyring;

// The keyring is the whole of what a site trusts: an answer about its license
// counts only when one of these public keys verifies its signature. So the
// tests that matter are that the set is exactly what the class holds, and that
// nothing outside the class can add to it.

describe('LicenseKeyring', function (): void {
	it('holds the offline key and the two production keys, and nothing else', function (): void {
		$keyring = new LicenseKeyring();

		expect($keyring->keyIds())->toBe(['tcms-offline-2025', 'tcms-2026-a', 'tcms-2027-b'])
			->and($keyring->legacyOfflineKid())->toBe('tcms-offline-2025');
	});

	// A key swapped for another one would verify licenses nobody at Total CMS
	// signed. These are the SHA-256 of each key's base64 body. One changes only
	// when a key is rotated on purpose, in the same commit as its new value here.
	it('holds exactly the keys Total CMS made', function (string $kid, string $fingerprint): void {
		$pem  = (string)(new LicenseKeyring())->publicKey($kid);
		$body = implode('', array_filter(
			array_map(trim(...), explode("\n", $pem)),
			static fn (string $line): bool => $line !== '' && !str_starts_with($line, '-----'),
		));

		expect($pem)->toStartWith('-----BEGIN PUBLIC KEY-----')
			->and(hash('sha256', $body))->toBe($fingerprint)
			->and(openssl_pkey_get_details(openssl_pkey_get_public($pem))['bits'] ?? 0)->toBeGreaterThanOrEqual(2048);
	})->with([
		'tcms-offline-2025' => ['tcms-offline-2025', '335391b9f44dd1466af5c5fc86770b04cbbeb70093874e3159d96eb1e23a49c1'],
		'tcms-2026-a'       => ['tcms-2026-a', '0857df9422f8bc47327a940d6b4696b4abdc3d44894a3b33668f6ae53d210840'],
		'tcms-2027-b'       => ['tcms-2027-b', '9a23436f2b394e587baabbff94b79dd94a1a803da3b47de225ee21829f5c36a0'],
	]);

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
