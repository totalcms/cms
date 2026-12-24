<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Action\Admin\Utils\UtilsPageData;
use TotalCMS\Action\Admin\Utils\UtilsPageDataResolver;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Renderer\TwigRenderer;
use TotalCMS\Support\PathResolver;

/**
 * Renders admin/utils.twig for every utility page. Page-specific data comes
 * from the UtilsPageData builder registered for the page (see the
 * UtilsPageDataResolver factory in config/container.php); pages with no
 * builder — logs, cache manager and the other HTMX-driven
 * utilities — render with the default payload only.
 */
readonly class AdminUtilsAction
{
	/**
	 * Every builder-owned template variable, defaulted so the template sees
	 * the same keys whichever page renders. Builders return only the keys
	 * they own; the merge below layers them over these.
	 */
	/** Utility pages gated to an edition. */
	private const array EDITION_PAGES = [
		'import-rss'       => EditionFeature::RSS_IMPORT,
		'import-wordpress' => EditionFeature::RSS_IMPORT,
		'share-cards'      => EditionFeature::IMAGE_LAYERS,
	];

	private const array DEFAULT_PAGE_DATA = [
		'totalcms1DetectionData' => null,
		'apiKeys'                => null,
		'webhooks'               => null,
		'accessGroupsData'       => null,
		'oauthClients'           => null,
		'oauthClientsForm'       => null,
		'oauthGrants'            => null,
		'lintResults'            => null,
		'rssAnalysis'            => null,
		'rssError'               => null,
		'rssCollections'         => null,
		'updateInfo'             => null,
		'retainedBackup'         => null,
		'syncData'               => null,
		'jumpstartData'          => null,
		'visualizerData'         => null,
		'objectVisualizerData'   => null,
		'permissionMatrixData'   => null,
		'securityReport'         => null,
		'shareCards'             => null,
		'backups'                => null,
		'rewriteRules'           => null,
		'licenseScreen'          => null,
		'licensePreview'         => null,
	];

	public function __construct(
		private TwigRenderer $twigRenderer,
		private EditionFeatureService $editionFeatures,
		private UtilsPageDataResolver $pageData,
	) {
	}

	/** @param array<string,string> $args The routing arguments */
	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
		array $args,
	): ResponseInterface {
		// Handle specific routes by setting expected page based on route name
		$routeName = RouteContext::fromRequest($request)->getRoute()?->getName() ?? '';

		if ($routeName === 'admin-utils-access-groups') {
			$args['page'] = 'access-groups';
		} elseif ($routeName === 'admin-utils-api-keys') {
			$args['page'] = 'api-keys';
		} elseif ($routeName === 'admin-utils-webhooks') {
			$args['page'] = 'webhooks';
		}
		$page = $args['page'] ?? 'index';

		$query     = $request->getQueryParams();
		$rawAction = $args['action'] ?? $query['action'] ?? '';
		$action    = is_string($rawAction) ? $rawAction : '';

		// Utility pages that need an edition above the one running
		$feature = self::EDITION_PAGES[$page] ?? null;
		if ($feature instanceof EditionFeature && !$this->editionFeatures->can($feature)) {
			return $this->twigRenderer->template($response, 'access-denied.twig', [
				'message'  => $feature->deniedMessage(),
				'details'  => null,
				'referrer' => $request->getHeaderLine('Referer') ?: null,
			]);
		}

		$builder  = $this->pageData->for($page);
		$pageData = $builder instanceof UtilsPageData ? $builder->build($request, $page, $action) : [];

		/** @var array<string,mixed> $pageData */
		return $this->twigRenderer->template($response, 'admin/utils.twig', array_merge(
			self::DEFAULT_PAGE_DATA,
			$pageData,
			[
				'page'   => $page,
				'action' => $action,
				'url'    => [
					'path'   => $request->getUri()->getPath(),
					'query'  => $request->getUri()->getQuery(),
					'params' => $args,
					'page'   => 'utils',
				],
				'composerInstall' => PathResolver::isComposerInstall(),
				'postData'        => $request->getMethod() === 'POST' ? (array)$request->getParsedBody() : [],
			],
		));
	}
}
