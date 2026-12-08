<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\AccessGroup\Service\AccessGroupLister;
use TotalCMS\Domain\ApiKey\Service\ApiKeyFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Extension\Service\ExtensionManager;
use TotalCMS\Domain\Schema\Service\SchemaLister;
use TotalCMS\Domain\WebhookSubscription\Repository\WebhookSubscriptionRepository;

/** Access Groups (list / new / edit), API Keys (list / new) and Webhooks (list / new). */
final readonly class AccessPageData implements UtilsPageData
{
	public function __construct(
		private ApiKeyFetcher $apiKeyFetcher,
		private AccessGroupLister $accessGroupLister,
		private CollectionLister $collectionLister,
		private SchemaLister $schemaLister,
		private ExtensionManager $extensionManager,
		private WebhookSubscriptionRepository $webhooks,
	) {
	}

	#[\Override]
	public function build(ServerRequestInterface $request, string $page, string $action): array
	{
		return [
			'apiKeys'          => in_array($page, ['api-keys', 'webhooks'], true) && $action !== 'new' ? $this->apiKeyFetcher->getAllKeys() : null,
			'webhooks'         => $page === 'webhooks' && $action !== 'new' ? $this->webhooks->getAll() : null,
			'accessGroupsData' => $page === 'access-groups' ? $this->createAccessGroupData($action) : null,
		];
	}

	/** @return array<string,mixed> */
	private function createAccessGroupData(string $action): array
	{
		// Ensure the default group exists for backwards compatibility
		$this->accessGroupLister->ensureDefaultGroupExists();

		$isEdit = $action !== 'new' && $action !== '';

		return [
			'groups'      => $this->accessGroupLister->listAll(),
			'collections' => $this->collectionLister->listAllCollections(),
			'schemas'     => $this->schemaLister->listAllSchemas(),
			'extensions'  => $this->extensionManager->listExtensionsWithAdminSurface(),
			'group'       => $isEdit ? $this->accessGroupLister->findById($action) : '',
			'isEdit'      => $isEdit,
		];
	}
}
