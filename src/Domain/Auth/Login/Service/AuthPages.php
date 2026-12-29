<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Login\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Support\Config;
use TotalCMS\Support\SameOriginRedirect;

/**
 * The site's own page for a step of signing in, when an auth collection names
 * one (`loginPage`, `forgotPasswordPage`, `resetPasswordPage`).
 *
 * The built-in pages ask here and send the visitor on, so every link, email
 * and redirect keeps pointing at the built-in address and still ends on the
 * branded page. '' means there is none: show the built-in page.
 *
 * The default auth collection is where admins sign in, and a custom page can
 * break. Its pages are the site's only for a visitor who brings a return
 * address on the site, as a protected page or a form on a site page gives
 * one. Anyone else keeps the built-in pages: opening `/admin/login`, and the
 * forgot password link there, is always the way back in.
 */
readonly class AuthPages
{
	public function __construct(
		private Config $config,
		private CollectionFetcher $collectionFetcher,
	) {
	}

	/** @param array<string,string> $query added to the page's address; empty values are left out */
	public function login(string $collection, array $query = []): string
	{
		$page = $this->pageFor($collection, 'loginPage', $query);

		if ($page !== '' && self::loops($page, $query['redirect'] ?? '')) {
			return '';
		}

		return self::withQuery($page, $query);
	}

	/** @param array<string,string> $query added to the page's address; empty values are left out */
	public function forgotPassword(string $collection, array $query = []): string
	{
		return self::withQuery($this->pageFor($collection, 'forgotPasswordPage', $query), $query);
	}

	/** @param array<string,string> $query added to the page's address; empty values are left out */
	public function resetPassword(string $collection, array $query = []): string
	{
		return self::withQuery($this->pageFor($collection, 'resetPasswordPage', $query), $query);
	}

	/**
	 * The return address for a form on one of the site's pages whose template
	 * gives none: the default collection's login page. A visitor who opened
	 * the page directly brings no return address, and without one the next
	 * step would be a built-in page. It is also where a reset should end.
	 *
	 * '' when it is not needed: another collection, a built-in page, or no
	 * login page set.
	 */
	public function siteReturn(string $collection, string $onPage): string
	{
		if (!$this->isDefault($collection) || $onPage === '' || $this->inAdmin($onPage)) {
			return '';
		}

		return $this->page($this->defaultCollection(), 'loginPage');
	}

	/** The default auth collection, which a login address names by leaving the collection out. */
	public function isDefault(string $collection): bool
	{
		return $collection === '' || $collection === $this->defaultCollection();
	}

	/**
	 * What a reset link carries from step to step besides its token: the
	 * collection it was made for, so an expired link (whose token says nothing
	 * any more) still leads to the right form, and where the visitor started.
	 * It arrives from outside, so only a plain id and a same-site address
	 * survive.
	 *
	 * @param array<mixed> $input a query or a form body
	 *
	 * @return array{collection: string, redirect: string}
	 */
	public static function carried(array $input, string $requestHost): array
	{
		$collection = is_string($input['collection'] ?? null) ? $input['collection'] : '';
		$redirect   = is_string($input['redirect'] ?? null) ? $input['redirect'] : '';

		return [
			'collection' => preg_match('/^[A-Za-z0-9_-]+$/D', $collection) === 1 ? $collection : '',
			'redirect'   => SameOriginRedirect::resolve($redirect, $requestHost, ''),
		];
	}

	public function defaultCollection(): string
	{
		return (string)($this->config->auth['collection'] ?? 'auth');
	}

	/**
	 * The configured page for this visitor. The default collection's is only
	 * for one who started on the site.
	 *
	 * @param array<string,string> $query
	 */
	private function pageFor(string $collection, string $setting, array $query): string
	{
		if (!$this->isDefault($collection)) {
			return $this->page($collection, $setting);
		}

		$redirect = $query['redirect'] ?? '';

		return $redirect === '' || $this->inAdmin($redirect) ? '' : $this->page($this->defaultCollection(), $setting);
	}

	/** The configured page: a path on this site that is not a built-in page itself. */
	private function page(string $collection, string $setting): string
	{
		try {
			$data = $this->collectionFetcher->fetchCollection($collection);
		} catch (\Throwable) {
			return '';
		}

		$page = $data instanceof CollectionData ? $data->{$setting} : '';
		if (!str_starts_with($page, '/') || $this->inAdmin($page)) {
			return '';
		}

		return SameOriginRedirect::resolve($page, '', '');
	}

	/** Whether an address is the admin or a page in it, the built-in auth pages included. */
	private function inAdmin(string $url): bool
	{
		$admin = rtrim($this->config->api, '/') . '/admin';
		$path  = self::path($url);

		return $path === $admin || str_starts_with($path, $admin . '/');
	}

	/** @param array<string,string> $query empty values are left out */
	public static function withQuery(string $page, array $query): string
	{
		$query = array_filter($query, static fn (string $value): bool => $value !== '');
		if ($page === '' || $query === []) {
			return $page;
		}

		return $page . (str_contains($page, '?') ? '&' : '?') . http_build_query($query);
	}

	/**
	 * Whether the login page keeps sending the visitor back here because it
	 * needs a login itself. Each round puts the page's address inside its own
	 * `redirect`. Finding it there once is normal: a login form returns to its
	 * own page unless told otherwise.
	 */
	private static function loops(string $page, string $redirect): bool
	{
		parse_str((string)parse_url($redirect, PHP_URL_QUERY), $inner);
		$inner = $inner['redirect'] ?? '';

		return is_string($inner) && self::path($redirect) === self::path($page) && self::path($inner) === self::path($page);
	}

	private static function path(string $url): string
	{
		return rtrim((string)parse_url($url, PHP_URL_PATH), '/');
	}
}
