<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Service;

use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Data\Entitlement;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicensedProductRow;
use TotalCMS\Domain\License\Data\LicenseScreen;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;

/**
 * Builds what the admin's License screen shows.
 *
 * Two sources, and the line between them is the point of this class:
 *
 *   - The license facts (edition, updates, DNS, trial, the products) come
 *     from LicenseData. For an answer signed by the license manager the
 *     validator has already replaced them with the token's own.
 *   - The domains block (main domain, testing domains and their limit, the
 *     key's last characters) comes from the verified token and from nowhere
 *     else. Without a verified token the block is empty: the unsigned JSON
 *     beside a token is never read here.
 *
 * The screen must build whatever state the license is in, since it is where
 * an operator is sent to fix a license that is not valid.
 */
final readonly class LicenseScreenBuilder
{
	/** Updates that end within this many days get the Renew button made prominent. */
	private const int RENEW_SOON_DAYS = 60;

	/** @param (\Closure(): int)|null $now the current Unix time; tests pass one, a site uses time() */
	public function __construct(
		private LicenseValidator $validator,
		private LicenseStatus $status,
		private StoreLinks $links,
		private ?\Closure $now = null,
	) {
	}

	/**
	 * @param bool $refresh ask the license server again first, as the page does on every load
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag") the page refreshes; a partial reload of the same request does not
	 */
	public function build(bool $refresh = true): LicenseScreen
	{
		if ($refresh) {
			$this->status->forceRefresh();
		}

		if ($this->status->isOffline()) {
			return $this->offline();
		}

		try {
			$license = $this->validator->validateLicense();
		} catch (\Exception) {
			return $this->unavailable();
		}

		return $this->screen($license, $this->validator->verifiedClaims());
	}

	/** A valid offline license file. The panel above the screen says the rest, so only Manage is offered. */
	public function offline(): LicenseScreen
	{
		return new LicenseScreen(kind: 'offline', domain: $this->links->domain(), valid: true, registered: true, links: $this->links->all(), buttons: ['manage']);
	}

	/** No answer and nothing stored. The screen still shows, and says so. */
	public function unavailable(): LicenseScreen
	{
		return new LicenseScreen(kind: 'unlicensed', domain: $this->links->domain(), unavailable: true, links: $this->links->all(), buttons: ['buy', 'manage']);
	}

	/**
	 * The screen for one answer from the license server.
	 *
	 * @param LicenseTokenClaims|null $claims the answer's verified token, or null when it had none
	 */
	public function screen(LicenseData $license, ?LicenseTokenClaims $claims): LicenseScreen
	{
		$domain     = $this->links->domain();
		$kind       = $this->kind($license);
		$mainDomain = $claims?->mainDomain();

		return new LicenseScreen(
			kind               : $kind,
			domain             : $domain,
			valid              : $license->valid,
			edition            : $license->edition,
			updatesUntil       : self::day($license->updatesExpireDate),
			updatesValid       : $license->updatesValid,
			renewSoon          : $kind === 'license' && $this->renewSoon($license),
			dnsVerified        : $license->dnsVerified,
			isTestingDomain    : $mainDomain !== null && $mainDomain !== $domain,
			mainDomain         : $mainDomain,
			testingDomains     : $claims instanceof LicenseTokenClaims ? $claims->testingDomains() : [],
			testingDomainLimit : $claims?->testingDomainLimit(),
			licenseKeyHint     : $claims?->licenseKeyHint(),
			trialDaysRemaining : $kind === 'trial' ? $this->trialDays($license, $claims) : null,
			registered         : $license->registered,
			products           : $license->valid ? $this->products($license) : [],
			links              : $this->links->all(),
			buttons            : $this->buttons($kind, $license),
		);
	}

	/** A development domain is checked first: the server reports it as a trial that never ends. */
	private function kind(LicenseData $license): string
	{
		return match (true) {
			$license->valid && $license->edition === Edition::DEVELOPMENT->value => 'development',
			$license->trial                                                     => 'trial',
			$license->valid                                                     => 'license',
			default                                                             => 'unlicensed',
		};
	}

	/**
	 * The buttons for a state, in the screen's order. "Buy extensions" is not
	 * among them until the store browser ships.
	 *
	 * @return list<string>
	 */
	private function buttons(string $kind, LicenseData $license): array
	{
		if ($kind !== 'license') {
			return ['buy', 'manage'];
		}

		$level   = Edition::fromString($license->edition)->level();
		$upgrade = $level > Edition::UNKNOWN->level() && $level < Edition::PRO->level();

		return $upgrade ? ['upgrade', 'renew', 'manage'] : ['renew', 'manage'];
	}

	private function renewSoon(LicenseData $license): bool
	{
		if (!$license->updatesValid) {
			return true;
		}

		$ends = $license->updatesExpireDate === null ? false : strtotime($license->updatesExpireDate);

		return $ends !== false && $ends - $this->now() <= self::RENEW_SOON_DAYS * 86400;
	}

	/**
	 * Days left on a trial. From the token's own end date when it has one:
	 * the count in the JSON beside the token is not signed. A trial with no
	 * verified token (the old license server) has only that count.
	 */
	private function trialDays(LicenseData $license, ?LicenseTokenClaims $claims): ?int
	{
		$ends = $claims?->trialExpiresAt() === null ? false : strtotime((string)$claims->trialExpiresAt());
		if ($ends !== false) {
			return max(0, (int)ceil(($ends - $this->now()) / 86400));
		}
		if ($claims instanceof LicenseTokenClaims) {
			return null;
		}

		return $license->trialDaysRemaining === null ? null : max(0, $license->trialDaysRemaining);
	}

	/**
	 * One row per paid product the license carries. Read-only for now: the
	 * store browser adds the catalog names and the Install and Update actions.
	 *
	 * @return list<LicensedProductRow>
	 */
	private function products(LicenseData $license): array
	{
		$rows = [];
		foreach ($license->entitlements as $entitlement) {
			$rows[$entitlement->product] ??= $this->row($entitlement);
		}
		ksort($rows);

		return array_values($rows);
	}

	private function row(Entitlement $entitlement): LicensedProductRow
	{
		return new LicensedProductRow(
			product      : $entitlement->product,
			name         : $entitlement->product,
			scope        : $entitlement->scope,
			updatesUntil : self::day($entitlement->updatesUntil),
		);
	}

	/** A date as the screen prints it. One that cannot be read is shown as it came. */
	private static function day(?string $date): ?string
	{
		if ($date === null || $date === '') {
			return null;
		}

		$time = strtotime($date);

		return $time === false ? $date : date('Y-m-d', $time);
	}

	private function now(): int
	{
		return $this->now instanceof \Closure ? ($this->now)() : time();
	}
}
