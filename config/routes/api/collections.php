<?php

declare(strict_types=1);

use Slim\Interfaces\RouteCollectorProxyInterface;
use Slim\Routing\RouteCollectorProxy;
use TotalCMS\Action;
use TotalCMS\Action\Collection;
use TotalCMS\Action\Property;
use TotalCMS\Action\Schema;
use TotalCMS\Middleware\Access\CollectionAccessMiddleware;
use TotalCMS\Middleware\Access\CollectionMetaAccessMiddleware;
use TotalCMS\Middleware\Access\SystemCollectionGuardMiddleware;
use TotalCMS\Middleware\Auth\AuthMiddleware;
use TotalCMS\Middleware\Auth\DualAuthMiddleware;
use TotalCMS\Middleware\Commerce\CommerceCollectionGuardMiddleware;
use TotalCMS\Middleware\License\CollectionEditionMiddleware;
use TotalCMS\Middleware\Response\NoCacheMiddleware;
use TotalCMS\Middleware\Security\ExternalCorsMiddleware;
use TotalCMS\Middleware\Security\IncrementRateLimitMiddleware;
use TotalCMS\Middleware\Security\PublicUploadGuardMiddleware;
use TotalCMS\Middleware\Security\UniqueCheckRateLimitMiddleware;

return function (RouteCollectorProxyInterface $app): void {
	$app->group('/collections', function (RouteCollectorProxy $group): void {
		// Collection
		$group->post('', Collection\CollectionSaveAction::class)->setName('collection-save');
		$group->delete('/{collection}', Collection\CollectionDeleteAction::class)->setName('collection-delete');
		$group->put('/{collection}', Collection\CollectionUpdateAction::class)->setName('collection-update');
		$group->patch('/{collection}', Collection\CollectionPatchAction::class)->setName('collection-patch');
	})->add(CommerceCollectionGuardMiddleware::class)
		->add(CollectionEditionMiddleware::class)
		->add(CollectionMetaAccessMiddleware::class)
		->add(AuthMiddleware::class);

	$app->group('/collections', function (RouteCollectorProxy $group): void {
		// All Collections
		$group->get('', Collection\CollectionListAction::class)->setName('collections-list');
		// Collection
		$group->get('/{collection}', Collection\CollectionFetchAction::class)->setName('collection-fetch');
		$group->map(['HEAD'], '/{collection}', Collection\CollectionExistsAction::class)->setName('collection-exists');
		// Collection Schema
		$group->get('/{collection}/schema', Schema\SchemaFetchForCollectionAction::class)->setName('collection-fetch-schema');
	})->add(CollectionEditionMiddleware::class)
		->add(CollectionMetaAccessMiddleware::class)
		->add(DualAuthMiddleware::class)
		->add(ExternalCorsMiddleware::class);

	$app->group('/collections', function (RouteCollectorProxy $group): void {
		// Collection Query (paginated)
		$group->get('/{collection}/query', Collection\Index\IndexQueryAction::class)->setName('collection-query');

		// Collection Index
		$group->get('/{collection}/index', Collection\Index\IndexGetAction::class)->setName('collection-fetch-index');
		$group->put('/{collection}/index', Collection\Index\IndexBuildAction::class)->setName('collection-reindex');

		// Whether a value of a unique property is taken, for a form to say so
		// while its visitor types. A property with `publicUniqueCheck` in its
		// settings answers anyone, rate-limited per IP; any other answers only
		// a caller who may read the whole collection.
		$group->get('/{collection}/unique/{property}', Property\PropertyUniqueCheckAction::class)->setName('property-unique-check')->add(UniqueCheckRateLimitMiddleware::class);

		// Objects
		$group->post('/{collection}', Action\Object\ObjectSaveAction::class)->setName('object-save');
		$group->get('/{collection}/{id}', Action\Object\ObjectFetchAction::class)->setName('object-fetch');
		$group->delete('/{collection}/{id}', Action\Object\ObjectDeleteAction::class)->setName('object-delete');
		// Bulk delete — body carries the explicit `ids` to remove. Uses POST (not
		// DELETE) so the id list rides in the request body. Registered BEFORE the
		// `/{collection}/{id}` routes so `bulk` isn't captured as an object id.
		$group->post('/{collection}/bulk/delete', Action\Object\ObjectBulkDeleteAction::class)->setName('object-bulk-delete');
		$group->put('/{collection}/{id}', Action\Object\ObjectUpdateAction::class)->setName('object-update');
		$group->patch('/{collection}/{id}', Action\Object\ObjectPatchAction::class)->setName('object-patch');
		$group->post('/{collection}/{id}/clone', Action\Object\ObjectCloneAction::class)->setName('object-clone');
		$group->map(['HEAD'], '/{collection}/{id}', Action\Object\ObjectExistsAction::class)->setName('object-exists');

		// Object Property
		$group->put('/{collection}/{id}/{property}', Action\Object\ObjectUpdatePropertyAction::class)->setName('property-update');
		$group->patch('/{collection}/{id}/{property}', Action\Object\ObjectPatchPropertyAction::class)->setName('property-patch');
		$group->delete('/{collection}/{id}/{property}', Action\Object\ObjectDeletePropertyAction::class)->setName('property-delete');
		// Counters may be opened to the public via the collection's `increment`
		// operation; anonymous callers are rate-limited per IP.
		$group->post('/{collection}/{id}/{property}/increment[/{amount}]', Action\Object\ObjectPropertyIncrementAction::class)->setName('property-increment')->add(IncrementRateLimitMiddleware::class);
		$group->post('/{collection}/{id}/{property}/decrement[/{amount}]', Action\Object\ObjectPropertyDecrementAction::class)->setName('property-decrement')->add(IncrementRateLimitMiddleware::class);

		// Depot file move — MUST register before the greedy `{path:.+}` PUT below.
		// Same FastRoute ordering concern as the `/cache` DELETE route: the bare
		// catch-all would otherwise capture `{name}/move` as `path` and 404.
		$group->put('/{collection}/{id}/{property}/{name}/move', Property\File\FileMoveAction::class)->setName('property-file-move');

		// Deck Items (for deck properties)
		$group->post('/{collection}/{id}/{property}/deck', Property\Deck\DeckItemCreateAction::class)->setName('deck-item-create');
		$group->get('/{collection}/{id}/{property}/deck/{itemId}', Property\Deck\DeckItemFetchAction::class)->setName('deck-item-fetch');
		$group->put('/{collection}/{id}/{property}/deck/{itemId}', Property\Deck\DeckItemUpdateAction::class)->setName('deck-item-update');
		$group->delete('/{collection}/{id}/{property}/deck/{itemId}', Property\Deck\DeckItemDeleteAction::class)->setName('deck-item-delete');

		// Property File
		// A depot with a `publicUpload` grant takes anonymous uploads here, and
		// only here: the guard holds them to what the grant allows.
		$group->post('/{collection}/{id}/{property}', Property\File\FileSaveAction::class)->setName('property-file-save')->add(PublicUploadGuardMiddleware::class);
		$group->post('/{collection}/{id}/{property}/folder', Property\File\FolderSaveAction::class)->setName('property-folder-save');
		$group->put('/{collection}/{id}/{property}/folder/rename', Property\File\FolderRenameAction::class)->setName('property-folder-rename');
		// Several gallery images in one save. Literal, so it MUST stay ahead of
		// the greedy nested-save POST `{path:.+}` at the end of this group.
		$group->post('/{collection}/{id}/{property}/bulk/delete', Property\File\FileBulkDeleteAction::class)->setName('property-file-bulk-delete');

		// Object Property Meta — `{path:.+}` covers both gallery item meta and
		// card-nested property updates. The action dispatches on filesystem state.
		// MUST register after every literal PUT/PATCH under `{property}/` above
		// (`deck/{itemId}`, `folder/rename`): FastRoute takes the first match in
		// registration order, and the greedy pattern swallowed both, answering a
		// folder rename and a deck item update with 404 (TOTALCMS-DASHBOARD-5K).
		// DepotFolderRenameRouteTest pins the order.
		$group->put('/{collection}/{id}/{property}/{path:.+}', Action\Object\ObjectUpdatePropertyMetaAction::class)->setName('property-meta-update');
		$group->patch('/{collection}/{id}/{property}/{path:.+}', Action\Object\ObjectPatchPropertyMetaAction::class)->setName('property-meta-patch');

		$group->delete('/{collection}/{id}/{property}/cache', Property\PropertyClearCacheAction::class)->setName('property-clear-cache');
		// `{path:.+}/cache` covers both cases that look identical at the URL level:
		// (1) gallery file cache (path is a filename — clears `prop/.cache/{name}/`)
		// (2) nested property cache (card child or deck-item child — clears `prop/{key}/.cache/`)
		// PropertyFileClearCacheAction dispatches based on filesystem state.
		// MUST register before the catch-all `{path:.+}` delete below — FastRoute
		// chunks routes in registration order and the bare greedy pattern would
		// otherwise swallow URLs ending in `/cache`.
		$group->delete('/{collection}/{id}/{property}/{path:.+}/cache', Property\PropertyFileClearCacheAction::class)->setName('property-file-clear-cache');
		// `{path:.+}` covers gallery file delete AND nested property delete.
		// FileDeleteAction dispatches based on filesystem state.
		$group->delete('/{collection}/{id}/{property}/{path:.+}', Property\File\FileDeleteAction::class)->setName('property-file-delete');

		// Nested file save — children of card (and later deck) fields. The
		// `{path:.+}` greedy segment captures one or more child-key/item-id
		// segments and is dispatched after the literal-prefix routes above
		// (folder, deck, increment, decrement) which take precedence.
		$group->post('/{collection}/{id}/{property}/{path:.+}', Property\File\FileSaveAction::class)->setName('property-file-save-nested');
	})->add(NoCacheMiddleware::class)
		->add(CollectionEditionMiddleware::class)
		->add(CommerceCollectionGuardMiddleware::class)
		->add(SystemCollectionGuardMiddleware::class)
		->add(CollectionAccessMiddleware::class)
		->add(DualAuthMiddleware::class)
		->add(ExternalCorsMiddleware::class);
};
