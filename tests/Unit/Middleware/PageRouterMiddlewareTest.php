<?php

namespace Tests\Unit\Middleware;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use TotalCMS\Domain\Builder\Data\RouteMatch;
use TotalCMS\Domain\Builder\Exception\PageNotFoundException;
use TotalCMS\Domain\Builder\Exception\PageRedirectException;
use TotalCMS\Domain\Builder\Exception\PageResponseException;
use TotalCMS\Domain\Builder\Service\PageInspectorRenderer;
use TotalCMS\Domain\Builder\Service\PageMiddlewareRunner;
use TotalCMS\Domain\Builder\Service\PageReloadInjectorRenderer;
use TotalCMS\Domain\Builder\Service\PageRouter;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Middleware\PageRouterMiddleware;
use Twig\Error\RuntimeError;

#[AllowMockObjectsWithoutExpectations]
final class PageRouterMiddlewareTest extends TestCase
{
	private PageRouterMiddleware $middleware;
	private MockObject $pageRouter;
	private MockObject $twigEngine;
	private Stub $pageMiddlewareRunner;
	private MockObject $pageInspector;
	private MockObject $pageReloadInjector;

	protected function setUp(): void
	{
		$this->pageRouter           = $this->createMock(PageRouter::class);
		$this->twigEngine           = $this->createMock(TwigEngine::class);
		$this->pageMiddlewareRunner = $this->createStub(PageMiddlewareRunner::class);
		$this->pageInspector        = $this->createMock(PageInspectorRenderer::class);
		$this->pageReloadInjector   = $this->createMock(PageReloadInjectorRenderer::class);

		// Default: middleware chain is empty / passes through. Individual
		// tests that care about per-page middleware behavior override this.
		$this->pageMiddlewareRunner->method('run')->willReturn(null);

		// Defaults: both injectors are no-ops (return the body unchanged).
		// Tests that care about injection override these expectations.
		$this->pageInspector->method('maybeInject')
			->willReturnCallback(fn (string $body): string => $body);
		$this->pageReloadInjector->method('maybeInject')
			->willReturnCallback(fn (string $body): string => $body);

		$this->middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$this->pageMiddlewareRunner,
			$this->pageInspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);
	}

	private function loggerFactory(): LoggerFactory
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());

		return $loggerFactory;
	}

	private function createHandler(int $statusCode = 200, string $body = ''): RequestHandlerInterface
	{
		$handler  = $this->createStub(RequestHandlerInterface::class);
		$response = new Response();

		if ($body !== '') {
			$response->getBody()->write($body);
		}

		$handler->method('handle')->willReturn($response->withStatus($statusCode));

		return $handler;
	}

	public function testPassesThroughWhenSlimMatchesRoute(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/api/collections/blog');
		$handler = $this->createHandler(200, '{"collections":[]}');

		$this->pageRouter->expects($this->never())->method('match');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testPassesThroughForUnsupportedMethods(): void
	{
		// PUT/DELETE/etc. have no page semantics — the router never tries to match.
		$request = (new ServerRequestFactory())->createServerRequest('DELETE', '/about');
		$handler = $this->createHandler(404);

		$this->pageRouter->expects($this->never())->method('match');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testHeadRendersBuilderPageLikeGet(): void
	{
		// HTTP requires HEAD wherever GET works. Uptime monitors, link checkers
		// and `curl -I` probe with HEAD, and every builder page used to answer
		// them 404. The server drops the body; status and headers match GET.
		$request = (new ServerRequestFactory())->createServerRequest('HEAD', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about'],
			params: [],
		);
		$this->pageRouter->expects($this->atLeastOnce())->method('match')->with('/about')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html>About</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
	}

	public function testHeadFollowsPageRedirectLikeGet(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('HEAD', '/old');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/old.twig',
			pageData: ['id' => 'old'],
			params: [],
			status: 301,
			redirectTo: '/new',
		);
		$this->pageRouter->method('match')->willReturn($match);

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(301, $response->getStatusCode());
		$this->assertSame('/new', $response->getHeaderLine('Location'));
	}

	public function testHeadWithNoPageMatchUsesFallback404LikeGet(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('HEAD', '/missing');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(null);
		$this->pageRouter->expects($this->once())->method('fallback404')->willReturn(new RouteMatch(
			template: 'pages/not-found.twig',
			pageData: ['id' => 'not-found'],
			params: [],
			status: 404,
		));
		$this->twigEngine->method('render')->willReturn('<html>Custom 404</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testPostToPageRunsMiddlewareAndReturnsShortCircuit(): void
	{
		// A page feature (e.g. Protect's passcode form) POSTs back to the page
		// URL. Slim has no POST route for a builder page, so it 404s; the router
		// must still run the page-middleware chain so the feature can handle the
		// POST (validate the passcode, set a cookie, 302 back).
		$request = (new ServerRequestFactory())->createServerRequest('POST', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about'],
			params: [],
		);
		$this->pageRouter->expects($this->atLeastOnce())->method('match')->with('/about')->willReturn($match);

		$redirect = (new Response())->withStatus(302)->withHeader('Location', '/about');
		$runner   = $this->createStub(PageMiddlewareRunner::class);
		$runner->method('run')->willReturn($redirect);

		// A POST must never render a page body.
		$this->twigEngine->expects($this->never())->method('render');

		$middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$runner,
			$this->pageInspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);

		$response = $middleware->process($request, $handler);

		$this->assertSame(302, $response->getStatusCode());
		$this->assertSame('/about', $response->getHeaderLine('Location'));
	}

	public function testPostToPageWithoutShortCircuitReturns404(): void
	{
		// POST to a page whose middleware doesn't handle it → still a 404. Pages
		// only render on GET; we never render a page body in response to a POST.
		$request = (new ServerRequestFactory())->createServerRequest('POST', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about'],
			params: [],
		);
		$this->pageRouter->method('match')->willReturn($match);
		// Default runner (from setUp) returns null — no short-circuit.

		$this->twigEngine->expects($this->never())->method('render');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testPostWithNoPageMatchDoesNotRenderFallback404(): void
	{
		// The custom 404 page renders HTML — never do that for a POST.
		$request = (new ServerRequestFactory())->createServerRequest('POST', '/nope');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(null);
		$this->pageRouter->expects($this->never())->method('fallback404');
		$this->twigEngine->expects($this->never())->method('render');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testPostToApiPathPassesThroughWithoutMatching(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('POST', '/api/collections/blog');
		$handler = $this->createHandler(404, '{"error":"Not Found"}');

		$this->pageRouter->expects($this->never())->method('match');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testInterceptsGet404AndMatchesBuilderPage(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about', 'title' => 'About Us'],
			params: [],
		);

		$this->pageRouter->expects($this->atLeastOnce())->method('match')->with('/about')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html><body>About Us</body></html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
		$this->assertStringContainsString('About Us', (string)$response->getBody());
	}

	public function testReturns404WhenNoBuilderPageMatches(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/nonexistent');
		$handler = $this->createHandler(404, '{"error":"Not Found"}');

		$this->pageRouter->method('match')->willReturn(null);
		$this->pageRouter->method('fallback404')->willReturn(null);

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testFallsBackToConfigured404PageWhenNoRouteMatches(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/totally-missing');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(null);
		$this->pageRouter->method('fallback404')->willReturn(new RouteMatch(
			template: 'pages/not-found.twig',
			pageData: ['id' => 'not-found', 'title' => '404'],
			params: [],
			status: 404,
		));
		$this->twigEngine->method('render')->willReturn('<html>Custom 404</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertStringContainsString('Custom 404', (string)$response->getBody());
	}

	public function testTemplateNotFoundRendersFallback404InPlace(): void
	{
		// A collection URL matched a draft; the template called cms.notFound().
		// The answer is the 404 page at the visitor's URL with status 404 — no
		// Location header — exactly as if nothing had matched.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/articles/my-draft');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/articles.twig',
			pageData: ['id' => 'my-draft', 'draft' => true],
			params: ['id' => 'my-draft'],
			collection: 'articles',
		));
		$this->pageRouter->expects($this->once())->method('fallback404')->willReturn(new RouteMatch(
			template: 'pages/not-found.twig',
			pageData: ['id' => 'not-found'],
			params: [],
			status: 404,
		));

		// Twig wraps a function's exception in its RuntimeError, once per
		// include level — the middleware must find ours through the chain.
		$wrapped = new RuntimeError('An exception has been thrown during the rendering of a template', -1, null, new RuntimeError('inner', -1, null, new PageNotFoundException()));
		$this->twigEngine->method('render')->willReturnCallback(
			static fn (string $template): string => $template === 'pages/not-found.twig' ? '<html>Custom 404</html>' : throw $wrapped,
		);

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertFalse($response->hasHeader('Location'));
		$this->assertStringContainsString('Custom 404', (string)$response->getBody());
	}

	public function testTemplateResponseAnswersTheRequest(): void
	{
		// protect_page() in a template: its prompt replaces the page, status and all.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/preview');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/preview.twig',
			pageData: ['id' => 'preview'],
		));
		$this->pageRouter->expects($this->never())->method('fallback404');

		$answer = new Response(403);
		$answer->getBody()->write('<form>prompt</form>');
		$this->twigEngine->method('render')->willThrowException(new PageResponseException($answer));

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(403, $response->getStatusCode());
		$this->assertStringContainsString('prompt', (string)$response->getBody());
	}

	public function testTemplateRedirectAnswersWithLocation(): void
	{
		// A forwarding page (a badge link) called cms.redirect(): the answer is
		// the redirect itself, no body, with the query string kept as given.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/badges/davide');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/badge-link.twig',
			pageData: ['id' => 'badge-link'],
			params: ['handle' => 'davide'],
		));
		$this->pageRouter->expects($this->never())->method('fallback404');
		$this->twigEngine->method('render')->willThrowException(new PageRedirectException('/@davide?mtm_campaign=badge'));

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(302, $response->getStatusCode());
		$this->assertSame('/@davide?mtm_campaign=badge', $response->getHeaderLine('Location'));
		$this->assertSame('', (string)$response->getBody());
	}

	public function testTemplateRedirectThroughTwigWrapping(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/old');
		$handler = $this->createHandler(404);

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/old.twig',
			pageData: ['id' => 'old'],
			params: [],
		));
		$wrapped = new RuntimeError('An exception has been thrown during the rendering of a template', -1, null, new RuntimeError('inner', -1, null, new PageRedirectException('https://example.com/new', 301)));
		$this->twigEngine->method('render')->willThrowException($wrapped);

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(301, $response->getStatusCode());
		$this->assertSame('https://example.com/new', $response->getHeaderLine('Location'));
	}

	public function testTemplateNotFoundWithoutFallbackPageReturnsPlain404(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/articles/my-draft');
		$handler = $this->createHandler(404, 'Slim not found');

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/articles.twig',
			pageData: ['id' => 'my-draft'],
			params: [],
			collection: 'articles',
		));
		$this->pageRouter->method('fallback404')->willReturn(null);
		$this->twigEngine->method('render')->willThrowException(new PageNotFoundException());

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertSame('Slim not found', (string)$response->getBody());
	}

	public function testTemplateNotFoundDoesNotLoopWhenThe404PageItselfFails(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/articles/my-draft');
		$handler = $this->createHandler(404, 'Slim not found');

		$this->pageRouter->method('match')->willReturn(new RouteMatch(
			template: 'pages/articles.twig',
			pageData: ['id' => 'my-draft'],
			params: [],
			collection: 'articles',
		));
		$this->pageRouter->expects($this->once())->method('fallback404')->willReturn(new RouteMatch(
			template: 'pages/not-found.twig',
			pageData: ['id' => 'not-found'],
			params: [],
			status: 404,
		));
		// Every render raises not-found, the 404 page's included.
		$this->twigEngine->method('render')->willThrowException(new PageNotFoundException());

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
		$this->assertSame('Slim not found', (string)$response->getBody());
	}

	public function testJsonAcceptHeaderOrFormatParamStillRendersTheTemplate(): void
	{
		// Until 3.6.3 either one returned the matched record as JSON before
		// the template ran — every field, drafts included, no template guard.
		// Record data is the API's job; the page router only renders.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/about?_format=json')
			->withHeader('Accept', 'application/json');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about', 'title' => 'About'],
			params: ['lang' => 'en'],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->expects($this->once())->method('render')->willReturn('<html>About</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
		$this->assertSame('<html>About</html>', (string)$response->getBody());
	}

	public function testRedirectsWhen301WithLocationSet(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/old');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/old.twig',
			pageData: ['id' => 'old'],
			params: [],
			status: 301,
			redirectTo: '/new',
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->expects($this->never())->method('render');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(301, $response->getStatusCode());
		$this->assertSame('/new', $response->getHeaderLine('Location'));
		$this->assertSame('', (string)$response->getBody());
	}

	public function testRedirectsWhen302WithAbsoluteUrl(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/temp-redirect');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/temp.twig',
			pageData: ['id' => 'temp'],
			params: [],
			status: 302,
			redirectTo: 'https://example.com/landing',
		);

		$this->pageRouter->method('match')->willReturn($match);

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(302, $response->getStatusCode());
		$this->assertSame('https://example.com/landing', $response->getHeaderLine('Location'));
	}

	public function testRendersNormallyWhen3xxButNoRedirectTo(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/old');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/old.twig',
			pageData: ['id' => 'old'],
			params: [],
			status: 301,
			redirectTo: '',
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html>old</html>');

		$response = $this->middleware->process($request, $handler);

		// No Location header — falls through to normal render with 301 status.
		// This is the "broken" pre-redirectTo behavior, kept as the fallback.
		$this->assertSame(301, $response->getStatusCode());
		$this->assertSame('', $response->getHeaderLine('Location'));
	}

	public function testIgnoresRedirectToWhenStatusIs2xx(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/page');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/page.twig',
			pageData: ['id' => 'page'],
			params: [],
			status: 200,
			redirectTo: '/should-not-redirect',
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html>page</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertSame('', $response->getHeaderLine('Location'));
	}

	public function testAppliesPageStatusToResponse(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/gone');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/gone.twig',
			pageData: ['id' => 'gone', 'title' => 'Gone'],
			params: [],
			status: 410,
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html>Gone</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(410, $response->getStatusCode());
	}

	public function testReturnsOriginal404WhenRenderFails(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about', 'title' => 'About'],
			params: [],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willThrowException(new \RuntimeException('Template not found'));

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(404, $response->getStatusCode());
	}

	public function testPassesPageDataToTemplate(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/products/widget');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/product.twig',
			pageData: ['id' => 'product', 'title' => 'Product'],
			params: ['id' => 'widget'],
		);

		$this->pageRouter->method('match')->willReturn($match);

		$this->twigEngine->expects($this->once())
			->method('render')
			->with('pages/product.twig', [
				'page'   => ['id' => 'product', 'title' => 'Product'],
				'params' => ['id' => 'widget'],
			])
			->willReturn('<html>Product</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testCollectionMatchExposesObjectVariableNotPage(): void
	{
		// Collection-URL matches render with `object.*` instead of `page.*` —
		// the loaded record is a collection object, not a page record.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/blog/hello');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/blog.twig',
			pageData: ['id' => 'hello', 'title' => 'Hello'],
			params: ['id' => 'hello'],
			collection: 'blog',
		);

		$this->pageRouter->method('match')->willReturn($match);

		$this->twigEngine->expects($this->once())
			->method('render')
			->with('pages/blog.twig', [
				'params' => ['id' => 'hello'],
				'object' => ['id' => 'hello', 'title' => 'Hello'],
			])
			->willReturn('<html>Hello</html>');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
	}

	public function testPassesThroughFor500Errors(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/about');
		$handler = $this->createHandler(500, 'Internal Server Error');

		$this->pageRouter->expects($this->never())->method('match');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(500, $response->getStatusCode());
	}

	/**
	 * Content-Type is auto-detected from the route's file extension. A page
	 * routed at `/robots.txt` serves as text/plain so the rendered output is
	 * treated as a plain-text file by browsers and crawlers.
	 */
	#[DataProvider('contentTypeByExtensionProvider')]
	public function testContentTypeAutoDetectedFromRouteExtension(string $route, string $expectedContentTypeFragment): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', $route);
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/file.twig',
			pageData: ['id' => 'file', 'title' => 'File'],
			params: [],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('rendered');

		$response = $this->middleware->process($request, $handler);

		$this->assertSame(200, $response->getStatusCode());
		$this->assertStringContainsString($expectedContentTypeFragment, $response->getHeaderLine('Content-Type'));
	}

	public function testInjectsInspectorIntoHtmlResponses(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/about');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/about.twig',
			pageData: ['id' => 'about', 'title' => 'About'],
			params: [],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<html><body>hi</body></html>');

		// Override the default no-op stub for this test only.
		$inspector = $this->createMock(PageInspectorRenderer::class);
		$inspector->expects($this->once())
			->method('maybeInject')
			->with('<html><body>hi</body></html>')
			->willReturn('<html><body>hi<!--inspector--></body></html>');

		$middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$this->pageMiddlewareRunner,
			$inspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);

		$response = $middleware->process($request, $handler);

		$this->assertStringContainsString('<!--inspector-->', (string)$response->getBody());
	}

	public function testInjectsInspectorIntoMiddlewareShortCircuitHtmlResponses(): void
	{
		// Regression: when a page feature like ab-split variant B short-circuits
		// the chain with its own Response, the inspector still has to be
		// injected — otherwise the chip would silently disappear for whichever
		// variant skipped the normal render branch.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/contact');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/contact.twig',
			pageData: ['id' => 'contact', 'title' => 'Contact'],
			params: [],
		);

		$shortCircuit = (new Response())
			->withStatus(200)
			->withHeader('Content-Type', 'text/html; charset=utf-8');
		$shortCircuit->getBody()->write('<html><body>variant B</body></html>');

		$runner = $this->createStub(PageMiddlewareRunner::class);
		$runner->method('run')->willReturn($shortCircuit);

		$inspector = $this->createMock(PageInspectorRenderer::class);
		$inspector->expects($this->once())
			->method('maybeInject')
			->with('<html><body>variant B</body></html>')
			->willReturn('<html><body>variant B<!--inspector--></body></html>');

		$this->pageRouter->method('match')->willReturn($match);

		$middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$runner,
			$inspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);

		$response = $middleware->process($request, $handler);

		$this->assertStringContainsString('<!--inspector-->', (string)$response->getBody());
		$this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
	}

	public function testDoesNotInjectInspectorIntoNonHtmlMiddlewareShortCircuitResponses(): void
	{
		// A middleware that short-circuits with a redirect or JSON response
		// must come through verbatim — no inspector injection on those.
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/legacy');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/legacy.twig',
			pageData: ['id' => 'legacy'],
			params: [],
		);

		$shortCircuit = (new Response())
			->withStatus(302)
			->withHeader('Location', '/new-home');

		$runner = $this->createStub(PageMiddlewareRunner::class);
		$runner->method('run')->willReturn($shortCircuit);

		$inspector = $this->createMock(PageInspectorRenderer::class);
		$inspector->expects($this->never())->method('maybeInject');

		$this->pageRouter->method('match')->willReturn($match);

		$middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$runner,
			$inspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);

		$response = $middleware->process($request, $handler);

		$this->assertSame(302, $response->getStatusCode());
		$this->assertSame('/new-home', $response->getHeaderLine('Location'));
	}

	public function testSkipsInspectorForNonHtmlContentTypes(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/sitemap.xml');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/sitemap.twig',
			pageData: ['id' => 'sitemap'],
			params: [],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<urlset></urlset>');

		$inspector = $this->createMock(PageInspectorRenderer::class);
		$inspector->expects($this->never())->method('maybeInject');

		$middleware = new PageRouterMiddleware(
			$this->pageRouter,
			$this->twigEngine,
			$this->pageMiddlewareRunner,
			$inspector,
			$this->pageReloadInjector,
			$this->loggerFactory(),
		);

		$middleware->process($request, $handler);
	}

	/** @return array<string,array{string,string}> */
	/**
	 * The Page Inspector overlay and live-reload snippet are injected only into
	 * text/html responses. Before `/changelog/rss` resolved to application/rss+xml
	 * it fell through to the HTML default, so an admin fetching their own feed got
	 * the overlay markup spliced into the XML.
	 */
	public function testSkipsInspectorForExtensionlessRssRoute(): void
	{
		$request = (new ServerRequestFactory())->createServerRequest('GET', '/changelog/rss');
		$handler = $this->createHandler(404);

		$match = new RouteMatch(
			template: 'pages/feed.twig',
			pageData: ['id' => 'changelog-rss', 'title' => 'Feed'],
			params: [],
		);

		$this->pageRouter->method('match')->willReturn($match);
		$this->twigEngine->method('render')->willReturn('<rss></rss>');

		$this->pageInspector->expects($this->never())->method('maybeInject');
		$this->pageReloadInjector->expects($this->never())->method('maybeInject');

		$response = $this->middleware->process($request, $handler);

		$this->assertStringContainsString('application/rss+xml', $response->getHeaderLine('Content-Type'));
	}

	public static function contentTypeByExtensionProvider(): array
	{
		return [
			'plain text (robots.txt)'            => ['/robots.txt', 'text/plain'],
			'plain text (llms.txt)'              => ['/llms.txt', 'text/plain'],
			'XML (sitemap.xml)'                  => ['/sitemap.xml', 'application/xml'],
			'JSON'                               => ['/manifest.json', 'application/json'],
			'CSS'                                => ['/style.css', 'text/css'],
			'JavaScript'                         => ['/script.js', 'application/javascript'],
			'Markdown'                           => ['/notes.md', 'text/markdown'],
			'unknown extension defaults to HTML' => ['/about', 'text/html'],
			'no extension defaults to HTML'      => ['/blog/post', 'text/html'],
			// A feed route is conventionally written without an extension, and
			// an RSS document served as text/html gets the Page Inspector
			// injected into it (see testSkipsInspectorForExtensionlessRssRoute).
			'bare rss segment'                   => ['/changelog/rss', 'application/rss+xml'],
			'bare rss segment at the root'       => ['/rss', 'application/rss+xml'],
			'rss extension still works'          => ['/changelog/feed.rss', 'application/rss+xml'],
			// Only an exact `rss` segment counts — a page whose name merely
			// starts with rss is still a page.
			'rss- prefix stays HTML'             => ['/rss-help', 'text/html'],
			'rss as a word fragment stays HTML'  => ['/crossroads', 'text/html'],
			// The rule is deliberately narrow: other map keys are not matched
			// as bare segments, because /docs/css and /support/txt are far more
			// likely to be pages than files.
			'bare css segment stays HTML'        => ['/docs/css', 'text/html'],
			'bare json segment stays HTML'       => ['/data/json', 'text/html'],
		];
	}
}
