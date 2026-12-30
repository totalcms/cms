<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Builder\Data;

/**
 * A Site Builder page record.
 *
 * @SuppressWarnings("PHPMD.TooManyFields") One field per builder-page schema property; the class mirrors the stored record.
 */
readonly class PageData
{
	public string $id;
	public string $title;
	public string $route;
	public string $template;
	public bool $draft;
	public bool $nav;
	public bool $sitemap;
	public string $changeFrequency;
	public float $priority;
	public int $status;
	public string $redirectTo;

	/** @var array<string,mixed> */
	public array $data;

	/** @var array<string,mixed> The seo card (title, description, image, canonical, noindex, nofollow, jsonldType) */
	public array $seo;

	/** @var list<string> Names of page-middleware to run before render */
	public array $middleware;

	/** @var list<string> Access group ids — restricts the `auth` middleware. Empty = any login. */
	public array $accessGroups;

	/** Auth collection a signed-out visitor signs in to under the `auth` middleware. Empty = the default login. */
	public string $accessCollection;

	/**
	 * Page hierarchy and ordering live in the order file (.order.json) — not
	 * here. PageData carries page CONTENT only.
	 *
	 * @param array<string,mixed> $data
	 */
	public function __construct(array $data)
	{
		$this->id               = (string)($data['id'] ?? '');
		$this->title            = (string)($data['title'] ?? '');
		$this->route            = (string)($data['route'] ?? '');
		$this->template         = (string)($data['template'] ?? '');
		$this->draft            = (bool)($data['draft'] ?? false);
		$this->nav              = (bool)($data['nav'] ?? true);
		$this->sitemap          = (bool)($data['sitemap'] ?? true);
		$this->changeFrequency  = (string)($data['changeFrequency'] ?? '');
		$this->priority         = (float)($data['priority'] ?? 0);
		$this->status           = $this->parseStatus($data['status'] ?? null);
		$this->redirectTo       = (string)($data['redirectTo'] ?? '');
		$this->data             = $this->parseData($data['data'] ?? null);
		$this->seo              = is_array($data['seo'] ?? null) ? $data['seo'] : [];
		$this->middleware       = $this->parseStringList($data['middleware'] ?? null);
		$this->accessGroups     = $this->parseStringList($data['accessGroups'] ?? null);
		$this->accessCollection = (string)($data['accessCollection'] ?? '');
	}

	/**
	 * Coerce the page-level HTTP status code, defaulting to 200. Out-of-range
	 * (non-3xx-or-larger) values are clamped to 200 so a malformed record
	 * cannot make a page silently disappear behind an unknown status.
	 */
	private function parseStatus(mixed $raw): int
	{
		$status = (int)($raw ?? 200);

		return ($status >= 100 && $status <= 599) ? $status : 200;
	}

	/**
	 * Decode the page-level `data` field. Accepts a JSON string (from storage)
	 * or an already-decoded array (from tests / programmatic construction).
	 * Invalid or non-object JSON falls back to an empty array.
	 *
	 * @return array<string,mixed>
	 */
	private function parseData(mixed $raw): array
	{
		if (is_array($raw)) {
			/** @var array<string,mixed> $raw */
			return $raw;
		}

		if (!is_string($raw) || trim($raw) === '') {
			return [];
		}

		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * Coerce a string-list field (`middleware`, `accessGroups`). Accepts a
	 * JSON-encoded array (from checklist / list form widgets), a plain
	 * PHP array, or a comma-separated string fallback. Empty/non-string
	 * entries are dropped so a malformed value can't inject garbage downstream.
	 *
	 * @return list<string>
	 */
	private function parseStringList(mixed $raw): array
	{
		if ($raw === null || $raw === '') {
			return [];
		}

		// Form widgets serialize to a JSON array; some legacy inputs may
		// still arrive as a comma-separated string.
		if (is_string($raw)) {
			$trimmed = trim($raw);
			if ($trimmed !== '' && $trimmed[0] === '[') {
				$decoded = json_decode($trimmed, true);
				$raw     = is_array($decoded) ? $decoded : [];
			} else {
				$raw = array_map(trim(...), explode(',', $trimmed));
			}
		}

		if (!is_array($raw)) {
			return [];
		}

		$names = [];
		foreach ($raw as $entry) {
			if (!is_string($entry)) {
				continue;
			}
			$entry = trim($entry);
			if ($entry !== '') {
				$names[] = $entry;
			}
		}

		return $names;
	}

	public function isPublished(): bool
	{
		return !$this->draft;
	}

	/**
	 * The Twig name of a page's template. A page stores the short name its
	 * template select writes (`pay`, `account/order`); the file is
	 * `pages/{name}.twig`. Empty for a page with no template.
	 */
	public static function templatePath(string $template): string
	{
		return $template === '' ? '' : 'pages/' . $template . '.twig';
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id'               => $this->id,
			'title'            => $this->title,
			'route'            => $this->route,
			'template'         => $this->template,
			'draft'            => $this->draft,
			'nav'              => $this->nav,
			'sitemap'          => $this->sitemap,
			'changeFrequency'  => $this->changeFrequency,
			'priority'         => $this->priority,
			'status'           => $this->status,
			'redirectTo'       => $this->redirectTo,
			'data'             => $this->data,
			'seo'              => $this->seo,
			'middleware'       => $this->middleware,
			'accessGroups'     => $this->accessGroups,
			'accessCollection' => $this->accessCollection,
		];
	}
}
