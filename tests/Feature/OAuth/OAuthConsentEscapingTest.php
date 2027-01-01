<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Repository\OAuthClientRepository;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Support\Config;

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());

	$dir = sys_get_temp_dir() . '/oauth-consent-test-' . uniqid('', true);
	mkdir($dir, 0700, true);
	['privateKey' => $private, 'publicKey' => $public] = testOAuthKeyPair();
	file_put_contents($dir . '/private.key', $private);
	file_put_contents($dir . '/public.key', $public);
	chmod($dir . '/private.key', 0600);

	$config        = $this->app->getContainer()->get(Config::class);
	$config->oauth = array_merge($config->oauth, [
		'signingKeyPath' => $dir . '/private.key',
		'publicKeyPath'  => $dir . '/public.key',
	]);
});

/**
 * An app picks its own name when it registers, so the consent screen and the
 * admin's client list print text that a stranger wrote.
 */
it('prints a self-registered app\'s name and host as text on the consent screen', function (string $redirectUri): void {
	$this->app->getContainer()->get(OAuthClientRepository::class)->save(new OAuthClientData(
		id: 'client-markup',
		name: '<img src=x onerror=alert(1)>',
		secretHash: '',
		redirectUris: [$redirectUri],
		scopes: ['cms:read'],
		isDynamic: true,
		isConfidential: false,
		createdAt: gmdate('c'),
		createdBy: 'test',
	));

	$session = $this->app->getContainer()->get(PhpSession::class);
	if (!$session->isStarted()) {
		$session->start();
	}
	$session->set(SessionKeys::AUTH_USER, 'admin@example.test');

	$response = $this->app->handle((new Psr17Factory())->createServerRequest('GET', '/oauth/authorize?' . http_build_query([
		'response_type'         => 'code',
		'client_id'             => 'client-markup',
		'redirect_uri'          => $redirectUri,
		'scope'                 => 'cms:read',
		'code_challenge'        => str_repeat('a', 43),
		'code_challenge_method' => 'S256',
	])));

	expect($response->getStatusCode())->toBe(200);
	expect((string)$response->getBody())
		->not->toContain('<img src=x')
		->toContain('&lt;img src=x');
})->with([
	'markup in the name' => 'https://app.test/cb',
	'markup in the host' => 'https://<img src=x>/cb',
]);
