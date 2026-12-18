<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

use TotalCMS\Domain\RewriteRules\Data\ProbeResult;
use TotalCMS\Support\HttpClientInterface;

/**
 * Finds out what the web server does with rewrite rules in an .htaccess
 * file, in a folder made for the test, before the site's own file is touched.
 *
 * A server that does not allow the rules answers every request under that
 * file with an error. In the site's own folder that is every page and the
 * admin too, with no way left to undo it from the admin. In the test folder
 * it is one request.
 */
final readonly class RewriteProbe
{
	private const string FOLDER = 'tcms-rewrite-test-';

	public function __construct(
		private HttpClientInterface $http,
	) {
	}

	/**
	 * Make the test folder in the document root, with one file in it.
	 *
	 * @return array{dir:string,name:string,token:string}|null Null when it could not be made
	 */
	public function open(string $docRoot): ?array
	{
		$name  = self::FOLDER . bin2hex(random_bytes(8));
		$probe = ['dir' => $docRoot . '/' . $name, 'name' => $name, 'token' => bin2hex(random_bytes(16))];

		if (!@mkdir($probe['dir'], 0o755) || @file_put_contents($probe['dir'] . '/pong.txt', $probe['token']) === false) {
			$this->close($probe);

			return null;
		}

		return $probe;
	}

	/**
	 * Does a rewrite rule in the test folder work?
	 *
	 * The plain file is asked for first. When that does not come back, the
	 * site cannot be reached from the server it runs on, and a failed
	 * rewrite after it would say nothing.
	 *
	 * @param array{dir:string,name:string,token:string} $probe
	 */
	public function rewriteWorks(array $probe, string $baseUrl): ProbeResult
	{
		if ($this->get($probe, $baseUrl, 'pong.txt') !== ProbeResult::Works) {
			return ProbeResult::Unknown;
		}

		// An absolute target: some hosts cannot map a relative one back to a URL.
		$rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule ^ping$ /{$probe['name']}/pong.txt [L]\n</IfModule>\n";
		if (@file_put_contents($probe['dir'] . '/.htaccess', $rules) === false) {
			return ProbeResult::Unknown;
		}

		return $this->get($probe, $baseUrl, 'ping');
	}

	/**
	 * Is the plain file still served? Asked after the site's own file was
	 * written: an error now is that file's doing.
	 *
	 * @param array{dir:string,name:string,token:string} $probe
	 */
	public function fileServed(array $probe, string $baseUrl): ProbeResult
	{
		return $this->get($probe, $baseUrl, 'pong.txt');
	}

	/** @param array{dir:string,name:string,token:string} $probe */
	public function close(array $probe): void
	{
		foreach (['/.htaccess', '/pong.txt'] as $file) {
			if (is_file($probe['dir'] . $file)) {
				@unlink($probe['dir'] . $file);
			}
		}
		if (is_dir($probe['dir'])) {
			@rmdir($probe['dir']);
		}
	}

	/** @param array{dir:string,name:string,token:string} $probe */
	private function get(array $probe, string $baseUrl, string $file): ProbeResult
	{
		try {
			// The request goes to this site itself and reads back a random
			// value written a moment ago, so a certificate that does not
			// match from the inside (common on a loopback) costs nothing.
			$response = $this->http->request('GET', rtrim($baseUrl, '/') . '/' . $probe['name'] . '/' . $file, [
				'timeout'          => 5,
				'connect_timeout'  => 3,
				'follow_redirects' => 3,
				'verify_ssl'       => false,
			]);
		} catch (\Throwable) {
			return ProbeResult::Unknown;
		}

		return match (true) {
			$response->statusCode === 200 && str_contains($response->body, $probe['token']) => ProbeResult::Works,
			$response->statusCode >= 500                                                    => ProbeResult::Error,
			$response->statusCode === 404                                                   => ProbeResult::Ignored,
			default                                                                         => ProbeResult::Unknown,
		};
	}
}
