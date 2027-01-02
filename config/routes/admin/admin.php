<?php

declare(strict_types=1);

use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action\Admin\ActivityExportAction;
use TotalCMS\Action\Admin\Admin404Action;
use TotalCMS\Action\Admin\AdminAutomationsAction;
use TotalCMS\Action\Admin\AdminBuilderAction;
use TotalCMS\Action\Admin\AdminCellAction;
use TotalCMS\Action\Admin\AdminCollectionAction;
use TotalCMS\Action\Admin\AdminDataViewsAction;
use TotalCMS\Action\Admin\AdminDocsAction;
use TotalCMS\Action\Admin\AdminEditProfileAction;
use TotalCMS\Action\Admin\AdminExtensionReviewAction;
use TotalCMS\Action\Admin\AdminExtensionsAction;
use TotalCMS\Action\Admin\AdminFileLinksAction;
use TotalCMS\Action\Admin\AdminImageworksAction;
use TotalCMS\Action\Admin\AdminIndexAction;
use TotalCMS\Action\Admin\AdminJumpStartAction;
use TotalCMS\Action\Admin\AdminJumpStartExportAction;
use TotalCMS\Action\Admin\AdminMailerAction;
use TotalCMS\Action\Admin\AdminMcpConnectionTestAction;
use TotalCMS\Action\Admin\AdminPackageInstallAction;
use TotalCMS\Action\Admin\AdminPlaygroundAction;
use TotalCMS\Action\Admin\AdminSchemaAction;
use TotalCMS\Action\Admin\AdminSettingsAction;
use TotalCMS\Action\Admin\AdminSettingsSaveSectionAction;
use TotalCMS\Action\Admin\AdminUtilsAction;
use TotalCMS\Action\Admin\BackupPictureAction;
use TotalCMS\Action\Admin\BackupRestoreAction;
use TotalCMS\Action\Admin\Builder\BuilderPreviewAction;
use TotalCMS\Action\Admin\Builder\BuilderReorderAction;
use TotalCMS\Action\Admin\ExtensionLicenseNoticeAction;
use TotalCMS\Action\Admin\ExtensionSettingsAction;
use TotalCMS\Action\Admin\ExtensionSettingsSaveAction;
use TotalCMS\Action\Admin\ExtensionToggleAction;
use TotalCMS\Action\Admin\Impersonate\ImpersonateStartAction;
use TotalCMS\Action\Admin\Impersonate\ImpersonateStopAction;
use TotalCMS\Action\Admin\LogDownloadAction;
use TotalCMS\Action\Admin\RewriteRulesSaveAction;
use TotalCMS\Action\Admin\Seo\OverlayPreviewAction;
use TotalCMS\Action\Admin\Seo\OverlayPreviewOptionsAction;
use TotalCMS\Action\Admin\ShareCardsChunkAction;
use TotalCMS\Action\Admin\SyncAction;
use TotalCMS\Action\Admin\UpdateAction;
use TotalCMS\Action\Admin\UpdateBackupDeleteAction;
use TotalCMS\Action\Automation\AutomationReenableAction;
use TotalCMS\Action\Automation\AutomationRunNowAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderAcceptAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderCancelAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderDismissAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderFulfillAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderNoteAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderReceiptAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderRefulfillAction;
use TotalCMS\Action\Commerce\Admin\AdminOrderRefundAction;
use TotalCMS\Action\Commerce\Admin\AdminOrdersAction;
use TotalCMS\Action\Commerce\Admin\AdminStoreSetupAction;
use TotalCMS\Action\Commerce\Admin\AdminStoreTaxCheckAction;
use TotalCMS\Action\Commerce\Admin\AdminSubscriptionAction;
use TotalCMS\Action\Commerce\Admin\AdminSubscriptionCancelAction;
use TotalCMS\Action\Commerce\Admin\AdminSubscriptionDismissAction;
use TotalCMS\Action\Commerce\Admin\AdminSubscriptionsAction;
use TotalCMS\Action\Commerce\Admin\AdminSubscriptionSyncAction;
use TotalCMS\Action\Extension\ExtensionAdminRouteAction;
use TotalCMS\Middleware\Access\AdminOnlyMiddleware;
use TotalCMS\Middleware\Access\BuilderAccessMiddleware;
use TotalCMS\Middleware\Access\CollectionAccessMiddleware;
use TotalCMS\Middleware\Access\CollectionMetaAccessMiddleware;
use TotalCMS\Middleware\Access\CommerceAccessMiddleware;
use TotalCMS\Middleware\Access\DataViewsAccessMiddleware;
use TotalCMS\Middleware\Access\DocsAccessMiddleware;
use TotalCMS\Middleware\Access\ExtensionAdminAccessMiddleware;
use TotalCMS\Middleware\Access\MailerAccessMiddleware;
use TotalCMS\Middleware\Access\PlaygroundAccessMiddleware;
use TotalCMS\Middleware\Access\SchemaAccessMiddleware;
use TotalCMS\Middleware\Access\UtilsAccessMiddleware;
use TotalCMS\Middleware\Auth\AuthMiddleware;
use TotalCMS\Middleware\Auth\DualAuthMiddleware;
use TotalCMS\Middleware\Cache\VersionCheckMiddleware;
use TotalCMS\Middleware\Commerce\CommerceEditionMiddleware;
use TotalCMS\Middleware\License\AccessGroupsEditionMiddleware;
use TotalCMS\Middleware\License\ApiKeysEditionMiddleware;
use TotalCMS\Middleware\License\AutomationsEditionMiddleware;
use TotalCMS\Middleware\License\CollectionEditionMiddleware;
use TotalCMS\Middleware\License\DataViewsEditionMiddleware;
use TotalCMS\Middleware\License\ImageLayersEditionMiddleware;
use TotalCMS\Middleware\License\MailerEditionMiddleware;
use TotalCMS\Middleware\License\SchemaEditionMiddleware;
use TotalCMS\Middleware\Response\NoCacheMiddleware;
use TotalCMS\Middleware\Security\CSRFProtectionMiddleware;
use TotalCMS\Middleware\Security\SecurityHeadersMiddleware;
use TotalCMS\Middleware\UserLocaleMiddleware;

