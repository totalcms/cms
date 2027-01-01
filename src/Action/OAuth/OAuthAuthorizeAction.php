<?php

declare(strict_types=1);

namespace TotalCMS\Action\OAuth;

use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Routing\RouteContext;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\OAuth\Adapter\LeagueScopeRepository;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Data\OAuthClientKind;
use TotalCMS\Domain\OAuth\Data\OAuthUserRef;
use TotalCMS\Domain\OAuth\Exception\ClientMetadataException;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\OAuth\Service\ClientMetadataDocuments;
use TotalCMS\Domain\OAuth\Service\OAuthLoginCollection;
use TotalCMS\Domain\OAuth\Service\OAuthRedirectClassifier;
use TotalCMS\Domain\OAuth\Service\OAuthScopeRegistry;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Renderer\TwigRenderer;

readonly class OAuthAuthorizeAction
{
	/**
	 * @SuppressWarnings("PHPMD.ExcessiveParameterList") one collaborator per
	 * step of the consent screen; none of them belong together
	 */
	public function __construct(
		private AuthorizationServer $authServer,
		private PhpSession $session,
		private TwigRenderer $twig,
		private OAuthClientRepository $clients,
		private OAuthScopeRegistry $scopes,
		private CSRFTokenManager $csrf,
		private LeagueScopeRepository $scopeRepository,
		private UserValidationService $userValidation,
		private OAuthRedirectClassifier $redirectClassifier,
		private OAuthLoginCollection $loginCollection,
		private ClientMetadataDocuments $documents,
	) {
	}

	public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$requested = $request->getQueryParams()['client_id'] ?? '';
		$requested = is_string($requested) ? $requested : '';
		if (OAuthClientData::isDocumentUrl($requested)) {
			// Sign-in comes before the document is read, so a stranger can
			// neither make this server fetch a URL nor store a client.
			$user = $this->signedInUser($requested);
			if ($user === null) {
				return $this->toLogin($request, $response);
			}
			if (!$this->documents->enabled()) {
				return $this->error($response, 400, 'invalid_client', 'This site does not accept Client ID Metadata Documents.');
			}

			try {
				$this->documents->resolve($requested, $this->session->get(SessionKeys::AUTH_COLLECTION) . ':' . $user);
			} catch (ClientMetadataException $e) {
				return $this->error($response, 400, 'invalid_client', $e->getMessage());
			}
		}

		try {
			$authRequest = $this->authServer->validateAuthorizationRequest($request);
			$this->scopeRepository->normalizeRequested($authRequest);
		} catch (OAuthServerException $e) {
			// Do NOT redirect on validation errors — the redirect_uri may be attacker-controlled.
			return $this->error($response, $e->getHttpStatusCode(), $e->getErrorType(), $e->getMessage());
		}

		$userId = $this->signedInUser($authRequest->getClient()->getIdentifier());
		if ($userId === null) {
			return $this->toLogin($request, $response);
		}

		// Persist the parsed AuthorizationRequest for the POST handler.
		// league/oauth2-server's AuthorizationRequest is serialize-safe.
		$this->session->set('oauth_authorize_request', serialize($authRequest));

		$client = $this->clients->find($authRequest->getClient()->getIdentifier());

		$scopeRows = $this->consentScopes($authRequest, $userId);

		// Where approval sends the code. league leaves getRedirectUri() null
		// when the request omitted redirect_uri and the client's registered
		// one is used instead — show that one.
		$redirectUri = $authRequest->getRedirectUri();
		if ($redirectUri === null) {
			$registered  = $authRequest->getClient()->getRedirectUri();
			$redirectUri = is_array($registered) ? (string)($registered[0] ?? '') : $registered;
		}
		$redirect = $this->redirectClassifier->classify($redirectUri);

		return $this->twig->template($response, 'oauth/consent.twig', [
			'clientName'     => $client instanceof OAuthClientData ? $client->name : $authRequest->getClient()->getIdentifier(),
			'selfRegistered' => $client instanceof OAuthClientData && $client->kind() !== OAuthClientKind::Admin,
			'documentHost'   => $client?->documentHost() ?? '',
			'documentKind'   => $client?->kind() === OAuthClientKind::Document ? $this->redirectClassifier->classify($client->id)['kind'] : '',
			'redirectHost'   => $redirect['host'],
			'redirectKind'   => $redirect['kind'],
			'scopes'         => $scopeRows,
			'userId'         => $userId,
			'userName'       => $this->displayName($userId),
			'csrfField'      => $this->csrf->getTokenField(),
			'state'          => $authRequest->getState(),
		]);
	}

	/**
	 * The user who may authorize this client, or null when the caller has to
	 * sign in. A session from an auth collection that may not authorize (see
	 * OAuthLoginCollection) is treated as logged out.
	 */
	private function signedInUser(string $clientId): ?string
	{
		$userId = $this->session->get(SessionKeys::AUTH_USER);
		if ($userId === null || !$this->loginCollection->accepts(
			(string)($this->session->get(SessionKeys::AUTH_COLLECTION) ?: ''),
			(string)$userId,
			$clientId,
		)) {
			return null;
		}

		return (string)$userId;
	}

	private function error(ResponseInterface $response, int $status, string $type, string $description): ResponseInterface
	{
		return $this->twig->template($response->withStatus($status), 'oauth/error.twig', [
			'errorType'        => $type,
			'errorDescription' => $description,
		]);
	}

	/**
	 * The scopes the consent screen lists: what approving will actually grant.
	 * finalizeScopes() narrows admin-gated scopes away for users who can't
	 * convey them, so displaying them here would ask the user to consent to a
	 * permission the token will never carry. Both ask the scope repository
	 * the same question.
	 *
	 * @return list<array{identifier: string, description: string}>
	 */
	private function consentScopes(AuthorizationRequestInterface $authRequest, string $userId): array
	{
		$collection = (string)($this->session->get(SessionKeys::AUTH_COLLECTION) ?: '');
		$isAdmin    = $this->scopeRepository->userCanConveyAdmin($collection !== '' ? OAuthUserRef::compose($collection, $userId) : $userId);

		$rows = [];
		foreach ($authRequest->getScopes() as $scope) {
			$id = $scope->getIdentifier();
			if (!$isAdmin && in_array($id, OAuthScopeRegistry::ADMIN_GATED, true)) {
				continue;
			}
			$rows[] = ['identifier' => $id, 'description' => $this->scopes->has($id) ? $this->scopes->get($id)->description : $id];
		}

		return $rows;
	}

	/**
	 * Send the caller to sign in, then back here.
	 *
	 * Return-to via the session, the same mechanism DualAuthMiddleware uses
	 * for admin pages: AuthLoginSubmitAction reads REQUEST_ORIGIN_URL after
	 * authentication and sends the operator back here — full authorize query
	 * string intact — so the consent screen appears instead of the dashboard.
	 * (A `next` query param was passed previously, but nothing ever consumed
	 * it.) The login page is the OAuth login collection's, when one is set.
	 */
	private function toLogin(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
	{
		$this->session->set(SessionKeys::REQUEST_ORIGIN_URL, (string)$request->getUri());
		$configured = $this->loginCollection->configured();
		$loginUrl   = RouteContext::fromRequest($request)->getRouteParser()->urlFor('login', $configured !== '' ? ['collection' => $configured] : []);

		return $response->withStatus(302)->withHeader('Location', $loginUrl);
	}

	/**
	 * Human-facing identity for the "signed in as" line. The session stores
	 * the user's object id, which can be as opaque as "3"; prefer their name,
	 * then email, before falling back to the raw id.
	 */
	private function displayName(string $userId): string
	{
		$collection = (string)($this->session->get(SessionKeys::AUTH_COLLECTION) ?: '');

		try {
			$user = $this->userValidation->validateUserById($userId, $collection);
		} catch (\Throwable) {
			return $userId;
		}

		$name  = trim((string)($user['name'] ?? ''));
		$email = trim((string)($user['email'] ?? ''));

		return $name !== '' ? $name : ($email !== '' ? $email : $userId);
	}
}
