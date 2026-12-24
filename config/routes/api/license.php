<?php

declare(strict_types=1);

use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action\License\LicenseTrialRegisterAction;
use TotalCMS\Action\License\LicenseTrialVerifyAction;
use TotalCMS\Middleware\Access\AdminOnlyMiddleware;
use TotalCMS\Middleware\Auth\AuthMiddleware;
use TotalCMS\Middleware\Auth\SessionOnlyMiddleware;

return function (RouteCollectorProxyInterface $app): void {
	// The License screen's trial registration. Slim runs the last-added
	// middleware first: AuthMiddleware authenticates the session and
	// validates CSRF, SessionOnlyMiddleware rejects API-key and OAuth bearer
	// callers, AdminOnlyMiddleware lets only super admins through. A trial
	// ties this domain to a person's email address, so it is an operator's
	// act, as installing an extension is.
	//
	// LicenseValidationMiddleware lets both route names through when the
	// license is not valid: this is how a site without one gets one.
	$app->group('/license', function (RouteCollectorProxy $group): void {
		$group->post('/trial/register', LicenseTrialRegisterAction::class)->setName('api-license-trial-register');
		$group->post('/trial/verify', LicenseTrialVerifyAction::class)->setName('api-license-trial-verify');
	})->add(AdminOnlyMiddleware::class)->add(SessionOnlyMiddleware::class)->add(AuthMiddleware::class);
};
