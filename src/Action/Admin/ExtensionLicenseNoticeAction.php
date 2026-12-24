<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Domain\Extension\Service\UnlicensedExtensions;

/**
 * POST /admin/extensions/{vendor}/{name}/dismiss-license-notice: put the "not
 * licensed" notice for one extension away for 30 days, then go back to the
 * page the button was on. For the whole site, not only the admin who pressed
 * it. Nothing about the extension changes.
 */
readonly class ExtensionLicenseNoticeAction
{
	public function __construct(
		private UnlicensedExtensions $unlicensed,
		private RouteParserInterface $routeParser,
	) {
	}

	/**
	 * @param array<string,string> $args
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$extensionId = $args['extension'] ?? '';
		$this->unlicensed->dismiss($extensionId);

		$body = $request->getParsedBody();
		$back = is_array($body) && ($body['return'] ?? '') === 'settings'
			? $this->routeParser->urlFor('admin-extension-settings', ['extension' => $extensionId])
			: $this->routeParser->urlFor('admin-extensions');

		return $response->withHeader('Location', $back)->withStatus(302);
	}
}
