<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Slim\App;
use TotalCMS\Domain\Auth\Access\Service\OperationDetector;

/**
 * Guardrail for the OperationDetector route map.
 *
 * Routes guarded by an operation-detecting access middleware (CollectionAccessMiddleware
 * and its siblings, via BaseAccessMiddleware) need their route name mapped to a CRUD
 * operation in OperationDetector. If a name is missing, BaseAccessMiddleware::process()
 * cannot resolve an operation and 403s any NON-super-admin user who has the right access
 * groups (super-admins bypass before the operation check, so it stays hidden in testing).
 * This is the bug class behind the nested card/deck upload 403.
 *
 * This boots the real app, enumerates every named route, and asserts each is EITHER mapped
 * in OperationDetector OR listed in EXEMPT below. EXEMPT = routes that do NOT pass through
 * an operation-detecting middleware (auth, oauth, public assets/feeds, downloads, streams,
 * setup wizard, cache, job queue, MCP, emergency, super-admin-only admin actions, and
 * DualAuth/edition-gated import/export/sync/mailer routes).
 *
 * When this fails for a NEW route: if it is behind CollectionAccessMiddleware /
 * SchemaAccessMiddleware / CollectionMetaAccessMiddleware / DataViewsAccessMiddleware /
 * MailerAccessMiddleware / PlaygroundAccessMiddleware / BuilderAccessMiddleware /
 * UtilsAccessMiddleware / DocsAccessMiddleware, map its name in OperationDetector;
 * otherwise add it to EXEMPT here.
 */
