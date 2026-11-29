<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Builder;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Builder\Service\BuilderPreviewService;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatWarning;
use TotalCMS\Renderer\RawRenderer;

/**
 * POST /admin/builder/preview — render a Site Builder template preview.
 *
 * The editor JS posts the in-progress template content (plus optional URL
 * + page id) and gets back rendered HTML for the preview iframe.
 *
 * The `X-Twig4-Warning` header carries the editor's Twig 4 warning for the
 * edited content (base64 HTML, empty when there is nothing to warn about), so
 * the warning above the editor follows the edit without a save. The preview
 * is not recorded as an issue of the site: the edit is not saved.
 */
readonly class BuilderPreviewAction
{
	public function __construct(
		private BuilderPreviewService $previewService,
		private RawRenderer $rawRenderer,
		private TwigCompatCollector $twigCompat,
		private TwigCompatScanner $twigCompatScanner,
		private TwigCompatWarning $twigCompatWarning,
	) {
	}

	public function __invoke(
		ServerRequestInterface $request,
		ResponseInterface $response,
	): ResponseInterface {
		$post = (array)$request->getParsedBody();

		$path    = (string)($post['path'] ?? '');
		$content = (string)($post['template'] ?? $post['content'] ?? '');

		[$html, $raised] = $this->twigCompat->capture(fn (): string => $this->previewService->render(
			$path,
			$content,
			(string)($post['previewUrl'] ?? ''),
			(string)($post['pageId'] ?? ''),
		), record: false);

		$response = $response->withHeader('Content-Type', 'text/html');
		if ($path !== '' && $content !== '') {
			$warning  = $this->twigCompatWarning->html($this->twigCompatScanner->editorIssues($path, $content, $raised));
			$response = $response->withHeader('X-Twig4-Warning', base64_encode($warning));
		}

		return $this->rawRenderer->render($response, $html);
	}
}
