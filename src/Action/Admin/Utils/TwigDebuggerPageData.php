<?php

declare(strict_types=1);

namespace TotalCMS\Action\Admin\Utils;

use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatStore;
use TotalCMS\Domain\Twig\Service\TwigLintService;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * Twig Debugger: lint a file under the document root, and the Twig 4
 * readiness report — what the site's templates use that Total CMS 3.8
 * (Twig 4) will refuse. POST `scan` checks every template again; POST
 * `clear` forgets what renders recorded, once those templates are fixed.
 */
final readonly class TwigDebuggerPageData implements UtilsPageData
{
	public function __construct(
		private TwigLintService $twigLintService,
		private Config $config,
		private TwigCompatScanner $compatScanner,
		private TwigCompatStore $compatStore,
		private LoggerFactory $loggerFactory,
	) {
	}

	#[\Override]
	public function build(ServerRequestInterface $request, string $page, string $action): array
	{
		return [
			'lintResults' => $this->lintResults($request),
			'twig4'       => $this->twig4Report($request, $action),
		];
	}

	/**
	 * A check that throws must not take the debugger page down with it; the
	 * page says it could not check rather than that all is well.
	 *
	 * @return array{groups:list<array{template:string,issues:list<array<string,mixed>>}>,count:int,scannedAt:string,scanned:int,done:string,failed:bool}
	 */
	private function twig4Report(ServerRequestInterface $request, string $action): array
	{
		try {
			return $this->runTwig4Report($request, $action);
		} catch (\Throwable $e) {
			$this->loggerFactory->channelLogger(LogChannel::Twig)->error('Twig 4 readiness check failed: ' . $e->getMessage(), ['exception' => $e]);

			return ['groups' => [], 'count' => 0, 'scannedAt' => '', 'scanned' => 0, 'done' => '', 'failed' => true];
		}
	}

	/** @return array{groups:list<array{template:string,issues:list<array<string,mixed>>}>,count:int,scannedAt:string,scanned:int,done:string,failed:bool} */
	private function runTwig4Report(ServerRequestInterface $request, string $action): array
	{
		$done = '';
		if ($request->getMethod() === 'POST' && $action === 'scan') {
			$this->compatScanner->scan();
			$done = 'scan';
		} elseif ($request->getMethod() === 'POST' && $action === 'clear') {
			$this->compatStore->clearRendered();
			$done = 'clear';
		} else {
			$this->compatScanner->scanIfStale();
		}

		$groups = [];
		$issues = $this->compatStore->issues();
		foreach ($issues as $issue) {
			$groups[$issue->template][] = $issue->toView();
		}
		$scan = $this->compatStore->lastScan();

		return [
			'groups'    => array_map(static fn (string $template, array $rows): array => ['template' => $template, 'issues' => $rows], array_keys($groups), array_values($groups)),
			'count'     => count($issues),
			'scannedAt' => $scan['scannedAt'],
			'scanned'   => $scan['scanned'],
			'done'      => $done,
			'failed'    => false,
		];
	}

	/** @return array<string,mixed>|null */
	private function lintResults(ServerRequestInterface $request): ?array
	{
		// Check POST first, then query params
		if ($request->getMethod() === 'POST') {
			$post     = (array)$request->getParsedBody();
			$filepath = isset($post['filepath']) && $post['filepath'] !== '' ? (string)$post['filepath'] : null;
		} else {
			$query    = $request->getQueryParams();
			$filepath = isset($query['filepath']) && $query['filepath'] !== '' ? (string)$query['filepath'] : null;
		}

		return $filepath !== null ? $this->lintTwigFile($filepath) : null;
	}

	/**
	 * Lint a Twig file for syntax errors. The file must live under the
	 * document root, resolved through Config (which always has one — it falls
	 * back to <root>/public) rather than the raw $_SERVER value: an empty root
	 * would make every path "inside" it, since every string starts with "".
	 *
	 * @return array<string,mixed>
	 */
	private function lintTwigFile(string $relativePath): array
	{
		$relativePath = ltrim($relativePath, '/');

		// realpath('') is the working directory, so the empty case is checked first.
		$documentRoot = $this->config->docroot === '' ? false : realpath($this->config->docroot);

		if ($documentRoot === false) {
			return $this->lintError($relativePath, 'Access denied: no document root');
		}

		$realPath = realpath($documentRoot . '/' . $relativePath);

		if ($realPath === false) {
			return $this->lintError($relativePath, "File not found: {$relativePath}");
		}

		// The separator matters: /var/www-old must not pass for a root of /var/www.
		if (!str_starts_with($realPath, rtrim($documentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
			return $this->lintError($relativePath, 'Access denied: path outside document root');
		}

		return $this->twigLintService->lintFile($realPath)->toArray();
	}

	/** @return array<string,mixed> */
	private function lintError(string $relativePath, string $message): array
	{
		return [
			'success' => false,
			'error'   => [
				'message' => $message,
				'line'    => 0,
				'context' => '',
			],
			'file'    => $relativePath,
		];
	}
}
