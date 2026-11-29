<?php

namespace TotalCMS\Action\Admin;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Playground\Service\PlaygroundLister;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatKind;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatCollector;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatScanner;
use TotalCMS\Domain\Twig\Compat\Service\TwigCompatWarning;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Renderer\RawRenderer;
use TotalCMS\Renderer\TwigRenderer;

readonly class AdminPlaygroundAction
{
	public function __construct(
		private TwigRenderer $twigRenderer,
		private TwigEngine $twigEngine,
		private RawRenderer $rawRenderer,
		private PlaygroundLister $playgroundLister,
		private TwigCompatCollector $twigCompat,
		private TwigCompatScanner $twigCompatScanner,
		private TwigCompatWarning $twigCompatWarning,
	) {
	}

	/** @param array<string,string> $args The routing arguments */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
	{
		// Handle HTMX POST requests - return only the results fragment
		if ($request->getMethod() === 'POST' && $request->getHeaderLine('HX-Request') === 'true') {
			return $this->renderResultsFragment($request, $response);
		}

		// Provision the reserved playground collection on first visit so the
		// snippet list/autosave have somewhere to write (mirrors how the
		// automations/mailer admin pages ensure their collections on entry).
		$this->playgroundLister->ensureCollection();

		// Handle GET requests for the playground page
		return $this->twigRenderer->template($response, 'admin/playground.twig', [
			'url' => [
				'path'       => $request->getUri()->getPath(),
				'query'      => $request->getUri()->getQuery(),
				'page'       => 'playground',
				'id'         => $args['id'] ?? '',
				'collection' => 'playground',
			],
		]);
	}

	private function renderResultsFragment(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$post    = (array)$request->getParsedBody();
		$render  = '';
		$warning = '';

		if (isset($post['twig'])) {
			$twig   = (string)$post['twig'];
			$raised = [];
			try {
				// A snippet is not part of the site: what it raises is shown, not recorded.
				[$render, $raised] = $this->twigCompat->capture(fn (): string => $this->twigEngine->renderString($twig), record: false);
			} catch (\Throwable $e) {
				$render = '<div class="cms-twig-error"><strong>Error:</strong> <pre>' .
					htmlspecialchars($e->getMessage()) .
					'</pre></div>';
			}
			$warning = $this->twigCompatWarning->html($this->snippetIssues($twig, $raised));
		}

		$html     = $warning . $this->buildResultsFragment($render);
		$response = $response->withHeader('Content-Type', 'text/html');

		return $this->rawRenderer->render($response, $html);
	}

	/**
	 * What Twig 4 will refuse in a snippet: a fresh compile (a cached snippet
	 * repeats none of its compile-time notices) and what its render raised,
	 * once each.
	 *
	 * @param list<TwigCompatIssue> $raised
	 *
	 * @return list<TwigCompatIssue>
	 */
	private function snippetIssues(string $twig, array $raised): array
	{
		$name   = 'playground.twig';
		$issues = [];
		foreach ([...$this->twigCompatScanner->check($name, $twig), ...$raised] as $issue) {
			// The render ran it as a string template under a generated name.
			$issue = new TwigCompatIssue($issue->kind, $issue->template !== '' ? str_replace($issue->template, $name, $issue->message) : $issue->message, $name, $issue->line, $issue->source);
			// Twig names the template inside its message, so compare without it.
			$issues[$issue->kind->value . ':' . $issue->line] ??= $issue;
		}

		return array_values(array_filter($issues, static fn (TwigCompatIssue $issue): bool => $issue->kind !== TwigCompatKind::SyntaxError));
	}

	private function buildResultsFragment(string $results): string
	{
		if ($results === '') {
			return '';
		}

		$escaped = htmlspecialchars($results);

		return <<<HTML
		<h2>Results</h2>
		<div class="result-section">
			<h3>Rendered HTML</h3>
			<div class="rendered-output">{$results}</div>
		</div>
		<div class="result-section">
			<h3>HTML</h3>
			<textarea id="html-output">{$escaped}</textarea>
		</div>
		HTML;
	}
}
