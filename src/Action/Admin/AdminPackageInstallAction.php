<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\Package\Data\PackageInstallResult;
use TotalCMS\Domain\Package\Data\PackagePreview;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\InstalledPackages;
use TotalCMS\Domain\Package\Service\PackageDownloader;
use TotalCMS\Domain\Package\Service\PackageHosts;
use TotalCMS\Domain\Package\Service\PackageInstaller;
use TotalCMS\Domain\Package\Service\PackageStaging;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|POST /admin/utils/packages: install an extension or a JumpStart
 * package from a link or a file, and list what has been installed. Super
 * admins only: the route is pinned ahead of the utilities catch-all, so an
 * access group that is granted utility pages never reaches it.
 *
 * It is its own action, not a UtilsPageData builder, because it redirects
 * (an installed extension goes to its review page) and answers 400 on a
 * refused package; it renders inside the utilities shell like the rest.
 *
 * Three steps, and only the first can be reached by a link:
 *
 *  1. GET shows the form. `?url=…&sha256=…` fills it in, which is how an
 *     "Add to my site" button on the store opens this page. Nothing is
 *     downloaded: a link cannot make this server fetch anything.
 *  2. POST `step=review` downloads the file (allowed hosts only, checked
 *     against the SHA-256) or takes the upload, and shows what the package
 *     would add. Nothing is written to the site.
 *  3. POST `step=install` installs the file that was shown in step 2.
 */
readonly class AdminPackageInstallAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageInstaller $installer,
		private PackageDownloader $downloader,
		private PackageStaging $staging,
		private PackageHosts $hosts,
		private InstalledPackages $installed,
		private RouteParserInterface $routeParser,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if ($request->getMethod() !== 'POST') {
			$query = $request->getQueryParams();

			return $this->form($request, $response, $this->text($query, 'url'), $this->text($query, 'sha256'));
		}

		$body = $request->getParsedBody();
		$body = is_array($body) ? $body : [];
		$url  = $this->text($body, 'url');

		try {
			return $this->text($body, 'step') === 'install'
				? $this->install($request, $response, $body, $url)
				: $this->review($request, $response, $body, $url);
		} catch (PackageException $e) {
			return $this->form($request, $response, $url, $this->text($body, 'sha256'), $e->getMessage(), 400);
		}
	}

	/**
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function review(ServerRequestInterface $request, ResponseInterface $response, array $body, string $url): ResponseInterface
	{
		$file = $request->getUploadedFiles()['package'] ?? null;
		if ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
			$path = $this->receive($file);
			$url  = '';
		} elseif ($url !== '') {
			$path = $this->downloader->fetch($url, $this->text($body, 'sha256'), allowedHostsOnly: true);
		} else {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Give the package\'s link and SHA-256, or choose a package file.');
		}

		try {
			$preview = $this->installer->preview($path);
		} catch (PackageException $e) {
			unlink($path);

			throw $e;
		}

		return $this->showReview($request, $response, $preview, $this->staging->stage($path), $url);
	}

	private function showReview(ServerRequestInterface $request, ResponseInterface $response, PackagePreview $preview, string $token, string $url, string $error = ''): ResponseInterface
	{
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
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function install(ServerRequestInterface $request, ResponseInterface $response, array $body, string $url): ResponseInterface
	{
		$token = $this->text($body, 'token');
		$path  = $this->staging->path($token);

		// The link is kept only as a record of where the file came from, and
		// only when it is one this page could have downloaded.
		try {
			$result = $this->installer->install($path, $this->hosts->allows($url) ? $url : '', $this->text($body, 'trust') === '1');
		} catch (PackageException $e) {
			if ($e->codeName !== PackageException::CONTAINS_CODE) {
				throw $e;
			}

			// The box was not ticked: show the same package again, still waiting.
			return $this->showReview($request, $response, $this->installer->preview($path), $token, $url, 'Tick the box to say you trust this package, or cancel.');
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

			throw PackageException::of(PackageException::INVALID_PACKAGE, $limit !== '' ? "The file exceeds this server's upload limit of {$limit}." : "The file exceeds this server's upload limit.");
		}
		if ($file->getError() !== UPLOAD_ERR_OK) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'The upload failed. Try again, or install the file with `tcms package:install`.');
		}

		$path = $this->staging->incomingPath();
		$file->moveTo($path);

		return $path;
	}

	private function form(ServerRequestInterface $request, ResponseInterface $response, string $url, string $sha256, string $error = '', int $status = 200): ResponseInterface
	{
		return $this->twigRenderer->template($response->withStatus($status), self::TEMPLATE, $this->page($request) + [
			'step'        => 'form',
			'source'      => $url,
			'sha256'      => $sha256,
			'host'        => PackageHosts::host($url),
			'hostAllowed' => $url === '' || $this->hosts->allows($url),
			'error'       => $error,
			'uploadLimit' => UploadLimit::describe(),
			'addedHosts'  => $this->hosts->added(),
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
			'page'   => 'packages',
			'action' => '',
			'url'    => [
				'path'   => $request->getUri()->getPath(),
				'query'  => $request->getUri()->getQuery(),
				'params' => ['page' => 'packages'],
				'page'   => 'utils',
			],
			'store' => PackageHosts::STORE,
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
