<?php

namespace TotalCMS\Domain\License\Service;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\License\Data\LicenseData;
use TotalCMS\Domain\License\Data\LicenseTokenClaims;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\License\Exception\UnknownDomainException;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\Version;

/**
 * License validation service.
 */
class LicenseValidator
{
	private const string JWT_SECRET = 'VwRmMdlSNBD1soVXlNklfzKTkXpU5Bnc4cAiQrCi3tvsHfVpz3L2XDrCxv3UImAj';

	/** @var LicenseData|null In-memory cache for current request */
	private ?LicenseData $cachedResult = null;

	/**
	 * How long to wait after a failed check before the license server is asked
	 * again, in seconds. Without it a site whose answers are refused, or that
	 * cannot reach the server, asks on every request, and during a fault on
	 * the server that is every site at once. A forced check and a cleared
	 * license do not wait.
	 */
	private const int RETRY_PAUSE = 300;

	/** The claims of the RS256 token behind the license in use, when it has one. */
	private ?LicenseTokenClaims $claims = null;

	/**
	 * Why this request has no license, once that is known. A page asks for the
	 * license many times; without this each ask would be another request to
	 * the license server, with the same result.
	 */
	private ?LicenseException $failure = null;

	private readonly LoggerInterface $logger;

	/**
	 * Every parameter is required on purpose. PHP-DI fills no optional
	 * parameter, and from 3.5.0 to 3.6.12 the offline validator and the logger
	 * were optional: the container built this class without them, so an offline
	 * license file was never read and the license log stayed empty.
	 */
	public function __construct(
		private readonly Config $config,
		private readonly CacheManager $cacheManager,
		private readonly HttpClientInterface $httpClient,
		private readonly OfflineLicenseValidator $offlineValidator,
		LoggerFactory $loggerFactory,
		private readonly LicenseTokenVerifier $tokenVerifier,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::License);
	}

	/**
	 * Validate license for current domain and version.
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public function validateLicense(bool $forceRefresh = false): LicenseData
	{
		// Return in-memory cached result (unless force refresh)
		if (!$forceRefresh && $this->cachedResult instanceof LicenseData) {
			return $this->cachedResult;
		}
		if (!$forceRefresh && $this->failure instanceof LicenseException) {
			throw $this->failure;
		}

		// Skip license validation for preview environment
		// This prevents rate limiting when many users preview simultaneously
		if ($this->isPreviewEnvironment()) {
			$this->cachedResult = LicenseData::preview($this->config->domain);

			return $this->cachedResult;
		}

		// Check for offline license first (takes precedence over online)
		$offlineLicense = $this->validateOfflineLicense();
		if ($offlineLicense instanceof LicenseData) {
			$this->cachedResult = $offlineLicense;

			return $this->cachedResult;
		}

		// Check cache first (unless force refresh)
		if (!$forceRefresh) {
			$cached = $this->getCachedLicense();
			if ($cached instanceof LicenseData && $cached->isCacheValid()) {
				$this->cachedResult = $cached;

				return $this->cachedResult;
			}

			// The last check failed a moment ago: do not ask again yet.
			$pause = $this->cacheManager->licenseCheckPause(LicenseData::CACHE_KEY);
			if ($pause !== null && $pause['until'] > time()) {
				return $this->withoutAsking($cached, $pause['reason']);
			}
		}

		// The command line of a site whose domain is not set and that nobody
		// has loaded in a browser. The server is not asked about the literal
		// 'unknown': its answer would be about no site at all, and with
		// auto_trial the question alone can start a trial. No wait is set
		// either, since nothing failed.
		if ($this->domainUnknown()) {
			return $this->withoutDomain();
		}

		try {
			// Make API call for fresh validation. An answer whose token cannot be
			// trusted is thrown out here, and the stored answer below is used.
			$licenseData = $this->checkToken($this->callLicenseApi());

			$licenseInfo = $licenseData->toArray();
			unset($licenseInfo['validationToken']);
			$this->logger->info('License validated via API', $licenseInfo);

			// Cache the result
			$this->cacheLicense($licenseData);
			$this->cachedResult = $licenseData;

			return $licenseData;
		} catch (\Exception $e) {
			$this->cacheManager->pauseLicenseChecks(LicenseData::CACHE_KEY, self::RETRY_PAUSE, $e->getMessage());

			// Said out loud: without this line a server that signs badly, or
			// cannot be reached, is invisible for as long as a stored answer lasts.
			$this->logger->warning('License answer refused or not received', ['error' => $e->getMessage(), 'retryInSeconds' => self::RETRY_PAUSE]);

			// Try cached data as fallback, even if expired
			return $this->withoutAsking($this->getCachedLicense(), $e->getMessage(), $e);
		}
	}

	/**
	 * The license to use when the server was not asked, or its answer could
	 * not be used: the stored answer, even past its refresh age. With none,
	 * the failure, which the middleware turns into a site that serves its
	 * pages and refuses saves.
	 *
	 * @throws LicenseException
	 */
	private function withoutAsking(?LicenseData $stored, string $reason, ?\Throwable $previous = null): LicenseData
	{
		if ($stored instanceof LicenseData) {
			$this->cachedResult = $stored;

			return $stored;
		}

		$this->failure = new LicenseException('License validation failed and no cached data available: ' . $reason, 0, $previous);

		throw $this->failure;
	}

	/**
	 * Whether there is a domain to validate. config/defaults.php falls back
	 * to the literal 'unknown' when a request has no Host header and no
	 * SERVER_NAME, which is the command line before a page request has
	 * recorded the site's address.
	 */
	private function domainUnknown(): bool
	{
		return in_array($this->config->domain, ['', 'unknown'], true);
	}

	/**
	 * The license when the domain is not known: the stored answer if there is
	 * one, as when the server cannot be reached, and otherwise a failure that
	 * says what is missing.
	 *
	 * @throws UnknownDomainException
	 */
	private function withoutDomain(): LicenseData
	{
		$stored = $this->getCachedLicense();
		if ($stored instanceof LicenseData) {
			$this->cachedResult = $stored;

			return $stored;
		}

		$this->failure = new UnknownDomainException();

		throw $this->failure;
	}

	/**
	 * Check for valid offline license.
	 */
	private function validateOfflineLicense(): ?LicenseData
	{
		return $this->offlineValidator->validate();
	}

	/**
	 * Check if an offline license file exists.
	 */
	public function hasOfflineLicense(): bool
	{
		return $this->offlineValidator->hasOfflineLicense();
	}

	/**
	 * Why the offline license file was rejected, or null when there is none or
	 * it validated.
	 */
	public function getOfflineLicenseError(): ?string
	{
		return $this->offlineValidator->getValidationError();
	}

	/**
	 * Get offline license details for display.
	 *
	 * @return array<string,mixed>|null
	 */
	public function getOfflineLicenseDetails(): ?array
	{
		return $this->offlineValidator->getDetails();
	}

	/**
	 * Get the expected filename for the offline license.
	 */
	public function getOfflineLicenseFilename(): ?string
	{
		return $this->offlineValidator->getExpectedFilename();
	}

	/**
	 * Get the expected directory for the offline license.
	 */
	public function getOfflineLicenseDirectory(): ?string
	{
		return $this->offlineValidator->getExpectedDirectory();
	}

	/**
	 * Get cached license data.
	 */
	private function getCachedLicense(): ?LicenseData
	{
		$cached = $this->cacheManager->getLicenseData(LicenseData::CACHE_KEY);

		if (!$cached instanceof LicenseData) {
			return null;
		}

		// Check for old cached objects missing new properties (e.g., dnsVerified)
		// Accessing an uninitialized typed property throws an Error
		try {
			$cached->toArray(); // This will throw if any property is uninitialized
		} catch (\Error) {
			// Clear invalid cache and return null to trigger fresh API call
			$this->clearCache();

			return null;
		}

		// A stored answer is trusted no further than a fresh one: its token is
		// checked again on every read, so a file edited by hand, or a token
		// past its date, is not used and the server is asked. It is ignored,
		// not deleted: when the cause is this server's clock, the same answer
		// is good again once the clock is right, and the next good answer
		// from the license server replaces it either way.
		try {
			return $this->checkToken($cached);
		} catch (LicenseException $e) {
			$this->logger->warning('Stored license answer not used', ['error' => $e->getMessage()]);

			return null;
		}
	}

	/**
	 * Check the token an answer carries, and return the answer to use.
	 *
	 *   - RS256 (the license manager): verified against the built-in public
	 *     keys. The license facts are then taken from the token, not from the
	 *     unsigned JSON beside it. A token that fails is never tried as HS256.
	 *   - Anything else with a token (the old license server signs HS256):
	 *     the check Total CMS has always made, and the JSON is used as it is.
	 *   - No token: accepted, as it always has been.
	 *
	 * The last two end with the release that requires a signed answer.
	 *
	 * @throws LicenseException when the token cannot be trusted
	 */
	private function checkToken(LicenseData $licenseData): LicenseData
	{
		$token = $licenseData->validationToken;

		if ($token === null) {
			$this->claims = null;

			return $licenseData;
		}

		if (LicenseTokenVerifier::algorithm($token) !== 'RS256') {
			$this->validateJwtToken($token);
			$this->claims = null;

			return $licenseData;
		}

		try {
			$claims = $this->tokenVerifier->verify($token, $this->config->domain);
		} catch (LicenseException $e) {
			throw new LicenseException('License response signature is not valid: ' . $e->getMessage(), 0, $e);
		}

		$this->claims = $claims;

		return $licenseData->withVerified($claims->data, $this->getCurrentVersion(), time());
	}

	/**
	 * What the verified token behind the current license says: the main
	 * domain, the testing domains and their limit, the key's last characters.
	 * Null when the license in use has no RS256 token (an offline license, the
	 * old license server, a preview) or cannot be validated at all.
	 */
	public function verifiedClaims(): ?LicenseTokenClaims
	{
		try {
			$this->validateLicense();
		} catch (LicenseException) {
			return null;
		}

		return $this->claims;
	}

	/**
	 * Cache license data.
	 */
	private function cacheLicense(LicenseData $licenseData): void
	{
		$this->cacheManager->storeLicenseData(LicenseData::CACHE_KEY, $licenseData, LicenseData::CACHE_STORAGE_TTL);
	}

	/**
	 * Clear cached license data.
	 */
	public function clearCache(): void
	{
		$this->cachedResult = null;
		$this->claims       = null;
		$this->failure      = null;
		$this->cacheManager->clearLicenseData(LicenseData::CACHE_KEY);
	}

	/**
	 * Register a trial contact with the license server. Returns the API
	 * response: status 'verification_required' (code emailed) or
	 * 'trial_created' (email already verified — trial is live).
	 *
	 * @throws LicenseException
	 *
	 * @return array<string,mixed>
	 */
	public function registerTrial(string $name, string $email): array
	{
		$response = $this->makeHttpRequest('/trial/register', [
			'domain' => $this->config->domain,
			'name'   => $name,
			'email'  => $email,
		]);

		if (($response['status'] ?? '') === 'trial_created') {
			$this->clearCache();
		}

		return $response;
	}

	/**
	 * Redeem a 6-digit verification code, creating the trial.
	 *
	 * @throws LicenseException
	 *
	 * @return array<string,mixed>
	 */
	public function verifyTrial(string $email, string $code): array
	{
		$response = $this->makeHttpRequest('/trial/verify', [
			'domain' => $this->config->domain,
			'email'  => $email,
			'code'   => $code,
		]);

		if (($response['status'] ?? '') === 'trial_created') {
			$this->clearCache();
		}

		return $response;
	}

	/**
	 * Call license validation API, letting the server resolve trial state
	 * gracefully via auto_trial=true.
	 *
	 * auto_trial no longer implies the server will always mint a trial —
	 * whether a trial is actually created is decided server-side by the
	 * AUTO_TRIAL_CREATION flag. When that flag is off, an unlicensed domain
	 * gets back a registration-required response, which LicenseData maps to
	 * valid:false, trial:false, registered:false so the client can route the
	 * operator to registerTrial()/verifyTrial() instead of assuming a trial
	 * already exists.
	 */
	private function callLicenseApi(): LicenseData
	{
		$domain  = $this->config->domain;
		$version = $this->getCurrentVersion();

		$payload = [
			'domain'  => $domain,
			'version' => $version,
		];

		// auto_trial=true just asks the server to resolve trial state gracefully;
		// it does not guarantee a trial gets minted (see this method's docblock above)
		$response = $this->makeHttpRequest('/license/validate?auto_trial=true', $payload);

		// May come back valid (license or minted trial) or registration-required —
		// fromApiResponse() maps either shape onto LicenseData
		return LicenseData::fromApiResponse($response);
	}

	/**
	 * Get current CMS version.
	 */
	private function getCurrentVersion(): string
	{
		return Version::number();
	}

	/**
	 * Check a token from the old license server (HS256, shared secret).
	 *
	 * @throws LicenseException
	 */
	private function validateJwtToken(string $token): void
	{
		try {
			// Validate JWT token with shared secret
			$decoded = JWT::decode($token, new Key(self::JWT_SECRET, 'HS256'));

			// Basic token validation - expiresAt is in ISO format
			if (isset($decoded->expiresAt)) {
				$expiresAt = new \DateTime($decoded->expiresAt);
				if ($expiresAt < new \DateTime()) {
					throw new LicenseException('JWT token has expired');
				}
			} elseif (isset($decoded->exp) && $decoded->exp < time()) {
				// Fallback for old-style exp claim
				throw new LicenseException('JWT token has expired');
			}

			// JWT token validation passed
		} catch (\Throwable $e) {
			// Throwable: the JWT library ends with a TypeError, not an exception,
			// on a header whose `kid` is not a string.
			throw new LicenseException('JWT token validation failed: ' . $e->getMessage(), (int)$e->getCode(), $e);
		}
	}

	/**
	 * The old embedded store's page for this install's domain.
	 *
	 * @deprecated The admin no longer embeds the store: its License screen is
	 *             built from LicenseScreenBuilder, and the links out come from
	 *             StoreLinks. Nothing in Total CMS calls this. It stays for
	 *             one release, for templates that still do, and answers the
	 *             page the license server keeps at the old address.
	 */
	public function getStoreUrl(): string
	{
		return $this->getApiBaseUrl() . '/store/' . $this->config->domain;
	}

	/**
	 * Check if running in preview environment.
	 */
	private function isPreviewEnvironment(): bool
	{
		return $this->config->env === 'preview';
	}

	/**
	 * The license API URL is deliberately a hardcoded constant, not config:
	 * a configurable value would let an install point itself at a spoof
	 * license server. Dev/staging license-server work is tested against the
	 * license repo directly, not through a T3 client override.
	 */
	private function getApiBaseUrl(): string
	{
		return Config::LICENSE_API_URL;
	}

	/**
	 * Make HTTP request to license API.
	 *
	 * @param array<string,mixed> $payload
	 *
	 * @throws LicenseException
	 *
	 * @return array<string,mixed>
	 */
	private function makeHttpRequest(string $endpoint, array $payload): array
	{
		$url         = $this->getApiBaseUrl() . $endpoint;
		$jsonPayload = json_encode($payload);

		if ($url === '') {
			throw new LicenseException('Invalid license API URL');
		}

		if ($jsonPayload === false) {
			throw new LicenseException('Failed to encode request payload');
		}

		try {
			$response = $this->httpClient->request('POST', $url, [
				'body'              => $jsonPayload,
				'headers'           => [
					'Content-Type: application/json',
					'User-Agent: Total CMS/' . $this->getCurrentVersion(),
				],
				'timeout'           => 5,
				'connect_timeout'   => 2,
				'follow_redirects'  => 3,
				'verify_ssl'        => true,
				'user_agent'        => 'Total CMS/' . $this->getCurrentVersion(),
			]);
		} catch (\RuntimeException $e) {
			throw new LicenseException('HTTP request failed: ' . $e->getMessage(), 0, $e);
		}

		$decodedResponse = $response->json();

		if ($decodedResponse === null) {
			throw new LicenseException(
				'Invalid JSON response from license server. HTTP Code: ' . $response->statusCode
			);
		}

		// Check for API error responses
		if (isset($decodedResponse['error'])) {
			$errorMessage = is_array($decodedResponse['error'])
				? (string)json_encode($decodedResponse['error'])
				: $decodedResponse['error'];
			throw new LicenseException(
				$errorMessage,
				$decodedResponse['code'] ?? $response->statusCode
			);
		}

		// Check for HTTP error codes
		if ($response->statusCode >= 400) {
			$errorMessage = 'HTTP Error';
			if (isset($decodedResponse['error'])) {
				$errorMessage = is_array($decodedResponse['error'])
					? (string)json_encode($decodedResponse['error'])
					: $decodedResponse['error'];
			}
			throw new LicenseException($errorMessage, $response->statusCode);
		}

		return $decodedResponse;
	}
}
