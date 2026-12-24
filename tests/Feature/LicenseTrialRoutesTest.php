<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\HttpResponse;

use function TotalCMS\Slim\Pest\post;

// POST /api/license/trial/register and /api/license/trial/verify: the License
// screen's trial form. They do what the setup wizard's license step does,
// through the same two LicenseValidator calls, for a super admin's session
// only. No mail is sent here: the license server is a fake that answers by
// address and keeps what it was sent.

/**
 * A license server that answers each address with what the test set for it,
 * and fails as a dead network does for any other.
 */
final class TrialLicenseServer implements HttpClientInterface
{
	/** @var array<string,HttpResponse> */
	public array $answers = [];

	/** @var list<array{path: string, body: array<string,mixed>}> */
	public array $requests = [];

	public function answer(string $path, int $status, array $json): void
	{
		$this->answers[$path] = new HttpResponse($status, (string)json_encode($json));
	}

	public function request(string $method, string $url, array $options = []): HttpResponse
	{
		$path             = (string)parse_url($url, PHP_URL_PATH);
		$body             = json_decode((string)($options['body'] ?? ''), true);
		$this->requests[] = ['path' => $path, 'body' => is_array($body) ? $body : []];

		return $this->answers[$path] ?? new HttpResponse(0, '');
	}

	/** @return list<string> */
	public function paths(): array
	{
		return array_column($this->requests, 'path');
	}

	/** @return array<string,mixed> the body of the last request to $path */
	public function sent(string $path): array
	{
		foreach (array_reverse($this->requests) as $request) {
			if ($request['path'] === $path) {
				return $request['body'];
			}
		}

		return [];
	}
}

beforeEach(function (): void {
	// Start from the fixture users: without this the file ran on whatever
	// the test before it in the same worker left in the data folder.
	recursiveDelete(cmsDataDir());
	restoreFixtures();

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}

	// The real validator, so the test covers what is sent to the license
	// server and how its answers are read; only the network is a fake.
	$this->server = $server = new TrialLicenseServer();
	$this->setUpApp(bootstrapWithLicense(
		static fn (ContainerInterface $c): LicenseValidator => licenseValidatorWith($c->get(Config::class), $c->get(CacheManager::class), $server)
	));
});

/** Turn auth on with nobody signed in. */
function trialRoutesRequireLogin(Slim\App $app): void
{
	/** @var Config $config */
	$config         = $app->getContainer()->get(Config::class);
	$auth           = $config->auth;
	$auth['enable'] = true;
	$config->auth   = $auth;
}

const TRIAL_REGISTER = '/api/license/trial/register';
const TRIAL_VERIFY   = '/api/license/trial/verify';
const TRIAL_HTMX           = ['HX-Request' => 'true'];

/** @return array<string,mixed> */
function trialJson(TotalCMS\Slim\Test\TestResponse $response): array
{
	return (array)json_decode((string)$response->getBody(), true);
}

// ---------------------------------------------------------------- who may call

