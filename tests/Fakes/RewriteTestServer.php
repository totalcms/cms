<?php

declare(strict_types=1);

namespace Tests\Fakes;

use TotalCMS\Domain\RewriteRules\Service\HtaccessFile;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;

/**
 * The web server, as the installer's test requests see it. `rewrite` is what
 * a rewritten URL in the test folder answers; `file` what a plain file does.
 */
final class RewriteTestServer implements HttpClientInterface
{
	/** @var list<string> */
	public array $requests = [];

	/** Answer for a plain file once the site's own .htaccess has a Total CMS block. */
	public ?int $fileAfterInstall = null;

	/** Runs once, on the first request: something that happens to the site while the test is under way. */
	public ?\Closure $meanwhile = null;

	public function __construct(public string $docroot, public string $rewrite = 'works', public string $file = 'served')
	{
	}

	public function request(string $method, string $url, array $options = []): HttpResponse
	{
		$this->requests[] = $url;
		if ($this->meanwhile !== null) {
			[$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
			$meanwhile();
		}
		$path             = (string)parse_url($url, PHP_URL_PATH);
		$folder           = $this->docroot . dirname($path);
		$pong             = is_file($folder . '/pong.txt') ? (string)file_get_contents($folder . '/pong.txt') : null;

		if ($this->file === 'unreachable') {
			throw new \RuntimeException('Connection refused');
		}
		if (str_ends_with($path, '/pong.txt')) {
			$installed = is_file($this->docroot . '/.htaccess') && HtaccessFile::block((string)file_get_contents($this->docroot . '/.htaccess')) !== null;
			if ($installed && $this->fileAfterInstall !== null) {
				return new HttpResponse($this->fileAfterInstall, 'Internal Server Error');
			}

			return $pong === null ? new HttpResponse(404, 'Not Found') : new HttpResponse(200, $pong);
		}

		return match ($this->rewrite) {
			'works'   => new HttpResponse(200, (string)$pong),
			'ignored' => new HttpResponse(404, 'Not Found'),
			'error'   => new HttpResponse(500, 'Internal Server Error'),
			default   => new HttpResponse(401, 'Authorization Required'),
		};
	}
}
