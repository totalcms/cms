<?php

namespace TotalCMS\Action\Upload;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Property\Service\UploadFetcher;
use TotalCMS\Infrastructure\Filesystem\PathUtils;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

readonly class ListUploadFilesAction
{
	private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif', 'bmp', 'ico', 'tiff', 'tif'];
	private const array VIDEO_EXTENSIONS = ['mp4', 'webm', 'ogg', 'ogv', 'mov', 'avi', 'mkv', 'm4v'];
	private const array AUDIO_EXTENSIONS = ['mp3', 'wav', 'aac', 'flac', 'm4a', 'wma', 'opus'];

	public function __construct(
		private JsonRenderer $renderer,
		private UploadFetcher $fetcher,
		private Config $config,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args,
	): ResponseInterface {
		$collection = $args['collection'];
		$id         = $args['id'];
		$property   = $args['property'];

		$queryParams = $request->getQueryParams();
		$preset      = $queryParams['preset'] ?? null;
		$type        = $queryParams['type'] ?? null;
		$pathParam   = $queryParams['path'] ?? null;
		$subpath     = is_string($pathParam) && $pathParam !== ''
			? PathUtils::sanitizeSubpath($pathParam)
			: null;
		$subpath     = $subpath === '' ? null : $subpath;

		$files = $this->fetcher->listFiles($collection, $id, $property, $subpath);

		// imageworks/download/stream live at the unprefixed base path (not under
		// /api) — they're public asset endpoints whose URLs get embedded in
		// styledtext content and must remain stable.
		$basePath = parse_url($this->config->api, PHP_URL_PATH) ?: $this->config->api;

		// Filter files by type if requested
		if (is_string($type) && $type !== '') {
			$files = array_values(array_filter($files, fn (array $file): bool => $this->matchesType($file['name'], $type)));
		}

		$result = [];
		foreach ($files as $file) {
			$path = $file['path'];
			$name = $file['name'];
			$ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));

			$isImage = in_array($ext, self::IMAGE_EXTENSIONS, true);
			$isVideo = in_array($ext, self::VIDEO_EXTENSIONS, true);
			$isAudio = in_array($ext, self::AUDIO_EXTENSIONS, true);

			if ($ext === 'svg') {
				// Stream, not ImageWorks: any ImageWorks parameter (thumbnail
				// crop or preset) rasterizes an SVG to JPEG.
				$thumbnail = $basePath . '/stream/upload/' . $path;
				$url       = $thumbnail;
			} elseif ($isImage) {
				$thumbnail = $basePath . '/imageworks/upload/' . $path . '?w=200&h=200&fit=crop';
				$url       = $basePath . '/imageworks/upload/' . $path;

				if (is_string($preset) && $preset !== '') {
					$url .= '?p=' . urlencode($preset);
				}
			} elseif ($isVideo || $isAudio) {
				$thumbnail = null;
				$url       = $basePath . '/stream/upload/' . $path;
			} else {
				$thumbnail = null;
				$url       = $basePath . '/download/upload/' . $path;
			}

			$result[] = [
				'name'      => $name,
				'thumbnail' => $thumbnail,
				'url'       => $url,
			];
		}

		return $this->renderer->json($response, ['files' => $result]);
	}

	private function matchesType(string $filename, string $type): bool
	{
		$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

		return match ($type) {
			'image' => in_array($ext, self::IMAGE_EXTENSIONS, true),
			'video' => in_array($ext, self::VIDEO_EXTENSIONS, true),
			'audio' => in_array($ext, self::AUDIO_EXTENSIONS, true),
			'media' => in_array($ext, self::VIDEO_EXTENSIONS, true) || in_array($ext, self::AUDIO_EXTENSIONS, true),
			'file'  => !in_array($ext, self::IMAGE_EXTENSIONS, true) && !in_array($ext, self::VIDEO_EXTENSIONS, true) && !in_array($ext, self::AUDIO_EXTENSIONS, true),
			default => true,
		};
	}
}
