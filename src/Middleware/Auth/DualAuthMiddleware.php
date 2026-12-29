<?php

declare(strict_types=1);

namespace TotalCMS\Middleware\Auth;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Auth\Access\Service\OperationDetector;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Auth\Login\Service\LoginRedirector;
use TotalCMS\Domain\Auth\Login\Service\PersistentLoginService;
use TotalCMS\Domain\Auth\Login\Service\SessionActivityTracker;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\License\Data\EditionFeature;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Media\Data\PublicUploadGrant;
use TotalCMS\Domain\Media\Service\PublicUploadPolicy;
use TotalCMS\Domain\Object\Service\UniqueValueChecker;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Security\CSRF\CSRFRequestValidator;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Middleware\Access\CollectionAccessMiddleware;
use TotalCMS\Renderer\ForbiddenRenderer;
use TotalCMS\Renderer\JsonRenderer;
use TotalCMS\Support\Config;

/**
 * Dual Authentication Middleware.
 *
 * Supports BOTH API key authentication AND session authentication.
 * Tries API key first (from Authorization header), falls back to session auth.
 *
 * Bearer-authenticated requests are passed through without further auth:
 * when OAuthBearerMiddleware (mounted as an outer layer on the /api/ group)
 * successfully validates a JWT it sets the `oauth_access_token_id` request
 * attribute. The presence of that attribute means the request is already
 * authenticated via OAuth — attempting API key or session auth on top of it
 * would be redundant (and would fail, since the Bearer JWT is not a stored
 * API key).
 */
