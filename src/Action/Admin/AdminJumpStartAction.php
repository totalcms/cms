<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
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
 * GET|POST /admin/utils/jumpstart: the JumpStart page. Super admins only:
 * the route is pinned ahead of the utilities catch-all, so an access group
 * that is granted utility pages never reaches it.
 *
 * An import is never applied straight from the file:
 *
 *  1. GET shows the page: choose a file to import, or export. With `?url=`
 *     and `&sha256=` (a link from the store) it shows where the package
 *     would come from, and downloads nothing until asked.
 *  2. POST `step=review` takes the file, or downloads the store's, and
 *     shows what it would do, row by row. Nothing is written to the site.
 *     The same step, sent again with the token of the waiting file, shows
 *     it under other choices.
 *  3. POST `step=install` imports the file that was shown, with the choices
 *     and the rows that were ticked.
 *
 * The file starts out held to a package's rules: it only adds, and it
 * creates no users. Replacing what the site has and creating the users in
 * the file are two choices on the review step, both off until ticked, and
 * offered for a file you chose yourself only: a package that came from a
 * link is always held to a package's rules.
 */
readonly class AdminJumpStartAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageInstaller $installer,
		private PackageStaging $staging,
		private PackageDownloader $downloader,
		private PackageHosts $hosts,
		private InstalledPackages $installed,
		private JumpStartPageData $pageData,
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
			return $this->showReview($request, $response, $token, ImportChoices::fromForm($body));
		}

		$url  = $this->text($body, 'url');
		$file = $request->getUploadedFiles()['jumpstart'] ?? null;
		if ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
			$path = $this->receive($file);
			$url  = '';
		} elseif ($url !== '') {
			$path = $this->downloader->fetch($url, $this->text($body, 'sha256'), allowedHostsOnly: true);
		} else {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose a JumpStart file to import.');
		}

		// Where the file came from is kept with it: the next step reads it
		// from there, not from the form.
		$token = $this->staging->stage($path, $url);

		try {
			return $this->showReview($request, $response, $token, ImportChoices::fromForm($body));
		} catch (PackageException $e) {
			// Not something this page can import: it does not wait for a yes.
			$this->staging->discard($token);

			throw $e;
		}
	}

	/**
	 * @param ImportChoices $asked what the form chose; a file from a link is held to a package's rules whatever it says
	 *
	 * @throws PackageException
	 */
	private function showReview(ServerRequestInterface $request, ResponseInterface $response, string $token, ImportChoices $asked, string $error = ''): ResponseInterface
	{
		$url     = $this->staging->origin($token);
		$choices = $asked->forOrigin($url);
		$preview = $this->installer->preview($this->staging->path($token), $choices);

		return $this->twigRenderer->template($response->withStatus($error === '' ? 200 : 400), self::TEMPLATE, $this->page($request) + [
			'step'    => 'review',
			'preview' => $preview->toArray(),
			'token'   => $token,
			'choices' => ['replace' => $choices->replace, 'users' => $choices->users],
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
		$token = $this->text($body, 'token');
		$asked = ImportChoices::fromForm($body);
		// Where the file came from, as it was recorded when it was downloaded:
		// it decides what the file may do, and it is the address the site
		// remembers the package by.
		$url = $this->staging->origin($token);

		try {
			$result = $this->installer->install($this->staging->path($token), $url, $this->text($body, 'trust') === '1' ? ImportTrust::Code : ImportTrust::None, $asked->forOrigin($url));
		} catch (PackageException $e) {
			if ($e->codeName !== PackageException::CONTAINS_CODE) {
				throw $e;
			}

			// The box was not ticked: show the same file again, still waiting.
			return $this->showReview($request, $response, $token, $asked, 'Tick the box to say you trust this file, or cancel.');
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
	 * @throws PackageException
	 */
	private function receive(UploadedFileInterface $file): string
	{
		if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
			$limit = UploadLimit::describe();

			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf(
				'The file exceeds this server\'s upload limit%s. Copy it to the server and run "tcms jumpstart:import" there, which has no limit.',
				$limit !== '' ? " of {$limit}" : '',
			));
		}
		if ($file->getError() !== UPLOAD_ERR_OK) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'The upload failed. Try again, or import the file with "tcms jumpstart:import".');
		}

		$path = $this->staging->incomingPath();
		$file->moveTo($path);

		return $path;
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
