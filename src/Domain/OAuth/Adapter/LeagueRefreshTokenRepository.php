<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Adapter;

use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use TotalCMS\Domain\OAuth\Data\OAuthGrantData;
use TotalCMS\Domain\OAuth\Repository\OAuthGrantRepository;
use TotalCMS\Domain\OAuth\Repository\OAuthReplayDetector;
use TotalCMS\Domain\OAuth\Service\OAuthActivityLogger;

/**
 * Bridges league's RefreshTokenRepositoryInterface to T3's OAuthGrantRepository.
 *
 * Refresh tokens are stored as grant records keyed by a SHA-256 hash of the
 * token identifier. Access tokens are stateless JWTs; the grant record carries
 * the client ID, user ID, scopes, and expiry for later introspection.
 */
final class LeagueRefreshTokenRepository implements RefreshTokenRepositoryInterface
{
	/**
	 * The grant a refresh just replaced. league revokes the old token and then
	 * stores the new one in the same request, without naming the old one again.
	 */
	private ?OAuthGrantData $replaced = null;

	public function __construct(
		private readonly OAuthGrantRepository $grants,
		private readonly OAuthReplayDetector $replayDetector,
		private readonly OAuthActivityLogger $activityLogger,
	) {
	}

	#[\Override]
	// @phpstan-ignore-next-line return.unusedType
	public function getNewRefreshToken(): RefreshTokenEntityInterface
	{
		// Nullable per interface contract; T3 never returns null here.
		return new LeagueRefreshTokenEntity();
	}

	#[\Override]
	public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
	{
		$accessToken    = $refreshTokenEntity->getAccessToken();
		$userIdentifier = $accessToken->getUserIdentifier();

		/** @var list<string> $scopes */
		$scopes = array_map(
			static fn (ScopeEntityInterface $s): string => $s->getIdentifier(),
			$accessToken->getScopes(),
		);

		$now      = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$clientId = $accessToken->getClient()->getIdentifier();
		$userId   = $userIdentifier ?? '';
		$replaced = $this->replaced;

		$this->replaced = null;

		$grant = new OAuthGrantData(
			id: $this->generateId(),
			clientId: $clientId,
			userId: $userId,
			scopes: $scopes,
			refreshTokenHash: hash('sha256', $refreshTokenEntity->getIdentifier()),
			issuedAt: $now->format(DATE_ATOM),
			expiresAt: $refreshTokenEntity->getExpiryDateTime()->format(DATE_ATOM),
			connectionId: $replaced instanceof OAuthGrantData && $replaced->clientId === $clientId && $replaced->userId === $userId ? $replaced->connection() : '',
		);

		$this->grants->save($grant);
	}

	#[\Override]
	public function revokeRefreshToken(string $tokenId): void
	{
		$hash  = hash('sha256', $tokenId);
		$grant = $this->grants->findByRefreshTokenHash($hash);
		if ($grant instanceof OAuthGrantData) {
			$this->replayDetector->recordRotated($hash, $grant->clientId, $grant->userId, $grant->connection());
			$this->grants->delete($grant->id);
			$this->replaced = $grant;
		}
	}

	#[\Override]
	public function isRefreshTokenRevoked(string $tokenId): bool
	{
		$hash = hash('sha256', $tokenId);

		if ($this->grants->findByRefreshTokenHash($hash) instanceof OAuthGrantData) {
			return false; // grant is live
		}

		// No live grant — check if this hash was previously rotated out.
		$rotated = $this->replayDetector->getRotatedIdentity($hash);
		if ($rotated !== null) {
			// REPLAY DETECTED. Revoke the connection the token belonged to, or
			// every grant of this client+user when the record names none.
			$clientId = $rotated['client_id'];
			$userId   = $rotated['user_id'];
			$only     = $rotated['connection_id'];

			$grantsForClient = $this->grants->findByClientId($clientId);
			$revokedGrantId  = null;
			foreach ($grantsForClient as $g) {
				if ($g->userId === $userId && ($only === '' || $g->connection() === $only)) {
					$this->grants->delete($g->id);
					$revokedGrantId ??= $g->id;
				}
			}

			$this->activityLogger->refreshReplayDetected(
				$clientId,
				$revokedGrantId ?? '',
				$hash,
			);
		}

		return true; // either way, this specific token is revoked
	}

	/**
	 * Generate a random UUIDv4 string for the grant record id.
	 */
	private function generateId(): string
	{
		$bytes = random_bytes(16);
		// Set version 4 bits.
		$bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
		// Set variant bits.
		$bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

		return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
	}
}
