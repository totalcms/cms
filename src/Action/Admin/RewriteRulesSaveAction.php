<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\RewriteRules\Service\RewriteRulesForm;

/**
 * POST /admin/utils/rewrite-rules/save.
 *
 * Installs, updates or removes Total CMS's block in the .htaccess of the
 * site's document root, then goes back to the page, which says what happened.
 *
 * For super admins only, behind the admin's CSRF check: the file decides what
 * every URL of the site answers with, and the page's own grant only lets a
 * user read the rules.
 */
final readonly class RewriteRulesSaveAction
{
	public function __construct(
		private RewriteRulesForm $form,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$this->form->submit((array)$request->getParsedBody(), $request->getUri());

		$back = RouteContext::fromRequest($request)->getRouteParser()->urlFor('admin-utils', ['page' => 'rewrite-rules']);

		return $response->withStatus(302)->withHeader('Location', $back);
	}
}
