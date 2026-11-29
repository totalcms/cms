<?php

declare(strict_types=1);

namespace TotalCMS\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle-based implementation of HttpClientInterface.
 */
class GuzzleHttpClient implements HttpClientInterface
{
	public function __construct(private readonly Client $client = new Client())
	{
	}

	/**
	 * @param array<string,mixed> $options
	 */
	#[\Override]
	public function request(string $method, string $url, array $options = []): HttpResponse
	{
		$guzzleOptions = [
			RequestOptions::HTTP_ERRORS => false,
		];

		// Timeout
		if (isset($options['timeout'])) {
			$guzzleOptions[RequestOptions::TIMEOUT] = (int)$options['timeout'];
		}
		if (isset($options['connect_timeout'])) {
			$guzzleOptions[RequestOptions::CONNECT_TIMEOUT] = (int)$options['connect_timeout'];
		}

		// SSL verification
		$guzzleOptions[RequestOptions::VERIFY] = $options['verify_ssl'] ?? true;

		// Redirects
		$followRedirects = $options['follow_redirects'] ?? false;
		if ($followRedirects === false) {
			$guzzleOptions[RequestOptions::ALLOW_REDIRECTS] = false;
		} elseif (is_int($followRedirects)) {
			$guzzleOptions[RequestOptions::ALLOW_REDIRECTS] = ['max' => $followRedirects];
		}
		// true uses Guzzle's default (5 redirects)

		// Headers
		$headers = [];
		if (isset($options['user_agent'])) {
			$headers['User-Agent'] = (string)$options['user_agent'];
		}
		// Merge raw header strings (e.g., "Content-Type: application/json")
		if (isset($options['headers']) && is_array($options['headers'])) {
			foreach ($options['headers'] as $name => $header) {
				// A name => value pair. Without this the value alone is read as
				// a header line, has no colon, and the header is silently lost.
				if (is_string($name)) {
					$headers[$name] = trim((string)$header);

					continue;
				}
				$parts = explode(':', (string)$header, 2);
				if (count($parts) === 2) {
					$headers[trim($parts[0])] = trim($parts[1]);
				}
			}
		}
		if ($headers !== []) {
			$guzzleOptions[RequestOptions::HEADERS] = $headers;
		}

		// Request body
		if (isset($options['body'])) {
			$guzzleOptions[RequestOptions::BODY] = (string)$options['body'];
		}

		// Sink (write response to file)
		if (isset($options['sink'])) {
			$guzzleOptions[RequestOptions::SINK] = $options['sink'];
		}

		// Max download size enforcement via progress callback
		$maxBytes = (int)($options['max_bytes'] ?? 0);
		if ($maxBytes > 0) {
			$guzzleOptions[RequestOptions::PROGRESS] = function (int $downloadTotal, int $downloadedBytes) use ($maxBytes): void {
				if ($downloadTotal > $maxBytes || $downloadedBytes > $maxBytes) {
					throw new \RuntimeException('Download exceeds maximum size limit');
				}
			};
		}

		try {
			$response = $this->client->request($method, $url, $guzzleOptions);
		} catch (GuzzleException $e) {
			// Guzzle 8 no longer lets a progress callback's exception escape the
			// cURL handler: it is wrapped in a RequestException whose message is
			// the generic "An error was encountered during the progress event".
			// Surface our own size-limit message instead so callers (and users)
			// still see why the download stopped.
			$cause = $e->getPrevious();
			if ($cause instanceof \RuntimeException && !$cause instanceof GuzzleException) {
				throw new \RuntimeException('HTTP request failed: ' . $cause->getMessage(), 0, $e);
			}

			throw new \RuntimeException('HTTP request failed: ' . $e->getMessage(), 0, $e);
		}

		return new HttpResponse(
			$response->getStatusCode(),
			(string)$response->getBody(),
			$this->flattenHeaders($response),
		);
	}

	/** @return array<string,string> */
	private function flattenHeaders(ResponseInterface $response): array
	{
		$flat = [];
		foreach ($response->getHeaders() as $name => $values) {
			$flat[strtolower((string)$name)] = implode(', ', $values);
		}

		return $flat;
	}
}
