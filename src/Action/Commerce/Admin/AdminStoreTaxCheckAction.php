<?php

declare(strict_types=1);

namespace TotalCMS\Action\Commerce\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Commerce\Payment\Service\TaxSetupChecker;
use TotalCMS\Renderer\TwigRenderer;

/**
 * HTMX target for Check Tax Setup in Settings → Commerce: asks each payment
 * provider that works out tax itself whether its account is ready to, as
 * `tcms stripe:tax` does for Stripe. It calls the provider (seconds, not
 * ms), so it runs on the button and never on page load. It changes nothing.
 */
final readonly class AdminStoreTaxCheckAction
{
	public function __construct(
		private TaxSetupChecker $checker,
		private TwigRenderer $twigRenderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		return $this->twigRenderer->template($response, 'admin/commerce/partials/tax-check.twig', [
			'reports' => $this->checker->run(),
		]);
	}
}
