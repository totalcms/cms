<?php

declare(strict_types=1);

use TotalCMS\Domain\Extension\Service\ReservedNamespaces;

it('refuses core\'s namespace to every extension, whoever it is from', function (string $extensionId): void {
	expect(ReservedNamespaces::refusal('TotalCMS\\Domain\\Auth\\Login\\Service\\LoginService', $extensionId))->toBe('the TotalCMS\\ namespace belongs to Total CMS')
		->and(ReservedNamespaces::refusal('\\TotalCMS\\Support\\Config', $extensionId))->not->toBeNull();
})->with(['acme/seo-pro', 'totalcms/pushover']);

it('leaves the bundled namespace open, so a site\'s copy of a bundled extension still loads', function (): void {
	expect(ReservedNamespaces::refusal('TotalCMS\\Bundled\\Pushover\\PushoverService', 'totalcms/pushover'))->toBeNull()
		->and(ReservedNamespaces::refusal('TotalCMS\\Bundled\\Pushover\\', 'acme/patched'))->toBeNull();
});

it('keeps TotalCMSExt for the totalcms vendor', function (): void {
	expect(ReservedNamespaces::refusal('TotalCMSExt\\LicenseManager\\Ledger', 'totalcms/license-manager'))->toBeNull()
		->and(ReservedNamespaces::refusal('TotalCMSExt\\LicenseManager\\Ledger', 'acme/license-manager'))->toBe("the TotalCMSExt\\ namespace belongs to Total CMS's own extensions")
		->and(ReservedNamespaces::refusal('TotalCMSExt\\', 'totalcms-fan/thing'))->not->toBeNull()
		->and(ReservedNamespaces::refusal('TotalCMSExt\\Thing', 'no-slash'))->not->toBeNull();
});

it('lets an extension use any other name', function (): void {
	expect(ReservedNamespaces::refusal('Acme\\SeoPro\\Service', 'acme/seo-pro'))->toBeNull()
		->and(ReservedNamespaces::refusal('TotalCMSExtras\\Thing', 'acme/seo-pro'))->toBeNull()
		->and(ReservedNamespaces::refusal('TotalCMSish\\Thing', 'acme/seo-pro'))->toBeNull()
		->and(ReservedNamespaces::refusal('acme.service', 'acme/seo-pro'))->toBeNull();
});