test('every named route is mapped in OperationDetector or explicitly exempt', function (): void {
	/** @var App<ContainerInterface> $app */
	$app = bootstrap();

	$routeNames = [];
	foreach ($app->getRouteCollector()->getRoutes() as $route) {
		$name = (string)$route->getName();
		if ($name !== '') {
			$routeNames[$name] = true;
		}
	}

	// Union of every *_ROUTES list OperationDetector knows about.
	$mapped = [];
	foreach ((new ReflectionClass(OperationDetector::class))->getConstants() as $constName => $values) {
		if (str_ends_with($constName, '_ROUTES') && is_array($values)) {
			$mapped = array_merge($mapped, $values);
		}
	}

	// Routes that legitimately do NOT need operation detection (no op-detecting middleware).
	$exempt = [
		'access-group-delete',
		'access-group-edit',
		'access-group-save',
		'action-send-email',
		'actpub-feed',
		'admin-404',
		'admin-automations',
		'admin-automations-enable',
		'admin-automations-post',
		'admin-automations-run',
		'admin-ext-route',
		'admin-extension-license-notice-dismiss',
		'admin-extension-review',
		'admin-extension-settings',
		'admin-extension-settings-save',
		'admin-extension-toggle',
		'admin-extensions',
		'admin-impersonate-start',
		'admin-impersonate-stop',
		'admin-index',
		// JumpStart import and export: super admins only (AdminOnlyMiddleware).
		'admin-jumpstart',
		'admin-jumpstart-download',
		'admin-jumpstart-export',
		'admin-jumpstart-objects',
		'admin-jumpstart-submit',
		// Package Installer: super admins only (AdminOnlyMiddleware).
		'admin-package-install',
		'admin-package-install-submit',
		// Overlay designer: the actions check read access to the previewed record (MediaToolAccess).
		'admin-overlay-preview',
		'admin-overlay-preview-options',
		'admin-profile',
		'admin-sync',
		'admin-update-apply',
		'admin-update-backup-delete',
		'admin-utils-access-groups',
		'admin-utils-api-keys',
		// Writes the site's .htaccess: super admins only (AdminOnlyMiddleware).
		'admin-utils-rewrite-rules-save',
		'admin-utils-webhooks',
		'all-collection-image-cache-delete',
		'api-docs',
		// Admin-only and session-only (AdminOnlyMiddleware + SessionOnlyMiddleware); no operation detection.
		'api-extension-install',
		'api-extension-remove',
		'api-license-trial-register',
		'api-license-trial-verify',
		'apikey-create',
		'apikey-delete',
		'apple-touch-icon', // /apple-touch-icon.png — a public asset like /favicon.ico
		'applenews-feed',
		'automation-webhook',
		'cache-delete',
		'cache-devmode-disable',
		'cache-devmode-enable',
		'cache-devmode-status',
		// The cancel link in the notice of an email change: its token is the authority.
		'cancel-email-change',
		'clear-queue',
		'clear-queue-collection',
		'clear-queue-failed',
		'collection-image-cache-delete',
		// The confirm link of an email change: its token is the authority.
		'confirm-email-change',
		// Cron endpoints authenticate with their own token, not access groups.
		'cron-automations',
		'cron-jobs',
		'denied',
		'designer-template-update',
		'download-file',
		'download-file-depot',
		'download-file-depot-password',
		'download-file-password',
		'download-upload',
		// A signed-in member cancels their own pending email change.
		'email-change-cancel',
		'emergency-cache-clear',
		'emergency-license-cache-clear',
		'export-jumpstart',
		'export-jumpstart-demo',
		'favicon', // /favicon.ico + /favicon.svg — a public asset like the sitemaps and feeds
		'indexnow-key', // /{key}.txt — the IndexNow verification file, a public asset like /favicon.ico; the action 404s unless it is the configured key
		'filelinks',
		'forgot-password',
		'gallery-image-fetch',
		'gallery-image-fetch-dynamic',
		'gallery-image-fetch-short',
		'image-fetch',
		'image-fetch-short',
		'imageworks',
		'import-alloy',
		'import-alloy-analyze',
		'import-jumpstart',
		'import-rss',
		'import-rss-analyze',
		'import-totalcms-one',
		'import-wordpress',
		'import-wordpress-analyze',
		'json-feed',
		'livereload-events',
		'login',
		'logout',
		'mcp',
		'mcp-discovery',
		'oauth-client-create',
		'oauth-client-delete',
		'oauth-client-prune',
		'oauth-grant-revoke',
		'oauth.approve',
		'oauth.authorize',
		'oauth.discovery',
		'oauth.discovery.path',
		'oauth.jwks',
		'oauth.protected-resource',
		'oauth.protected-resource.path',
		'oauth.register',
		'oauth.revoke',
		'oauth.token',
		'orphan-cleanup',
		'orphan-scan',
		'post-collection-image-cache-delete',
		'public-asset',
		'queue-jobs-html',
		'queue-stats',
		'queue-stats-collection',
		'queue-stats-collection-html',
		'queue-stats-html',
		'register',
		'resend-verification',
		'reset-password',
		'rss-feed',
		'setup-account',
		'setup-account-submit',
		'setup-complete',
		'setup-data-path',
		'setup-data-path-submit',
		'setup-environment',
		'setup-error-monitoring',
		'setup-error-monitoring-submit',
		'setup-license',
		'setup-license-submit',
		'setup-license-verify',
		'setup-server-config',
		'setup-welcome',
		'setup-welcome-submit',
		'sitemap-factory',
		'sitemap-index',
		'sitemap-index-xml',
		'sitemap-pages',
		'stream-file',
		'stream-file-depot',
		'stream-upload',
		'sync-export',
		'social-image-fetch', // Public share image; the keyed hash decides what is drawn
		'sync-import',
		'upload-delete',
		'upload-get',
		'upload-list',
		'upload-post',
		'upload-post-nested',
		'uploads-image-fetch',
		'verify-email',
		'unsubscribe', // Bulk Send link: the signed token is the authorization
		'unused-image-cache-delete', // In the /cache group, as the other image cache routes: CacheAccessMiddleware
		'watermark-cache-delete',
		// Event webhooks: DualAuth + AdminOnly, an API key scoped to /webhooks or a super admin.
		'webhook-list',
		'webhook-secret',
		'webhook-subscribe',
		'webhook-unsubscribe',
		// XML-RPC routes handle auth in the handler via XmlRpcAuth; no middleware-level authorization.
		'xmlrpc',
		'xmlrpc-collection',
		'xmlrpc-collection-discovery',
		'xmlrpc-discovery',
		// Storefront cart routes: public, behind the commerce gate, the CSRF
		// check and a per-address limit. No access group decides them.
		'commerce-cart',
		'commerce-cart-add',
		'commerce-cart-attributes',
		'commerce-cart-clear',
		'commerce-cart-discount',
		'commerce-cart-discount-remove',
		'commerce-cart-remove',
		'commerce-cart-update',
		// Checkout and the buyer's own order pages: the same gate and limits;
		// the order pages are opened by the order's signed link.
		'commerce-cancel',
		'commerce-checkout',
		'commerce-checkout-quote',
		'commerce-download',
		'commerce-subscription',
		'commerce-subscription-billing',
		'commerce-subscription-cancel',
		'commerce-order-status',
		'commerce-pay',
		'commerce-return',
		// The link in a guest buyer's new account email: its signed token is the authorization.
		'commerce-account',
		// A payment provider's webhook: opened by its signature, not by a login.
		'commerce-webhook',
		// Ratings and reviews: a signed-in member's own review. ReviewGate asks
		// the access groups for `create` on the reviews collection itself.
		'rating-delete',
		'rating-mine',
		'rating-save',
		// Comments: posted by anyone where the comments field allows it;
		// changed and removed only by their signed-in author. CommentGate
		// asks the access groups for `create` where signing in is required.
		'comment-create',
		'comment-delete',
		'comment-update',
		// The approved reviews and comments of a published object: public.
		'comment-list',
		'rating-list',
	];

	$unaccounted = array_values(array_diff(array_keys($routeNames), $mapped, $exempt));

	expect($unaccounted)->toBe([], 'Route(s) neither mapped in OperationDetector nor exempt: '
		. implode(', ', $unaccounted)
		. '. If a route is guarded by an operation-detecting access middleware, map its name in '
		. 'OperationDetector; otherwise add it to EXEMPT in this test.');
});
