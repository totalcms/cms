<?php

declare(strict_types=1);

namespace TotalCMS\Action\Cache;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Renderer\JsonRenderer;

/**
 * Clear the image renders nobody has asked for in `days` days: of one
 * `collection`, or of every collection when none is named.
 */
readonly class UnusedImageCacheDeleteAction
{
	/** Ten years: longer than that is a typing mistake. */
	private const int MAX_DAYS = 3650;

	public function __construct(
		private ImageCacheService $imageCacheService,
		private JsonRenderer $renderer,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$data       = (array)$request->getParsedBody();
		$days       = $data['days'] ?? null;
		$collection = $data['collection'] ?? null;

		if (!is_numeric($days) || (int)$days != $days || (int)$days < 1 || (int)$days > self::MAX_DAYS) {
			return $this->renderer->json($response->withStatus(400), [
				'error' => 'Days must be a whole number from 1 to ' . self::MAX_DAYS,
			]);
		}

		if ($collection !== null && !is_string($collection)) {
			return $this->renderer->json($response->withStatus(400), [
				'error' => 'Collection must be a collection ID',
			]);
		}

		try {
			$result = $this->imageCacheService->clearUnused((int)$days, $collection === '' ? null : $collection);
		} catch (\InvalidArgumentException $e) {
			return $this->renderer->json($response->withStatus(400), [
				'error' => $e->getMessage(),
			]);
		} catch (\RuntimeException $e) {
			return $this->renderer->json($response->withStatus(500), [
				'error' => 'Failed to clear unused image cache: ' . $e->getMessage(),
			]);
		}

		return $this->renderer->json($response, [
			'deleted'         => true,
			'days'            => $result['days'],
			'files_removed'   => $result['files'],
			'size_freed_mb'   => round($result['bytes'] / 1024 / 1024, 2),
			// An object, also when it is empty.
			'collections'     => (object)array_map(
				static fn (array $cleared): array => ['files_removed' => $cleared['files'], 'size_freed_mb' => round($cleared['bytes'] / 1024 / 1024, 2)],
				$result['collections'],
			),
			// Nothing can be found unused for `days` days before this date.
			'recording_since' => gmdate('c', $result['since']),
			'ready_at'        => gmdate('c', $result['ready_at']),
			'errors'          => $result['errors'],
		]);
	}
}