readonly class DualAuthMiddleware implements MiddlewareInterface
{
	/** What a session request is told when it does not show it came from this site. */
	public const string CSRF_MESSAGE = 'CSRF validation failed. Session-authenticated API requests must come from this site, or carry the CSRF token (X-CSRF-Token header or csrf_token field). Use an API key for scripted access.';

	private LoggerInterface $logger;

	public function __construct(
		private ApiKeyAuthenticator $authenticator,
		private JsonRenderer $jsonRenderer,
		private ResponseFactoryInterface $responseFactory,
		private Config $config,
		private AccessManager $accessManager,
		private PersistentLoginService $persistentLoginService,
		private CollectionFetcher $collectionFetcher,
		private OperationDetector $operationDetector,
		private EditionFeatureService $editionFeatures,
		private CSRFRequestValidator $csrfValidator,
		private PropertyMetaResolver $propertyMeta,
		private SessionActivityTracker $activity,
		private LoginRedirector $redirector,
		private AccessGuard $guard,
		private PublicUploadPolicy $uploadPolicy,
		private ActorResolver $actorResolver,
		private UniqueValueChecker $uniques,
		LoggerFactory $loggerFactory,
	) {
		$this->logger = $loggerFactory->channelLogger(LogChannel::DualAuth);
	}

	#[\Override]
	public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		// If auth is disabled globally, allow through
		if (!$this->config->authEnabled()) {
			return $handler->handle($request);
		}

		// Bearer-authenticated requests are already authenticated via OAuthBearerMiddleware
		// upstream. Skip API key + session auth so Bearer-only callers are not blocked.
		if ($request->getAttribute('oauth_access_token_id') !== null) {
			$request = $request->withAttribute('authMethod', 'oauth_bearer');

			return $handler->handle($request);
		}

		// Check if this is a public operation request (bypasses authentication)
		if ($this->isPublicUniqueCheck($request) || $this->isPublicCollectionRequest($request)) {
			// Mark as public submission for downstream middleware
			$request = $request->withAttribute('publicSubmission', true);

			return $handler->handle($request);
		}

		// Check if an API key was provided (regardless of validity)
		$hasApiKeyHeader = $this->authenticator->hasApiKeyHeader($request);

		// Try API key authentication first
		$apiKeyAuth = $this->authenticator->authenticate($request);
		if ($apiKeyAuth instanceof ApiKeyData) {
			// Check if External REST API feature is available for current edition
			if (!$this->editionFeatures->can(EditionFeature::EXTERNAL_REST_API)) {
				$edition = $this->editionFeatures->getEdition();

				return $this->jsonRenderer->json(
					$this->responseFactory->createResponse()->withStatus(403),
					['error' => [
						'message'  => 'External REST API access requires the Pro edition or higher.',
						'edition'  => $edition->value,
						'required' => 'pro',
					]]
				);
			}

			// API key is valid, add it to request attributes and proceed
			$request = $request->withAttribute('apiKey', $apiKeyAuth);
			$request = $request->withAttribute('authMethod', 'apikey');

			return $handler->handle($request);
		}

		// If API key header was provided but validation failed, return JSON error
		// Don't fall back to session auth - the client is clearly making an API request
		if ($hasApiKeyHeader) {
			// 401 for a key the site does not know, 403 for a key it knows that
			// does not grant this call. The two need different fixes (replace
			// the key, or edit its grants), and a client that reads 401 as
			// "sign in again" would otherwise ask for a new key when the grant
			// is the problem. The 403 does confirm that a key exists, but only
			// to a caller who already holds the whole key.
			$known = $this->authenticator->carriesKnownKey($request);
			$this->logger->warning('API key rejected', [
				'method' => $request->getMethod(),
				'path'   => $request->getUri()->getPath(),
				'reason' => $known ? 'the key does not grant this method and path' : 'unknown key',
			]);

			if ($known) {
				return $this->jsonRenderer->json(
					$this->responseFactory->createResponse()->withStatus(403),
					['error' => ['message' => ApiKeyAuthenticator::notGrantedMessage($request)]]
				);
			}

			return $this->unauthorizedJsonResponse('Invalid API key');
		}

		// No API key provided, fall back to session authentication
		$this->logger->debug('No API key, falling back to session auth', ['path' => $request->getUri()->getPath()]);

		return $this->sessionAuth($request, $handler);
	}

	/**
	 * Perform session-based authentication (existing AuthMiddleware logic).
	 */
	private function sessionAuth(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
	{
		$this->activity->touch();

		// Try to restore from persistent login if not authenticated
		if (!$this->accessManager->sessionHasUser()) {
			$hasCookie = $this->persistentLoginService->hasPersistentCookie();
			$this->logger->debug('No session user in dual auth', [
				'has_persistent_cookie' => $hasCookie,
				'path'                  => $request->getUri()->getPath(),
			]);

			$restored = $this->persistentLoginService->restoreFromPersistentToken();
			if (!$restored) {
				$this->logger->debug('Persistent restore failed in dual auth');

				return $this->redirectToLogin($request);
			}
			$this->logger->debug('Session restored from persistent token in dual auth');
		}

		// Check if user is logged in (any auth collection)
		// Pass empty string to accept any authenticated user, regardless of which collection they're in
		if (!$this->accessManager->userLoggedIn('')) {
			return $this->redirectToDenied($request);
		}

		// Session-cookie auth is the one mode CSRF can ride (browsers attach
		// the cookie cross-site). API-key, OAuth Bearer, and public paths all
		// exited above; state-changing session requests must prove they came
		// from us, by same origin or by token.
		if (!$this->csrfValidator->passes($request)) {
			return $this->jsonRenderer->json(
				$this->responseFactory->createResponse()->withStatus(403),
				['error' => ['message' => self::CSRF_MESSAGE]]
			);
		}

		// Mark as session auth
		$request = $request->withAttribute('authMethod', 'session');

		return $handler->handle($request);
	}

	private function redirectToLogin(ServerRequestInterface $request): ResponseInterface
	{
		// API requests get JSON 401 response
		if (!ForbiddenRenderer::isAdminUi($request)) {
			return $this->unauthorizedJsonResponse('Authentication required');
		}

		return $this->redirector->toRoute($request, 'login');
	}

	private function redirectToDenied(ServerRequestInterface $request): ResponseInterface
	{
		// API requests get JSON 403 response
		if (!ForbiddenRenderer::isAdminUi($request)) {
			return $this->jsonRenderer->json(
				$this->responseFactory->createResponse()->withStatus(403),
				['error' => ['message' => 'Access denied']]
			);
		}

		return $this->redirector->toRoute($request, 'denied');
	}

	/**
	 * Return a JSON 401 Unauthorized response.
	 */
	private function unauthorizedJsonResponse(string $message): ResponseInterface
	{
		return $this->jsonRenderer->json(
			$this->responseFactory->createResponse()->withStatus(401),
			['error' => ['message' => $message]]
		);
	}

	/**
	 * Check if this is a public operation request that should bypass authentication.
	 *
	 * Requirements:
	 * - Must have a collection route parameter
	 * - HEAD/object-exists requests only where the public may create or read
	 * - Other operations must be in collection's publicOperations array
	 */
	private function propertyAllowsPublicIncrement(string $collectionId, string $property): bool
	{
		return $this->propertyOptsIn($collectionId, $property, 'publicIncrement');
	}

	/**
	 * Whether a property's settings switch on a grant the public gets per
	 * property (`publicIncrement`).
	 */
	private function propertyOptsIn(string $collectionId, string $property, string $setting): bool
	{
		if ($property === '') {
			return false;
		}

		try {
			$meta = $this->propertyMeta->resolve($collectionId, $property);
		} catch (\Throwable) {
			return false;
		}

		return ($meta['settings'][$setting] ?? false) === true;
	}

	private function propertyHasPublicUpload(string $collectionId, string $property): bool
	{
		if ($property === '') {
			return false;
		}

		try {
			return $this->uploadPolicy->grantFor($collectionId, $property) instanceof PublicUploadGrant;
		} catch (\Throwable) {
			return false;
		}
	}

	/**
	 * Whether a caller on a granted depot should be authenticated rather than
	 * treated as a visitor: anyone sending an API key, and a signed-in user who
	 * may update the collection. They go through CSRF and the access check and
	 * are stamped with `authMethod`, which is what spares them the upload
	 * guard. A signed-in member with no such right stays a visitor and is held
	 * to the grant's limits; the one thing their session spares them is the
	 * bot check, which BotSubmissionGate skips for a signed-in caller.
	 */
	private function uploadsWithOwnRights(ServerRequestInterface $request, string $collectionId, string $objectId): bool
	{
		if ($this->authenticator->hasApiKeyHeader($request)) {
			return true;
		}

		if (!$this->accessManager->sessionHasUser() && !$this->persistentLoginService->restoreFromPersistentToken()) {
			return false;
		}

		return $this->guard->groupAllows($this->actorResolver->fromSession(), $collectionId, Operation::Update->value, $objectId);
	}

	/**
	 * Whether a caller asking about a property anyone may ask about should be
	 * authenticated rather than treated as a visitor: anyone sending an API
	 * key, and a signed-in user who may read the whole collection. They are
	 * stamped with `authMethod`, which spares them the visitor's rate limit
	 * (an admin's own form must not run out of answers). A signed-in member
	 * with no such right stays a visitor, and the property's grant answers.
	 */
	private function readsWithOwnRights(ServerRequestInterface $request, string $collectionId): bool
	{
		if ($this->authenticator->hasApiKeyHeader($request)) {
			return true;
		}

		if (!$this->accessManager->sessionHasUser() && !$this->persistentLoginService->restoreFromPersistentToken()) {
			return false;
		}

		return $this->guard->can($this->actorResolver->fromSession(), $collectionId, Operation::Export)->passes();
	}

	/**
	 * "Is this value taken" is granted per property, like a counter: a
	 * unique property with `publicUniqueCheck: true` in its settings answers
	 * anyone, and nothing else about the collection opens up. The answer
	 * tells a stranger whether a value exists (an email address, say), so
	 * the collection's public Read or Create never opens it: the route is in
	 * no list of public routes.
	 */
	private function isPublicUniqueCheck(ServerRequestInterface $request): bool
	{
		$route = RouteContext::fromRequest($request)->getRoute();
		if (!$route instanceof RouteInterface || (string)$route->getName() !== 'property-unique-check') {
			return false;
		}

		$collectionId = (string)$route->getArgument('collection');

		// The checker's own answer, as an upload asks its policy: the rule is
		// stated once, where a form and the action also ask it.
		return $this->uniques->openToPublic($collectionId, (string)$route->getArgument('property'))
			&& !$this->readsWithOwnRights($request, $collectionId);
	}

	private function isPublicCollectionRequest(ServerRequestInterface $request): bool
	{
		// Must have collection in route - get from route arguments, not request attributes
		$routeContext = RouteContext::fromRequest($request);
		$route        = $routeContext->getRoute();
		if (!$route instanceof RouteInterface) {
			return false;
		}

		$collectionId = $route->getArgument('collection');
		if ($collectionId === null || $collectionId === '') {
			return false;
		}

		// A public form's id field asks with HEAD whether an id is taken, so a
		// collection the public may create in or read answers it. Any other
		// collection authenticates like a GET: answering a stranger there was
		// an oracle for which ids exist, user ids in `auth` included
		// (security scan, 2026-10-31).
		if ($request->getMethod() === 'HEAD') {
			return array_intersect(['create', 'read'], $this->publicOperations($collectionId)) !== [];
		}

		// The admin collection table (`format=table`) always signs in, public
		// Read or not, so the access middleware scopes it: on a collection with
		// an Owner Property a member sees only their own objects. Taken as a
		// public read it skipped that, and a member saw every object.
		if (($request->getQueryParams()['format'] ?? '') === 'table') {
			return false;
		}

		// Detect operation type from route
		$operation = $this->operationDetector->detectPublicOperation($request);
		if ($operation === null) {
			return false;
		}

		// Counters are granted per property, not per collection: a number field
		// with `publicIncrement: true` in its settings may be incremented or
		// decremented anonymously, and nothing else about the object opens up.
		if ($operation === 'increment') {
			return $this->propertyAllowsPublicIncrement($collectionId, (string)$route->getArgument('property'));
		}

		// A depot may take anonymous uploads when its `publicUpload` setting
		// names the extensions allowed. Only the plain upload route opens: the
		// nested route (card and deck children) and every other file route
		// stay closed, so a grant cannot read, replace, move or delete. This
		// answers for a grant before public `update` can: a caller the grant
		// does not cover authenticates normally, and PublicUploadGuardMiddleware
		// holds everyone else to the grant, public `update` or not.
		if ((string)$route->getName() === 'property-file-save' && $this->propertyHasPublicUpload($collectionId, (string)$route->getArgument('property'))) {
			return !$this->uploadsWithOwnRights($request, $collectionId, (string)$route->getArgument('id'));
		}

		// Clone counts as `create`, but it is not one: it copies an EXISTING
		// object, with every value it holds, and returns the copy. A public
		// submission skips the access middleware entirely, so under a public
		// `create`:
		//   - on a collection with protected, forced or owner rules (which
		//     includes every owned collection) clone would let anyone copy an
		//     approved object with `draft: false`, or read and copy any
		//     member's object;
		//   - a body naming another target `collection` would write into a
		//     collection that was never checked at all.
		// Neither is public: the request authenticates normally, and
		// CollectionAccess refuses both for every non-admin.
		if ((string)$route->getName() === 'object-clone') {
			if ($this->guard->protectedFieldsFor($collectionId) !== []) {
				return false;
			}
			if (CollectionAccessMiddleware::cloneTargetsOtherCollection($request, $collectionId)) {
				return false;
			}
		}

		return in_array($operation, $this->publicOperations($collectionId), true);
	}

	/**
	 * The collection's publicOperations, lowercased; none when it cannot be read.
	 *
	 * @return list<string>
	 */
	private function publicOperations(string $collectionId): array
	{
		try {
			$collection = $this->collectionFetcher->fetchCollection($collectionId);
		} catch (\Throwable) {
			return [];
		}

		return $collection instanceof CollectionData ? array_values(array_map(strtolower(...), $collection->publicOperations)) : [];
	}
}
