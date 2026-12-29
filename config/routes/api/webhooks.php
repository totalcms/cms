<?php

declare(strict_types=1);

use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action\Webhook\WebhookListAction;
use TotalCMS\Action\Webhook\WebhookSecretAction;
use TotalCMS\Action\Webhook\WebhookSubscribeAction;
use TotalCMS\Action\Webhook\WebhookUnsubscribeAction;
use TotalCMS\Middleware\Access\AdminOnlyMiddleware;
use TotalCMS\Middleware\Auth\DualAuthMiddleware;
use TotalCMS\Middleware\Auth\SessionOnlyMiddleware;
use TotalCMS\Middleware\License\ApiKeysEditionMiddleware;

return function (RouteCollectorProxyInterface $app): void {
	// Webhooks: a URL that is sent object events as they happen. For an API
	// key scoped to /webhooks, or a super admin; Pro edition.
	$app->group('/webhooks', function (RouteCollectorProxy $group): void {
		$group->post('', WebhookSubscribeAction::class)->setName('webhook-subscribe');
		$group->get('', WebhookListAction::class)->setName('webhook-list');
		$group->delete('/{id}', WebhookUnsubscribeAction::class)->setName('webhook-unsubscribe');
		// A signed-in site owner only: an API key or an agent's token that leaks
		// must not be a way to read signing secrets back.
		$group->get('/{id}/secret', WebhookSecretAction::class)->setName('webhook-secret')->add(SessionOnlyMiddleware::class);
	})->add(ApiKeysEditionMiddleware::class)
		->add(AdminOnlyMiddleware::class)
		->add(DualAuthMiddleware::class);
};
