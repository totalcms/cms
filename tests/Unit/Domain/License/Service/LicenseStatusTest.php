<?php

use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseStatusData;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Factory\LoggerFactory;

function createLicenseStatus(string $edition = 'pro', bool $valid = true, bool $trial = false): LicenseStatus
{
	$licenseData = new LicenseData(
		valid              : $valid,
		trial              : $trial,
		domain             : 'example.com',
		edition            : $edition,
		message            : '',
		validationToken    : null,
		updatesValid       : true,
		trialDaysRemaining : $trial ? 14 : null,
	);

	$licenseValidator = test()->createStub(LicenseValidator::class);
	$licenseValidator->method('validateLicense')->willReturn($licenseData);

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$logger        = test()->createStub(LoggerInterface::class);
	$loggerFactory->method('addFileHandler')->willReturnSelf();
	$loggerFactory->method('createLogger')->willReturn($logger);

	return new LicenseStatus($licenseValidator, $loggerFactory);
}

function createLicenseStatusWithException(): LicenseStatus
{
	$licenseValidator = test()->createStub(LicenseValidator::class);
	$licenseValidator->method('validateLicense')->willThrowException(new Exception('License expired'));

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$logger        = test()->createStub(LoggerInterface::class);
	$loggerFactory->method('addFileHandler')->willReturnSelf();
	$loggerFactory->method('createLogger')->willReturn($logger);

	return new LicenseStatus($licenseValidator, $loggerFactory);
}

function createLicenseStatusWithData(LicenseData $licenseData): LicenseStatus
{
	$licenseValidator = test()->createStub(LicenseValidator::class);
	$licenseValidator->method('validateLicense')->willReturn($licenseData);

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$logger        = test()->createStub(LoggerInterface::class);
	$loggerFactory->method('addFileHandler')->willReturnSelf();
	$loggerFactory->method('createLogger')->willReturn($logger);

	return new LicenseStatus($licenseValidator, $loggerFactory);
}

describe('LicenseStatus', function (): void {
	test('can be instantiated', function (): void {
		$licenseStatus = createLicenseStatus();
		expect($licenseStatus)->toBeInstanceOf(LicenseStatus::class);
	});
});

describe('LicenseStatus::canSimulateEdition', function (): void {
	test('Pro edition can simulate', function (): void {
		$status = createLicenseStatus('pro');
		expect($status->canSimulateEdition())->toBeTrue();
	});

	test('Enterprise edition can simulate', function (): void {
		$status = createLicenseStatus('enterprise');
		expect($status->canSimulateEdition())->toBeTrue();
	});

	test('Development edition can simulate', function (): void {
		$status = createLicenseStatus('development');
		expect($status->canSimulateEdition())->toBeTrue();
	});

	test('Trial edition can simulate', function (): void {
		$status = createLicenseStatus('trial', trial: true);
		expect($status->canSimulateEdition())->toBeTrue();
	});

	test('Lite edition cannot simulate', function (): void {
		$status = createLicenseStatus('lite');
		expect($status->canSimulateEdition())->toBeFalse();
	});

	test('Standard edition cannot simulate', function (): void {
		$status = createLicenseStatus('standard');
		expect($status->canSimulateEdition())->toBeFalse();
	});

	test('Unknown edition cannot simulate', function (): void {
		$status = createLicenseStatus('unknown');
		expect($status->canSimulateEdition())->toBeFalse();
	});

	test('Invalid edition string cannot simulate', function (): void {
		$status = createLicenseStatus('garbage');
		expect($status->canSimulateEdition())->toBeFalse();
	});

	test('Expired license cannot simulate', function (): void {
		$status = createLicenseStatusWithException();
		expect($status->canSimulateEdition())->toBeFalse();
	});
});

