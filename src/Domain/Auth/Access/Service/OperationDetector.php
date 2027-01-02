<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Access\Service;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;

/**
 * Operation Detector Service.
 *
 * Maps route names to CRUD operations (create, read, update, delete), plus the
 * narrower public `increment` operation for the counter routes.
 * Centralized route mapping used by DualAuthMiddleware and BaseAccessMiddleware.
 */
readonly class OperationDetector
{
	/**
	 * Routes that map to PUBLIC operations.
	 */
	private const array PUBLIC_ROUTES = [
		'object-save',
		'object-clone',
		'collection-fetch-index',
		'object-fetch',
		'deck-item-fetch',
		'object-exists',
		'object-delete',
		'collection-reindex',
		'object-update',
		'object-patch',
		'property-update',
		'property-patch',
		'property-delete',
		'property-meta-update',
		'property-meta-patch',
		'deck-item-create',
		'deck-item-update',
		'deck-item-delete',
		'property-file-save',
		'property-file-save-nested',
		'property-folder-save',
		'property-clear-cache',
		'property-file-delete',
		'property-file-bulk-delete',
		'property-file-clear-cache',
		'property-file-move',
		'property-increment',
		'property-decrement',
		'collection-query',
		'dataview-fetch',
		'dataview-query',
	];

	/**
	 * Routes that map to CREATE operations.
	 */
	private const array CREATE_ROUTES = [
		'object-save',
		'object-clone',
		'schema-save',
		'collection-save',      // Collection metadata
		'template-save',
		'admin-schema-duplicate',
		'admin-template-duplicate',
		'admin-collection-post',
		'admin-playground-post',
		'admin-mail-post',
		'action-bulk-mailer',
		'action-bulk-mailer-cancel', // part of sending: whoever may send may call a send off
		'collection-save',
		'import-factory',
		'import-csv',
		'import-json',
		'import-deck-csv',
		'import-deck-json',
		'import-schema',
		'playground-save',
		'admin-collection-new',
		'dataview-test',
		'dataview-test-html',
	];

	/**
	 * Routes that map to READ operations.
	 */
	private const array READ_ROUTES = [
		'collection-fetch-index',
		'object-fetch',
		'deck-item-fetch',
		'object-exists',
		'property-unique-check', // id-less: the access middleware reads it as an Export, so only a reader of the whole collection is answered
		'collections-list',     // Collection metadata
		'collection-fetch',     // Collection metadata
		'collection-exists',    // Collection metadata
		'collection-fetch-schema', // Collection metadata
		'schema-fetch',
		'schema-list',
		'schema-exists',
		'template-list',
		'template-list-folder',
		'template-fetch',
		'template-exists',
		'admin-schema',
		'admin-template',
		'admin-collection',
		'admin-collection-cell',
		'admin-collection-cell-edit',
		'admin-docs',
		'admin-utils',
		'admin-utils-post',
		'admin-utils-logs-download',
		'admin-utils-activity-export',
		'admin-utils-backups-restore', // a utility page's own grant is a yes or no; the restore's write is checked by BackupAccess and the write gate
		'admin-utils-backups-picture', // the page's own grant; BackupAccess checks the right to edit the object
		'admin-utils-share-cards-cards',
		'admin-builder',
		'admin-builder-preview',
		'admin-playground',
		'admin-mail',
		'action-bulk-mailer-preview',
		'action-bulk-mailer-objects',
		'action-bulk-mailer-history',
		'admin-settings',
		'admin-settings-mcp-test',
		'admin-settings-store',
		'admin-settings-store-tax-check', // asks the payment provider; changes nothing
		'collections-list',
		'collection-fetch',
		'collection-exists',
		'collection-fetch-schema',
		'collection-query',
		'dataview-fetch',
		'dataview-query',
		'export-json',
		'export-csv',
		'export-deck-json',
		'export-deck-csv',
		'export-zip',
		'export-schema',
		'playground-list',
		'playground-fetch',
		'admin-collection-edit',
		'admin-dataviews',
		'admin-commerce',
		'admin-commerce-order',
		'admin-commerce-subscriptions',
		'admin-commerce-subscription',
		'export-object-zip',
		'report-fields',
		'report-csv',
		'report-json',
		// Rich-text embedded uploads (config/routes/api/upload.php).
		'upload-list',
		'upload-get',
	];

	/**
	 * Routes that map to UPDATE operations.
	 */
	private const array UPDATE_ROUTES = [
		'collection-update',    // Collection metadata
		// The store's admin actions: the grant is a yes or no (CommerceAccessMiddleware).
		'admin-commerce-order-fulfill',
		'admin-commerce-order-note',
		'admin-commerce-order-receipt',
		'admin-commerce-order-dismiss',
		'admin-commerce-order-cancel',
		'admin-commerce-order-accept',
		'admin-commerce-order-refund',
		'admin-commerce-order-refulfill',
		'admin-commerce-subscription-cancel',
		'admin-commerce-subscription-sync',
		'admin-commerce-subscription-dismiss',
		'collection-patch',     // Collection metadata
		'collection-reindex',
		'object-update',
		'object-patch',
		'property-update',
		'property-patch',
		'property-delete',
		'property-meta-update',
		'property-meta-patch',
		'deck-item-create',
		'deck-item-update',
		'deck-item-delete',
		'property-file-save',
		'property-file-save-nested',
		'property-folder-save',
		'property-clear-cache',
		'property-file-delete',
		'property-file-bulk-delete',
		'property-file-clear-cache',
		'property-file-move',
		'schema-update',
		'template-update',
		'admin-settings-save-section',
		'admin-settings-store-install',
		'collection-update',
		'collection-patch',
		'playground-update',
		'admin-collection-edit',
		'admin-collection-cell-patch',
		'property-increment',
		'property-decrement',
		'property-folder-rename',
		'dataview-rebuild',
		'admin-builder-reorder',
		// Rich-text embedded uploads: writing or removing a file edits a
		// property of the object, same as property-file-save / -delete.
		'upload-post',
		'upload-post-nested',
		'upload-delete',
	];

	/**
	 * Routes that map to DELETE operations.
	 */
	private const array DELETE_ROUTES = [
		'object-delete',
		'object-bulk-delete',
		'schema-delete',
		'collection-delete',    // Collection metadata
		'template-delete',
		'playground-delete',
	];

	/**
	 * Detect the CRUD operation type based on route name.
	 *
	 * @return string|null Operation type: 'create', 'read', 'update', 'delete', or null if not determinable
	 */
	public function detectOperation(ServerRequestInterface $request): ?string
	{
		$routeName = $this->getRouteName($request);

		if ($routeName === '') {
			return null;
		}

		return $this->getCrudOperationFromRouteName($routeName);
	}

	/**
	 * Routes that anonymous callers may use under the `increment` public
	 * operation. For a logged-in user these are ordinary updates (see
	 * detectOperation()); for the public they are a narrower grant, so a
	 * collection can allow likes and counters without allowing anonymous
	 * PUT/PATCH on the whole object.
	 */
	private const array INCREMENT_ROUTES = [
		'property-increment',
		'property-decrement',
	];

	/**
	 * Detect the public operation type based on route name.
	 *
	 * @return string|null Operation type: 'create', 'read', 'update', 'delete', 'increment', or null if not determinable
	 */
	public function detectPublicOperation(ServerRequestInterface $request): ?string
	{
		$routeName = $this->getRouteName($request);

		if ($routeName === '') {
			return null;
		}

		if (in_array($routeName, self::INCREMENT_ROUTES, true)) {
			return 'increment';
		}

		// Check if route is in public routes
		if (in_array($routeName, self::PUBLIC_ROUTES, true)) {
			return $this->getCrudOperationFromRouteName($routeName);
		}

		return null;
	}

	private function getRouteName(ServerRequestInterface $request): string
	{
		$routeContext = RouteContext::fromRequest($request);
		$route        = $routeContext->getRoute();

		if (!$route instanceof RouteInterface) {
			return '';
		}

		return (string)$route->getName();
	}

	private function getCrudOperationFromRouteName(string $routeName): ?string
	{
		// Check each operation type
		if (in_array($routeName, self::CREATE_ROUTES, true)) {
			return 'create';
		}

		if (in_array($routeName, self::READ_ROUTES, true)) {
			return 'read';
		}

		if (in_array($routeName, self::DELETE_ROUTES, true)) {
			return 'delete';
		}

		if (in_array($routeName, self::UPDATE_ROUTES, true)) {
			return 'update';
		}

		return null;
	}
}
