<?php

namespace TotalCMS\Action\Object;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Auth\Account\Service\EmailChangeHold;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Transformer\ObjectMetaTransformer;

readonly class ObjectPatchAction
{
	public function __construct(
		private JsonRenderer $renderer,
		private ObjectPatcher $objectPatcher,
		private FragmentResponder $fragments,
		private EmailChangeHold $emailChanges,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$data   = (array)$request->getParsedBody();
		$object = $this->objectPatcher->patchObject($args['collection'], $args['id'], $data);

		if ($this->fragments->wants($request)) {
			return $this->fragments->respond($request, $response, $object, $args['collection']);
		}

		return $this->renderer->jsonItem($response, $object, new ObjectMetaTransformer(), $this->emailChanges->meta());
	}
}