test('both routes need a signed-in user', function (string $path): void {
	trialRoutesRequireLogin($this->app);

	expect(post($path, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '123456'])->getStatusCode())->toBe(401)
		->and($this->server->paths())->not->toContain('/trial/register')
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with([TRIAL_REGISTER, TRIAL_VERIFY]);

test('both routes refuse a user who is not a super admin', function (string $path): void {
	signInAs($this->app, 'blogger-user-test-com', 'auth');

	expect(post($path, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '123456'])->getStatusCode())->toBe(403)
		->and($this->server->paths())->not->toContain('/trial/register')
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with([TRIAL_REGISTER, TRIAL_VERIFY]);

test('both routes refuse an API key, even one allowed everything', function (string $path): void {
	trialRoutesRequireLogin($this->app);
	$key = $this->app->getContainer()->get(ApiKeyCreator::class)->createApiKey('trial probe', ['methods' => ['*'], 'paths' => ['*']]);

	$response = post($path, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '123456'], ['X-API-Key' => $key->key]);

	expect($response->getStatusCode())->toBeIn([401, 403])
		->and($this->server->paths())->not->toContain('/trial/register')
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with([TRIAL_REGISTER, TRIAL_VERIFY]);

test('both routes refuse a session request without the CSRF token', function (string $path): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	// signInAs sends the session's token on every request; send a wrong one.
	$response = post($path, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '123456'], ['X-CSRF-Token' => 'not-the-token']);

	expect($response->getStatusCode())->toBe(403)
		->and($this->server->paths())->not->toContain('/trial/register')
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with([TRIAL_REGISTER, TRIAL_VERIFY]);

test('both routes refuse a request from another origin', function (string $path): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post($path, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '123456'], ['Origin' => 'https://evil.example']);

	expect($response->getStatusCode())->toBe(403)
		->and($this->server->paths())->not->toContain('/trial/register')
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with([TRIAL_REGISTER, TRIAL_VERIFY]);

// -------------------------------------------------------------------- register

test('register sends this domain, the name and the email, and says a code was mailed', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', 200, ['status' => 'verification_required', 'email' => 'ada@example.com', 'expiresAt' => '2026-12-24T12:15:00Z']);

	$response = post(TRIAL_REGISTER, ['name' => '  Ada Lovelace ', 'email' => ' Ada@Example.com ']);

	expect($response->getStatusCode())->toBe(200)
		->and(trialJson($response))->toMatchArray(['status' => 'verification_required', 'email' => 'ada@example.com'])
		->and(trialJson($response)['message'])->toContain('ada@example.com')
		->and($this->server->sent('/trial/register'))->toBe(['domain' => 'totalcms.test', 'name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
});

test('register answers an TRIAL_HTMX form with the code step, the email carried in it', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', 200, ['status' => 'verification_required', 'email' => 'ada@example.com']);

	$response = post(TRIAL_REGISTER, ['name' => 'Ada <b>Lovelace</b>', 'email' => 'ada@example.com'], TRIAL_HTMX);
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200)
		->and($html)->toStartWith('<div id="license-trial"')
		->and($html)->toContain('name="code"')
		->and($html)->toMatch('#hx-post="[^"]*/api/license/trial/verify"#')
		->and($html)->toContain('name="email" value="ada@example.com"')
		->and($html)->toContain('We emailed a 6-digit code to ada@example.com')
		// The name comes back in a hidden field for "send again", escaped.
		->and($html)->toContain('value="Ada &lt;b&gt;Lovelace&lt;/b&gt;"')
		->and($html)->not->toContain('<b>Lovelace</b>')
		->and($html)->not->toContain('<html');
});

test('register refuses a form with no name or a bad email without calling the server', function (array $form): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(TRIAL_REGISTER, $form);

	expect($response->getStatusCode())->toBe(400)
		->and(trialJson($response))->toMatchArray(['code' => 'invalid_request', 'error' => 'Enter your name and a valid email address.'])
		->and($this->server->paths())->not->toContain('/trial/register');
})->with([
	'no name'      => [['name' => '  ', 'email' => 'ada@example.com']],
	'no email'     => [['name' => 'Ada']],
	'bad email'    => [['name' => 'Ada', 'email' => 'not-an-email']],
	'long name'    => [['name' => str_repeat('a', 201), 'email' => 'ada@example.com']],
	'array fields' => [['name' => ['x'], 'email' => ['y']]],
]);

test('register passes on the license server\'s refusal as a 400, in its words', function (int $status, string $code): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', $status, ['error' => 'This domain has already used its trial.']);

	$response = post(TRIAL_REGISTER, ['name' => 'Ada', 'email' => 'ada@example.com']);

	expect($response->getStatusCode())->toBe(400)
		->and(trialJson($response))->toBe(['error' => 'This domain has already used its trial.', 'code' => $code]);
})->with([
	[400, 'invalid_request'],
	[404, 'not_found'],
	[409, 'conflict'],
	[429, 'rate_limited'],
]);

test('register says 502 when the license server cannot be reached', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	// No answer set: the fake fails as a dead network does.
	$response = post(TRIAL_REGISTER, ['name' => 'Ada', 'email' => 'ada@example.com']);

	expect($response->getStatusCode())->toBe(502)
		->and(trialJson($response))->toBe(['error' => 'The license server could not be reached. Try again in a few minutes.', 'code' => 'license_server_unavailable']);
});

test('register says 502 with the server\'s words when it answers 503', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', 503, ['error' => 'We could not send the email. Try again shortly.']);

	$response = post(TRIAL_REGISTER, ['name' => 'Ada', 'email' => 'ada@example.com']);

	expect($response->getStatusCode())->toBe(502)
		->and(trialJson($response))->toBe(['error' => 'We could not send the email. Try again shortly.', 'code' => 'license_server_unavailable']);
});

test('register draws an TRIAL_HTMX form again with the error and what was typed, escaped', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', 429, ['error' => 'Too many codes <script>alert(1)</script>']);

	$response = post(TRIAL_REGISTER, ['name' => 'Ada "A"', 'email' => 'ada@example.com'], TRIAL_HTMX);
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(400)
		->and($html)->toStartWith('<div id="license-trial"')
		->and($html)->toContain('role="alert"')
		->and($html)->toContain('Too many codes &lt;script&gt;')
		->and($html)->not->toContain('<script>')
		->and($html)->toContain('name="name" value="Ada &quot;A&quot;"')
		->and($html)->toContain('name="email" value="ada@example.com"')
		->and($html)->toMatch('#hx-post="[^"]*/api/license/trial/register"#');
});

