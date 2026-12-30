<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\ApiKey;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyAuthenticator;
use TotalCMS\Domain\ApiKey\Service\ApiKeyFetcher;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class ApiKeyAuthenticatorTest extends TestCase
{
	private ApiKeyAuthenticator $authenticator;
	private MockObject $apiKeyFetcher;
	private Stub $config;
	private MockObject $request;

	protected function setUp(): void
	{
		$this->apiKeyFetcher = $this->createMock(ApiKeyFetcher::class);
		$this->config        = $this->createStub(Config::class);
		$this->request       = $this->createMock(ServerRequestInterface::class);

		// Mock the config->api property
		$this->config->api = 'https://demo.totalcms.test/rw_common/plugins/stacks/tcms';

		$this->authenticator = new ApiKeyAuthenticator(
			$this->apiKeyFetcher,
			$this->config,
			openApiKeyReach(),
		);
	}

	public function testHasApiKeyHeaderReturnsFalseWhenNoHeaders(): void
	{
		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('');

		$this->request->expects($this->once())
			->method('hasHeader')
			->with('X-API-Key')
			->willReturn(false);

		$result = $this->authenticator->hasApiKeyHeader($this->request);

		$this->assertFalse($result);
	}

	public function testHasApiKeyHeaderReturnsTrueForBearerToken(): void
	{
		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('Bearer tcms_test123');

		$result = $this->authenticator->hasApiKeyHeader($this->request);

		$this->assertTrue($result);
	}

	public function testHasApiKeyHeaderReturnsTrueForXApiKey(): void
	{
		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('');

		$this->request->expects($this->once())
			->method('hasHeader')
			->with('X-API-Key')
			->willReturn(true);

		$result = $this->authenticator->hasApiKeyHeader($this->request);

		$this->assertTrue($result);
	}

	public function testAuthenticateReturnsNullWhenNoApiKey(): void
	{
		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('');

		$this->request->expects($this->once())
			->method('hasHeader')
			->with('X-API-Key')
			->willReturn(false);

		$result = $this->authenticator->authenticate($this->request);

		$this->assertNull($result);
	}

	public function testAuthenticateWithBearerToken(): void
	{
		$apiKey     = 'tcms_validkey123';
		$apiKeyData = new ApiKeyData([
			'id'      => 'key-123',
			'name'    => 'Test Key',
			'key'     => $apiKey,
			'created' => gmdate('Y-m-d\TH:i:s\Z'),
			'scopes'  => [
				'methods' => ['GET'],
				'paths'   => ['/collections/blog'],
			],
		]);

		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('Bearer ' . $apiKey);

		$this->request->expects($this->once())
			->method('getMethod')
			->willReturn('GET');

		$uri = $this->createMock(UriInterface::class);
		$uri->expects($this->once())
			->method('getPath')
			->willReturn('/rw_common/plugins/stacks/tcms/collections/blog');

		$this->request->expects($this->once())
			->method('getUri')
			->willReturn($uri);

		$this->apiKeyFetcher->expects($this->once())
			->method('validateKey')
			->with($apiKey, 'GET', '/collections/blog')
			->willReturn($apiKeyData);

		$result = $this->authenticator->authenticate($this->request);

		$this->assertSame($apiKeyData, $result);
	}

	public function testAuthenticateWithXApiKeyHeader(): void
	{
		$apiKey     = 'tcms_validkey123';
		$apiKeyData = new ApiKeyData([
			'id'      => 'key-123',
			'name'    => 'Test Key',
			'key'     => $apiKey,
			'created' => gmdate('Y-m-d\TH:i:s\Z'),
			'scopes'  => [
				'methods' => ['GET'],
				'paths'   => ['*'],
			],
		]);

		// getHeaderLine called twice: once for Authorization, once for X-API-Key
		$this->request->expects($this->exactly(2))
			->method('getHeaderLine')
			->willReturnMap([
				['Authorization', ''],
				['X-API-Key', $apiKey],
			]);

		$this->request->expects($this->once())
			->method('hasHeader')
			->with('X-API-Key')
			->willReturn(true);

		$this->request->expects($this->once())
			->method('getMethod')
			->willReturn('GET');

		$uri = $this->createMock(UriInterface::class);
		$uri->expects($this->once())
			->method('getPath')
			->willReturn('/collections');

		$this->request->expects($this->once())
			->method('getUri')
			->willReturn($uri);

		$this->apiKeyFetcher->expects($this->once())
			->method('validateKey')
			->with($apiKey, 'GET', '/collections')
			->willReturn($apiKeyData);

		$result = $this->authenticator->authenticate($this->request);

		$this->assertSame($apiKeyData, $result);
	}

	public function testAuthenticateStripsBasePathFromChildRoute(): void
	{
		$apiKey     = 'tcms_validkey123';
		$apiKeyData = new ApiKeyData([
			'id'      => 'key-123',
			'name'    => 'Test Key',
			'key'     => $apiKey,
			'created' => gmdate('Y-m-d\TH:i:s\Z'),
			'scopes'  => [
				'methods' => ['GET'],
				'paths'   => ['/collections/text'],
			],
		]);

		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('Bearer ' . $apiKey);

		$this->request->expects($this->once())
			->method('getMethod')
			->willReturn('GET');

		$uri = $this->createMock(UriInterface::class);
		$uri->expects($this->once())
			->method('getPath')
			->willReturn('/rw_common/plugins/stacks/tcms/collections/text/abc123');

		$this->request->expects($this->once())
			->method('getUri')
			->willReturn($uri);

		// Should strip base path and validate with /collections/text/abc123
		$this->apiKeyFetcher->expects($this->once())
			->method('validateKey')
			->with($apiKey, 'GET', '/collections/text/abc123')
			->willReturn($apiKeyData);

		$result = $this->authenticator->authenticate($this->request);

		$this->assertSame($apiKeyData, $result);
	}

	public function testAuthenticateReturnsNullWhenValidationFails(): void
	{
		$apiKey = 'tcms_invalidkey';

		$this->request->expects($this->once())
			->method('getHeaderLine')
			->with('Authorization')
			->willReturn('Bearer ' . $apiKey);

		$this->request->expects($this->once())
			->method('getMethod')
			->willReturn('GET');

		$uri = $this->createMock(UriInterface::class);
		$uri->expects($this->once())
			->method('getPath')
			->willReturn('/collections/blog');

		$this->request->expects($this->once())
			->method('getUri')
			->willReturn($uri);

		$this->apiKeyFetcher->expects($this->once())
			->method('validateKey')
			->with($apiKey, 'GET', '/collections/blog')
			->willReturn(null);

		$result = $this->authenticator->authenticate($this->request);

		$this->assertNull($result);
	}

	public function testCarriesKnownKeyTellsAKeyTheSiteHasFromOneItDoesNot(): void
	{
		$known = new ApiKeyData(['id' => 'k', 'name' => 'Known', 'key' => 'tcms_known', 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'scopes' => ['methods' => ['GET'], 'paths' => ['/collections']]]);
		$this->apiKeyFetcher->method('findKey')->willReturnCallback(static fn (string $key): ?ApiKeyData => $key === 'tcms_known' ? $known : null);

		$with = function (string $key): ServerRequestInterface {
			$request = $this->createStub(ServerRequestInterface::class);
			$request->method('getHeaderLine')->willReturnCallback(static fn (string $name): string => $name === 'X-API-Key' ? $key : '');
			$request->method('hasHeader')->willReturnCallback(static fn (string $name): bool => $name === 'X-API-Key' && $key !== '');
			$request->method('getServerParams')->willReturn([]);

			return $request;
		};

		$this->assertTrue($this->authenticator->carriesKnownKey($with('tcms_known')));
		$this->assertFalse($this->authenticator->carriesKnownKey($with('tcms_guess')));
		$this->assertFalse($this->authenticator->carriesKnownKey($with('')));
	}

	public function testCarriesKnownKeyIsFalseForALocalOnlyKeyUsedFromElsewhere(): void
	{
		$local = new ApiKeyData(['id' => 'l', 'name' => 'Local', 'key' => 'tcms_local', 'created' => gmdate('Y-m-d\TH:i:s\Z'), 'localOnly' => true, 'scopes' => ['methods' => ['GET'], 'paths' => ['/collections']]]);
		$this->apiKeyFetcher->method('findKey')->willReturn($local);

		$request = $this->createStub(ServerRequestInterface::class);
		$request->method('getHeaderLine')->willReturnCallback(static fn (string $name): string => $name === 'X-API-Key' ? 'tcms_local' : '');
		$request->method('hasHeader')->willReturnCallback(static fn (string $name): bool => $name === 'X-API-Key');
		$request->method('getServerParams')->willReturn(['REMOTE_ADDR' => '203.0.113.9']);

		$this->assertTrue($local->localOnly);
		$this->assertFalse($this->authenticator->carriesKnownKey($request));
	}
}
