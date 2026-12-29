<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Data\EngagementTarget;
use TotalCMS\Domain\Engagement\Exception\EngagementRefused;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Query\Service\TemplateQuery;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Support\Config;

/**
 * What the public is shown of a review or a comment, and the pages of them
 * an object has.
 */
final class EngagementQuery
{
	/** Never shown, whatever a schema lists: who wrote it, and how to reach them. */
	public const array PRIVATE_FIELDS = ['userId', 'userCollection', 'email'];

	/** @var array<string,list<string>> The fields shown, by engagement collection. */
	private array $shown = [];

	public const int LIMIT_DEFAULT = 10;
	public const int LIMIT_MAX     = 50;

	/** What a list may be sorted by, per kind. Never a field that says who wrote an item. */
	private const array SORTS = [
		'reviews'  => ['created', 'value'],
		'comments' => ['created'],
	];

	private const array DEFAULT_SORT = [
		'reviews'  => 'created:desc',
		'comments' => 'created:desc',
	];

	public function __construct(
		private readonly SchemaFetcher $schemas,
		private readonly TemplateQuery $templates,
		private readonly ObjectFetcher $objects,
		private readonly Config $config,
	) {
	}

	/**
	 * One page of an object's approved reviews or comments, as the public
	 * sees them.
	 *
	 * @param array<mixed> $options `page` (from 1), `limit` (10, at most 50), `sort` (`created` or, for
	 *                              reviews, `value`, with `:asc` or `:desc`) and, for reviews, `value`:
	 *                              only the reviews that gave this rating
	 *
	 * @throws EngagementRefused 400 for a sort that is not offered, or a `value` that is not on the scale
	 *
	 * @return array{items: list<array<string,mixed>>, total: int, page: int, pages: int, hasMore: bool}
	 */
	public function page(EngagementTarget $target, array $options, ?Actor $viewer = null): array
	{
		$viewer ??= Actor::anonymous();
		$limit = self::limit($options);
		$page  = max(1, self::whole($options['page'] ?? 1) ?? 1);

		$filter = [
			['property' => 'targetCollection', 'value' => $target->collection],
			['property' => 'targetId', 'value' => $target->id],
			['property' => 'status', 'value' => 'approved'],
		];
		$value = self::value($target, $options);
		if ($value !== null) {
			$filter[] = ['property' => 'value', 'value' => $value];
		}

		$result = $this->templates->collection($target->engagement, [
			'filter' => $filter,
			'sort'  => self::sort($target->kind, $options),
			'limit' => $limit,
			'page'  => $page,
		]);

		$items = [];
		foreach ($result->items as $row) {
			$id = is_string($row['id'] ?? null) ? $row['id'] : '';

			try {
				// The listing has no body; the stored object does.
				$items[] = $this->publicItem($target->engagement, $this->objects->fetchObject($target->engagement, $id)->toArray(), $viewer);
			} catch (\Throwable) {
				// Deleted since the listing was read: leave it out.
			}
		}

		$pages = (int)ceil($result->total / $limit);

		return ['items' => $items, 'total' => $result->total, 'page' => $page, 'pages' => $pages, 'hasMore' => $page < $pages];
	}

	/**
	 * The address of another page of the same list, for a "More" button.
	 *
	 * @param array<mixed> $options the options of the page shown, and `template`, `buttonLabel`, `buttonClass`
	 */
	public function moreUrl(EngagementTarget $target, array $options, int $nextPage): string
	{
		$query = ['page' => $nextPage, 'limit' => self::limit($options)];
		foreach (['sort', 'template', 'buttonLabel', 'buttonClass'] as $key) {
			if (is_string($options[$key] ?? null) && $options[$key] !== '') {
				$query[$key] = $options[$key];
			}
		}
		// The next page of a filtered list is filtered too.
		$value = self::whole($options['value'] ?? null);
		if ($value !== null && $target->kind === EngagementKind::Review) {
			$query['value'] = $value;
		}

		return $this->listUrl($target) . '?' . http_build_query($query);
	}

