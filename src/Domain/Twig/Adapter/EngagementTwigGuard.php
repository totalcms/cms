<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Adapter;

use TotalCMS\Domain\Engagement\Exception\TargetNotFound;
use TotalCMS\Domain\Engagement\Service\EngagementTargetResolver;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * What `cms.rating` and `cms.comments` share: no helper throws into a page.
 *
 * - On an edition without ratings every helper gives its empty value, and
 *   the Twig log says why once for the request (a notice, so a page that
 *   uses the helpers does not fill the site's main log).
 * - A draft takes no reviews or comments: the empty value, and nothing said.
 * - Anything else that stops a helper (no such field, no such object, a
 *   sort that is not offered) gives the empty value and a warning in the
 *   Twig log that names the helper.
 */
final class EngagementTwigGuard
{
	/** A page of nothing. */
	public const array EMPTY_PAGE = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 0, 'hasMore' => false];

	/** Whether this request's log already says the edition has no ratings. */
	private bool $editionNoted = false;

	public function __construct(
		private readonly EditionFeatureService $editions,
		private readonly EngagementTargetResolver $targets,
		private readonly LoggerFactory $loggers,
	) {
	}

	/**
	 * @template T
	 *
	 * @param array<mixed>|string $objectOrId
	 * @param T                   $empty      what the helper gives when it has nothing
	 * @param \Closure(): T       $helper
	 *
	 * @return T
	 */
	public function run(string $name, string $collection, array|string $objectOrId, mixed $empty, \Closure $helper): mixed
	{
		if (!$this->editions->can(EditionFeature::RATINGS)) {
			$this->noteEdition($name);

			return $empty;
		}

		try {
			return $helper();
		} catch (TargetNotFound $e) {
			// There, but not public: a draft being previewed.
			if ($this->targets->targetExists($collection, self::id($objectOrId))) {
				return $empty;
			}
			$this->warn($name, $collection, $objectOrId, $e);
		} catch (\Throwable $e) {
			$this->warn($name, $collection, $objectOrId, $e);
		}

		return $empty;
	}

	/**
	 * The id of the object a template passed: itself, or its `id`.
	 *
	 * @param array<mixed>|string $objectOrId
	 */
	public static function id(array|string $objectOrId): string
	{
		if (is_string($objectOrId)) {
			return $objectOrId;
		}

		return is_string($objectOrId['id'] ?? null) ? $objectOrId['id'] : '';
	}

	/** @param array<mixed> $options */
	public static function property(array $options): string
	{
		return is_string($options['property'] ?? null) ? $options['property'] : '';
	}

	/**
	 * The page a template asked the address of: 1 unless it names another.
	 *
	 * @param array<mixed> $options
	 */
	public static function page(array $options): int
	{
		return is_numeric($options['page'] ?? null) ? max(1, (int)$options['page']) : 1;
	}

	/** Say once that the edition leaves the helpers empty, naming the first helper a page used. */
	private function noteEdition(string $name): void
	{
		if ($this->editionNoted) {
			return;
		}

		$this->editionNoted = true;
		$feature            = EditionFeature::RATINGS->label();
		$this->loggers->channelLogger(LogChannel::Twig)->notice(
			"{$name}: this edition does not include {$feature}, so the rating and comments helpers give nothing.",
		);
	}

	/** @param array<mixed>|string $objectOrId */
	private function warn(string $name, string $collection, array|string $objectOrId, \Throwable $e): void
	{
		$this->loggers->channelLogger(LogChannel::Twig)->warning(
			"{$name}: {$e->getMessage()}",
			['collection' => $collection, 'id' => self::id($objectOrId)],
		);
	}
}