return function (App $app): void {
	// Stop impersonation — registered BEFORE the /admin group on purpose. FastRoute throws
	// if a static route is shadowed by a *previously* defined variable route, and the group
	// ends in a catch-all (`/admin/{path:...}`). Registering this static route first avoids
	// that shadow error and still wins at dispatch (static beats variable). It lives OUTSIDE
	// the group so it skips AuthMiddleware's operator-collection gate — an impersonated member
	// session (and the front-end banner) must always be able to return.
	//
	// No CSRF middleware here on purpose: stop() is a no-op unless the caller's OWN session
	// holds the IMPERSONATOR key, and a forged stop only returns that user to their real
	// account — it exposes nothing and acts as no one, so CSRF adds no meaningful protection.
	// It is also the reliable choice: the return control is injected by middleware in the
	// response phase, where a session-bound CSRF token is not dependably available.
	$app->post('/admin/impersonate/stop', ImpersonateStopAction::class)
		->setName('admin-impersonate-stop');

	// The ImageWorks and file-links tools open in a dialog from an image or
	// file field, which can sit on a front-end form edited by a member of any
	// auth collection. They live OUTSIDE the group (registered first for the
	// same shadow reason as above) so they skip AuthMiddleware's
	// operator-collection gate: DualAuthMiddleware accepts a session from any
	// auth collection, and the actions check that the user may read the
	// object named in the query (MediaToolAccess). The rest matches the group.
	$app->group('/admin', function (RouteCollectorProxy $group): void {
		$group->get('/imageworks', AdminImageworksAction::class)->setName('imageworks');
		$group->any('/filelinks', AdminFileLinksAction::class)->setName('filelinks');
	})
		->add(UserLocaleMiddleware::class)
		->add(VersionCheckMiddleware::class)
		->add(CSRFProtectionMiddleware::class)
		->add(DualAuthMiddleware::class)
		->add(NoCacheMiddleware::class)
		->add(SecurityHeadersMiddleware::class);

	$app->group('/admin', function (RouteCollectorProxy $group): void {
		// Display Admin Interface
		$group->get('', AdminIndexAction::class)->setName('admin-index');

		$group->get('/schemas[/{schema}[/{id}]]', AdminSchemaAction::class)->setName('admin-schema')->add(SchemaEditionMiddleware::class)->add(SchemaAccessMiddleware::class);
		$group->post('/schemas/new', AdminSchemaAction::class)->setName('admin-schema-duplicate')->add(SchemaEditionMiddleware::class)->add(SchemaAccessMiddleware::class);

		// Builder (replaces Templates) — available to all editions
		$group->post('/builder/preview', BuilderPreviewAction::class)->setName('admin-builder-preview')->add(BuilderAccessMiddleware::class);
		$group->post('/builder/reorder', BuilderReorderAction::class)->setName('admin-builder-reorder')->add(BuilderAccessMiddleware::class);
		$group->get('/builder[/{section}[/{path:.*}]]', AdminBuilderAction::class)->setName('admin-builder')->add(BuilderAccessMiddleware::class);

		$group->get('/collections/new', AdminCollectionAction::class)->setName('admin-collection-new')->add(CollectionMetaAccessMiddleware::class);
		$group->get('/collections/{collection}/edit', AdminCollectionAction::class)->setName('admin-collection-edit')->add(CollectionEditionMiddleware::class)->add(CollectionMetaAccessMiddleware::class);

		$group->get('/collections[/{collection}[/{id}]]', AdminCollectionAction::class)->setName('admin-collection')->add(CollectionEditionMiddleware::class)->add(CollectionAccessMiddleware::class);
		$group->post('/collections/{collection}/{id}', AdminCollectionAction::class)->setName('admin-collection-post')->add(CollectionEditionMiddleware::class)->add(CollectionAccessMiddleware::class);

		// Inline edit: one cell of the collection table as a fragment — display,
		// edit form, and save-then-display. Same access rules as the object page.
		$group->get('/collections/{collection}/{id}/cell/{property}', AdminCellAction::class)->setName('admin-collection-cell')->add(CollectionEditionMiddleware::class)->add(CollectionAccessMiddleware::class);
		$group->get('/collections/{collection}/{id}/cell/{property}/edit', AdminCellAction::class)->setName('admin-collection-cell-edit')->add(CollectionEditionMiddleware::class)->add(CollectionAccessMiddleware::class);
		$group->patch('/collections/{collection}/{id}/cell/{property}', AdminCellAction::class)->setName('admin-collection-cell-patch')->add(CollectionEditionMiddleware::class)->add(CollectionAccessMiddleware::class);

		$group->get('/docs[/{page:.*}]', AdminDocsAction::class)->setName('admin-docs')->add(DocsAccessMiddleware::class);

		$group->get('/profile', AdminEditProfileAction::class)->setName('admin-profile');

		$group->get('/utils/access-groups[/{action}]', AdminUtilsAction::class)->setName('admin-utils-access-groups')->add(AccessGroupsEditionMiddleware::class)->add(AdminOnlyMiddleware::class);
		$group->get('/utils/api-keys[/{action}]', AdminUtilsAction::class)->setName('admin-utils-api-keys')->add(ApiKeysEditionMiddleware::class)->add(AdminOnlyMiddleware::class);
		$group->get('/utils/webhooks[/{action}]', AdminUtilsAction::class)->setName('admin-utils-webhooks')->add(ApiKeysEditionMiddleware::class)->add(AdminOnlyMiddleware::class);

		// `{page:…}` so UtilsAccessMiddleware checks that page's own grant,
		// not just access to some utility.
		$group->get('/utils/{page:activity}/export', ActivityExportAction::class)->setName('admin-utils-activity-export')->add(UtilsAccessMiddleware::class);
		$group->get('/utils/{page:logs}/download', LogDownloadAction::class)->setName('admin-utils-logs-download')->add(UtilsAccessMiddleware::class);
		// The share-image overlay designer (a dialog on the Social Image Overlay
		// fields): previews a draft on a record the user may read. No edition
		// gate: below Pro the preview answers with the plain image and says why.
		$group->post('/seo/overlay-preview', OverlayPreviewAction::class)->setName('admin-overlay-preview');
		$group->get('/seo/overlay-preview/options', OverlayPreviewOptionsAction::class)->setName('admin-overlay-preview-options');

		$group->get('/utils/{page:share-cards}/cards', ShareCardsChunkAction::class)->setName('admin-utils-share-cards-cards')->add(UtilsAccessMiddleware::class)->add(ImageLayersEditionMiddleware::class);

		$group->post('/utils/update/apply', UpdateAction::class)->setName('admin-update-apply')->add(AdminOnlyMiddleware::class);
		$group->post('/utils/update/backup/delete', UpdateBackupDeleteAction::class)->setName('admin-update-backup-delete')->add(AdminOnlyMiddleware::class);

		// Utilities → Backups: restore an object from a snapshot. A plain form POST, answered with a redirect.
		$group->post('/utils/{page:backups}/restore', BackupRestoreAction::class)->setName('admin-utils-backups-restore')->add(UtilsAccessMiddleware::class);
		// A picture a snapshot names, for the comparison: the one in the field or a kept copy.
		$group->get('/utils/{page:backups}/picture', BackupPictureAction::class)->setName('admin-utils-backups-picture')->add(UtilsAccessMiddleware::class);

		// Writes the site's .htaccess: super admins only, whoever has the page's grant.
		$group->post('/utils/{page:rewrite-rules}/save', RewriteRulesSaveAction::class)->setName('admin-utils-rewrite-rules-save')->add(AdminOnlyMiddleware::class);

		// JumpStart: a site's own export and import. An import is reviewed
		// before it is applied, and can replace schemas and create users.
		// Super admins only: pinned ahead of the catch-all below, with
		// AdminOnlyMiddleware, so a group granted utility pages never
		// reaches it.
		$group->get('/utils/jumpstart', AdminJumpStartAction::class)->setName('admin-jumpstart')->add(AdminOnlyMiddleware::class);
		$group->post('/utils/jumpstart', AdminJumpStartAction::class)->setName('admin-jumpstart-submit')->add(AdminOnlyMiddleware::class);
		$group->post('/utils/jumpstart/export', AdminJumpStartExportAction::class)->setName('admin-jumpstart-export')->add(AdminOnlyMiddleware::class);
		$group->get('/utils/jumpstart/export/{token}', AdminJumpStartExportAction::class)->setName('admin-jumpstart-download')->add(AdminOnlyMiddleware::class);
		$group->get('/utils/jumpstart/objects/{collection}', AdminJumpStartExportAction::class)->setName('admin-jumpstart-objects')->add(AdminOnlyMiddleware::class);

		// Package Installer: a theme, a JumpStart or an extension somebody
		// else made, from a file or a store link. Reviewed before it is
		// installed, and it only adds. Super admins only, as above.
		$group->get('/utils/package-install', AdminPackageInstallAction::class)->setName('admin-package-install')->add(AdminOnlyMiddleware::class);
		$group->post('/utils/package-install', AdminPackageInstallAction::class)->setName('admin-package-install-submit')->add(AdminOnlyMiddleware::class);

		$group->get('/utils[/{page}[/{action}]]', AdminUtilsAction::class)->setName('admin-utils')->add(UtilsAccessMiddleware::class);
		$group->post('/utils[/{page}[/{action}]]', AdminUtilsAction::class)->setName('admin-utils-post')->add(UtilsAccessMiddleware::class);

		$group->post('/sync/{action}', SyncAction::class)->setName('admin-sync')->add(AdminOnlyMiddleware::class);

		$group->get('/dataviews[/{id}]', AdminDataViewsAction::class)->setName('admin-dataviews')->add(DataViewsEditionMiddleware::class)->add(DataViewsAccessMiddleware::class);

		// The store. Two locks, and both must open: the site has Commerce, and
		// the user's access group grants it (orders hold buyers' details).
		$group->group('/commerce', function (RouteCollectorProxy $commerce): void {
			$commerce->get('[/orders]', AdminOrdersAction::class)->setName('admin-commerce');
			$commerce->get('/orders/{id}', AdminOrderAction::class)->setName('admin-commerce-order');
			$commerce->post('/orders/{id}/fulfill', AdminOrderFulfillAction::class)->setName('admin-commerce-order-fulfill');
			$commerce->post('/orders/{id}/note', AdminOrderNoteAction::class)->setName('admin-commerce-order-note');
			$commerce->post('/orders/{id}/receipt', AdminOrderReceiptAction::class)->setName('admin-commerce-order-receipt');
			$commerce->post('/orders/{id}/dismiss', AdminOrderDismissAction::class)->setName('admin-commerce-order-dismiss');
			// What undoes or repeats a sale is for a super admin.
			$commerce->post('/orders/{id}/refund', AdminOrderRefundAction::class)->setName('admin-commerce-order-refund')->add(AdminOnlyMiddleware::class);
			$commerce->post('/orders/{id}/cancel', AdminOrderCancelAction::class)->setName('admin-commerce-order-cancel')->add(AdminOnlyMiddleware::class);
			$commerce->post('/orders/{id}/accept', AdminOrderAcceptAction::class)->setName('admin-commerce-order-accept')->add(AdminOnlyMiddleware::class);
			$commerce->post('/orders/{id}/refulfill', AdminOrderRefulfillAction::class)->setName('admin-commerce-order-refulfill')->add(AdminOnlyMiddleware::class);

			$commerce->get('/subscriptions', AdminSubscriptionsAction::class)->setName('admin-commerce-subscriptions');
			$commerce->get('/subscriptions/{id}', AdminSubscriptionAction::class)->setName('admin-commerce-subscription');
			$commerce->post('/subscriptions/{id}/dismiss', AdminSubscriptionDismissAction::class)->setName('admin-commerce-subscription-dismiss');
			// Ending one, or taking the provider's word for where it stands, is for a super admin.
			$commerce->post('/subscriptions/{id}/cancel', AdminSubscriptionCancelAction::class)->setName('admin-commerce-subscription-cancel')->add(AdminOnlyMiddleware::class);
			$commerce->post('/subscriptions/{id}/sync', AdminSubscriptionSyncAction::class)->setName('admin-commerce-subscription-sync')->add(AdminOnlyMiddleware::class);
		})->add(CommerceEditionMiddleware::class)->add(CommerceAccessMiddleware::class);

		$group->get('/playground[/{id}]', AdminPlaygroundAction::class)->setName('admin-playground')->add(PlaygroundAccessMiddleware::class);
		$group->post('/playground[/{id}]', AdminPlaygroundAction::class)->setName('admin-playground-post')->add(PlaygroundAccessMiddleware::class);

		$group->get('/mailer[/{id}]', AdminMailerAction::class)->setName('admin-mail')->add(MailerEditionMiddleware::class)->add(MailerAccessMiddleware::class);
		$group->post('/mailer[/{id}]', AdminMailerAction::class)->setName('admin-mail-post')->add(MailerEditionMiddleware::class)->add(MailerAccessMiddleware::class);

		$group->get('/automations[/{id}]', AdminAutomationsAction::class)->setName('admin-automations')->add(AutomationsEditionMiddleware::class)->add(AdminOnlyMiddleware::class);
		$group->post('/automations[/{id}]', AdminAutomationsAction::class)->setName('admin-automations-post')->add(AutomationsEditionMiddleware::class)->add(AdminOnlyMiddleware::class);
		// `{id:.+}` rather than `{id}`: extension automation ids are
		// `{vendor}/{name}:{automation}`, and the default placeholder stops at a
		// slash, so run and re-enable were unreachable for every extension
		// automation — including re-enabling one the failure guard had disabled.
		$group->post('/automations/{id:.+}/run', AutomationRunNowAction::class)->setName('admin-automations-run')->add(AutomationsEditionMiddleware::class)->add(AdminOnlyMiddleware::class);
		$group->post('/automations/{id:.+}/enable', AutomationReenableAction::class)->setName('admin-automations-enable')->add(AutomationsEditionMiddleware::class)->add(AdminOnlyMiddleware::class);

		$group->get('/settings[/{section}]', AdminSettingsAction::class)->setName('admin-settings')->add(AdminOnlyMiddleware::class);
		// Registered ABOVE the /settings/{section} route below: Slim matches
		// static segments in registration order, so this static path must be
		// registered first or it would be swallowed by the {section} placeholder.
		$group->post('/settings/mcp/connection-test', AdminMcpConnectionTestAction::class)->setName('admin-settings-mcp-test')->add(AdminOnlyMiddleware::class);
		// The Store Setup card of Settings → Commerce. Each asks the Commerce
		// gate itself: the page is there to switch Commerce on, so its routes
		// cannot sit behind the store's own middleware.
		$group->get('/settings/commerce/store', AdminStoreSetupAction::class)->setName('admin-settings-store')->add(AdminOnlyMiddleware::class);
		$group->post('/settings/commerce/store', AdminStoreSetupAction::class)->setName('admin-settings-store-install')->add(AdminOnlyMiddleware::class);
		$group->post('/settings/commerce/tax-check', AdminStoreTaxCheckAction::class)->setName('admin-settings-store-tax-check')->add(AdminOnlyMiddleware::class);
		$group->post('/settings/{section}', AdminSettingsSaveSectionAction::class)->setName('admin-settings-save-section')->add(AdminOnlyMiddleware::class);

		// Extension management
		$group->get('/extensions', AdminExtensionsAction::class)->setName('admin-extensions')->add(AdminOnlyMiddleware::class);
		$group->post('/extensions/{extension:.+}/{action:enable|disable}', ExtensionToggleAction::class)->setName('admin-extension-toggle')->add(AdminOnlyMiddleware::class);
		$group->post('/extensions/{extension:.+}/dismiss-license-notice', ExtensionLicenseNoticeAction::class)->setName('admin-extension-license-notice-dismiss')->add(AdminOnlyMiddleware::class);
		$group->get('/extensions/{extension:.+}/review', AdminExtensionReviewAction::class)->setName('admin-extension-review')->add(AdminOnlyMiddleware::class);
		$group->get('/extensions/{extension:.+}/settings', ExtensionSettingsAction::class)->setName('admin-extension-settings')->add(AdminOnlyMiddleware::class);
		$group->post('/extensions/{extension:.+}/settings', ExtensionSettingsSaveAction::class)->setName('admin-extension-settings-save')->add(AdminOnlyMiddleware::class);

		// Extension admin pages (routed by extension system)
		$group->any('/ext/{vendor}/{name}/{path:.+}', ExtensionAdminRouteAction::class)->setName('admin-ext-route')->add(ExtensionAdminAccessMiddleware::class);

		// Start impersonation: super-admin only (enforced by ImpersonationService). Lives in
		// the admin group — the operator starting it passes AuthMiddleware. (Stop is registered
		// OUTSIDE the group below so an impersonated member session can still return.)
		$group->post('/impersonate/{collection}/{userId}', ImpersonateStartAction::class)->setName('admin-impersonate-start');

		// Catch-all 404 route - MUST BE LAST (excludes /admin/ext/ which is handled by extensions)
		$group->any('/{path:(?!ext/).*}', Admin404Action::class)->setName('admin-404');
	})
		// Innermost: runs after AuthMiddleware has established the session user,
		// right before the action renders, so the user's preferred locale drives
		// both the t() strings and the injected JS catalog.
		->add(UserLocaleMiddleware::class)
		->add(VersionCheckMiddleware::class)
		// CSRF after auth: only authed sessions need protection. The middleware
		// bypasses API-keyed requests automatically (non-cookie auth = no CSRF
		// surface). Forms get the token from TotalForm; HTMX gets it from the
		// meta tag in admin-dashboard.twig.
		->add(CSRFProtectionMiddleware::class)
		->add(AuthMiddleware::class)
		->add(NoCacheMiddleware::class)
		// Outermost so the headers land on every admin response, including
		// auth redirects produced by the middlewares above.
		->add(SecurityHeadersMiddleware::class);
};
