<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Builder\Service;

use TotalCMS\Domain\Builder\Data\PageData;
use TotalCMS\Domain\Builder\Data\RouteMatch;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Mailer\Service\EmailLayout;
use TotalCMS\Domain\Mailer\Service\EmailTheme;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Template\Repository\TemplateRepository;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/**
 * Renders Site Builder template previews against a realistic page/object
 * context. The preview pane in the builder editor sends the user-edited
 * template content here along with an optional URL — the service routes the
 * URL through PageRouter to derive the right context (builder page vs.
 * collection-URL match), then renders the user's content with that context.
 *
 * Falls back to path-based context when no URL is supplied (e.g. the user
 * is previewing a layout/partial that has no URL of its own).
 */
readonly class BuilderPreviewService
{
	/** A note above a previewed mail. Its styles are its own: the frame has only the mail's. */
	private const string MAIL_NOTE = '<pre class="cms-twig-error" style="margin:0;padding:12px 16px;background:#fef2f2;color:#991b1b;border-bottom:1px solid #fecaca;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre-wrap;text-align:left;">%s</pre>';

	public function __construct(
		private TwigEngine $twigEngine,
		private BuilderConfigService $builderConfig,
		private IndexReader $indexReader,
		private ObjectFetcher $objectFetcher,
		private PageRouter $pageRouter,
		private EmailLayout $emailLayout,
	) {
	}

	/**
	 * Render a preview for the given template path + content.
	 *
	 * Empty content returns an empty string so the iframe shows nothing
	 * rather than a Twig error.
	 *
	 * Errors are caught and rendered as a styled error box inside the
	 * preview frame — never thrown.
	 */
	public function render(string $path, string $content, string $previewUrl, string $pageId): string
	{
		if ($content === '') {
			return '';
		}

		try {
			if (self::isEmailTheme($path)) {
				return $this->withNotes(fn (): string => $this->emailLayout->sampleMail($content));
			}

			if ($path !== '') {
				$html = $this->twigEngine->renderWithOverride(
					$path,
					$content,
					$this->buildContext($path, $pageId, $previewUrl),
				);

				return self::isEmailLayout($path) ? $this->withNotes(fn (): string => $this->emailLayout->asSent($html)) : $html;
			}

			// Path-less preview (legacy/playground-style snippet) — fall back to string render
			return $this->twigEngine->renderString($content);
		} catch (\Throwable $e) {
			return sprintf(
				'<div class="cms-twig-error"><strong>Preview error:</strong><pre>%s</pre></div>',
				htmlspecialchars($e->getMessage()),
			);
		}
	}

	private static function isEmailLayout(string $path): bool
	{
		return str_starts_with($path, EmailLayout::CATEGORY . '/');
	}

	/** The site's email theme: Sass, shown on the sample mail in the site's layout. */
	private static function isEmailTheme(string $path): bool
	{
		return $path === EmailTheme::SITE_THEME . TemplateRepository::FILE_EXT;
	}

	/**
	 * An email template as the mail that is sent, not as the template: built
	 * by Inky 2 where the site has it, with the email theme, and with every
	 * style written onto the tags. What there is to say about the build (a
	 * mistake in the Sass, a warning) is shown above the mail.
	 *
	 * @param \Closure(): string $mail builds the mail
	 */
	private function withNotes(\Closure $mail): string
	{
		// Notes of a mail built earlier in this process are not this one's.
		$this->emailLayout->takeBuildNotes();
		$mail  = $mail();
		$notes = '';
		foreach ($this->emailLayout->takeBuildNotes() as $note) {
			$notes .= sprintf(self::MAIL_NOTE, htmlspecialchars($note));
		}
		if ($notes === '') {
			return $mail;
		}

		// After the body tag, so the page keeps its doctype and its head.
		$withNotes = preg_replace('~<body\b[^>]*>~i', '$0' . addcslashes($notes, '\\$'), $mail, 1, $placed);

		return $placed === 1 && $withNotes !== null ? $withNotes : $notes . $mail;
	}

	/**
	 * Build the render context for a preview.
	 *
	 * Priority:
	 *   1. If `previewUrl` is provided, run it through PageRouter — that gives
	 *      us a real `page` record + extracted `{param}` values + collection
	 *      context for any URL shape (builder pages, dynamic routes, collection
	 *      URL templates). The user-edited template content is then rendered
	 *      against that real context.
	 *   2. Otherwise, for `pages/*.twig` paths, auto-detect a matching builder-
	 *      page record so `page.*` is at least populated.
	 *   3. Otherwise (layouts/partials/macros/templates with no URL), render
	 *      with an empty page and empty params.
	 *
	 * @return array<string,mixed>
	 */
	private function buildContext(string $path, string $pageId, string $previewUrl): array
	{
		if ($previewUrl !== '') {
			$match = $this->pageRouter->match($previewUrl);
			if ($match instanceof RouteMatch) {
				$data = ['params' => $match->params];
				// Same convention as PageRouterMiddleware: collection-URL
				// matches expose the record as `object`, builder-page matches
				// as `page`. Templates read whichever fits their context.
				if ($match->collection !== null) {
					$data['object'] = $match->pageData;
				} else {
					$data['page'] = $match->pageData;
				}

				return $data;
			}
			// Fall through if URL didn't match — rather than returning empty,
			// at least give the page-template path-based fallback below a chance.
		}

		// An email layout has no page: it is shown around a sample mail.
		if (self::isEmailLayout($path)) {
			return $this->emailLayout->sampleVariables();
		}

		if (!str_starts_with($path, 'pages/')) {
			return ['page' => new PageData([])->toArray(), 'params' => []];
		}

		$collectionId = $this->builderConfig->getPagesCollectionId();
		$pageRecord   = $this->resolvePageRecord($collectionId, $path, $pageId);

		return [
			'page'   => $pageRecord !== null ? new PageData($pageRecord)->toArray() : new PageData([])->toArray(),
			'params' => [],
		];
	}

	/**
	 * Resolve a page record either by explicit ID (preferred — selected from
	 * the editor UI) or by scanning for the first page that uses this template.
	 *
	 * @return array<string,mixed>|null
	 */
	private function resolvePageRecord(string $collectionId, string $path, string $pageId): ?array
	{
		if ($pageId !== '') {
			try {
				return $this->objectFetcher->fetchObject($collectionId, $pageId)->toArrayWithoutPasswords();
			} catch (\Throwable) {
				return null;
			}
		}

		// Path is e.g. "pages/about.twig" — strip prefix + extension to get template name
		$templateName = preg_replace('#^pages/|\\.twig$#', '', $path) ?? '';
		if ($templateName === '') {
			return null;
		}

		try {
			$index = $this->indexReader->fetchIndex($collectionId);
		} catch (\Throwable) {
			return null;
		}

		foreach ($index->objects as $object) {
			if ((string)($object['template'] ?? '') === $templateName) {
				try {
					return $this->objectFetcher->fetchObject($collectionId, (string)$object['id'])->toArrayWithoutPasswords();
				} catch (\Throwable) {
					return $object;
				}
			}
		}

		return null;
	}
}
