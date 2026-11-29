<?php

declare(strict_types=1);

namespace TotalCMS\Bundled\Protect;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Builder\Data\PageData;
use TotalCMS\Domain\Builder\Exception\PageResponseException;
use TotalCMS\Domain\Builder\PageMiddleware\PageMiddlewareInterface;
use TotalCMS\TotalCMS;

/**
 * Gate a page behind a numeric passcode. Visitors who enter the correct
 * code get a cookie so they aren't prompted again.
 *
 * Per-page configuration lives in the page's `data` JSON blob:
 *
 *     {
 *       "passcode":     "8675",
 *       "promptTitle":  "Enter passcode to view",
 *       "protectScope": "client-preview"
 *     }
 *
 * Cookie: `tcms_protect_<scope>=<hmac>`, lifetime configurable (default 7 days).
 *
 * The `scope` is the page's own id by default, so each page is gated
 * independently. Set a shared `protectScope` group id on several pages to let
 * one passcode unlock the whole group from a single cookie — enter the code on
 * any page in the group, the rest unlock too (they must share the passcode).
 *
 * The HMAC uses a per-install secret (32 random bytes stored in
 * `.system/extension-data/totalcms/protect/secret`) so cookie values are bound to this
 * installation and cannot be computed from public information alone.
 * The message is `<scope>:passcode` so a valid cookie for one scope
 * cannot be replayed against a different one.
 *
 * Logging out expires every one of these cookies (AuthLogoutAction), so
 * `cms.auth.logout()` locks the pages again. Keep the prefix in step with it.
 *
 * Attaching this middleware to a page is what gates it. A passcode is an
 * optional unlock code, NOT a required on-switch: with no passcode configured
 * the page fails CLOSED (the public sees the prompt but can never enter a code
 * that doesn't exist — effectively operators-only). Logged-in operators always
 * bypass the gate to preview the page, the same way the Maintenance extension
 * behaves.
 */
class ProtectMiddleware implements PageMiddlewareInterface
{
	public const COOKIE_PREFIX    = 'tcms_protect_';
	public const COOKIE_TTL       = 7 * 86400;
	public const GLOBAL_SCOPE_KEY = 'global';

	/**
	 * @param \Closure(): bool|null $isAdmin
	 *        Returns true when an admin/operator is logged in, so they preview the
	 *        page instead of the gate. Front-end members (public registration) do
	 *        not count. Null means "no one bypasses" (safe default).
	 * @param int $cookieTtl
	 *        How long (in seconds) the unlock cookie lasts. `0` or less makes it a
	 *        session cookie that the browser drops when it closes.
	 * @param bool $globalScope
	 *        Site-wide mode: every protected page shares one scope cookie and the
	 *        default passcode, so a single code unlocks the whole site. Per-page
	 *        passcodes and `protectScope` groups are ignored while this is on.
	 * @param string $headerHtml
	 *        HTML shown above the form, inside the box. Added unescaped: only an
	 *        admin can save extension settings, the same trust as a template.
	 * @param string $footerHtml
	 *        HTML shown at the bottom of the page, below the box. Added unescaped.
	 */
	public function __construct(
		private readonly string $secret,
		private readonly string $defaultPasscode = '',
		private readonly string $defaultPromptTitle = 'Enter passcode to view',
		private readonly ?\Closure $isAdmin = null,
		private readonly int $cookieTtl = self::COOKIE_TTL,
		private readonly bool $globalScope = false,
		private readonly string $headerHtml = '',
		private readonly string $footerHtml = '',
	) {
	}

	#[\Override]
	public function handle(ServerRequestInterface $request, PageData $page): ?ResponseInterface
	{
		// Logged-in operators preview the page instead of the gate, like Maintenance.
		if ($this->isAdmin()) {
			return null;
		}

		$passcode = $this->passcode($page);

		// Attached but no passcode configured: fail closed. There is no valid code
		// to enter, so the public is blocked while operators (above) still preview.
		if ($passcode === '') {
			return $this->renderPrompt($page, false);
		}

		$key = $this->scopeKey($page);

		if ($this->hasCookie($request, $key, $passcode)) {
			return null;
		}

		if ($request->getMethod() === 'POST') {
			return $this->handleSubmit($request, $page, $key, $passcode);
		}

		return $this->renderPrompt($page, false);
	}

