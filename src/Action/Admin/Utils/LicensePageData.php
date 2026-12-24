<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\License\Data\LicenseScreen;
use TotalCMS\Domain\License\Service\LicenseScreenBuilder;
use TotalCMS\Domain\License\Service\LicenseScreenPreview;

/**
 * Utilities → License Manager: this domain's license, as the License screen
 * shows it. Building it asks the license server again, as the page always
 * has on every load, so a purchase made a moment ago on totalcms.co shows.
 *
 * On a development domain the page can also draw another license state
 * (`?preview=<state>`), to look at. The real license is still read first:
 * it is what decides whether previews are offered at all.
 */
final readonly class LicensePageData implements UtilsPageData
{
	public function __construct(
		private LicenseScreenBuilder $builder,
		private LicenseScreenPreview $preview,
	) {
	}

	#[\Override]
	public function build(ServerRequestInterface $request, string $page, string $action): array
	{
		$real = $this->builder->build();

		if (!$this->preview->allowedOn($real)) {
			return ['licenseScreen' => $real];
		}

		$asked = $request->getQueryParams()['preview'] ?? '';
		$state = is_string($asked) ? $asked : '';
		$shown = $this->preview->screen($state);

		if (!$shown instanceof LicenseScreen) {
			$state = '';
		}

		return [
			'licenseScreen'  => $shown ?? $real,
			'licensePreview' => [
				'states'    => LicenseScreenPreview::STATES,
				'state'     => $state,
				'trialStep' => $this->preview->trialStep($state),
				'offline'   => $this->preview->offlineDetails($state),
			],
		];
	}
}
