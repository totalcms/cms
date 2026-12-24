<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Interfaces\RouteParserInterface;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\Package\Data\ImportChoices;
use TotalCMS\Domain\Package\Data\PackageInstallResult;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\PackageInstaller;
use TotalCMS\Domain\Package\Service\PackageStaging;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|POST /admin/utils/jumpstart: the JumpStart page. Super admins only:
 * the route is pinned ahead of the utilities catch-all, so an access group
 * that is granted utility pages never reaches it.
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
 */
readonly class AdminJumpStartAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageInstaller $installer,
		private PackageStaging $staging,
		private JumpStartPageData $pageData,
		private RouteParserInterface $routeParser,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if ($request->getMethod() !== 'POST') {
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
		$choices = ImportChoices::fromForm($body);
		$token   = $this->text($body, 'token');
		if ($token !== '') {
			return $this->showReview($request, $response, $token, $choices);
		}

		$file = $request->getUploadedFiles()['jumpstart'] ?? null;
		if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose a JumpStart file to import.');
		}

		$token = $this->staging->stage($this->receive($file));

		try {
			return $this->showReview($request, $response, $token, $choices);
		} catch (PackageException $e) {
			// Not something this page can import: it does not wait for a yes.
			$this->staging->discard($token);

			throw $e;
		}
	}

	/**
	 * @throws PackageException
	 */
	private function showReview(ServerRequestInterface $request, ResponseInterface $response, string $token, ImportChoices $choices, string $error = ''): ResponseInterface
	{
		$preview = $this->installer->preview($this->staging->path($token), $choices);

		return $this->twigRenderer->template($response->withStatus($error === '' ? 200 : 400), self::TEMPLATE, $this->page($request) + [
			'step'    => 'review',
			'preview' => $preview->toArray(),
			'token'   => $token,
			'choices' => ['replace' => $choices->replace, 'users' => $choices->users],
			'error'   => $error,
		]);
	}

	/**
	 * @param array<mixed> $body
	 *
	 * @throws PackageException
	 */
	private function install(ServerRequestInterface $request, ResponseInterface $response, array $body): ResponseInterface
	{
		$token   = $this->text($body, 'token');
		$choices = ImportChoices::fromForm($body);

		try {
			$result = $this->installer->install($this->staging->path($token), '', $this->text($body, 'trust') === '1', $choices);
		} catch (PackageException $e) {
			if ($e->codeName !== PackageException::CONTAINS_CODE) {
				throw $e;
			}

			// The box was not ticked: show the same file again, still waiting.
			return $this->showReview($request, $response, $token, $choices, 'Tick the box to say you trust this file, or cancel.');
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
		return $this->twigRenderer->template($response->withStatus($status), self::TEMPLATE, $this->page($request) + $this->pageData->build($request, 'jumpstart', '') + [
			'step'        => 'form',
			'error'       => $error,
			'uploadLimit' => UploadLimit::describe(),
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
