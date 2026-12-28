<?php

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Middleware\Security\OAuthBearerMiddleware;
use TotalCMS\Middleware\Security\OAuthRestScopeMiddleware;

return function (App $app): void {
	// Admin UI, auth, and setup (auth must load before admin catch-all)
	(require __DIR__ . '/routes/admin/auth.php')($app);
	(require __DIR__ . '/routes/admin/admin.php')($app);
	(require __DIR__ . '/routes/admin/setup.php')($app);

	// Public crawler-facing routes and public-asset endpoints — these return
	// non-JSON content (XML, binary file bytes, image bytes) and their URLs
	// get embedded in user-rendered HTML, so they live at stable, unprefixed
	// paths rather than under `/api/...` (which is reserved for JSON endpoints).
	(require __DIR__ . '/routes/public/sitemap.php')($app);
	(require __DIR__ . '/routes/public/favicon.php')($app);
	(require __DIR__ . '/routes/public/indexnow.php')($app);
	(require __DIR__ . '/routes/public/feed.php')($app);
	(require __DIR__ . '/routes/public/imageworks.php')($app);
	(require __DIR__ . '/routes/public/download.php')($app);
	(require __DIR__ . '/routes/public/stream.php')($app);
	(require __DIR__ . '/routes/public/livereload.php')($app);
	(require __DIR__ . '/routes/public/mcp.php')($app);
	(require __DIR__ . '/routes/public/xmlrpc.php')($app);
	(require __DIR__ . '/routes/public/oauth.php')($app);
	(require __DIR__ . '/routes/public/automations.php')($app);
	(require __DIR__ . '/routes/public/cron.php')($app);
	(require __DIR__ . '/routes/public/commerce.php')($app);

	// All API routes under /api prefix
	$app->group('/api', function (RouteCollectorProxy $api): void {
		(require __DIR__ . '/routes/api/access-groups.php')($api);
		(require __DIR__ . '/routes/api/apikey.php')($api);
		(require __DIR__ . '/routes/api/oauth-clients.php')($api);
		(require __DIR__ . '/routes/api/assets.php')($api);
		(require __DIR__ . '/routes/api/passkeys.php')($api);
		(require __DIR__ . '/routes/api/cache.php')($api);
		(require __DIR__ . '/routes/api/emergency.php')($api);
		(require __DIR__ . '/routes/api/engagement.php')($api);
		(require __DIR__ . '/routes/api/collections.php')($api);
		(require __DIR__ . '/routes/api/docs.php')($api);
		(require __DIR__ . '/routes/api/import.php')($api);
		(require __DIR__ . '/routes/api/sync.php')($api);
		(require __DIR__ . '/routes/api/export.php')($api);
		(require __DIR__ . '/routes/api/report.php')($api);
		(require __DIR__ . '/routes/api/jobqueue.php')($api);
		(require __DIR__ . '/routes/api/schemas.php')($api);
		(require __DIR__ . '/routes/api/templates.php')($api);
		(require __DIR__ . '/routes/api/designer.php')($api);
		(require __DIR__ . '/routes/api/upload.php')($api);
		(require __DIR__ . '/routes/api/playground.php')($api);
		(require __DIR__ . '/routes/api/dataviews.php')($api);
		(require __DIR__ . '/routes/api/orphan.php')($api);
		(require __DIR__ . '/routes/api/ext.php')($api);
		(require __DIR__ . '/routes/api/extensions.php')($api);
		(require __DIR__ . '/routes/api/license.php')($api);
		(require __DIR__ . '/routes/api/action.php')($api);
		(require __DIR__ . '/routes/api/webhooks.php')($api);
		// OAuthBearerMiddleware runs first (outermost): validates JWT + sets oauth_* request attributes.
		// OAuthRestScopeMiddleware runs second (inner): gates Bearer-authed requests by scope.
		// Requests without a Bearer header pass through both transparently so the
		// existing DualAuthMiddleware / AuthMiddleware / ApiKeyAuthMiddleware flows are unaffected.
	})->add(OAuthRestScopeMiddleware::class)->add(OAuthBearerMiddleware::class);
};
