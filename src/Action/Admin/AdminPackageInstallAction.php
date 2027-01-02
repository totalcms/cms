<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Action\Admin\Utils\UploadedPackage;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Install\Repository\InstalledPackages;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;
use TotalCMS\Domain\Package\Install\Service\PackageDownloader;
use TotalCMS\Domain\Package\Install\Service\PackageHosts;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|POST /admin/utils/package-install: the Package Installer, for a theme,
 * a JumpStart or an extension somebody else made. Super admins only: the
 * route is pinned ahead of the utilities catch-all, so an access group that
 * is granted utility pages never reaches it.
 *
 * A package is never installed straight from the file:
 *
 *  1. GET shows the page: choose a file, and the packages this site has
 *     installed. With `?url=` and `&sha256=` (a link from the store) it
 *     shows where the package would come from, and downloads nothing until
 *     asked.
 *  2. POST `step=review` takes the file, or downloads the store's, and
 *     shows what it would do. Nothing is written to the site. The same
 *     step, sent again with the token of the waiting file, shows it under
 *     other choices.
 *  3. POST `step=install` installs the file that was shown.
 *
 * Every file here is held to a package's rules: it only adds, and it
 * creates no users. The one thing more is for a theme on a site that
 * already has some of its templates or assets: the theme's can take their
 * place, which is a box on the review step, off until ticked, with a second
 * box that confirms the files named. Pages, objects, schemas and
 * collections the site has are kept either way. Importing your own export,
 * with its own choices, is the JumpStart page.
 */
