<?php

namespace Tests\Unit\Domain\Auth\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Access\Service\AccessManager;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class AccessManagerTest extends TestCase
{
	private AccessManager $accessManager;
	private MockObject $session;
	private Config $config;
	private MockObject $userValidator;
	private MockObject $loggerFactory;

	/**
	 * Three tests below set REQUEST_URI/HTTP_REFERER and used to leave them
	 * behind. Under --parallel every later test file in the same worker then
	 * saw a phantom "/admin/dashboard" request — the podcast feed's self
	 * link, which reads the request path, failed on it whenever the files
	 * landed together. Restore what was there.
	 */
	private array $savedServer = [];

	protected function tearDown(): void
	{
		foreach (['REQUEST_URI', 'HTTP_REFERER'] as $key) {
			if (array_key_exists($key, $this->savedServer)) {
				$_SERVER[$key] = $this->savedServer[$key];
			} else {
				unset($_SERVER[$key]);
			}
		}
		parent::tearDown();
	}

	protected function setUp(): void
	{
		$this->savedServer   = array_intersect_key($_SERVER, ['REQUEST_URI' => 1, 'HTTP_REFERER' => 1]);
		$this->session       = $this->createMock(SessionInterface::class);
		$this->config        = $this->createTestConfig();
		$this->userValidator = $this->createMock(UserValidationService::class);
		$this->loggerFactory = $this->createMock(LoggerFactory::class);

		// Mock logger factory chain
		$logger = $this->createStub(LoggerInterface::class);
		$this->loggerFactory->expects($this->atLeastOnce())->method('channelLogger')
			->with(LogChannel::Access)
			->willReturn($logger);

		$this->accessManager = new AccessManager(
			$this->session,
			$this->config,
			$this->userValidator,
			$this->loggerFactory
		);
	}

	// ==================== Session Has User Tests ====================

	public function testSessionHasUserReturnsTrueWhenBothKeysPresent(): void
	{
		$this->setupSessionWithUser('user-1', 'auth');

		$this->assertTrue($this->accessManager->sessionHasUser());
	}

	public function testSessionHasUserReturnsFalseWhenUserKeyMissing(): void
	{
		$this->session->method('get')
			->willReturnMap([
				[SessionKeys::AUTH_USER, null, null],
				[SessionKeys::AUTH_COLLECTION, null, 'auth'],
			]);

		$this->assertFalse($this->accessManager->sessionHasUser());
	}

	public function testSessionHasUserFallsBackToTheDefaultCollection(): void
	{
		// The test harness (and older sessions) store '' for the default auth
		// collection; the user is still logged in, against the configured one.
		$this->session->method('get')
			->willReturnMap([
				[SessionKeys::AUTH_USER, null, 'user-1'],
				[SessionKeys::AUTH_COLLECTION, null, ''],
			]);
		$this->userValidator->expects($this->atLeastOnce())->method('isSuperAdmin')
			->with('user-1', 'auth')
			->willReturn(true);

		$this->assertTrue($this->accessManager->sessionHasUser());
		$this->assertTrue($this->accessManager->sessionIsSuperAdmin());
	}

	// ==================== User Logged In Tests ====================

	public function testUserLoggedInReturnsFalseWhenNoSession(): void
	{
		$this->session->method('has')->willReturn(false);

		$this->assertFalse($this->accessManager->userLoggedIn());
	}

	public function testUserLoggedInReturnsTrueForSuperAdmin(): void
	{
		$this->setupSessionWithUser('admin-user', 'auth');

		$this->userValidator->expects($this->once())
			->method('isSuperAdmin')
			->with('admin-user')
			->willReturn(true);

		$this->assertTrue($this->accessManager->userLoggedIn());
	}

