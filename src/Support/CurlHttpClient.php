<?php

namespace TotalCMS\Support;

/**
 * cURL-based implementation of HttpClientInterface.
 *
 * This preserves the existing curl behavior while allowing
 * it to be swapped for Guzzle later.
 */
class CurlHttpClient implements HttpClientInterface
{
	/**
	 * @param array<string,mixed> $options
	 */
	#[\Override]
	public function request(string $method, string $url, array $options = []): HttpResponse
	{
		// cURL rejects an empty custom request, and every caller means a real
		// verb — an empty one here would otherwise reach curl_setopt_array and
		// fail somewhere far less obvious than the call site.
		if ($method === '') {
			throw new \InvalidArgumentException('HTTP method cannot be empty');
		}

		$ch = curl_init($url);
		if ($ch === false) {
			throw new \RuntimeException('Failed to initialize cURL');
		}

		$curlOptions = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
		];

		// Timeout
		if (isset($options['timeout'])) {
			$curlOptions[CURLOPT_TIMEOUT] = (int)$options['timeout'];
		}
		if (isset($options['connect_timeout'])) {
			$curlOptions[CURLOPT_CONNECTTIMEOUT] = (int)$options['connect_timeout'];
		}

		// SSL verification
		$verifySSL                           = $options['verify_ssl'] ?? true;
		$curlOptions[CURLOPT_SSL_VERIFYPEER] = $verifySSL;
		$curlOptions[CURLOPT_SSL_VERIFYHOST] = $verifySSL ? 2 : 0;

		// Redirects
		$followRedirects = $options['follow_redirects'] ?? false;
		if ($followRedirects !== false) {
			$curlOptions[CURLOPT_FOLLOWLOCATION] = true;
			$curlOptions[CURLOPT_MAXREDIRS]      = is_int($followRedirects) ? $followRedirects : 5;
		}

		// User agent — an empty string would tell cURL to send no agent at all,
		// which is not what a caller passing the option means, so ignore it and
		// leave cURL's own default in place.
		if (isset($options['user_agent'])) {
			$userAgent = (string)$options['user_agent'];
			if ($userAgent !== '') {
				$curlOptions[CURLOPT_USERAGENT] = $userAgent;
			}
		}

		// Headers
		if (isset($options['headers']) && is_array($options['headers'])) {
			// cURL wants "Name: value" lines; a name => value pair becomes one.
			$lines = [];
			foreach ($options['headers'] as $name => $header) {
				$lines[] = is_string($name) ? $name . ': ' . $header : (string)$header;
			}
			$curlOptions[CURLOPT_HTTPHEADER] = $lines;
		}

		// Request body
		if (isset($options['body'])) {
			$curlOptions[CURLOPT_POSTFIELDS] = (string)$options['body'];
		}

		// POST shorthand
		if ($method === 'POST' && !isset($curlOptions[CURLOPT_POSTFIELDS])) {
			$curlOptions[CURLOPT_POST] = true;
		}

		// Sink (write response to file)
		$sinkFp = null;
		if (isset($options['sink'])) {
			$sink = $options['sink'];
			if (is_string($sink)) {
				$sinkFp = fopen($sink, 'w');
				if ($sinkFp === false) {
					throw new \RuntimeException('Unable to open sink file: ' . $sink);
				}
			} elseif (is_resource($sink)) {
				$sinkFp = $sink;
			}
			if ($sinkFp !== null) {
				$curlOptions[CURLOPT_FILE] = $sinkFp;
				unset($curlOptions[CURLOPT_RETURNTRANSFER]);
			}
		}

		// Max download size enforcement via progress callback
		$maxBytes = (int)($options['max_bytes'] ?? 0);
		if ($maxBytes > 0) {
			$curlOptions[CURLOPT_NOPROGRESS]       = false;
			$curlOptions[CURLOPT_PROGRESSFUNCTION] = fn (
				\CurlHandle $resource,
				int $downloadSize,
				int $downloaded,
				int $uploadSize,
				int $uploaded,
			): int => ($downloadSize > $maxBytes || $downloaded > $maxBytes) ? 1 : 0;
		}

		// Collect response headers; a redirect restarts the block at each status line
		$responseHeaders                     = [];
		$curlOptions[CURLOPT_HEADERFUNCTION] = static function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
			if (str_starts_with($line, 'HTTP/')) {
				$responseHeaders = [];
			} elseif (str_contains($line, ':')) {
				[$name, $value]         = explode(':', $line, 2);
				$name                   = strtolower(trim($name));
				$value                  = trim($value);
				$responseHeaders[$name] = isset($responseHeaders[$name]) ? $responseHeaders[$name] . ', ' . $value : $value;
			}

			return strlen($line);
		};

		curl_setopt_array($ch, $curlOptions);

		$result    = curl_exec($ch);
		$httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);

		// A handle we opened ourselves (sink given as a path) is ours to close;
		// a stream the caller passed in stays theirs
		if ($sinkFp !== null && is_string($options['sink'])) {
			fclose($sinkFp);
		}

		if ($result === false || $curlError !== '') {
			if ($maxBytes > 0 && str_contains($curlError, 'aborted by callback')) {
				throw new \RuntimeException('Download exceeds maximum size limit');
			}
			throw new \RuntimeException('HTTP request failed: ' . ($curlError ?: 'Unknown cURL error'));
		}

		$body = is_string($result) ? $result : '';

		return new HttpResponse($httpCode, $body, $responseHeaders);
	}
}
