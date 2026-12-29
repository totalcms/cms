<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin;

use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use TotalCMS\Action\Admin\Utils\JumpStartPageData;
use TotalCMS\Domain\Extension\Service\Install\UploadLimit;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Export\Data\ExportRequest;
use TotalCMS\Domain\Package\Export\Service\JumpStartExportBuilder;
use TotalCMS\Domain\Package\Install\Repository\PackageStaging;
use TotalCMS\Renderer\TwigRenderer;

/**
 * The export half of Utilities → JumpStart.
 *
 *  - POST `/utils/jumpstart/export` builds the file the form asked for,
 *    keeps it for an hour and shows what went into it and what was left out.
 *  - GET `/utils/jumpstart/export/{token}` sends that file.
 *  - GET `/utils/jumpstart/objects/{collection}` lists a small collection's
 *    objects, for the form's "specific objects" choice.
 *
 * The file is built first and downloaded second so that what was left out
 * (a file with a password on it, a file that is missing) is said on a page
 * and not lost in a download.
 */
readonly class AdminJumpStartExportAction
{
	private const string TEMPLATE = 'admin/utils.twig';

	public function __construct(
		private TwigRenderer $twigRenderer,
		private JumpStartExportBuilder $builder,
		private PackageStaging $staging,
		private JumpStartPageData $pageData,
		private IndexReader $index,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		if (isset($args['collection'])) {
			return $this->objects($response, $args['collection']);
		}
		if (isset($args['token'])) {
			return $this->download($request, $response, $args['token']);
		}

		$body = $request->getParsedBody();
		$body = is_array($body) ? $body : [];

		try {
			$result = $this->builder->build(ExportRequest::fromForm($body));
			$token  = $this->staging->stage($result->path);
		} catch (PackageException $e) {
			return $this->render($request, $response->withStatus(400), $this->pageData->build($request, 'jumpstart', '') + [
				'step'        => 'form',
				'uploadLimit' => UploadLimit::describe(),
				'exportError' => $e->getMessage(),
				'export'      => $body,
			]);
		}

		return $this->render($request, $response, [
			'step'   => 'exported',
			'result' => $result->toArray(),
			'token'  => $token,
		]);
	}

	private function download(ServerRequestInterface $request, ResponseInterface $response, string $token): ResponseInterface
	{
		try {
			$path = $this->staging->path($token);
		} catch (PackageException) {
			throw new HttpNotFoundException($request, 'That export is no longer kept. Export again.');
		}

		$handle = fopen($path, 'r');
		if ($handle === false) {
			throw new HttpNotFoundException($request, 'That export is no longer kept. Export again.');
		}

		// The name comes back from the page that offered the download; only
		// its plain part is used, and the file itself says what kind it is.
		$zip  = JumpStartFile::isZip($path);
		$name = (string)($request->getQueryParams()['as'] ?? '');
		$name = preg_match('/^([a-z0-9][a-z0-9._-]{0,120})\.(?:zip|json)$/i', $name, $match) === 1 ? $match[1] : 'jumpstart-export';

		return $response
			->withHeader('Content-Type', $zip ? 'application/zip' : 'application/json')
			->withHeader('Content-Disposition', sprintf('attachment; filename="%s.%s"', $name, $zip ? 'zip' : 'json'))
			->withHeader('Content-Length', (string)filesize($path))
			->withHeader('Cache-Control', 'no-store')
			->withBody(Stream::create($handle));
	}

	/**
	 * The objects of one collection as tick boxes. Only small collections
	 * offer the choice, so a long list is cut off rather than sent.
	 */
	private function objects(ResponseInterface $response, string $collection): ResponseInterface
	{
		$html = '';
		try {
			$rows = $this->index->fetchIndex($collection)->objects;
		} catch (\Throwable) {
			$rows = [];
		}

		$listed = 0;
		foreach ($rows as $row) {
			$id = (string)($row['id'] ?? '');
			if ($id === '' || ++$listed > JumpStartPageData::PICK_LIMIT) {
				continue;
			}
			$label = $row['title'] ?? $row['name'] ?? '';
			$label = is_string($label) && $label !== '' && $label !== $id ? $label : '';
			// The markup a checklist field renders, so the list takes that field's look.
			$field = sprintf('pick-%s-%d', $collection, $listed);
			$html .= sprintf(
				'<div class="checkbox"><input id="%1$s" class="checkbox" type="checkbox" name="pick[%2$s][]" value="%3$s"><label for="%1$s" class="checkbox-label"><code>%3$s</code>%4$s</label></div>',
				htmlspecialchars($field, ENT_QUOTES),
				htmlspecialchars($collection, ENT_QUOTES),
				htmlspecialchars($id, ENT_QUOTES),
				$label !== '' ? ' ' . htmlspecialchars($label, ENT_QUOTES) : '',
			);
		}
		$html = $html === '' ? '<p class="jump-help">This collection has no objects.</p>' : "<fieldset>{$html}</fieldset>";

		$response->getBody()->write($html);

		return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store');
	}

	/** @param array<string,mixed> $data */
	private function render(ServerRequestInterface $request, ResponseInterface $response, array $data): ResponseInterface
	{
		return $this->twigRenderer->template($response, self::TEMPLATE, [
			'page'   => 'jumpstart',
			'action' => '',
			'url'    => [
				'path'   => $request->getUri()->getPath(),
				'query'  => $request->getUri()->getQuery(),
				'params' => ['page' => 'jumpstart'],
				'page'   => 'utils',
			],
		] + $data);
	}
}
