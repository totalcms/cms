<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseScreen;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;

/**
 * The License screen as it would look in another license state, for looking
 * at on a development domain.
 *
 * A preview is a picture and nothing more. Each state is a made-up answer
 * from the license server, put through the same LicenseScreenBuilder a real
 * answer goes through, so the screen shown is the one a site in that state
 * gets. The made-up answer goes nowhere else: it is never stored, the
 * validator never sees it, and no edition gate or license check reads it.
 * That is why a preview can unlock nothing and can lock nobody out.
 *
 * Only a development domain is offered previews (allowedOn): a customer's
 * site never shows a license that is not its own.
 */
final readonly class LicenseScreenPreview
{
	/** Every state that can be previewed, in the order the screen lists them. */
	public const array STATES = [
		'lite',
		'standard',
		'pro',
		'renew_soon',
		'updates_ended',
		'testing_domain',
		'testing_unlimited',
		'trial',
		'trial_code',
		'trial_registered',
		'trial_expired',
		'unlicensed',
		'unavailable',
		'offline',
	];

	private const string OTHER_DOMAIN = 'example.com';

	private const int DAY = 86400;

	/** @param (\Closure(): int)|null $now the current Unix time; tests pass one, a site uses time() */
	public function __construct(
		private LicenseScreenBuilder $builder,
		private StoreLinks $links,
		private ?\Closure $now = null,
	) {
	}

	/** Whether previews are offered: only where the real answer is a development domain. */
	public function allowedOn(LicenseScreen $real): bool
	{
		return $real->kind === 'development' && $real->valid;
	}

	/** The screen for a state, or null when there is no such state. */
	public function screen(string $state): ?LicenseScreen
	{
		if (!in_array($state, self::STATES, true)) {
			return null;
		}

		return match ($state) {
			'offline'     => $this->builder->offline(),
			'unavailable' => $this->builder->unavailable(),
			default       => $this->builder->screen(LicenseData::fromApiResponse($this->answer($state)), $this->claims($state)),
		};
	}

	/** The step the trial form is drawn at. A preview never posts it. */
	public function trialStep(string $state): string
	{
		return $state === 'trial_code' ? 'code' : 'register';
	}

	/**
	 * What the offline license panel shows for the offline state, in the
	 * shape OfflineLicenseValidator::getDetails() gives. Null for every
	 * other state: the panel is left out.
	 *
	 * @return array<string,mixed>|null
	 */
	public function offlineDetails(string $state): ?array
	{
		if ($state !== 'offline') {
			return null;
		}

		$domain = $this->links->domain();

		return [
			'valid'             => true,
			'domain'            => $domain,
			'domainMatch'       => true,
			'currentDomain'     => $domain,
			'edition'           => 'pro',
			'licenseKey'        => 'PREVIEW-0000-0000-AB12',
			'updatesValidUntil' => $this->date(365),
			'updatesValid'      => true,
			'allowedVersion'    => null,
			'issuedAt'          => $this->date(-30),
			'type'              => 'offline',
		];
	}

	/**
	 * The license server's answer for a state, as LicenseData reads it.
	 *
	 * @return array<string,mixed>
	 */
	private function answer(string $state): array
	{
		$license = [
			'valid'             => true,
			'trial'             => false,
			'domain'            => $this->links->domain(),
			'edition'           => 'standard',
			'updatesValid'      => true,
			'updatesExpireDate' => $this->date(365),
			'dnsVerified'       => true,
			'registered'        => true,
		];
		$trial = ['trial' => true, 'edition' => 'trial', 'updatesExpireDate' => null, 'dnsVerified' => false] + $license;

		return match ($state) {
			'lite' => ['edition' => 'lite'] + $license,
			'pro'  => ['edition' => 'pro', 'entitlements' => [
				['product' => 'totalcms/commerce', 'updatesUntil' => $this->date(200)],
				['product' => 'totalcms/s3-uploads'],
			]] + $license,
			'renew_soon'        => ['updatesExpireDate' => $this->date(30)] + $license,
			'updates_ended'     => ['updatesValid' => false, 'updatesExpireDate' => $this->date(-30)] + $license,
			'testing_unlimited' => ['edition' => 'pro'] + $license,
			'trial', 'trial_code' => ['registered' => false, 'trialDaysRemaining' => 21] + $trial,
			'trial_registered' => ['trialDaysRemaining' => 12] + $trial,
			'trial_expired'    => ['valid' => false, 'trialDaysRemaining' => 0] + $trial,
			'unlicensed'       => ['valid' => false, 'edition' => 'unknown', 'updatesValid' => false, 'updatesExpireDate' => null, 'dnsVerified' => false, 'registered' => false] + $license,
			default            => $license,
		};
	}

	/**
	 * The token a license answer carries: it is where the domains block comes
	 * from. Trials and unlicensed domains are shown without one, as the
	 * screen draws them from the answer alone.
	 */
	private function claims(string $state): ?LicenseTokenClaims
	{
		if (str_starts_with($state, 'trial') || $state === 'unlicensed') {
			return null;
		}

		$domain = $this->links->domain();
		$data   = match ($state) {
			'testing_domain'    => ['mainDomain' => self::OTHER_DOMAIN, 'testingDomains' => [$domain], 'testingDomainLimit' => 2],
			'testing_unlimited' => ['mainDomain' => $domain, 'testingDomains' => ['staging.' . self::OTHER_DOMAIN, 'preview.' . self::OTHER_DOMAIN, 'client.' . self::OTHER_DOMAIN], 'testingDomainLimit' => -1],
			default             => ['mainDomain' => $domain, 'testingDomains' => ['staging.' . self::OTHER_DOMAIN], 'testingDomainLimit' => 2],
		};

		return new LicenseTokenClaims('license', $domain, $this->now(), $this->now() + self::DAY, $data + ['licenseKeyHint' => 'AB12']);
	}

	private function date(int $days): string
	{
		return date('Y-m-d H:i:s', $this->now() + $days * self::DAY);
	}

	private function now(): int
	{
		return $this->now instanceof \Closure ? ($this->now)() : time();
	}
}