	/**
	 * The address an object's reviews or comments are listed at, with no
	 * options: a form that fetches the list sends its own.
	 */
	public function listUrl(EngagementTarget $target): string
	{
		return sprintf(
			'%s/api/%s/%s/%s/%s/list',
			rtrim($this->config->api, '/'),
			$target->kind === EngagementKind::Review ? 'ratings' : 'comments',
			rawurlencode($target->engagement),
			rawurlencode($target->collection),
			rawurlencode($target->id),
		);
	}

	/**
	 * A stored review or comment as the public may see it: the fields its
	 * schema lists, a comment's website and the body, without the private ones. `mine` says
	 * whether $actor wrote it.
	 *
	 * The one place that decides this, for the routes and the templates.
	 *
	 * @param array<string,mixed> $stored
	 *
	 * @return array<string,mixed>
	 */
	public function publicItem(string $engagement, array $stored, Actor $actor): array
	{
		$item = [];
		foreach ($this->shownFields($engagement) as $field) {
			if (array_key_exists($field, $stored)) {
				$item[$field] = $stored[$field];
			}
		}

		$item['mine'] = $actor->userId !== ''
			&& ($stored['userId'] ?? '') === $actor->userId
			&& ($stored['userCollection'] ?? '') === $actor->authCollection;

		return $item;
	}

	/** @return list<string> */
	private function shownFields(string $engagement): array
	{
		return $this->shown[$engagement] ??= array_values(array_diff(
			// Kept out of the index, shown on the page: the words, and the
			// website a commenter gave to be shown beside their name.
			array_unique([...$this->schemas->fetchSchemaForCollection($engagement)->listed(), 'website', 'body']),
			self::PRIVATE_FIELDS,
		));
	}

	/** @param array<mixed> $options */
	private static function limit(array $options): int
	{
		$limit = self::whole($options['limit'] ?? null);

		return $limit === null || $limit < 1 ? self::LIMIT_DEFAULT : min($limit, self::LIMIT_MAX);
	}

	private static function whole(mixed $value): ?int
	{
		if (is_int($value)) {
			return $value;
		}

		return is_string($value) && preg_match('/^-?[0-9]{1,9}\z/', $value) === 1 ? (int)$value : null;
	}

	/**
	 * The rating a list of reviews is narrowed to, or null for all of them.
	 * An empty value is no filter: it is what the "all" choice of a form
	 * sends.
	 *
	 * @param array<mixed> $options
	 *
	 * @throws EngagementRefused
	 */
	private static function value(EngagementTarget $target, array $options): ?int
	{
		$given = $options['value'] ?? '';
		if ($given === '') {
			return null;
		}

		$value = self::whole($given);
		if ($target->kind !== EngagementKind::Review || $value === null || $value < 1 || $value > $target->max()) {
			throw new EngagementRefused('Unsupported value.', 400);
		}

		return $value;
	}

	/**
	 * Whether a list with these options starts at the newest item. The
	 * comments widget puts its form at that end, beside where a new comment
	 * lands.
	 *
	 * @param array<mixed> $options
	 *
	 * @throws EngagementRefused
	 */
	public static function newestFirst(EngagementKind $kind, array $options): bool
	{
		return self::sort($kind, $options) === 'created:desc';
	}

	/**
	 * @param array<mixed> $options
	 *
	 * @throws EngagementRefused
	 */
	private static function sort(EngagementKind $kind, array $options): string
	{
		$sort = $options['sort'] ?? '';
		if ($sort === '') {
			return self::DEFAULT_SORT[$kind->value];
		}

		$fields = implode('|', self::SORTS[$kind->value]);
		if (!is_string($sort) || preg_match('/^(' . $fields . ')(?::(asc|desc))?\z/', $sort, $m) !== 1) {
			throw new EngagementRefused('Unsupported sort.', 400);
		}

		return $m[1] . ':' . ($m[2] ?? 'asc');
	}
}
