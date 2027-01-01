<?php

namespace TotalCMS\Domain\Auth\Access\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Domain\Session\SessionUser;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

class AccessManager
{
	private readonly LoggerInterface $logger;

	private readonly string $defaultAuthCollection;
	private string $userID;
	private string $userCollection;

	public function __construct(
		private readonly SessionInterface $session,
		private readonly Config $config,
		private readonly UserValidationService $userValidator,
		private readonly LoggerFactory $loggerFactory,
	) {
		$this->logger = $this->loggerFactory->channelLogger(LogChannel::Access);

		$this->defaultAuthCollection = $this->config->auth['collection'];
	}

	/**
	 * @SuppressWarnings("PHPMD.Superglobals")
	 *
	 * @param string|array<string> $groups
	 */
	public function restrictPageAccess(array|string $groups = [], string $collection = '', ?string $customLoginUrl = null): bool
	{
		$this->session->set(SessionKeys::REQUEST_REFERER_URL, $_SERVER['HTTP_REFERER'] ?? '');
		$this->session->set(SessionKeys::REQUEST_ORIGIN_URL, $_SERVER['REQUEST_URI']);

		if (!$this->sessionHasUser()) {
			$this->redirectToLogin($collection, $customLoginUrl);

			return true;
		}

		if (!$this->userHasAccess($groups, $collection)) {
			$this->redirectToAccessDenied();

			return true;
		}

		return false;
	}

	/** @param string|array<string> $groups */
	public function userHasAccess(array|string $groups, string $collection = ''): bool
	{
		if (!$this->userLoggedIn($collection)) {
			return false;
		}

		// SuperAdmins have access to everything regardless of collection
		if ($this->isSuperAdmin()) {
			return true;
		}

		if ($groups === [] || $groups === '') {
			return $this->userLoggedIn($collection);
		}

		try {
			// When no collection is specified, use the user's session collection
			// so users from any auth collection can be validated by groups alone
			$groupCollection = $collection !== '' ? $collection : $this->userCollection;
			if ($this->userValidator->validateUserInGroups($this->userID, $groups, $groupCollection)) {
				return true;
			}
		} catch (\Throwable $th) {
			$this->logger->error($th->getMessage(), ['exception' => $th]);
		}

		return false;
	}

	public function userLoggedIn(string $collection = ''): bool
	{
		if (!$this->sessionHasUser()) {
			return false;
		}

		// Get the user data from the session. It was not available in the constructor
		$this->getSessionData();

		if ($this->isSuperAdmin()) {
			return true;
		}

		if ($collection === '' && $this->userID !== '') {
			// No specific collection required, just check if user is valid
			return true;
		}

		if ($this->userCollection !== $collection) {
			return false;
		}

		try {
			if ($this->userValidator->validateUserById($this->userID, $collection)) {
				return true;
			}
		} catch (\Throwable $th) {
			$this->logger->error($th->getMessage(), ['exception' => $th]);
		}

		return false;
	}

	/**
	 * The signed-in user's full record, password hashes included. For
	 * internal callers only — templates and the PHP API use publicUserData().
	 *
	 * @return array<string,mixed>
	 */
	public function userData(): array
	{
		return $this->loadUserData(false);
	}

	/**
	 * Same shape as userData() (including `collection`) but without any
	 * password property. Safe to hand to templates.
	 *
	 * @return array<string,mixed>
	 */
	public function publicUserData(): array
	{
		return $this->loadUserData(true);
	}

	/** @return array<string,mixed> */
	private function loadUserData(bool $withoutPasswords): array
	{
		if (!$this->sessionHasUser()) {
			return [];
		}

		$this->getSessionData();

		try {
			$userData = $this->userValidator->validateUserById($this->userID, $this->userCollection, $withoutPasswords);
		} catch (\Throwable) {
			// Current session user could be in a different user collection
			return [];
		}

		$userData['collection'] = $this->userCollection;

		return $userData;
	}

	private function isSuperAdmin(): bool
	{
		$this->getSessionData();

		return $this->userValidator->isSuperAdmin($this->userID, $this->userCollection);
	}

	private function getSessionData(): void
	{
		$user = SessionUser::fromSession($this->session);
		if (!$user instanceof SessionUser) {
			return;
		}

		$this->userID         = $user->id;
		$this->userCollection = $user->collection !== '' ? $user->collection : $this->defaultAuthCollection;
	}

	public function sessionHasUser(): bool
	{
		return SessionUser::fromSession($this->session) instanceof SessionUser;
	}

	/**
	 * Whether the session belongs to a super admin. The one check behind every
	 * "only a real admin session may do this" gate (system-collection writes,
	 * JumpStart and sync imports) — an API key or OAuth token never qualifies.
	 */
	public function sessionIsSuperAdmin(): bool
	{
		return $this->sessionHasUser() && $this->isSuperAdmin();
	}

	private function redirectToLogin(string $collection = '', ?string $customLoginUrl = null): void
	{
		$loginUrl = $this->config->api . '/admin/login';
		if ($collection !== '') {
			$loginUrl .= "/$collection";
		}

		if ($customLoginUrl !== null) {
			$loginUrl = $customLoginUrl;
		}

		// Add the original requested URL as a redirect parameter
		$originUrl = $this->session->get(SessionKeys::REQUEST_ORIGIN_URL);
		if (!empty($originUrl)) {
			$separator = str_contains($loginUrl, '?') ? '&' : '?';
			$loginUrl .= $separator . http_build_query(['redirect' => $originUrl]);
		}

		header("Location: $loginUrl");
	}

	private function redirectToAccessDenied(): void
	{
		$deniedUrl = $this->config->api . '/admin/denied';
		header("Location: $deniedUrl");
	}
}
