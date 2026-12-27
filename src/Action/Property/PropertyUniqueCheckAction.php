<?php

declare(strict_types=1);

namespace TotalCMS\Action\Property;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use TotalCMS\Domain\Object\Service\UniqueValueChecker;
use TotalCMS\Renderer\JsonRenderer;

/**
 * `GET /collections/{collection}/unique/{property}?value=…&except=…`
 *
 * Answers `{"taken": true|false}`: whether an object other than `except`
 * (the one being edited) holds the value of a unique property. A form asks
 * while its visitor types, so a taken username shows before the save.
 *
 * Who may ask is decided before this runs: the access middleware lets in a
 * caller who may read the whole collection, and DualAuthMiddleware anyone at
 * all for a property with `publicUniqueCheck`. A property that is not
 * unique, or has nothing to compare (a password, a secret), is a 404.
 */
readonly class PropertyUniqueCheckAction
{
	public function __construct(
		private UniqueValueChecker $checker,
		private JsonRenderer $renderer,
	) {
	}

	/**
	 * @param array<string,string> $args
	 *
	 * @throws HttpNotFoundException
	 */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		$collection = $args['collection'] ?? '';
		$property   = $args['property'] ?? '';

		if (!$this->checker->checkable($collection, $property)) {
			throw new HttpNotFoundException($request);
		}

		$query  = $request->getQueryParams();
		$value  = is_string($query['value'] ?? null) ? $query['value'] : '';
		$except = is_string($query['except'] ?? null) ? $query['except'] : '';

		return $this->renderer->json($response, ['taken' => $this->checker->isTaken($collection, $property, $value, $except)]);
	}
}