describe('LicenseStatus::isUnregisteredTrial', function (): void {
	test('true for valid unregistered trial', function (): void {
		$licenseData = new LicenseData(
			valid              : true,
			trial              : true,
			domain             : 'example.com',
			edition            : 'trial',
			message            : '',
			validationToken    : null,
			updatesValid       : true,
			trialDaysRemaining : 14,
			registered         : false,
		);

		$status = createLicenseStatusWithData($licenseData);
		expect($status->isUnregisteredTrial())->toBeTrue();
	});

	test('false for registered trial', function (): void {
		$licenseData = new LicenseData(
			valid              : true,
			trial              : true,
			domain             : 'example.com',
			edition            : 'trial',
			message            : '',
			validationToken    : null,
			updatesValid       : true,
			trialDaysRemaining : 14,
			registered         : true,
		);

		$status = createLicenseStatusWithData($licenseData);
		expect($status->isUnregisteredTrial())->toBeFalse();
	});

	test('false for valid non-trial license', function (): void {
		$licenseData = new LicenseData(
			valid              : true,
			trial              : false,
			domain             : 'example.com',
			edition            : 'pro',
			message            : '',
			validationToken    : null,
			updatesValid       : true,
			registered         : false,
		);

		$status = createLicenseStatusWithData($licenseData);
		expect($status->isUnregisteredTrial())->toBeFalse();
	});

	test('false when validator throws', function (): void {
		$status = createLicenseStatusWithException();
		expect($status->isUnregisteredTrial())->toBeFalse();
	});
});

/**
 * @param callable(MockObject):void $configure
 */
function sidebarStatusWith(callable $configure): LicenseStatus
{
	$licenseValidator = test()->createStub(LicenseValidator::class);
	$configure($licenseValidator);

	$loggerFactory = test()->createStub(LoggerFactory::class);
	$loggerFactory->method('channelLogger')->willReturn(test()->createStub(LoggerInterface::class));

	return new LicenseStatus($licenseValidator, $loggerFactory);
}

describe('LicenseStatus::getSidebarStatus with an offline licence file', function (): void {
	// Reported by an air-gapped customer: the dashboard asked for DNS
	// verification. A valid offline licence reports DNS as verified, so that
	// warning can only come from the stale online data the validator fell
	// back to after rejecting the file — usually a domain mismatch.
	$unverifiedOnline = new LicenseData(
		valid           : true,
		trial           : false,
		domain          : 'cms.corp',
		edition         : 'pro',
		message         : '',
		validationToken : null,
		updatesValid    : true,
		dnsVerified     : false,
	);

	test('a rejected offline file outranks the licence data in use', function () use ($unverifiedOnline): void {
		$status = sidebarStatusWith(function ($validator) use ($unverifiedOnline): void {
			$validator->method('validateLicense')->willReturn($unverifiedOnline);
			$validator->method('getOfflineLicenseError')->willReturn(
				"Domain mismatch: license is for 'cms.corp', but current domain is 'cms.corp:8080'"
			);
		})->getSidebarStatus();

		expect($status->showIcon)->toBeTrue();
		expect($status->severity)->toBe('error');
		expect($status->tooltip)->toContain('Offline license file found but rejected');
		expect($status->tooltip)->toContain('cms.corp:8080');
		expect($status->tooltip)->not->toContain('DNS');
	});

	test('a rejected offline file is reported even when online validation throws', function (): void {
		$status = sidebarStatusWith(function ($validator): void {
			$validator->method('validateLicense')->willThrowException(new Exception('No route to host'));
			$validator->method('getOfflineLicenseError')->willReturn('Signature verification failed');
		})->getSidebarStatus();

		expect($status->severity)->toBe('error');
		expect($status->tooltip)->toContain('Signature verification failed');
	});

	test('without an offline file an unverified online licence still asks for DNS verification', function () use ($unverifiedOnline): void {
		$status = sidebarStatusWith(function ($validator) use ($unverifiedOnline): void {
			$validator->method('validateLicense')->willReturn($unverifiedOnline);
			$validator->method('getOfflineLicenseError')->willReturn(null);
		})->getSidebarStatus();

		expect($status->severity)->toBe('warning');
		expect($status->tooltip)->toContain('DNS verification required');
	});
});

/**
 * A license that would pass every check, with $overrides changed.
 *
 * @param array<string,mixed> $overrides LicenseData constructor arguments by name
 */
function statusLicense(array $overrides = []): LicenseData
{
	return new LicenseData(...array_merge([
		'valid'             => true,
		'trial'             => false,
		'domain'            => 'example.com',
		'edition'           => 'pro',
		'message'           => '',
		'validationToken'   => null,
		'updatesValid'      => true,
		'dnsVerified'       => true,
		'versionAuthorized' => true,
	], $overrides));
}