readonly class AdminPackageInstallAction
{
	private const string TEMPLATE = 'admin/utils.twig';
	private const string PAGE     = 'package-install';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageInstaller $installer,
		private PackageStaging $staging,
		private PackageDownloader $downloader,
		private PackageHosts $hosts,
		private InstalledPackages $installed,
		private UploadedPackage $uploads,
		private RouteParserInterface $routeParser,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if ($request->getMethod() !== 'POST') {
			$url = $this->text($request->getQueryParams(), 'url');

			return $url !== '' ? $this->link($request, $response, $url) : $this->form($request, $response);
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
			return $this->showReview($request, $response, $token, $body);
		}

		$url  = $this->text($body, 'url');
		$file = $request->getUploadedFiles()['package'] ?? null;
		if (UploadedPackage::sent($file)) {
			$path = $this->uploads->receive($file, 'tcms package:install');
			$url  = '';
		} elseif ($url !== '') {
			$path = $this->downloader->fetch($url, $this->text($body, 'sha256'), allowedHostsOnly: true);
		} else {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose a package file to install.');
		}

		// Where the file came from is kept with it: the next step reads it
		// from there, not from the form.
		$token = $this->staging->stage($path, $url);

		try {
			return $this->showReview($request, $response, $token, $body);
		} catch (PackageException $e) {
			// Not something that can be installed: it does not wait for a yes.
			$this->staging->discard($token);

			throw $e;
		}
	}

	/**
	 * @param array<mixed> $body the review form: the rows that were unticked, and whether a theme's files replace the site's
	 *
	 * @throws PackageException
	 */
	private function showReview(ServerRequestInterface $request, ResponseInterface $response, string $token, array $body, string $error = ''): ResponseInterface
	{
		$url     = $this->staging->origin($token);
		$preview = $this->installer->preview($this->staging->path($token), $this->choices($body), $this->replaces($body));

		return $this->twigRenderer->template($response->withStatus($error === '' ? 200 : 400), self::TEMPLATE, $this->page($request) + [
			'step'    => 'review',
			'preview' => $preview->toArray(),
			'token'   => $token,
			'source'  => $url,
			'host'    => PackageHosts::host($url),
			'error'   => $error,
		]);
	}

	/**
	 * A link from the store: say where the package would come from and wait.
	 * Following a link must not make this site download anything.
	 */
	private function link(ServerRequestInterface $request, ResponseInterface $response, string $url): ResponseInterface
	{
		return $this->twigRenderer->template($response, self::TEMPLATE, $this->page($request) + [
			'step'        => 'link',
			'source'      => $url,
			'sha256'      => $this->text($request->getQueryParams(), 'sha256'),
			'host'        => PackageHosts::host($url),
			'hostAllowed' => $this->hosts->allows($url),
			'addedHosts'  => $this->hosts->added(),
			'store'       => PackageHosts::STORE,
		]);
	}

	/**
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function install(ServerRequestInterface $request, ResponseInterface $response, array $body): ResponseInterface
	{
		$token    = $this->text($body, 'token');
		$path     = $this->staging->path($token);
		$replaces = $this->replaces($body);

		// Replacing files is confirmed against the files the review named.
		// A package with nothing to replace has nothing to confirm.
		if ($replaces && $this->text($body, 'confirm_replace') !== '1' && $this->installer->preview($path, $this->choices($body), true)->hasExistingFiles()) {
			return $this->showReview($request, $response, $token, $body, 'Tick the box to confirm the files that will be replaced, or untick Replace.');
		}

		try {
			$result = $this->installer->install(
				$path,
				// Where the file came from, as it was recorded when it was
				// downloaded: the address the site remembers the package by.
				$this->staging->origin($token),
				$this->text($body, 'trust') === '1' ? ImportTrust::Code : ImportTrust::None,
				$this->choices($body),
				$replaces,
			);
		} catch (PackageException $e) {
			if ($e->codeName !== PackageException::CONTAINS_CODE) {
				throw $e;
			}

			// The box was not ticked: show the same file again, still waiting.
			return $this->showReview($request, $response, $token, $body, 'Tick the box to say you trust this file, or cancel.');
		}
		$this->staging->discard($token);

		if ($result->extension !== null) {
			$target = $result->extension->isUpdate
				? $this->routeParser->urlFor('admin-extensions')
				: $this->routeParser->urlFor('admin-extension-review', ['extension' => $result->extension->id], ['installed' => '1']);

			return $response->withHeader('Location', $target)->withStatus(302);
		}

		return $this->twigRenderer->template($response, self::TEMPLATE, $this->page($request) + [
			'step'   => 'done',
			'result' => $this->resultData($result),
		]);
	}

	/**
	 * A package only adds and creates no users, whatever the form says: the
	 * one choice it has is which of its rows to leave out.
	 *
	 * @param array<mixed> $body
	 */
	private function choices(array $body): ImportChoices
	{
		return new ImportChoices(skip: ImportChoices::fromForm($body)->skip);
	}

	/** @param array<mixed> $body */
	private function replaces(array $body): bool
	{
		return $this->text($body, 'replace_files') === '1';
	}

	private function form(ServerRequestInterface $request, ResponseInterface $response, string $error = '', int $status = 200): ResponseInterface
	{
		return $this->twigRenderer->template($response->withStatus($status), self::TEMPLATE, $this->page($request) + [
			'step'        => 'form',
			'error'       => $error,
			'uploadLimit' => UploadLimit::describe(),
			'installed'   => $this->installedList(),
		]);
	}

	/** @return array<string,array<string,mixed>> what packages.json records, each with the host it came from */
	private function installedList(): array
	{
		$list = [];
		foreach ($this->installed->all() as $key => $entry) {
			$list[$key] = $entry + ['host' => PackageHosts::host(is_string($entry['url'] ?? null) ? $entry['url'] : '')];
		}

		return $list;
	}

	/** @return array<string,mixed> */
	private function page(ServerRequestInterface $request): array
	{
		return [
			'page'   => self::PAGE,
			'action' => '',
			'url'    => [
				'path'   => $request->getUri()->getPath(),
				'query'  => $request->getUri()->getQuery(),
				'params' => ['page' => self::PAGE],
				'page'   => 'utils',
			],
		];
	}

	/** @return array<string,mixed> */
	private function resultData(PackageInstallResult $result): array
	{
		$data   = $result->import->data ?? [];
		$errors = is_array($data['errors'] ?? null) ? $data['errors'] : [];
		// A theme's templates and assets are written either way; what can fail is its pages and sample content.
		if ($result->theme !== null && $result->theme->contentError !== '') {
			$errors[] = $result->theme->contentError;
		}

		return [
			'package' => $result->manifest->toArray(),
			'success' => $result->succeeded(),
			'summary' => is_array($data['summary'] ?? null) ? $data['summary'] : [],
			'errors'  => $errors,
			'theme'   => $result->theme?->toArray(),
		];
	}

	/** @param array<mixed> $values */
	private function text(array $values, string $key): string
	{
		$value = $values[$key] ?? '';

		return is_string($value) ? trim($value) : '';
	}
}
