<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Stream;
use TotalCMS\Domain\Package\Data\ShareRequest;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Package\Service\PackageSharer;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|POST /admin/utils/packages/share: pack collections into a JumpStart
 * package and download it. Super admins only, like the Packages page it
 * belongs to: sharing reads every object of the collections picked.
 *
 * GET shows the form; `?collections=a,b` ticks those, which is how the Share
 * button on a collection's Export page opens it. POST builds the package and
 * sends it as a download, or shows the form again saying what was wrong.
 */
readonly class AdminPackageShareAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private PackageSharer $sharer,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if ($request->getMethod() !== 'POST') {
			$ticked = explode(',', $this->text($request->getQueryParams(), 'collections'));

			return $this->form($request, $response, ['collections' => $ticked, 'files' => true]);
		}

		$body = $request->getParsedBody();
		$body = is_array($body) ? $body : [];
		$form = [
			'name'        => $this->text($body, 'name'),
			'description' => $this->text($body, 'description'),
			'id'          => $this->text($body, 'id'),
			'version'     => $this->text($body, 'version'),
			'collections' => array_values(array_filter(is_array($body['collections'] ?? null) ? $body['collections'] : [], is_string(...))),
			'content'     => $this->text($body, 'content') === '1',
			'files'       => $this->text($body, 'files') === '1',
		];

		try {
			$result = $this->sharer->share(new ShareRequest($form['name'], $form['collections'], $form['content'], $form['files'], $form['description'], $form['version'], $form['id']));
		} catch (PackageException $e) {
			return $this->form($request, $response, $form, $e->getMessage(), 400);
		}

		$handle = fopen($result->path, 'r');
		if ($handle === false) {
			return $this->form($request, $response, $form, 'The package was built but could not be read back. Try again.', 500);
		}
		$size = (int)filesize($result->path);
		// The open handle keeps the bytes; the temp file itself can go now.
		unlink($result->path);

		return $response
			->withHeader('Content-Type', 'application/zip')
			->withHeader('Content-Disposition', sprintf('attachment; filename="%s"', $result->filename))
			->withHeader('Content-Length', (string)$size)
			->withHeader('Cache-Control', 'no-store')
			->withBody(new Stream($handle));
	}

	/** @param array<string,mixed> $form what to show in the fields */
	private function form(ServerRequestInterface $request, ResponseInterface $response, array $form, string $error = '', int $status = 200): ResponseInterface
	{
		return $this->twigRenderer->template($response->withStatus($status), self::TEMPLATE, [
			'page'   => 'packages',
			'action' => 'share',
			'url'    => [
				'path'   => $request->getUri()->getPath(),
				'query'  => $request->getUri()->getQuery(),
				'params' => ['page' => 'packages'],
				'page'   => 'utils',
			],
			'step'       => 'share',
			'form'       => $form + ['name' => '', 'description' => '', 'id' => '', 'version' => '', 'collections' => [], 'content' => false, 'files' => true],
			'candidates' => $this->sharer->candidates(),
			'error'      => $error,
		]);
	}

	/** @param array<mixed> $from */
	private function text(array $from, string $key): string
	{
		return is_string($from[$key] ?? null) ? trim($from[$key]) : '';
	}
}
