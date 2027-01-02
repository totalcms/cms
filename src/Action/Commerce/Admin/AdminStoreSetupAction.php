<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Commerce\Payment\Service\TaxSetupChecker;
use TotalCMS\Domain\Commerce\Store\Service\StoreSetup;
use TotalCMS\Renderer\TwigRenderer;

/**
 * The Store Setup card of Settings → Commerce, for HTMX. A GET says where
 * the store stands; a POST installs what is missing first, as
 * `tcms commerce:install` does, and says what it did.
 *
 * Whether the site may have a store is {@see StoreSetup}'s to decide.
 */
final readonly class AdminStoreSetupAction
{
	public function __construct(
		private StoreSetup $store,
		private TaxSetupChecker $tax,
		private TwigRenderer $twigRenderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$report = $request->getMethod() === 'POST' ? $this->store->install() : null;

		return $this->twigRenderer->template($response, 'admin/commerce/partials/store-setup.twig', [
			'store'    => $this->store->status(),
			'report'   => $report,
			'taxCheck' => $this->tax->available(),
		]);
	}
}