	public function testPublicUserDataOmitsPasswordButKeepsCollection(): void
	{
		$this->setupSessionWithUser('regular-user', 'auth');

		$this->userValidator->expects($this->once())
			->method('validateUserById')
			->with('regular-user', 'auth', true)
			->willReturn(['id' => 'regular-user', 'name' => 'Reg']);

		$data = $this->accessManager->publicUserData();

		$this->assertArrayNotHasKey('password', $data);
		$this->assertSame('auth', $data['collection']);
		$this->assertSame('Reg', $data['name']);
	}

	public function testUserLoggedInValidatesUserInCollection(): void
	{
		$this->setupSessionWithUser('regular-user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->expects($this->once())
			->method('validateUserById')
			->with('regular-user', 'auth')
			->willReturn(['id' => 'regular-user', 'username' => 'testuser']);

		// Must specify collection to trigger validation
		$this->assertTrue($this->accessManager->userLoggedIn('auth'));
	}

	public function testUserLoggedInReturnsTrueWithoutValidationWhenNoCollectionSpecified(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		// Should NOT validate when no collection is specified
		$this->userValidator->expects($this->never())
			->method('validateUserById');

		$this->assertTrue($this->accessManager->userLoggedIn(''));
	}

	public function testUserLoggedInReturnsFalseWhenCollectionMismatch(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);

		// User is in 'auth' collection but checking for 'custom' collection
		$this->assertFalse($this->accessManager->userLoggedIn('custom'));
	}

	public function testUserLoggedInHandlesValidationException(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')
			->willThrowException(new \Exception('User not found'));

		// Must specify collection to trigger validation
		$this->assertFalse($this->accessManager->userLoggedIn('auth'));
	}

	// ==================== User Has Access Tests ====================

	public function testUserHasAccessReturnsFalseWhenNotLoggedIn(): void
	{
		$this->session->method('has')->willReturn(false);

		$this->assertFalse($this->accessManager->userHasAccess([], 'auth'));
	}

	public function testUserHasAccessReturnsTrueForSuperAdmin(): void
	{
		$this->setupSessionWithUser('admin', 'auth');

		$this->userValidator->expects($this->atLeastOnce())
			->method('isSuperAdmin')
			->willReturn(true);

		$this->assertTrue($this->accessManager->userHasAccess(['editor', 'admin']));
	}

	public function testUserHasAccessValidatesEmptyGroups(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')->willReturn(['id' => 'user']);

		// Empty groups should just check if user is logged in
		$this->assertTrue($this->accessManager->userHasAccess([], 'auth'));
	}

	public function testUserHasAccessValidatesStringGroup(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')->willReturn(['id' => 'user']);
		$this->userValidator->expects($this->once())
			->method('validateUserInGroups')
			->with('user', 'editor', 'auth')
			->willReturn(true);

		$this->assertTrue($this->accessManager->userHasAccess('editor', 'auth'));
	}

	public function testUserHasAccessValidatesArrayGroups(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')->willReturn(['id' => 'user']);
		$this->userValidator->expects($this->once())
			->method('validateUserInGroups')
			->with('user', ['editor', 'admin'], 'auth')
			->willReturn(true);

		$this->assertTrue($this->accessManager->userHasAccess(['editor', 'admin'], 'auth'));
	}

	public function testUserHasAccessReturnsFalseWhenNotInGroups(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserInGroups')->willReturn(false);

		$this->assertFalse($this->accessManager->userHasAccess(['admin'], 'auth'));
	}

	public function testUserHasAccessHandlesValidationException(): void
	{
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserInGroups')
			->willThrowException(new \Exception('Group validation failed'));

		$this->assertFalse($this->accessManager->userHasAccess(['admin'], 'auth'));
	}

	// ==================== User Data Tests ====================

	public function testUserDataReturnsEmptyWhenNoSession(): void
	{
		$this->session->method('has')->willReturn(false);

		$this->assertEquals([], $this->accessManager->userData());
	}

