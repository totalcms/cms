<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Commerce\Store\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Builder\Data\PageData;
use TotalCMS\Domain\Builder\Service\BuilderConfigService;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Twig\Service\TwigEngine;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

/**
 * Lets a store use one of its own Site Builder pages where the store would
 * otherwise show a built-in one: the order page, the pay page.
 *
 * The page's template is rendered with the page as `page`, as the page
 * router gives it, plus whatever the store hands over (`order`, `token`).
 */
final readonly class StorefrontPage
{
	private LoggerInterface $logger;

	public function __construct(
		private ObjectFetcher $objects,
		private TwigEngine $twig,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::Commerce);
	}

	/**
	 * A chosen page that cannot be drawn is logged: the buyer gets the
	 * built-in page, which nobody would otherwise know was not the choice.
	 *
	 * @param array<string,mixed> $vars
	 *
	 * @return string|null the rendered page, or null when no page is set, or it or its template is gone
	 */
	public function render(string $pageId, array $vars): ?string
	{
		if ($pageId === '') {
			return null;
		}

		$pages = BuilderConfigService::DEFAULT_COLLECTION_ID;
		if (!$this->objects->existsObject($pages, $pageId)) {
			$this->logger->warning('The page chosen for the store is gone, so the built-in page is shown', ['page' => $pageId]);

			return null;
		}

		$page     = $this->objects->fetchObject($pages, $pageId)->toArray();
		$template = PageData::templatePath(is_string($page['template'] ?? null) ? $page['template'] : '');
		if ($template === '' || !$this->twig->templateExists($template)) {
			$this->logger->warning('The page chosen for the store has no template to draw, so the built-in page is shown', ['page' => $pageId, 'template' => $template]);

			return null;
		}

		return $this->twig->render($template, $vars + ['page' => $page, 'params' => []]);
	}
}
