<?php

namespace Tests\Unit\Domain\Twig\Adapter;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\DataView\Service\DataViewQueryService;
use TotalCMS\Domain\Index\Service\IndexQueryService;
use TotalCMS\Domain\Query\Data\QueryResult;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Twig\Adapter\DataTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\MediaTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\RenderTwigAdapter;
use TotalCMS\Domain\Twig\Service\GridRenderer;
use TotalCMS\Domain\Twig\Service\HtmxRenderer;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class RenderTwigAdapterTest extends TestCase
{
	private MockObject&HtmxRenderer $htmxRenderer;
	private MockObject&IndexQueryService $indexQueryService;
	private MockObject&DataViewQueryService $dataViewQueryService;
	private RenderTwigAdapter $adapter;

	protected function setUp(): void
	{
		$this->htmxRenderer         = $this->createMock(HtmxRenderer::class);
		$this->indexQueryService    = $this->createMock(IndexQueryService::class);
		$this->dataViewQueryService = $this->createMock(DataViewQueryService::class);

		$config      = $this->createStub(Config::class);
		$config->api = '';

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		$this->adapter = buildRenderTwigAdapter(
			$this->htmxRenderer,
			$config,
			$this->createStub(DataTwigAdapter::class),
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
			indexQueryService: $this->indexQueryService,
			dataViewQueryServiceFactory: fn (): Stub => $this->dataViewQueryService,
		);
	}

	// --- server-rendered first page (load: true) ---

	/**
	 * `template: 'myblog'` must reach the Twig loader as
	 * `templates/myblog.twig` — user templates live in the `templates` builder
	 * category, and the loader roots are the builder read layers.
	 *
	 * Regression: this rendered `myblog.twig`, which resolved to
	 * `builder/myblog.twig` and blew up with "Unable to find template" on every
	 * site upgraded past the 3.5 migration that moved templates into
	 * `builder/templates/`.
	 */
	public function testFirstPageRendersFromTheTemplatesCategory(): void
	{
		$this->assertFirstPageRendersAs('myblog', 'templates/myblog.twig');
	}

	public function testFirstPageAcceptsAFolderedId(): void
	{
		$this->assertFirstPageRendersAs('blog/card.twig', 'templates/blog/card.twig');
	}

	public function testFirstPageDoesNotDoubleTheCategory(): void
	{
		$this->assertFirstPageRendersAs('templates/myblog', 'templates/myblog.twig');
	}

	private function assertFirstPageRendersAs(string $given, string $expected): void
	{
		$twigEngine = $this->createMock(TwigEngine::class);
		$twigEngine->expects($this->once())
			->method('render')
			->with($expected, $this->anything())
			->willReturn('<article></article>');

		$this->indexQueryService
			->method('query')
			->willReturn(new QueryResult([['id' => 'post-1']], 1, 0, 1));

		$adapter = $this->makeAdapterWithTwig($twigEngine);
		$adapter->loadMore('blog', ['template' => $given, 'load' => true, 'limit' => 1]);
	}

	private function makeAdapterWithTwig(TwigEngine $twigEngine): RenderTwigAdapter
	{
		$config      = $this->createStub(Config::class);
		$config->api = '';

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		return buildRenderTwigAdapter(
			$this->htmxRenderer,
			$config,
			$this->createStub(DataTwigAdapter::class),
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
			twigEngineFactory: fn (): TwigEngine => $twigEngine,
			indexQueryService: $this->indexQueryService,
			dataViewQueryServiceFactory: fn (): Stub => $this->dataViewQueryService,
		);
	}

	// --- loadMore ---

	public function testLoadMoreReturnsErrorWhenTemplateMissing(): void
	{
		$result = $this->adapter->loadMore('blog');

		$this->assertStringContainsString('template', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreReturnsErrorWhenTemplateEmpty(): void
	{
		$result = $this->adapter->loadMore('blog', ['template' => '']);

		$this->assertStringContainsString('template', $result);
	}

	public function testLoadMoreBuildsCorrectBaseUrl(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				'/api/collections/blog/query',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMore('blog', ['template' => 'blog/card']);
	}

	public function testLoadMorePassesOptionsToRenderer(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['format'] === 'html'
						&& $params['template'] === 'blog/card'
						&& $params['limit'] === '10'
						&& $params['offset'] === '10'),
				'revealed',
				'Load More',
				'',
				false,
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMore('blog', [
			'template' => 'blog/card',
			'limit'    => 10,
		]);
	}

	public function testLoadMoreForwardsOptionalParams(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['sort'] === 'date:desc'
						&& $params['include'] === 'published:true'
						&& $params['exclude'] === 'draft:true'
						&& $params['search'] === 'hello'),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMore('blog', [
			'template' => 'blog/card',
			'sort'     => 'date:desc',
			'include'  => 'published:true',
			'exclude'  => 'draft:true',
			'search'   => 'hello',
		]);
	}

	public function testLoadMoreCustomTriggerAndLabel(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => ($params['trigger'] ?? '') === 'click'
						&& ($params['buttonLabel'] ?? '') === 'Show More'),
				'click',
				'Show More',
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<button>Show More</button>');

		$this->adapter->loadMore('blog', [
			'template'    => 'blog/card',
			'trigger'     => 'click',
			'buttonLabel' => 'Show More',
		]);
	}

	public function testLoadMoreTransitionOption(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => ($params['transition'] ?? '') === '1'),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				true,
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMore('blog', [
			'template'   => 'blog/card',
			'transition' => true,
		]);
	}

	public function testLoadMoreExtraClass(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => ($params['buttonClass'] ?? '') === 'my-class'),
				$this->anything(),
				$this->anything(),
				'my-class',
				$this->anything(),
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMore('blog', [
			'template'    => 'blog/card',
			'buttonClass' => 'my-class',
		]);
	}

	// --- loadMoreDataView ---

	public function testLoadMoreDataViewReturnsErrorWhenTemplateMissing(): void
	{
		$result = $this->adapter->loadMoreDataView('my-view');

		$this->assertStringContainsString('template', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreDataViewBuildsCorrectBaseUrl(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				'/api/dataviews/my-view/query',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMoreDataView('my-view', ['template' => 'cards/item']);
	}

	public function testLoadMoreDataViewPassesOptions(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['template'] === 'cards/item'
						&& $params['limit'] === '6'
						&& $params['offset'] === '6'),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<div>trigger</div>');

		$this->adapter->loadMoreDataView('my-view', [
			'template' => 'cards/item',
			'limit'    => 6,
		]);
	}

	// --- empty option ---

	public function testLoadMoreEmptyOptionReturnsEmptyHtmlWhenZeroResults(): void
	{
		$this->indexQueryService->expects($this->once())
			->method('query')
			->with('blog', $this->callback(fn (array $params): bool => $params['limit'] === '1' && $params['offset'] === '0'))
			->willReturn(new QueryResult([], 0, 1, 0));

		$this->htmxRenderer->expects($this->never())->method('buildInitialTrigger');

		$result = $this->adapter->loadMore('blog', [
			'template' => 'blog/card',
			'empty'    => 'No posts found.',
		]);

		$this->assertStringContainsString('cms-no-results', $result);
		$this->assertStringContainsString('No posts found.', $result);
	}

	public function testLoadMoreEmptyOptionReturnsTriggerWhenResultsExist(): void
	{
		$this->indexQueryService->expects($this->once())
			->method('query')
			->willReturn(new QueryResult([['id' => 'test']], 5, 1, 0));

		$this->htmxRenderer->expects($this->once())
			->method('buildInitialTrigger')
			->willReturn('<div>trigger</div>');

		$result = $this->adapter->loadMore('blog', [
			'template' => 'blog/card',
			'empty'    => 'No posts found.',
		]);

		$this->assertSame('<div>trigger</div>', $result);
	}

	public function testLoadMoreEmptyOptionForwardsFilterParams(): void
	{
		$this->indexQueryService->expects($this->once())
			->method('query')
			->with('blog', $this->callback(fn (array $params): bool => $params['include'] === 'published:true'
					&& $params['exclude'] === 'draft:true'
					&& $params['search'] === 'hello'))
			->willReturn(new QueryResult([], 0, 1, 0));

		$this->adapter->loadMore('blog', [
			'template' => 'blog/card',
			'empty'    => 'Nothing here.',
			'include'  => 'published:true',
			'exclude'  => 'draft:true',
			'search'   => 'hello',
		]);
	}

	public function testLoadMoreDataViewEmptyOptionReturnsEmptyHtmlWhenZeroResults(): void
	{
		$this->dataViewQueryService->expects($this->once())
			->method('query')
			->with('my-view', $this->callback(fn (array $params): bool => $params['limit'] === '1' && $params['offset'] === '0'))
			->willReturn(new QueryResult([], 0, 1, 0));

		$this->htmxRenderer->expects($this->never())->method('buildInitialTrigger');

		$result = $this->adapter->loadMoreDataView('my-view', [
			'template' => 'cards/item',
			'empty'    => '<p>No items</p>',
		]);

		$this->assertStringContainsString('cms-no-results', $result);
		$this->assertStringContainsString('<p>No items</p>', $result);
	}

	// --- load option ---

	private function buildAdapterWithTwigEngine(
		Stub&HtmxRenderer $htmxRenderer,
		Stub&IndexQueryService $indexQueryService,
		Stub&DataViewQueryService $dataViewQueryService,
		Stub&TwigEngine $twigEngine,
	): RenderTwigAdapter {
		$config      = $this->createStub(Config::class);
		$config->api = '';

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('addFileHandler')->willReturnSelf();
		$loggerFactory->method('createLogger')->willReturn(new NullLogger());

		return buildRenderTwigAdapter(
			$htmxRenderer,
			$config,
			$this->createStub(DataTwigAdapter::class),
			$this->createStub(MediaTwigAdapter::class),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(CollectionLister::class),
			$this->createStub(SchemaFetcher::class),
			$this->createStub(GridRenderer::class),
			$loggerFactory,
			indexQueryService: $indexQueryService,
			dataViewQueryServiceFactory: fn (): Stub&\TotalCMS\Domain\DataView\Service\DataViewQueryService => $dataViewQueryService,
			twigEngineFactory: fn (): Stub&\TotalCMS\Domain\Twig\Service\TwigEngine => $twigEngine,
		);
	}

	public function testLoadOptionRendersItemsAndTrigger(): void
	{
		$htmx        = $this->createMock(HtmxRenderer::class);
		$index       = $this->createMock(IndexQueryService::class);
		$dataView    = $this->createStub(DataViewQueryService::class);
		$twigEngine  = $this->createMock(TwigEngine::class);

		$items = [['id' => 'a', 'title' => 'A'], ['id' => 'b', 'title' => 'B']];

		$index->expects($this->once())
			->method('query')
			->with('blog', $this->callback(fn (array $p): bool => $p['limit'] === '2' && $p['offset'] === '0'))
			->willReturn(new QueryResult($items, 5, 2, 0));

		$twigEngine->expects($this->exactly(2))
			->method('render')
			->willReturnCallback(fn (string $tpl, array $data): string => '<div>' . $data['object']['id'] . '</div>');

		$htmx->expects($this->once())
			->method('buildInitialTrigger')
			->willReturn('<div>trigger</div>');

		$adapter = $this->buildAdapterWithTwigEngine($htmx, $index, $dataView, $twigEngine);

		$result = $adapter->loadMore('blog', [
			'template' => 'blog/card',
			'limit'    => 2,
			'load'     => true,
		]);

		$this->assertStringContainsString('<div>a</div>', $result);
		$this->assertStringContainsString('<div>b</div>', $result);
		$this->assertStringContainsString('<div>trigger</div>', $result);
	}

	public function testLoadOptionRendersItemsWithoutTriggerWhenNoMore(): void
	{
		$htmx        = $this->createMock(HtmxRenderer::class);
		$index       = $this->createMock(IndexQueryService::class);
		$dataView    = $this->createStub(DataViewQueryService::class);
		$twigEngine  = $this->createMock(TwigEngine::class);

		$items = [['id' => 'only']];

		$index->expects($this->once())
			->method('query')
			->willReturn(new QueryResult($items, 1, 10, 0));

		$twigEngine->expects($this->once())
			->method('render')
			->willReturn('<div>only</div>');

		$htmx->expects($this->never())->method('buildInitialTrigger');

		$adapter = $this->buildAdapterWithTwigEngine($htmx, $index, $dataView, $twigEngine);

		$result = $adapter->loadMore('blog', [
			'template' => 'blog/card',
			'limit'    => 10,
			'load'     => true,
		]);

		$this->assertSame('<div>only</div>', $result);
	}

	public function testLoadOptionWithEmptyAndZeroResultsReturnsEmptyHtml(): void
	{
		$htmx        = $this->createMock(HtmxRenderer::class);
		$index       = $this->createMock(IndexQueryService::class);
		$dataView    = $this->createStub(DataViewQueryService::class);
		$twigEngine  = $this->createMock(TwigEngine::class);

		// The empty check query runs first with limit=1
		$index->expects($this->once())
			->method('query')
			->willReturn(new QueryResult([], 0, 1, 0));

		$twigEngine->expects($this->never())->method('render');
		$htmx->expects($this->never())->method('buildInitialTrigger');

		$adapter = $this->buildAdapterWithTwigEngine($htmx, $index, $dataView, $twigEngine);

		$result = $adapter->loadMore('blog', [
			'template' => 'blog/card',
			'load'     => true,
			'empty'    => 'Nothing here.',
		]);

		$this->assertStringContainsString('cms-no-results', $result);
		$this->assertStringContainsString('Nothing here.', $result);
	}

	// --- loadMoreButton ---

	public function testLoadMoreButtonReturnsErrorWhenTemplateMissing(): void
	{
		$result = $this->adapter->loadMoreButton('blog', ['target' => '#feed']);

		$this->assertStringContainsString('template', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreButtonReturnsErrorWhenTargetMissing(): void
	{
		$result = $this->adapter->loadMoreButton('blog', ['template' => 'blog/card']);

		$this->assertStringContainsString('target', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreButtonBuildsCorrectBaseUrl(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				'/api/collections/blog/query',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreButton('blog', [
			'template' => 'blog/card',
			'target'   => '#blog-feed',
		]);
	}

	public function testLoadMoreButtonPassesCorrectParams(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['format'] === 'html'
						&& $params['template'] === 'blog/card'
						&& $params['offset'] === '0'
						&& $params['limit'] === '10'
						&& $params['mode'] === 'append'
						&& $params['target'] === '#blog-feed'
						&& str_starts_with((string)$params['buttonId'], 'cms-lmb-')),
				'Load More',
				'',
				false,
				false,
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreButton('blog', [
			'template' => 'blog/card',
			'target'   => '#blog-feed',
			'limit'    => 10,
		]);
	}

	public function testLoadMoreButtonGeneratesDeterministicId(): void
	{
		$capturedParams1 = null;
		$capturedParams2 = null;

		$this->htmxRenderer->expects($this->exactly(2))
			->method('buildButton')
			->willReturnCallback(function (string $url, array $params) use (&$capturedParams1, &$capturedParams2): string {
				if ($capturedParams1 === null) {
					$capturedParams1 = $params;
				} else {
					$capturedParams2 = $params;
				}

				return '<button>Load More</button>';
			});

		$this->adapter->loadMoreButton('blog', ['template' => 'blog/card', 'target' => '#feed']);
		$this->adapter->loadMoreButton('blog', ['template' => 'blog/card', 'target' => '#feed']);

		$this->assertSame($capturedParams1['buttonId'], $capturedParams2['buttonId']);
	}

	public function testLoadMoreButtonRespectsCustomId(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['buttonId'] === 'my-custom-btn'),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreButton('blog', [
			'template' => 'blog/card',
			'target'   => '#feed',
			'id'       => 'my-custom-btn',
		]);
	}

	public function testLoadMoreButtonPassesLoadOption(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				true,
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreButton('blog', [
			'template' => 'blog/card',
			'target'   => '#feed',
			'load'     => true,
		]);
	}

	public function testLoadMoreButtonPassesCustomOffset(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				$this->anything(),
				$this->callback(fn (array $params): bool => $params['offset'] === '5'),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreButton('blog', [
			'template' => 'blog/card',
			'target'   => '#feed',
			'offset'   => 5,
		]);
	}

	// --- loadMoreDataViewButton ---

	public function testLoadMoreDataViewButtonReturnsErrorWhenTemplateMissing(): void
	{
		$result = $this->adapter->loadMoreDataViewButton('my-view', ['target' => '#feed']);

		$this->assertStringContainsString('template', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreDataViewButtonReturnsErrorWhenTargetMissing(): void
	{
		$result = $this->adapter->loadMoreDataViewButton('my-view', ['template' => 'card']);

		$this->assertStringContainsString('target', $result);
		$this->assertStringContainsString('<!--', $result);
	}

	public function testLoadMoreDataViewButtonBuildsCorrectBaseUrl(): void
	{
		$this->htmxRenderer->expects($this->once())
			->method('buildButton')
			->with(
				'/api/dataviews/my-view/query',
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
			)
			->willReturn('<button>Load More</button>');

		$this->adapter->loadMoreDataViewButton('my-view', [
			'template' => 'cards/item',
			'target'   => '#feed',
		]);
	}

	public function testLoadOptionDataViewRendersItemsAndTrigger(): void
	{
		$htmx        = $this->createMock(HtmxRenderer::class);
		$index       = $this->createStub(IndexQueryService::class);
		$dataView    = $this->createMock(DataViewQueryService::class);
		$twigEngine  = $this->createMock(TwigEngine::class);

		$items = [['id' => 'x']];

		$dataView->expects($this->once())
			->method('query')
			->with('my-view', $this->callback(fn (array $p): bool => $p['limit'] === '5' && $p['offset'] === '0'))
			->willReturn(new QueryResult($items, 10, 5, 0));

		$twigEngine->expects($this->once())
			->method('render')
			->willReturn('<div>x</div>');

		$htmx->expects($this->once())
			->method('buildInitialTrigger')
			->willReturn('<div>trigger</div>');

		$adapter = $this->buildAdapterWithTwigEngine($htmx, $index, $dataView, $twigEngine);

		$result = $adapter->loadMoreDataView('my-view', [
			'template' => 'cards/item',
			'limit'    => 5,
			'load'     => true,
		]);

		$this->assertStringContainsString('<div>x</div>', $result);
		$this->assertStringContainsString('<div>trigger</div>', $result);
	}
}
