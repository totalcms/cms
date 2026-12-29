<?php

declare(strict_types=1);

namespace TotalCMS\Bundled\S3Uploads\Action;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use TotalCMS\Bundled\S3Uploads\Access\S3Access;
use TotalCMS\Bundled\S3Uploads\Serving\DownloadCounter;
use TotalCMS\Bundled\S3Uploads\Serving\PointerLocator;
use TotalCMS\Bundled\S3Uploads\Serving\UrlResolver;
use TotalCMS\Domain\Auth\Access\Data\FileDecision;
use TotalCMS\Domain\Auth\Access\Service\FileAccessManager;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\FileDownloadedPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Renderer\TwigRenderer;

/**
 * GET|HEAD /api/ext/totalcms/s3-uploads/stream/{collection}/{id}/{property}[/{file}]
 * GET|HEAD /api/ext/totalcms/s3-uploads/download/{collection}/{id}/{property}[/{file}].
 *
 * The public links templates print, named and behaving as core's own
 * `/stream` and `/download` file routes do. Both count the hit and redirect to
 * the file; neither sends its bytes.
 *
 * - `/stream` shows the file: the bucket or CDN for a public bucket, a
 *   short-lived signed link for a private one. It counts and nothing more, so
 *   a feed or a player that uses it does not flood listeners.
 * - `/download` saves the file under its original name, always through a
 *   signed link (only a signed request can set the name). It also fires
 *   `file.downloaded`, and a protected one is written to the file-access log
 *   with the member who took it.
 *
 * Who may have a protected file is core's decision, the one its own file
 * links ask ({@see FileAccessManager::decide()}), and a refusal is answered as
 * core answers it: `/download` sends a visitor to the login page and shows a
 * member core's denied page; `/stream` has no page to show a player, so both
 * are a 403.
 *
 * The destination always comes from the stored pointer, never from the
 * request, so this cannot be used to redirect anywhere else. What is counted
 * is the redirect; the bucket serves the bytes, so whether the transfer
 * finished is not known here.
 */
final readonly class DownloadRedirectAction
{
	/**
	 * @param \Closure(string, string): string $loginUrl the login page for a collection, returning to a URL afterwards
	 */
	public function __construct(
		private PointerLocator $locator,
		private UrlResolver $urls,
		private DownloadCounter $counter,
		private S3Access $access,
		private FileAccessManager $files,
		private \Closure $loginUrl,
		private TwigRenderer $twig,
		private EventDispatcher $events,
	) {
	}

	/** @param array<string,string> $args */
	public function __invoke(ServerRequestInterface $request, ResponseInterface $response, array $args = []): ResponseInterface
	{
		$collection = (string)($args['collection'] ?? '');
		$id         = (string)($args['id'] ?? '');
		$property   = (string)($args['property'] ?? '');
		$fileId     = (string)($args['file'] ?? '');
		$download   = ($args['mode'] ?? 'stream') === 'download';

		$found = $this->locator->find($collection, $id, $property, $fileId);
		if ($found === null) {
			throw new HttpNotFoundException($request, 'File not found');
		}
		$pointer = $found['pointer'];

		$access = $this->files->decide($collection, $this->answersToGroups($found['settings']));
		if (!$access->passes()) {
			return $this->refuse($request, $response, $collection, $access, $download);
		}

		if ($this->counts($request)) {
			$this->counter->increment($collection, $id, $fileId === '' ? $property : $property . '/' . $fileId);
			if ($download) {
				$this->report($collection, $id, $property, $pointer->name, $access->isProtected());
			}
		}

		$location = $download ? $this->urls->downloadUrl($pointer) : $this->urls->directUrl($pointer);

		return $response
			->withStatus(302)
			->withHeader('Location', $location)
			->withHeader('Cache-Control', 'no-store')
			->withHeader('Referrer-Policy', 'no-referrer');
	}

	/**
	 * Whether this file answers to its collection's access groups: it does,
	 * unless the property sets `protectedByCollection` to false. That is
	 * core's setting for its own file fields, with core's default: in a
	 * collection with groups a file is protected until the schema says
	 * otherwise.
	 *
	 * @param array<string,mixed> $settings
	 */
	private function answersToGroups(array $settings): bool
	{
		// A site with authentication switched off has no login to send anyone to.
		if ($this->access->open()) {
			return false;
		}

		// A hand-written schema may say "false" or 0. Only a clear no opens the
		// file; anything else, a typo included, leaves it protected.
		return filter_var($settings['protectedByCollection'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true;
	}

	/**
	 * Answer a refusal as core's own file routes do.
	 *
	 * @throws HttpForbiddenException on `/stream`
	 */
	private function refuse(ServerRequestInterface $request, ResponseInterface $response, string $collection, FileDecision $access, bool $download): ResponseInterface
	{
		if (!$download) {
			throw new HttpForbiddenException($request, $access->refusal());
		}

		if ($access === FileDecision::Login) {
			return $response->withStatus(302)->withHeader('Location', ($this->loginUrl)($collection, (string)$request->getUri()));
		}

		return $this->twig->template($response->withStatus(403), 'admin/denied.twig');
	}

	/**
	 * Tell the rest of the site about a counted download, as core does for its
	 * own files. Bookkeeping only: it must never fail the download.
	 *
	 * @param bool $protected whether access groups stand in front of the file
	 */
	private function report(string $collection, string $id, string $property, string $filename, bool $protected): void
	{
		try {
			if ($protected) {
				$this->files->logDownload($collection, $id, $property, $filename);
			}

			$this->events->dispatch(CoreEvent::FILE_DOWNLOADED, new FileDownloadedPayload($collection, $id, $property, $filename, '', $protected));
		} catch (\Throwable) {
			// The file is still served.
		}
	}

	/**
	 * A GET for the file from its first byte. HEAD, a seek into the file and the
	 * two-byte probe media players send first are not downloads.
	 */
	private function counts(ServerRequestInterface $request): bool
	{
		if ($request->getMethod() !== 'GET') {
			return false;
		}

		$range = strtolower(str_replace(' ', '', $request->getHeaderLine('Range')));

		return $range === '' || (str_starts_with($range, 'bytes=0-') && $range !== 'bytes=0-1');
	}
}
