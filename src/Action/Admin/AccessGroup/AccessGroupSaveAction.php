<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\AccessGroup;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\AccessGroup\Service\AccessGroupManager;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Renderer\JsonRenderer;

/**
 * Save (create or update) an access group.
 */
readonly class AccessGroupSaveAction
{
	public function __construct(
		private AccessGroupManager $accessGroupManager,
		private JsonRenderer $jsonRenderer,
		private AccessGroupRepository $groups,
		private CommerceGate $commerce,
	) {
	}

	/**
	 * @param array<string,string> $args
	 */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args = [],
	): ResponseInterface {
		$data = (array)$request->getParsedBody();

		// Get ID from route parameter or POST data
		$id          = trim((string)($args['id'] ?? $data['id'] ?? ''));
		$description = trim((string)($data['description'] ?? ''));

		if ($id === '') {
			return $this->jsonRenderer->json($response->withStatus(400), [
				'error' => ['message' => 'ID is required'],
			]);
		}

		// Parse global operations
		$operations = $data['operations'] ?? [];
		if (!is_array($operations)) {
			$operations = [];
		}

		// Build permissions structure
		$permissions = $this->buildPermissions($data);

		// The form offers the Commerce grant only on a store. Where it was
		// not offered it cannot have been unticked, so what the group has
		// stays as it is: a store whose add-on lapsed keeps its grants.
		if (!$this->commerce->allowed()) {
			$permissions['commerce'] = ($this->groups->findById($id)?->permissions['commerce'] ?? false) === true;
		}

		try {
			$group = new AccessGroupData([
				'id'          => $id,
				'description' => $description,
				'operations'  => $operations,
				'permissions' => $permissions,
			]);

			$this->accessGroupManager->save($group);

			return $this->jsonRenderer->json($response->withStatus(200), [
				'success' => true,
				'message' => 'Access group saved successfully',
				'group'   => $group->toArray(),
			]);
		} catch (\Exception $e) {
			return $this->jsonRenderer->json($response->withStatus(500), [
				'error' => ['message' => $e->getMessage()],
			]);
		}
	}

	/**
	 * Build permissions structure from form data.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function buildPermissions(array $data): array
	{
		// Parse permissions-simple field (contains builder, mailer, playground, dataviews, commerce, docs, inlineEdit)
		$simplePermissions = isset($data['permissions-simple']) ? (array)$data['permissions-simple'] : [];

		// Collections permissions
		$collectionsMetaAll = isset($data['collectionsMeta-all']) && in_array('all', (array)$data['collectionsMeta-all']);
		$collectionsAll     = isset($data['collections-all']) && in_array('all', (array)$data['collections-all']);
		$schemasAll         = isset($data['schemas-all']) && in_array('all', (array)$data['schemas-all']);
		$utilsAll           = isset($data['utils-all']) && in_array('all', (array)$data['utils-all']);
		$extensionsAll      = isset($data['extensions-all']) && in_array('all', (array)$data['extensions-all']);
		$settingsAll        = isset($data['settings-all']) && in_array('all', (array)$data['settings-all']);

		return [
			'collectionsMeta' => [
				'operations' => $data['collectionsMeta-operations'] ?? [],
				'all'        => $collectionsMetaAll,
				'allowed'    => $collectionsMetaAll ? [] : ($data['collectionsMeta-allowed'] ?? []),
			],
			'collections' => [
				'operations' => $data['collections-operations'] ?? [],
				'all'        => $collectionsAll,
				'allowed'    => $collectionsAll ? [] : ($data['collections-allowed'] ?? []),
			],
			'schemas' => [
				'operations' => $data['schemas-operations'] ?? [],
				'all'        => $schemasAll,
				'allowed'    => $schemasAll ? [] : ($data['schemas-allowed'] ?? []),
			],
			'builder'    => in_array('builder', $simplePermissions),
			'mailer'     => in_array('mailer', $simplePermissions),
			'playground' => in_array('playground', $simplePermissions),
			'dataviews'  => in_array('dataviews', $simplePermissions),
			'commerce'   => in_array('commerce', $simplePermissions),
			'docs'       => in_array('docs', $simplePermissions),
			'inlineEdit' => in_array('inlineEdit', $simplePermissions),
			'utils'      => [
				'all'     => $utilsAll,
				'allowed' => $utilsAll ? [] : ($data['utils-allowed'] ?? []),
			],
			'settings' => [
				'all'     => $settingsAll,
				'allowed' => $settingsAll ? [] : ($data['settings-allowed'] ?? []),
			],
			'extensions' => [
				'all'     => $extensionsAll,
				'allowed' => $extensionsAll ? [] : ($data['extensions-allowed'] ?? []),
			],
		];
	}
}