	/**
	 * Gate a page with no builder-pages record, which is what the `protect_page()`
	 * Twig function runs on a Stacks page. The options are the Page Data keys
	 * (`passcode`, `promptTitle`, `protectScope`) and the page's id comes from its
	 * URL, so this is the same gate as ticking the feature on a page.
	 *
	 * The prompt comes back as a PageResponseException, which replaces the page
	 * being rendered. Returning means the visitor is through. Stacks preview has
	 * no session to log in to, so it shows the page.
	 *
	 * @param array<string,mixed> $options
	 *
	 * @throws PageResponseException when the visitor gets the prompt or the redirect
	 */
	public function gate(ServerRequestInterface $request, array $options = []): void
	{
		if (TotalCMS::isPreview()) {
			return;
		}

		$this->preventCaching();

		// `{passcode: 8675}` in Twig is a number; stringConfig() would drop it and
		// quietly fall back to the default passcode.
		if (is_int($options['passcode'] ?? null)) {
			$options['passcode'] = (string)$options['passcode'];
		}

		$page     = new PageData(['id' => $this->pathKey($request), 'data' => $options]);
		$response = $this->handle($request, $page);

		if ($response instanceof ResponseInterface) {
			throw new PageResponseException($response);
		}
	}

	/**
	 * A shared cache must not hand an unlocked page, or the prompt, to the next
	 * visitor. The cookie decides who sees what, and caches don't vary on it.
	 */
	private function preventCaching(): void
	{
		if (!headers_sent()) {
			header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
		}
	}

