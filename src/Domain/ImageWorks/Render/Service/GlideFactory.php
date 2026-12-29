<?php

namespace TotalCMS\Domain\ImageWorks\Render\Service;

use League\Glide\Api\Api;
use League\Glide\Responses\PsrResponseFactory;
use League\Glide\Server;
use League\Glide\ServerFactory;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;
use TotalCMS\Domain\ImageWorks\Filter\Service\FilterManipulator;
use TotalCMS\Domain\ImageWorks\Filter\Service\ImageFilterRegistry;
use TotalCMS\Domain\ImageWorks\Watermark\Service\MarkLayersManipulator;
use TotalCMS\Domain\ImageWorks\Watermark\Service\TextWatermarkFactory;
use TotalCMS\Domain\Media\Service\ImagickSupport;
use TotalCMS\Domain\Media\Service\VipsSupport;
use TotalCMS\Domain\Property\Data\ImageData;
use TotalCMS\Domain\Storage\StorageAdapterInterface;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

readonly class GlideFactory
{
	public const CACHEDIR  = '.cache';
	public const PALETTE   = 'palette';
	public const IMG_TYPES = ['jpg', 'jpeg', 'pjpg', 'png', 'gif', 'webp', 'avif', 'jxl'];

	public function __construct(
		private StorageAdapterInterface $filesystem,
		private Config $config,
		private ImageFilterRegistry $filters,
		private LoggerFactory $loggerFactory,
	) {
	}

	/**
	 * Get the original image.
	 *
	 * @return array<string,mixed>
	 */
	public function originalImage(string $imagePath): array
	{
		$imageFile = $this->filesystem->readStream($imagePath);
		$mimeType  = $this->filesystem->mimeType($imagePath);

		return [
			'stream'   => new Stream($imageFile),
			'mimeType' => $mimeType ?: 'image/jpeg',
		];
	}

	/**
	 * The Glide server for one source folder. With `$marks`, that manipulator
	 * draws the watermarks in place of Glide's own, which draws one.
	 */
	public function create(
		string $source,
		ImageData $imageData,
		?string $watermarkPath = null,
		?string $cacheDir      = null,
		?MarkLayersManipulator $marks = null,
		bool $plain = false,
	): Server {
		// Create Glide server
		$glide = ServerFactory::create([
			'source'                 => $this->filesystem->flysystem(),
			'cache'                  => $this->filesystem->flysystem(),
			'watermarks'             => $this->filesystem->flysystem(),
			'source_path_prefix'     => $source,
			'cache_path_prefix'      => sprintf('%s/%s', $source, $cacheDir ?? self::CACHEDIR),
			'watermarks_path_prefix' => $watermarkPath ?? TextWatermarkFactory::WATERMARK_DIR,
			'driver'                 => $this->driver($plain),
			'defaults'               => is_array($this->config->imageworks['defaults'] ?? []) ? $this->config->imageworks['defaults'] : [],
			'presets'                => $this->presets($imageData),
			'response'               => new PsrResponseFactory(new Response(), fn ($stream): Stream => new Stream($stream)),
		]);

		$api = $glide->getApi();
		if ($api instanceof Api) {
			$filter = new FilterManipulator(
				$this->filters,
				$imageData->palette,
				(int)($this->config->imageworks['filterMaxPixels'] ?? 25000000),
				$this->loggerFactory->channelLogger(LogChannel::ImageGenerator),
			);

			// With the decoder: it is what reads a large JPEG at a fraction of
			// its size when the request is for a small one.
			$glide->setApi(new Api(
				$api->getImageManager(),
				ManipulatorSwap::apply($api->getManipulators(), $filter, $marks),
				new OutputEncoder(),
				$api->getDecoder(),
			));
		}

		return $glide;
	}

	/**
	 * The image library's driver for a request.
	 *
	 * libvips when the server has it and the request is plain: a resize, a
	 * crop, a change of format, with no filter and no watermark. Those are
	 * drawn by code written for GD's and Imagick's own images, so a request
	 * with either goes to Imagick or GD as before. `imageworks.vips` set
	 * false keeps every request there.
	 *
	 * Between Imagick and GD it is capability, not presence: an Imagick that
	 * loads but has no coders registered would otherwise be chosen over a
	 * working GD, and every render would fail with Intervention's opaque
	 * "Unable to decode input" behind a 404. See ImagickSupport.
	 */
	private function driver(bool $plain): string
	{
		if ($plain && ($this->config->imageworks['vips'] ?? false) === true && VipsSupport::isUsable()) {
			return 'vips';
		}

		return ImagickSupport::isUsable() ? 'imagick' : 'gd';
	}

	/** @return array<string,array<string,mixed>> */
	public function presets(ImageData $imageData): array
	{
		$presets = $this->config->imageworks['presets'];

		foreach ($presets as $key => $preset) {
			if (array_key_exists('fit', $preset)) {
				$presets[$key]['fit'] = self::cropFocalpoint($preset['fit'], $imageData->focalpoint);
			}
		}

		return $presets;
	}

	public function filesystem(): StorageAdapterInterface
	{
		return $this->filesystem;
	}

	/** @param array<string,int> $focalpoint */
	public static function cropFocalpoint(string $crop, array $focalpoint): string
	{
		$newcrop = sprintf('crop-%g-%g', $focalpoint['x'], $focalpoint['y']);

		return str_replace('crop-focalpoint', $newcrop, $crop);
	}

	/** @param array<string> $imageColors */
	public static function updateBackgroundColor(string $background, array $imageColors): string
	{
		return self::colorFromPalette($background, $imageColors);
	}

	/** @param array<string> $imageColors */
	public static function updateBorderColor(string $border, array $imageColors): string
	{
		$parts = explode(',', $border);

		$size   = intval($parts[0]);
		$border = $parts[1] ?? '';
		$method = $parts[2] ?? '';

		if ($border === '') {
			$border = 'ffffff';
		}

		if ($method === '') {
			$method = 'overlay';
		}

		$border = self::colorFromPalette($border, $imageColors);

		return implode(',', [$size, $border, $method]);
	}

	/** @param array<string> $imageColors */
	private static function colorFromPalette(string $color, array $imageColors): string
	{
		// This method is used to get the color from the palette if the color is a palette color
		if (str_starts_with($color, self::PALETTE)) {
			$index = intval(str_replace(self::PALETTE, '', $color));
			// An image with no palette (extractPalette off) resolves to white.
			$color = $imageColors[$index] ?? ($imageColors === [] ? 'ffffff' : reset($imageColors));
		}

		return str_replace('#', '', $color);
	}
}
