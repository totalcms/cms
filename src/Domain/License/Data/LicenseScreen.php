<?php

declare(strict_types=1);

namespace TotalCMS\Domain\License\Data;

/**
 * Everything the admin's License screen shows, worked out before the
 * template runs. The template decides nothing: it prints what is here.
 *
 * `kind` picks the section:
 *   - `offline`: a valid offline license file. Only the Manage link is shown.
 *   - `development`: a development domain, which needs no license or trial.
 *   - `license`: a valid license for this domain.
 *   - `trial`: a trial, running or expired (`valid` says which).
 *   - `unlicensed`: none of those, or the license could not be read at all
 *     (`unavailable`).
 *
 * The domains block (`mainDomain`, `testingDomains`, `testingDomainLimit`,
 * `licenseKeyHint`) is filled only from a verified token. Without one those
 * fields are empty and the block is left out.
 */
final readonly class LicenseScreen
{
	public const array KINDS = ['offline', 'development', 'license', 'trial', 'unlicensed'];

	/** The buttons the screen can show, in the order it shows them. */
	public const array BUTTONS = ['buy', 'upgrade', 'renew', 'marketplace', 'manage'];

	/**
	 * @param string                   $kind               one of KINDS
	 * @param string                   $domain             this site's domain, as the license manager writes it
	 * @param bool                     $valid              the license or trial is good today
	 * @param bool                     $unavailable        the license could not be read: no answer and nothing stored
	 * @param string|null              $edition            `lite`, `standard`, `pro`, ...
	 * @param string|null              $updatesUntil       the last day of updates, `Y-m-d` when it can be read
	 * @param bool                     $renewSoon          updates have ended, or end within 60 days
	 * @param bool                     $isTestingDomain    this domain is a testing domain of `mainDomain`
	 * @param list<string>             $testingDomains
	 * @param int|null                 $testingDomainLimit -1 is no limit
	 * @param string|null              $licenseKeyHint     the last characters of the license key, never the key
	 * @param int|null                 $trialDaysRemaining null when it is not a trial or the count is not known
	 * @param bool                     $registered         a contact is registered for this domain's trial
	 * @param list<LicensedProductRow> $products
	 * @param string|null              $marketplaceReason  why the rows have no buttons, once the store browser can give them some
	 * @param array<string,string>     $links              every store link, by button name
	 * @param list<string>             $buttons            the buttons to show, in BUTTONS order
	 *
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList") a view model: one field per fact on the screen
	 */
	public function __construct(
		public string $kind,
		public string $domain,
		public bool $valid = false,
		public bool $unavailable = false,
		public ?string $edition = null,
		public ?string $updatesUntil = null,
		public bool $updatesValid = false,
		public bool $renewSoon = false,
		public bool $dnsVerified = false,
		public bool $isTestingDomain = false,
		public ?string $mainDomain = null,
		public array $testingDomains = [],
		public ?int $testingDomainLimit = null,
		public ?string $licenseKeyHint = null,
		public ?int $trialDaysRemaining = null,
		public bool $registered = false,
		public array $products = [],
		public ?string $marketplaceReason = null,
		public array $links = [],
		public array $buttons = [],
	) {
	}

	public function hasButton(string $button): bool
	{
		return in_array($button, $this->buttons, true);
	}

	/** Whether the token said anything about domains: the block is shown only then. */
	public function hasDomains(): bool
	{
		return $this->mainDomain !== null;
	}

	/**
	 * Whether the registration form belongs on the screen: a trial nobody
	 * registered, or a domain known to have neither a license nor a trial.
	 * Not when the license could not be read: the domain may well have one.
	 */
	public function needsRegistration(): bool
	{
		return !$this->unavailable
			&& in_array($this->kind, ['trial', 'unlicensed'], true)
			&& !$this->registered;
	}
}