	/**
	 * A cookie-safe page id from the URL. `/clients/index.php` and `/clients/` are
	 * one page, so they share a key.
	 */
	private function pathKey(ServerRequestInterface $request): string
	{
		$path = (string)preg_replace('#/index\.[a-z0-9]+$#i', '/', $request->getUri()->getPath());
		$key  = trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $path), '-');

		return $key !== '' ? $key : 'home';
	}

	/**
	 * The effective passcode. Site-wide mode always uses the extension default
	 * (one code for the whole site); otherwise a page's own passcode wins, falling
	 * back to the default.
	 */
	private function passcode(PageData $page): string
	{
		if ($this->globalScope) {
			return $this->defaultPasscode;
		}

		return $this->stringConfig($page, 'passcode') ?: $this->defaultPasscode;
	}

	/**
	 * The cookie scope. In site-wide mode every page shares one fixed scope, so a
	 * single cookie unlocks the whole site. Otherwise, when a page sets a
	 * `protectScope` group id, every page in that group shares one unlock cookie —
	 * enter the passcode once, unlock them all (provided they share the same
	 * passcode). Without a scope it falls back to the page's own id, so each page
	 * is gated independently (the default).
	 *
	 * The scope is reduced to a cookie-name-safe token; an empty result (e.g. a
	 * scope of only spaces/symbols) falls back to the page id.
	 */
	private function scopeKey(PageData $page): string
	{
		if ($this->globalScope) {
			return self::GLOBAL_SCOPE_KEY;
		}

		$scope = (string)preg_replace('/[^A-Za-z0-9_-]/', '', $this->stringConfig($page, 'protectScope'));

		return $scope !== '' ? $scope : $page->id;
	}

	private function isAdmin(): bool
	{
		return $this->isAdmin instanceof \Closure && ($this->isAdmin)() === true;
	}

	private function handleSubmit(
		ServerRequestInterface $request,
		PageData $page,
		string $key,
		string $passcode,
	): ResponseInterface {
		$body  = $request->getParsedBody();
		$input = is_array($body) ? trim((string)($body['passcode'] ?? '')) : '';

		if ($input === $passcode) {
			$cookie = $this->cookie($request, $key, $passcode);
			$uri    = $request->getUri();
			$query  = $uri->getQuery();

			return (new Psr17Factory())->createResponse(302)
				->withHeader('Location', $uri->getPath() . ($query !== '' ? '?' . $query : ''))
				->withHeader('Set-Cookie', $cookie);
		}

		return $this->renderPrompt($page, true);
	}

	private function hasCookie(ServerRequestInterface $request, string $key, string $passcode): bool
	{
		$cookies  = $request->getCookieParams();
		$existing = $cookies[self::COOKIE_PREFIX . $key] ?? null;

		if (!is_string($existing) || $existing === '') {
			return false;
		}

		return hash_equals($this->hmac($key, $passcode), $existing);
	}

	/**
	 * Compute the HMAC for a (scope key, passcode) pair.
	 *
	 * Key:     per-install secret (loaded from .system/extension-data/totalcms/protect/secret)
	 * Message: "<key>:passcode" — binds the token to both the scope (the page's
	 *          own id, or a shared `protectScope` group) and the correct passcode.
	 *          A cookie for one scope cannot be replayed against a different one.
	 */
	private function hmac(string $key, string $passcode): string
	{
		return hash_hmac('sha256', $key . ':' . $passcode, $this->secret);
	}

	private function cookie(ServerRequestInterface $request, string $key, string $passcode): string
	{
		$isHttps = $request->getUri()->getScheme() === 'https';
		$secure  = $isHttps ? '; Secure' : '';

		// A non-positive TTL means a session cookie: omit Expires so the browser
		// drops it when it closes. Otherwise expire it $cookieTtl seconds out.
		$expires = $this->cookieTtl > 0
			? '; Expires=' . gmdate('D, d M Y H:i:s T', time() + $this->cookieTtl)
			: '';

		return sprintf(
			'%s%s=%s%s; Path=/; SameSite=Lax; HttpOnly%s',
			self::COOKIE_PREFIX,
			$key,
			$this->hmac($key, $passcode),
			$expires,
			$secure,
		);
	}

	private function renderPrompt(PageData $page, bool $error): ResponseInterface
	{
		$rawTitle = $this->stringConfig($page, 'promptTitle') ?: $this->defaultPromptTitle;
		$title    = htmlspecialchars($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$message  = $error ? '<p class="tcms-protect-error">Incorrect passcode.</p>' : '';
		// Settings, Page Data and Twig all accept any text, so the field follows
		// the code it checks: a number pad and digit-only pattern for a numeric
		// code, a plain text field otherwise. An unset code keeps the number pad.
		$passcode = $this->passcode($page);
		$numeric  = $passcode === '' || ctype_digit($passcode);
		$keypad   = $numeric ? ' inputmode="numeric" pattern="[0-9]*"' : '';
		$hint     = $numeric ? '0000' : 'Passcode';
		$header   = trim($this->headerHtml) !== '' ? '<div class="tcms-protect-header">' . $this->headerHtml . '</div>' : '';
		$footer   = trim($this->footerHtml) !== '' ? '<footer class="tcms-protect-footer">' . $this->footerHtml . '</footer>' : '';

		$html = <<<HTML
		<!DOCTYPE html>
		<html lang="en">
		<head>
		<meta charset="utf-8">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<meta name="robots" content="noindex, nofollow">
		<title>{$title}</title>
		<style>
		*{margin:0;padding:0;box-sizing:border-box}
		body{font-family:system-ui,-apple-system,sans-serif;display:flex;flex-direction:column;min-height:100vh;background:#f5f5f5;color:#333}
		.tcms-protect{text-align:center;padding:2rem;max-width:360px;margin:auto}
		.tcms-protect-header{margin-bottom:1.5rem}
		.tcms-protect-footer{text-align:center;padding:1rem;font-size:.875rem}
		.tcms-protect h1{font-size:1.25rem;font-weight:600;margin-bottom:1.5rem}
		.tcms-protect form{display:flex;flex-direction:column;gap:.75rem}
		.tcms-protect input[type="text"]{font-size:1.5rem;text-align:center;letter-spacing:.5em;padding:.75rem 1rem;border:2px solid #ddd;border-radius:8px;outline:none;font-variant-numeric:tabular-nums}
		.tcms-protect input[type="text"]:focus{border-color:#666}
		.tcms-protect button{padding:.75rem 1.5rem;background:#333;color:#fff;border:none;border-radius:8px;font-size:1rem;cursor:pointer}
		.tcms-protect button:hover{background:#555}
		.tcms-protect-error{color:#c0392b;font-size:.875rem;margin-bottom:.5rem}
		</style>
		</head>
		<body>
		<div class="tcms-protect">
		{$header}
		<h1>{$title}</h1>
		{$message}
		<form method="post">
		<input type="text" name="passcode"{$keypad} autocomplete="off" placeholder="{$hint}" required autofocus>
		<button type="submit">Submit</button>
		</form>
		</div>
		{$footer}
		</body>
		</html>
		HTML;

		$psr17 = new Psr17Factory();

		return $psr17->createResponse(403)
			->withHeader('Content-Type', 'text/html; charset=utf-8')
			->withBody($psr17->createStream($html));
	}

	private function stringConfig(PageData $page, string $key): string
	{
		$value = $page->data[$key] ?? '';

		return is_string($value) ? trim($value) : '';
	}
}
