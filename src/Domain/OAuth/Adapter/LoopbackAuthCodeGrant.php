<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Adapter;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\Uri\Uri;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\OAuth\Service\ClientMetadataDocuments;

/**
 * The authorization-code grant, with `http://localhost` matched on any port
 * for a client that has a metadata document.
 *
 * Such a document is the same for everyone, so a command-line app cannot list
 * the port it got this time: Claude Code lists `http://localhost/callback`.
 * league ignores the port for 127.0.0.1 and [::1] (RFC 8252 §7.3), but not for
 * localhost. A registered client lists its own port and stays an exact match.
 */
final class LoopbackAuthCodeGrant extends AuthCodeGrant
{
	#[\Override]
	protected function validateRedirectUri(string $redirectUri, ClientEntityInterface $client, ServerRequestInterface $request): void
	{
		if (ClientMetadataDocuments::isDocumentUrl($client->getIdentifier()) && $this->matchesLocalhost($redirectUri, (array)$client->getRedirectUri())) {
			return;
		}

		parent::validateRedirectUri($redirectUri, $client, $request);
	}

	/**
	 * @param array<string> $allowed
	 */
	private function matchesLocalhost(string $redirectUri, array $allowed): bool
	{
		$wanted = $this->localhostWithoutPort($redirectUri);

		return $wanted !== null && in_array($wanted, array_map($this->localhostWithoutPort(...), $allowed), true);
	}

	private function localhostWithoutPort(string $uri): ?string
	{
		try {
			$parsed = Uri::new($uri);
		} catch (\Throwable) {
			return null;
		}

		return $parsed->getScheme() === 'http' && $parsed->getHost() === 'localhost' ? (string)$parsed->withPort(null) : null;
	}
}