test('register that makes the trial at once asks the license server again', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/register', 200, ['status' => 'trial_created']);

	$response = post(TRIAL_REGISTER, ['name' => 'Ada', 'email' => 'ada@example.com'], TRIAL_HTMX);

	expect($response->getStatusCode())->toBe(200)
		->and($response->getHeaderLine('HX-Refresh'))->toBe('true')
		->and((string)$response->getBody())->toContain('Your trial is registered.');

	// forceRefresh(): the stored license is thrown away and asked for again.
	$after = array_slice($this->server->paths(), (int)array_search('/trial/register', $this->server->paths(), true) + 1);
	expect($after)->not->toBe([]);
});

// ---------------------------------------------------------------------- verify

test('verify sends this domain, the email and the code, then asks the license server again', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/verify', 200, ['status' => 'trial_created', 'trialDaysRemaining' => 30]);

	$response = post(TRIAL_VERIFY, ['name' => 'Ada', 'email' => 'Ada@Example.com', 'code' => ' 123456 ']);

	expect($response->getStatusCode())->toBe(200)
		->and(trialJson($response))->toMatchArray(['status' => 'trial_created'])
		->and(trialJson($response)['message'])->toContain('Your trial is registered.')
		->and($this->server->sent('/trial/verify'))->toBe(['domain' => 'totalcms.test', 'email' => 'ada@example.com', 'code' => '123456']);

	$after = array_slice($this->server->paths(), (int)array_search('/trial/verify', $this->server->paths(), true) + 1);
	expect($after)->not->toBe([]);
});

test('verify tells an TRIAL_HTMX form to load the page again', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/verify', 200, ['status' => 'trial_created']);

	$response = post(TRIAL_VERIFY, ['email' => 'ada@example.com', 'code' => '123456'], TRIAL_HTMX);

	expect($response->getStatusCode())->toBe(200)
		->and($response->getHeaderLine('HX-Refresh'))->toBe('true')
		->and((string)$response->getBody())->toStartWith('<div id="license-trial"')
		->and((string)$response->getBody())->not->toContain('<form');
});

test('verify refuses a code that is not six digits without calling the server', function (string $code): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(TRIAL_VERIFY, ['email' => 'ada@example.com', 'code' => $code]);

	expect($response->getStatusCode())->toBe(400)
		->and(trialJson($response))->toBe(['error' => 'Enter the 6-digit code from the email.', 'code' => 'invalid_request'])
		->and($this->server->paths())->not->toContain('/trial/verify');
})->with(['', '12345', '1234567', 'abcdef', '12 456', '１２３４５６']);

test('verify trims a pasted code before it is checked', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/verify', 200, ['status' => 'trial_created']);

	expect(post(TRIAL_VERIFY, ['email' => 'ada@example.com', 'code' => "\t123456\n"])->getStatusCode())->toBe(200)
		->and($this->server->sent('/trial/verify')['code'])->toBe('123456');
});

test('verify refuses a bad email without calling the server', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$response = post(TRIAL_VERIFY, ['email' => 'nope', 'code' => '123456']);

	expect($response->getStatusCode())->toBe(400)
		->and(trialJson($response)['code'])->toBe('invalid_request')
		->and($this->server->paths())->not->toContain('/trial/verify');
});

test('verify keeps an TRIAL_HTMX form on the code step when the code is wrong', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->server->answer('/trial/verify', 400, ['error' => 'That code is not right. 4 tries left.']);

	$response = post(TRIAL_VERIFY, ['name' => 'Ada', 'email' => 'ada@example.com', 'code' => '000000'], TRIAL_HTMX);
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(400)
		->and($html)->toContain('That code is not right. 4 tries left.')
		->and($html)->toContain('name="code"')
		->and($html)->toContain('name="email" value="ada@example.com"')
		->and($html)->toContain('name="name" value="Ada"')
		->and($response->hasHeader('HX-Refresh'))->toBeFalse();
});

test('verify says 502 when the license server cannot be reached or answers nonsense', function (?array $answer): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	if ($answer !== null) {
		$this->server->answer('/trial/verify', 200, $answer);
	}

	$response = post(TRIAL_VERIFY, ['email' => 'ada@example.com', 'code' => '123456']);

	expect($response->getStatusCode())->toBe(502)
		->and(trialJson($response))->toBe(['error' => 'The license server could not be reached. Try again in a few minutes.', 'code' => 'license_server_unavailable']);
})->with([
	'no answer'          => [null],
	'an unknown status'  => [['status' => 'something_else']],
]);
