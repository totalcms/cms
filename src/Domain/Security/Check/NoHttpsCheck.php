<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Security\Check;

use TotalCMS\Domain\Security\Data\SecurityContext;
use TotalCMS\Domain\Security\Data\SecurityFinding;
use TotalCMS\Domain\Security\Data\Severity;
use TotalCMS\Domain\Security\Service\SiteProbe;

class NoHttpsCheck implements SecurityCheck
{
	private const string ID    = 'no-https';
	private const string TITLE = 'The site is not served over HTTPS';
	private const string DOCS  = 'operations/security#no-https';

	#[\Override]
	public function makesRequests(): bool
	{
		return false;
	}

	#[\Override]
	public function id(): string
	{
		return self::ID;
	}

	#[\Override]
	public function title(): string
	{
		return self::TITLE;
	}

	#[\Override]
	public function run(SecurityContext $context): array
	{
		if ($context->baseUrl === '' || $context->hostUnknown()) {
			return [SecurityFinding::skipped(self::ID, self::TITLE, SiteProbe::NO_URL)];
		}

		if ($context->https) {
			return [SecurityFinding::ok(self::ID, 'The site is served over HTTPS')];
		}
		if ($context->isLocalHost()) {
			return [SecurityFinding::ok(self::ID, 'HTTPS is not needed for a local site')];
		}

		return [SecurityFinding::found(
			self::ID,
			Severity::Warning,
			self::TITLE,
			'Logins and form data travel unencrypted.',
			'Install a certificate (most hosts offer a free one) and redirect HTTP to HTTPS.',
			self::DOCS,
		)];
	}
}
