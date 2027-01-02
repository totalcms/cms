<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
use TotalCMS\Action\Admin\Utils\UploadedPackage;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|POST /admin/utils/jumpstart: the JumpStart page, for a site's own
 * export and import. Super admins only: the route is pinned ahead of the
 * utilities catch-all, so an access group that is granted utility pages
 * never reaches it.
 *
 * An import is never applied straight from the file:
 *
 *  1. GET shows the page: choose a file to import, or export.
 *  2. POST `step=review` takes the file and shows what it would do, row by
 *     row. Nothing is written to the site. The same step, sent again with
 *     the token of the waiting file, shows it under other choices.
 *  3. POST `step=install` imports the file that was shown, with the choices
 *     and the rows that were ticked.
 *
 * The file starts out held to a package's rules: it only adds, and it
 * creates no users. Replacing what the site has and creating the users in
 * the file are two choices on the review step, both off until ticked.
 *
 * A theme, an extension, or anything that comes from a link is not this
 * page's: the Package Installer takes those, and a link that still names
 * this page is sent on to it.
 */
readonly class AdminJumpStartAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageInstaller $installer,
		private PackageStaging $staging,
		private UploadedPackage $uploads,
		private JumpStartPageData $pageData,
		private RouteParserInterface $routeParser,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if ($request->getMethod() !== 'POST') {
			// A store link made before the Package Installer had its own page.
			if ($this->text($request->getQueryParams(), 'url') !== '') {
				return $response
					->withHeader('Location', $this->routeParser->urlFor('admin-package-install', [], $request->getQueryParams()))
					->withStatus(302);
			}

			return $this->form($request, $response);
		}

		$body = $request->getParsedBody();
		$body = is_array($body) ? $body : [];

		try {
			return $this->text($body, 'step') === 'install'
				? $this->install($request, $response, $body)
				: $this->review($request, $response, $body);
		} catch (PackageException $e) {
			return $this->form($request, $response, $e->getMessage(), 400);
		}
	}

	/**
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function review(ServerRequestInterface $request, ResponseInterface $response, array $body): ResponseInterface
	{
		$token = $this->text($body, 'token');
		if ($token !== '') {
			return $this->showReview($request, $response, $token, ImportChoices::fromForm($body));
		}

		$file = $request->getUploadedFiles()['jumpstart'] ?? null;
		if (!UploadedPackage::sent($file)) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose a JumpStart file to import.');
		}

		$token = $this->staging->stage($this->uploads->receive($file, 'tcms jumpstart:import'));

		try {
			return $this->showReview($request, $response, $token, ImportChoices::fromForm($body));
		} catch (PackageException $e) {
			// Not something this page can import: it does not wait for a yes.
			$this->staging->discard($token);

			throw $e;
		}
	}

	/**
	 * @param ImportChoices $asked what the form chose
	 *
	 * @throws PackageException
	 */
	private function showReview(ServerRequestInterface $request, ResponseInterface $response, string $token, ImportChoices $asked, string $error = ''): ResponseInterface
	{
		$choices = $this->choicesFor($token, $asked);
		$preview = $this->jumpStart($this->installer->preview($this->staging->path($token), $choices));

		return $this->twigRenderer->template($response->withStatus($error === '' ? 200 : 400), self::TEMPLATE, $this->page($request) + [
			'step'    => 'review',
			'preview' => $preview->toArray(),
			'token'   => $token,
			'choices' => ['replace' => $choices->replace, 'users' => $choices->users],
			'error'   => $error,
		]);
	}

	/**
	 * The choices a waiting file may have. This page stages no file with an
	 * address, but a token is only a name: one the Package Installer staged
	 * from a link stays held to a package's rules here too.
	 *
	 * @throws PackageException
	 */
	private function choicesFor(string $token, ImportChoices $asked): ImportChoices
	{
		return $asked->forOrigin($this->staging->origin($token));
	}

	/**
	 * @throws PackageException when the file is a theme or an extension
	 */
	private function jumpStart(PackagePreview $preview): PackagePreview
	{
		if ($preview->manifest->kind !== PackageKind::JumpStart) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf(
				'This file is %s, not a JumpStart. Install it under Utilities, Package Installer.',
				$preview->manifest->kind === PackageKind::Extension ? 'an extension' : 'a theme',
			));
		}

		return $preview;
	}

	/**
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function install(ServerRequestInterface $request, ResponseInterface $response, array $body): ResponseInterface
	{
		$token   = $this->text($body, 'token');
		$asked   = ImportChoices::fromForm($body);
		$choices = $this->choicesFor($token, $asked);
		$path    = $this->staging->path($token);
		// The same check the review made: a token names a file, not a kind.
		$this->jumpStart($this->installer->preview($path, $choices));

		try {
			$result = $this->installer->install($path, $this->staging->origin($token), $this->text($body, 'trust') === '1' ? ImportTrust::Code : ImportTrust::None, $choices);
		} catch (PackageException $e) {
			if ($e->codeName !== PackageException::CONTAINS_CODE) {
				throw $e;
			}

			// The box was not ticked: show the same file again, still waiting.
			return $this->showReview($request, $response, $token, $asked, 'Tick the box to say you trust this file, or cancel.');
		}
		$this->staging->discard($token);

		return $this->twigRenderer->template($response, self::TEMPLATE, $this->page($request) + [
			'step'   => 'done',
			'result' => $this->resultData($result),
		]);
	}

	private function form(ServerRequestInterface $request, ResponseInterface $response, string $error = '', int $status = 200): ResponseInterface
	{
		$query = $request->getQueryParams();

		// A collection's Export page links here with the collection ticked.
		$collections = array_values(array_filter(explode(',', $this->text($query, 'collections'))));
		$export      = $collections === [] ? [] : ['collections' => $collections, 'share' => $this->text($query, 'share')];

		return $this->twigRenderer->template($response->withStatus($status), self::TEMPLATE, $this->page($request) + $this->pageData->build($request, 'jumpstart', '') + [
			'step'        => 'form',
			'error'       => $error,
			'uploadLimit' => UploadLimit::describe(),
			'export'      => $export,
		]);
	}

	/** @return array<string,mixed> */
	private function page(ServerRequestInterface $request): array
	{
		return [
			'page'   => 'jumpstart',
			'action' => '',
			'url'    => [
				'path'   => $request->getUri()->getPath(),
				'query'  => $request->getUri()->getQuery(),
				'params' => ['page' => 'jumpstart'],
				'page'   => 'utils',
			],
		];
	}

	/** @return array<string,mixed> */
	private function resultData(PackageInstallResult $result): array
	{
		$data = $result->import->data ?? [];

		return [
			'package' => $result->manifest->toArray(),
			'success' => $result->succeeded(),
			'summary' => is_array($data['summary'] ?? null) ? $data['summary'] : [],
			'errors'  => is_array($data['errors'] ?? null) ? $data['errors'] : [],
		];
	}

	/** @param array<mixed> $values */
	private function text(array $values, string $key): string
	{
		$value = $values[$key] ?? '';

		return is_string($value) ? trim($value) : '';
	}
}