function sidebarFor(LicenseData $license): LicenseStatusData
{
	return sidebarStatusWith(function ($validator) use ($license): void {
		$validator->method('validateLicense')->willReturn($license);
		$validator->method('getOfflineLicenseError')->willReturn(null);
	})->getSidebarStatus();
}

describe('LicenseStatus::getSidebarStatus', function (): void {
	// The sidebar icon is the only place most operators ever see their license
	// state, so each branch is pinned: which problem wins when several apply,
	// how loud it is, and what it tells them to do.
	test('a license with nothing wrong shows no icon', function (): void {
		expect(sidebarFor(statusLicense())->showIcon)->toBeFalse();
	});

	test('an invalid license is an error carrying the server message', function (): void {
		$status = sidebarFor(statusLicense(['valid' => false, 'message' => 'License blocked', 'updatesValid' => false]));

		expect($status->severity)->toBe('error')
			->and($status->tooltip)->toBe('License validation failed: License blocked');
	});

	test('an unauthorized version names the highest version the license allows', function (): void {
		$status = sidebarFor(statusLicense(['versionAuthorized' => false, 'allowedVersion' => '3.5.9']));

		expect($status->severity)->toBe('error')
			->and($status->tooltip)->toContain('not authorized')
			->and($status->tooltip)->toContain('allows up to version 3.5.9');
	});

	test('an unauthorized version without a ceiling asks to renew or downgrade', function (): void {
		$status = sidebarFor(statusLicense(['versionAuthorized' => false]));

		expect($status->tooltip)->toContain('Please renew your updates or downgrade.');
	});

	test('the version check outranks expired updates', function (): void {
		$status = sidebarFor(statusLicense(['versionAuthorized' => false, 'updatesValid' => false]));

		expect($status->severity)->toBe('error')->and($status->tooltip)->toContain('not authorized');
	});

	test('a trial gets louder as it runs out', function (int $days, string $severity, string $tooltip): void {
		$status = sidebarFor(statusLicense(['trial' => true, 'edition' => 'trial', 'trialDaysRemaining' => $days]));

		expect($status->showIcon)->toBeTrue()
			->and($status->severity)->toBe($severity)
			->and($status->daysRemaining)->toBe($days)
			->and($status->tooltip)->toBe($tooltip);
	})->with([
		'last day'      => [1, 'error', 'Trial expires in 1 day. Click to purchase a license.'],
		'three days'    => [3, 'error', 'Trial expires in 3 days. Click to purchase a license.'],
		'four days'     => [4, 'warning', 'Trial expires in 4 days. Click to purchase a license.'],
		'a week'        => [7, 'warning', 'Trial expires in 7 days. Click to purchase a license.'],
		'eight days'    => [8, 'info', 'Trial expires in 8 days. Click for license options.'],
	]);

	test('a trial that does not say how long it has left shows nothing', function (): void {
		expect(sidebarFor(statusLicense(['trial' => true, 'edition' => 'trial', 'dnsVerified' => false]))->showIcon)->toBeFalse();
	});

	test('expired updates are a warning', function (): void {
		$status = sidebarFor(statusLicense(['updatesValid' => false]));

		expect($status->severity)->toBe('warning')
			->and($status->tooltip)->toBe('License updates have expired. Some features may be limited.');
	});

	test('expired updates outrank an unverified domain', function (): void {
		$status = sidebarFor(statusLicense(['updatesValid' => false, 'dnsVerified' => false]));

		expect($status->tooltip)->toContain('updates have expired');
	});

	test('a development license says it is not for production', function (): void {
		$status = sidebarFor(statusLicense(['edition' => 'development', 'dnsVerified' => false, 'trial' => true]));

		expect($status->severity)->toBe('info')
			->and($status->tooltip)->toBe('Development license in use. Not for production sites.');
	});

	test('a validator that throws reports cached data rather than failing the page', function (): void {
		$status = sidebarStatusWith(function ($validator): void {
			$validator->method('validateLicense')->willThrowException(new RuntimeException('timeout'));
			$validator->method('getOfflineLicenseError')->willReturn(null);
		})->getSidebarStatus();

		expect($status->severity)->toBe('warning')
			->and($status->tooltip)->toBe('Unable to verify license status. Using cached data.');
	});
});

