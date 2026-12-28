<?php

declare(strict_types=1);

namespace TotalCMS\Action\Engagement;

use Odan\Session\SessionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Engagement\Data\ResponseFlash;
use TotalCMS\Domain\Engagement\Exception\Refusal;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

/**
 * Answers a rating or comment request in the caller's own terms:
 *
 * - an HTMX form gets the widget again, to swap in place of the old one;
 * - a script gets JSON;
 * - a plain form gets a redirect back to the page it was on.
 *
 * A refusal follows the same three shapes. The widget is given the reason
 * and answers 200, so HTMX swaps it in; a script that needs the status reads
 * `X-Response-Error`. A plain form finds the reason on the page it returns
 * to, the next time a widget is shown.
 */
final readonly class EngagementResponder
{
	/** Refusals with nothing to show a widget for: nobody signed in, nothing there. */
	private const array BARE = [401, 404];

	public function __construct(
		private JsonRenderer $json,
		private SessionInterface $session,
		private Config $config,
	) {
	}

	/**
	 * @param array<string,mixed> $json   what a script is told
	 * @param string              $notice something a person should be told, such as that their comment waits
	 *                                    for approval: given to the widget as `notice`, and kept for the page a
	 *                                    plain form returns to
	 * @param array<string,mixed> $state  what else the widget is given
	 */
	public function respond(ServerRequestInterface $request, ResponseInterface $response, array $json, WidgetReply $widget, string $notice = '', array $state = []): ResponseInterface
	{
		if ($this->isHtmx($request)) {
			return $this->html($response, ($widget->render)(['notice' => $notice] + $state));
		}
		if ($this->wantsJson($request)) {
			return $this->json->json($response, $json);
		}
		if ($notice !== '') {
			$this->session->getFlash()->add(ResponseFlash::notice($widget->kind, $widget->collection, $widget->id), $notice);
		}

		return $response->withStatus(303)->withHeader('Location', $this->back($request));
	}

	/**
	 * A refusal: the widget with the reason for an HTMX form, JSON for a
	 * script, and for a plain form the reason kept for the page it returns to.
	 */
	public function refuse(ServerRequestInterface $request, ResponseInterface $response, Refusal $refusal, WidgetReply $widget): ResponseInterface
	{
		$status  = $refusal->status();
		$message = $refusal->getMessage();

		if ($this->isHtmx($request)) {
			$html = in_array($status, self::BARE, true) ? '' : ($widget->render)(['error' => $message]);

			return $html === ''
				? $this->fragment($response, $refusal)
				: $this->html($response, $html)->withHeader('X-Response-Error', (string)$status);
		}
		if ($this->wantsJson($request)) {
			return $this->json->json($response, ['error' => ['message' => $message]], $status);
		}

		$this->session->getFlash()->add(ResponseFlash::error($widget->kind, $widget->collection, $widget->id), $message);

		return $response->withStatus(303)->withHeader('Location', $this->back($request));
	}

	/**
	 * A refusal with no widget to show it in: JSON for a script, a small
	 * error fragment for an HTMX request, each with the refusal's status.
	 */
	public function error(ServerRequestInterface $request, ResponseInterface $response, Refusal $refusal): ResponseInterface
	{
		if ($this->isHtmx($request)) {
			return $this->fragment($response, $refusal);
		}

		return $this->json->json($response, ['error' => ['message' => $refusal->getMessage()]], $refusal->status());
	}

	/** Whether the request came from HTMX. */
	public function isHtmx(ServerRequestInterface $request): bool
	{
		return $request->getHeaderLine('HX-Request') === 'true';
	}

	private function fragment(ResponseInterface $response, Refusal $refusal): ResponseInterface
	{
		$response->getBody()->write(sprintf(
			'<div class="cms-error cms-error-%d" role="alert">%s</div>',
			$refusal->status(),
			htmlspecialchars($refusal->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
		));

		return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withStatus($refusal->status());
	}

	/**
	 * The request body as a form or a JSON client sent it.
	 *
	 * @return array<mixed>
	 */
	public function body(ServerRequestInterface $request): array
	{
		$body = $request->getParsedBody();

		return is_array($body) ? $body : [];
	}

	/** Whether the caller is a script that reads JSON, not a page. */
	private function wantsJson(ServerRequestInterface $request): bool
	{
		return $request->getMethod() === 'GET'
			|| str_contains($request->getHeaderLine('Accept'), 'application/json')
			|| str_contains($request->getHeaderLine('Content-Type'), 'application/json');
	}

	private function html(ResponseInterface $response, string $html): ResponseInterface
	{
		$response->getBody()->write($html);

		return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
	}

	/**
	 * Where a plain form came from, if that is a page of this site. Anything
	 * else goes to the home page: a redirect must never leave the site.
	 */
	private function back(ServerRequestInterface $request): string
	{
		$referer = $request->getHeaderLine('Referer');
		$from    = parse_url($referer);
		$host    = is_array($from) && in_array($from['scheme'] ?? '', ['http', 'https'], true) ? strtolower($from['host'] ?? '') : '';

		// The same two hosts the CSRF check trusts: the site's own domain and
		// the host this request came to.
		$ours = array_filter([
			strtolower((string)parse_url('//' . $this->config->domain, PHP_URL_HOST)),
			strtolower($request->getUri()->getHost()),
		]);

		return $host !== '' && in_array($host, $ours, true) ? $referer : '/';
	}
}
