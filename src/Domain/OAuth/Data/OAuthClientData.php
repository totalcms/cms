<?php

declare(strict_types=1);

namespace TotalCMS\Domain\OAuth\Data;

/**
 * Value object describing an OAuth client (a third-party app that may
 * request tokens). Created either by an admin via the OAuth admin UI
 * (is_dynamic=false), self-registered via RFC 7591, or read from a client ID
 * metadata document (both is_dynamic=true). The last kind has the document's
 * URL as its id and no secret; `refreshed_at` is when it was last read.
 *
 * `secret_hash` is bcrypt of the plaintext secret. The plaintext is
 * shown to the admin exactly once at creation time and is never
 * recoverable afterward.
 */
readonly class OAuthClientData
{
	private const int MAX_URL_LENGTH = 1024;

	/**
	 * @param list<string> $redirectUris
	 * @param list<string> $scopes
	 *
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList") a value object: every
	 * stored field is a property
	 */
	public function __construct(
		public string $id,
		public string $name,
		public string $secretHash,
		public array $redirectUris,
		public array $scopes,
		public bool $isDynamic,
		public bool $isConfidential,
		public string $createdAt,
		public string $createdBy,
		public string $refreshedAt = '',
	) {
	}

	/**
	 * Whether a client id is the URL of a document: https, with a path, and
	 * without a fragment, credentials or dot segments.
	 */
	public static function isDocumentUrl(string $clientId): bool
	{
		if (!str_starts_with($clientId, 'https://') || strlen($clientId) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $clientId) === 1) {
			return false;
		}

		$parts = parse_url($clientId);
		if (!is_array($parts) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass']) || str_contains($clientId, '#')) {
			return false;
		}

		$path = $parts['path'] ?? '';

		return $path !== '' && $path !== '/' && array_intersect(explode('/', rawurldecode($path)), ['.', '..']) === [];
	}

	public function kind(): OAuthClientKind
	{
		return match (true) {
			self::isDocumentUrl($this->id) => OAuthClientKind::Document,
			$this->isDynamic               => OAuthClientKind::Registered,
			default                        => OAuthClientKind::Admin,
		};
	}

	/** Whether this secret authenticates the client. One that has none is not asked for it. */
	public function acceptsSecret(?string $secret): bool
	{
		return !$this->isConfidential || password_verify((string)$secret, $this->secretHash);
	}

	/** The site whose document names this client, or '' for a registered one. */
	public function documentHost(): string
	{
		return $this->kind() === OAuthClientKind::Document ? (string)parse_url($this->id, PHP_URL_HOST) : '';
	}

	/** The id as one URL path segment, for the admin's delete route. */
	public function key(): string
	{
		return $this->kind() === OAuthClientKind::Document ? hash('sha256', $this->id) : $this->id;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			id: (string)$data['id'],
			name: (string)$data['name'],
			secretHash: (string)$data['secret_hash'],
			redirectUris: array_values(array_map(strval(...), (array)$data['redirect_uris'])),
			scopes: array_values(array_map(strval(...), (array)$data['scopes'])),
			isDynamic: (bool)$data['is_dynamic'],
			isConfidential: (bool)$data['is_confidential'],
			createdAt: (string)$data['created_at'],
			createdBy: (string)$data['created_by'],
			refreshedAt: (string)($data['refreshed_at'] ?? ''),
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'id'              => $this->id,
			'name'            => $this->name,
			'secret_hash'     => $this->secretHash,
			'redirect_uris'   => $this->redirectUris,
			'scopes'          => $this->scopes,
			'is_dynamic'      => $this->isDynamic,
			'is_confidential' => $this->isConfidential,
			'created_at'      => $this->createdAt,
			'created_by'      => $this->createdBy,
		] + ($this->refreshedAt === '' ? [] : ['refreshed_at' => $this->refreshedAt]);
	}
}