describe('LicenseStatus::forceRefresh', function (): void {
	test('asks the validator for a fresh answer', function (): void {
		$validator = test()->createMock(LicenseValidator::class);
		$validator->expects(test()->once())->method('validateLicense')->with(true)->willReturn(statusLicense());
		$loggerFactory = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(test()->createStub(LoggerInterface::class));

		(new LicenseStatus($validator, $loggerFactory))->forceRefresh();
	});

	test('logs a failure instead of throwing it', function (): void {
		$validator = test()->createStub(LicenseValidator::class);
		$validator->method('validateLicense')->willThrowException(new RuntimeException('license server down'));
		$logger = test()->createMock(LoggerInterface::class);
		$logger->expects(test()->once())->method('warning')->with(test()->stringContains('license server down'));
		$loggerFactory = test()->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn($logger);

		(new LicenseStatus($validator, $loggerFactory))->forceRefresh();
	});
});

describe('LicenseStatus questions about the license', function (): void {
	test('isTrial follows the license', function (): void {
		expect(createLicenseStatusWithData(statusLicense(['trial' => true]))->isTrial())->toBeTrue()
			->and(createLicenseStatusWithData(statusLicense())->isTrial())->toBeFalse()
			->and(createLicenseStatusWithException()->isTrial())->toBeFalse();
	});

	test('an expired trial is a trial but not a running one', function (): void {
		$expired = createLicenseStatusWithData(statusLicense(['trial' => true, 'valid' => false]));

		expect($expired->isTrial())->toBeTrue()
			->and($expired->isRunningTrial())->toBeFalse()
			->and(createLicenseStatusWithData(statusLicense(['trial' => true]))->isRunningTrial())->toBeTrue()
			->and(createLicenseStatusWithException()->isRunningTrial())->toBeFalse();
	});

	test('isDevelopment is the development edition only', function (): void {
		expect(createLicenseStatusWithData(statusLicense(['edition' => 'development']))->isDevelopment())->toBeTrue()
			->and(createLicenseStatusWithData(statusLicense())->isDevelopment())->toBeFalse()
			->and(createLicenseStatusWithException()->isDevelopment())->toBeFalse();
	});

	test('getEdition is unknown when the license cannot be read', function (): void {
		expect(createLicenseStatusWithData(statusLicense(['edition' => 'enterprise']))->getEdition())->toBe('enterprise')
			->and(createLicenseStatusWithException()->getEdition())->toBe('unknown');
	});
});

describe('LicenseStatus and the offline license', function (): void {
	test('a site is offline only with a file whose details validate', function (?array $details, bool $hasFile, bool $offline): void {
		$status = sidebarStatusWith(function ($validator) use ($details, $hasFile): void {
			$validator->method('hasOfflineLicense')->willReturn($hasFile);
			$validator->method('getOfflineLicenseDetails')->willReturn($details);
		});

		expect($status->isOffline())->toBe($offline);
	})->with([
		'no file'                 => [['valid' => true], false, false],
		'file that validates'     => [['valid' => true], true, true],
		'file for another domain' => [['valid' => false], true, false],
		'file with no details'    => [null, true, false],
	]);

	test('hands the validator\'s answers through for the license manager page', function (): void {
		$status = sidebarStatusWith(function ($validator): void {
			$validator->method('hasOfflineLicense')->willReturn(true);
			$validator->method('getOfflineLicenseDetails')->willReturn(['domain' => 'example.com']);
			$validator->method('getOfflineLicenseFilename')->willReturn('example.com-offline-license.key');
			$validator->method('getOfflineLicenseDirectory')->willReturn('tcms-data/.system');
			$validator->method('getStoreUrl')->willReturn('https://license.totalcms.co/store/example.com');
		});

		expect($status->hasOfflineLicense())->toBeTrue()
			->and($status->getOfflineLicenseDetails())->toBe(['domain' => 'example.com'])
			->and($status->getOfflineLicenseFilename())->toBe('example.com-offline-license.key')
			->and($status->getOfflineLicenseDirectory())->toBe('tcms-data/.system')
			->and($status->getStoreUrl())->toBe('https://license.totalcms.co/store/example.com');
	});
});
