<?php

declare(strict_types=1);

use Middlewares\TrailingSlash;
use Selective\Validation\Middleware\ValidationExceptionMiddleware;
use Slim\App;
use Slim\Middleware\ErrorMiddleware;
use Slim\Middleware\MethodOverrideMiddleware;
use TotalCMS\Middleware\BasePathMiddleware;
use TotalCMS\Middleware\CacheInvalidationMiddleware;
use TotalCMS\Middleware\DemoModeMiddleware;
use TotalCMS\Middleware\Development\DevModeMiddleware;
use TotalCMS\Middleware\Development\ExtensionProfileFlushMiddleware;
use TotalCMS\Middleware\Development\SentryMiddleware;
use TotalCMS\Middleware\ImpersonationBannerMiddleware;
use TotalCMS\Middleware\LazySessionStartMiddleware;
use TotalCMS\Middleware\License\BundleMiddleware;
use TotalCMS\Middleware\License\LicenseValidationMiddleware;
use TotalCMS\Middleware\MaintenanceModeMiddleware;
use TotalCMS\Middleware\MigrationMiddleware;
use TotalCMS\Middleware\PageRouterMiddleware;
use TotalCMS\Middleware\PostMaxSizeMiddleware;
use TotalCMS\Middleware\RequestLocaleMiddleware;
use TotalCMS\Middleware\RequestScopeResetMiddleware;
use TotalCMS\Middleware\Response\NoCacheErrorMiddleware;
use TotalCMS\Middleware\Response\PreviewRouteMiddleware;
use TotalCMS\Middleware\Response\RobotsTagMiddleware;
use TotalCMS\Middleware\Security\AuthorizationHeaderMiddleware;
use TotalCMS\Middleware\Security\SlashedDeleteMiddleware;
use TotalCMS\Middleware\SetupCheckMiddleware;
use TotalCMS\TotalCMS;

return function (App $app): void {
	$app->addBodyParsingMiddleware();
	$app->add(AuthorizationHeaderMiddleware::class);
	$app->add(DevModeMiddleware::class);
	$app->add(BundleMiddleware::class);
	$app->add(MaintenanceModeMiddleware::class);
	$app->add(RobotsTagMiddleware::class);
	$app->add(LicenseValidationMiddleware::class);
	$app->add(ValidationExceptionMiddleware::class);
	$app->add(NoCacheErrorMiddleware::class);
	// Demo mode's read-only rule. Inside the routing layer, so it judges the
	// method MethodOverrideMiddleware (outside) has already settled on, and it
	// runs before any route's own middleware or action can write anything.
	$app->add(DemoModeMiddleware::class);
	// Added after DemoModeMiddleware, so it runs first: the page's language
	// (X-Locale) is set before demo mode builds its refusal message.
	// UserLocaleMiddleware still runs later on admin routes, so a signed-in
	// user's own locale wins.
	$app->add(RequestLocaleMiddleware::class);
	$app->addRoutingMiddleware();
	// SetupCheckMiddleware sits OUTSIDE RoutingMiddleware so it can intercept
	// requests for unrouted paths (e.g. `/`) — otherwise Slim would throw a
	// 404 before this middleware ever ran, and a fresh install would never
	// see the setup wizard. The middleware uses URL-prefix checks because
	// the route context isn't populated at this point in the chain.
	$app->add(SetupCheckMiddleware::class);
	$app->add(BasePathMiddleware::class);
	$app->add(SentryMiddleware::class);
	$app->add(ErrorMiddleware::class);
	$app->add(TrailingSlash::class);
	// Between the two: it needs the overridden method and the slash.
	$app->add(SlashedDeleteMiddleware::class);
	$app->add(MethodOverrideMiddleware::class);

	if (TotalCMS::isPreview()) {
		$app->add(PreviewRouteMiddleware::class);
	}

	// Page router wraps everything — catches 404s from Slim and tries builder pages.
	$app->add(PageRouterMiddleware::class);

	// Replays cache-invalidation signals left by CLI runs (`tcms cache:clear`,
	// job processing) that cannot reach the web process's APCu.
	//
	// This MUST wrap PageRouterMiddleware. It used to sit inside the routing
	// layer, which meant it only ever ran for requests Slim could route — admin
	// and API. A Site Builder page has no Slim route, so RoutingMiddleware threw
	// a 404 that unwound outward before this middleware was reached, and
	// PageRouter then rendered the page from the stale cache it was supposed to
	// have dropped. The signal file survived, so `tcms cache:clear` appeared to
	// do nothing on the front end until someone happened to load /admin.
	$app->add(CacheInvalidationMiddleware::class);

	// One-shot data/layout migrations (e.g. legacy `tcms-data/templates/` →
	// `tcms-data/builder/` for pre-3.5 upgrades, builder-page SEO fields for
	// pre-3.6 ones). Runs once per process via a static flag; the ledger
	// ensures each migration applies at most once per install.
	//
	// Like CacheInvalidationMiddleware above, this MUST wrap
	// PageRouterMiddleware. Registered inside the routing layer it only ran for
	// requests Slim could route — admin and API. A Site Builder page has no Slim
	// route, so RoutingMiddleware threw a 404 that unwound outward before this
	// middleware was reached: a site whose visitors only ever hit builder pages
	// never migrated until an operator happened to load /admin.
	$app->add(MigrationMiddleware::class);

	// Impersonation banner: inject a "Return to your account" bar into HTML
	// responses while a super-admin is impersonating another user. Placed
	// inside the session layer (added before LazySessionStartMiddleware in the
	// file) so the session is guaranteed open when it reads AUTH_USER.
	$app->add(ImpersonationBannerMiddleware::class);

	// Session must wrap PageRouter so the session is still open when
	// PageRouter does its post-Slim work (matching builder pages, running
	// per-page middleware like `auth`, rendering templates that read session
	// state). If the session middleware were registered earlier, save() would
	// close the session before PageRouter got control back, and auth checks
	// would see an empty session — which is what caused the /admin → builder
	// page redirect loop.
	//
	// LazySessionStartMiddleware starts and saves the session around the request, but
	// skips starting the session on the `/imageworks/*` image hot path, where
	// the per-request session file lock would otherwise serialize the parallel
	// image requests on an image-heavy page.
	$app->add(LazySessionStartMiddleware::class);

	// Reject oversized uploads (body > post_max_size) up front with a clear 413,
	// before session/routing — otherwise PHP has already discarded the body and
	// upload handlers 404 with a misleading "no file in request". Added late so
	// it runs early (near-outermost), doing minimal work before short-circuiting.
	$app->add(PostMaxSizeMiddleware::class);

	// The last middleware with after-handle() work. In Slim the middleware added
	// LAST wraps everything else, so its after-handle() code runs LAST — after
	// route rendering AND after PageRouter's post-Slim builder work (Twig
	// functions, listeners). That makes this the right place to flush accumulated
	// extension timing for the request. The reset middleware added after it does
	// nothing once the handler returns.
	$app->add(ExtensionProfileFlushMiddleware::class);

	// Added last, so it runs first on every request (before PageRouter too):
	// clears per-request forced values and memoised field-policy rules a
	// long-lived worker would otherwise carry over.
	$app->add(RequestScopeResetMiddleware::class);
};
