<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Auth\Login\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\UserEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

readonly class LogoutService
{
	public LoggerInterface $logger;

	public function __construct(
		private PhpSession $session,
		private LoggerFactory $loggerFactory,
		private PersistentLoginService $persistentLoginService,
		private EventDispatcher $eventDispatcher,
	) {
		$this->logger = $this->loggerFactory->channelLogger(LogChannel::Logout);
	}

	public function logout(): bool
	{
		$user            = $this->session->get(SessionKeys::AUTH_USER) ?? 'unknown';
		$persistentLogin = $this->session->get(SessionKeys::AUTH_PERSISTENT_LOGIN, false);

		$this->logger->info("User $user logged out");

		// If this was a persistent login session, clear the persistent login
		if ($persistentLogin) {
			$this->persistentLoginService->clearPersistentLogin();
		}

		$this->eventDispatcher->dispatch(CoreEvent::USER_LOGOUT, new UserEventPayload((string)$user));

		$this->session->clear();
		$this->session->destroy();

		return self::destroySession();
	}

	public static function destroySession(): bool
	{
		// this is purely a failsafe, as session->destroy() should already have done this
		if (session_status() === PHP_SESSION_ACTIVE) {
			session_unset();
			session_destroy();
		}

		return session_status() !== PHP_SESSION_ACTIVE;
	}
}