	public function testUserDataReturnsUserInformation(): void
	{
		$this->setupSessionWithUser('user-123', 'auth');

		$expectedUserData = [
			'id'       => 'user-123',
			'username' => 'testuser',
			'email'    => 'test@example.com',
		];

		$this->userValidator->expects($this->atLeastOnce())->method('validateUserById')
			->with('user-123', 'auth')
			->willReturn($expectedUserData);

		$userData = $this->accessManager->userData();

		$this->assertEquals('user-123', $userData['id']);
		$this->assertEquals('testuser', $userData['username']);
		$this->assertEquals('test@example.com', $userData['email']);
		$this->assertEquals('auth', $userData['collection']);
	}

	public function testUserDataReturnsEmptyOnValidationException(): void
	{
		$this->setupSessionWithUser('user-123', 'auth');

		$this->userValidator->method('validateUserById')
			->willThrowException(new \Exception('User not found'));

		$this->assertEquals([], $this->accessManager->userData());
	}

	// ==================== Restrict Page Access Tests ====================

	public function testRestrictPageAccessAllowsAccessWhenLoggedIn(): void
	{
		$_SERVER['REQUEST_URI']  = '/admin/dashboard';
		$_SERVER['HTTP_REFERER'] = 'http://example.com';

		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')->willReturn(['id' => 'user']);
		$this->userValidator->method('validateUserInGroups')->willReturn(true);

		$this->session->expects($this->atLeastOnce())
			->method('set');

		$result = $this->accessManager->restrictPageAccess(['editor'], 'auth');

		$this->assertFalse($result); // False means access allowed
	}

	public function testRestrictPageAccessRedirectsWhenNoSession(): void
	{
		$_SERVER['REQUEST_URI']  = '/admin/dashboard';
		$_SERVER['HTTP_REFERER'] = 'http://example.com';

		$this->session->method('has')->willReturn(false);

		$this->session->expects($this->atLeastOnce())
			->method('set');

		// Will call redirectToLogin which uses header()
		// We can't easily test header() in unit tests, but we can verify the return value
		$result = $this->accessManager->restrictPageAccess(['editor'], 'auth');

		$this->assertTrue($result); // True means access restricted
	}

	public function testRestrictPageAccessRedirectsWhenNoGroupAccess(): void
	{
		$_SERVER['REQUEST_URI']  = '/admin/dashboard';
		$_SERVER['HTTP_REFERER'] = 'http://example.com';

		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateUserById')->willReturn(['id' => 'user']);
		$this->userValidator->method('validateUserInGroups')->willReturn(false);

		$result = $this->accessManager->restrictPageAccess(['admin'], 'auth');

		$this->assertTrue($result); // True means access restricted
	}

	// ==================== Helper Methods ====================

	private function setupSessionWithUser(string $userId, string $collection): void
	{
		$this->session->method('has')
			->willReturnMap([
				[SessionKeys::AUTH_USER, true],
				[SessionKeys::AUTH_COLLECTION, true],
			]);

		$this->session->method('get')
			->willReturnMap([
				[SessionKeys::AUTH_USER, null, $userId],
				[SessionKeys::AUTH_COLLECTION, null, $collection],
			]);
	}

	private function createTestConfig(array $authOverrides = []): Config
	{
		$defaultAuth = [
			'enable'     => true,
			'collection' => 'auth',
		];

		$settings = [
			'env'        => 'test',
			'template'   => '/tmp',
			'dashboard'  => [],
			'datadir'    => '/tmp',
			'tmpdir'     => '/tmp',
			'cachedir'   => '/tmp/cache',
			'cache'      => [],
			'logger'     => [],
			'sentry'     => [],
			'error'      => [],
			'domain'     => 'test.com',
			'url'        => 'http://test.com',
			'api'        => 'http://test.com/api',
			'locale'     => 'en_US',
			'session'    => [],
			'auth'       => array_merge($defaultAuth, $authOverrides),
			'debug'      => false,
			'notfound'   => '/404',
			'htmlclean'  => [],
			'smtp'       => [],
			'mailer'     => [],
			'timezone'   => 'UTC',
			'imageworks' => [],
		];

		return new Config($settings);
	}
}
