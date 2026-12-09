<?php

declare(strict_types=1);

use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$this->app->getContainer()->get(CollectionFetcher::class)->fetchOrCreateReserved('automations');
});

function saveWebhookAutomation(object $container, string $id, string $auth, bool $sync, string $handler): void
{
	$container->get(ObjectSaver::class)->saveObject('automations', [
		'id'       => $id,
		'name'     => ucfirst($id),
		'enabled'  => true,
		'triggers' => ['t0' => ['id' => 't0', 'type' => 'webhook', 'auth' => $auth, 'sync' => $sync]],
		'handler'  => $handler,
	]);
}

it('accepts a none-auth webhook and queues a run (202)', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'hook', 'none', false, "<?php\n\nreturn function (\$ctx) { return \$ctx->args; };\n");

	$response = postJson('/automations/hook', ['order_id' => 42]);

	expect($response->getStatusCode())->toBe(202);
	$json = json_decode((string)$response->getBody(), true);
	expect($json)->toHaveKey('runId');
	expect($json['status'])->toBe('queued');
});

it('runs a sync webhook inline and returns the result', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'synchook', 'none', true, "<?php\n\nreturn function (\$ctx) { return ['echo' => \$ctx->args]; };\n");

	$response = postJson('/automations/synchook', ['x' => 1]);

	expect($response->getStatusCode())->toBe(200);
	$json = json_decode((string)$response->getBody(), true);
	expect($json['status'])->toBe('success');
	expect($json['return'])->toBe(['echo' => ['x' => 1]]);
});

it('surfaces handler error detail in a sync webhook outside production', function (): void {
	// Test env is 'test' (non-prod), so errors surface loudly for the builder.
	saveWebhookAutomation($this->app->getContainer(), 'boom', 'none', true, "<?php\n\nreturn function (\$ctx) { throw new \\RuntimeException('kaboom from handler'); };\n");

	$response = postJson('/automations/boom', []);

	expect($response->getStatusCode())->toBe(500);
	$json = json_decode((string)$response->getBody(), true);
	expect($json['status'])->toBe('failed');
	// Full detail (message + trace) is visible in dev/preview.
	expect($json['exception'])->toContain('kaboom from handler');
	expect($json['exception'])->toContain('#0'); // stack trace frame
});

it('hides handler error detail in a sync webhook in production', function (): void {
	// Flip to a true production request: the public caller must not see the
	// message or stack trace, only a generic failure. The app is rebuilt per
	// test (beforeEach), so this mutation does not leak.
	$this->app->getContainer()->get(Config::class)->env = 'prod';

	saveWebhookAutomation($this->app->getContainer(), 'boom-prod', 'none', true, "<?php\n\nreturn function (\$ctx) { throw new \\RuntimeException('secret path /var/www leaked'); };\n");

	$response = postJson('/automations/boom-prod', []);

	expect($response->getStatusCode())->toBe(500);
	$json = json_decode((string)$response->getBody(), true);
	expect($json['status'])->toBe('failed');
	expect($json['exception'])->toBe('Automation handler failed. See the server logs for details.');
	expect($json['exception'])->not->toContain('secret path');
	expect($json['exception'])->not->toContain('#0');
});

it('rejects an apiKey webhook with no key (401)', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'secure', 'apiKey', false, "<?php\n\nreturn function (\$ctx) { return true; };\n");

	expect(postJson('/automations/secure', [])->getStatusCode())->toBe(401);
});

it('fires an apiKey webhook for a key scoped to POST /automations', function (): void {
	$container = $this->app->getContainer();
	saveWebhookAutomation($container, 'syncsecure', 'apiKey', true, "<?php\n\nreturn function (\$ctx) { return ['ok' => true]; };\n");
	$key = $container->get(ApiKeyCreator::class)->createApiKey('hook', ['methods' => ['POST'], 'paths' => ['/automations']]);

	$response = postJson('/automations/syncsecure', ['x' => 1], ['X-API-Key' => $key->key]);

	expect($response->getStatusCode())->toBe(200);
	expect(json_decode((string)$response->getBody(), true)['return'])->toBe(['ok' => true]);
});

it('rejects an apiKey webhook for a key not scoped for /automations (403), and for a key the site does not know (401)', function (): void {
	// The key is valid but scoped to /collections, so authenticate() rejects it
	// against POST /automations: the same 403 the REST API returns for a scope miss.
	$container = $this->app->getContainer();
	saveWebhookAutomation($container, 'secure2', 'apiKey', false, "<?php\n\nreturn function (\$ctx) { return true; };\n");
	$key = $container->get(ApiKeyCreator::class)->createApiKey('wrong', ['methods' => ['POST'], 'paths' => ['/collections']]);

	expect(postJson('/automations/secure2', [], ['X-API-Key' => $key->key])->getStatusCode())->toBe(403);
	expect(postJson('/automations/secure2', [], ['X-API-Key' => 'tcms_' . str_repeat('0', 64)])->getStatusCode())->toBe(401);
});

// The host a request is compared against comes from the request URI (the
// browser-set Host header) or the operator's configured `domain` — never from
// X-Forwarded-Host, which any caller can send and would otherwise let a request
// nominate its own origin.

it('allows a sameOrigin webhook from the site\'s own host', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'form', 'sameOrigin', true, "<?php\n\nreturn function (\$ctx) { return ['ok' => true]; };\n");

	$response = postJson('https://mysite.test/automations/form', ['name' => 'Joe'], [
		'Origin' => 'https://mysite.test',
	]);

	expect($response->getStatusCode())->toBe(200);
	expect(json_decode((string)$response->getBody(), true)['return'])->toBe(['ok' => true]);
});

it('allows a sameOrigin webhook via the Referer fallback when Origin is absent', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'form-ref', 'sameOrigin', true, "<?php\n\nreturn function (\$ctx) { return 'ok'; };\n");

	$response = postJson('https://mysite.test/automations/form-ref', [], [
		'Referer' => 'https://mysite.test/contact',
	]);

	expect($response->getStatusCode())->toBe(200);
});

it('rejects a sameOrigin webhook from a different origin (403)', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'form2', 'sameOrigin', false, "<?php\n\nreturn function (\$ctx) { return true; };\n");

	expect(postJson('https://mysite.test/automations/form2', [], [
		'Origin' => 'https://evil.test',
	])->getStatusCode())->toBe(403);
});

it('rejects a sameOrigin webhook with no Origin or Referer (403)', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'form3', 'sameOrigin', false, "<?php\n\nreturn function (\$ctx) { return true; };\n");

	expect(postJson('https://mysite.test/automations/form3')->getStatusCode())->toBe(403);
});

it('does not let X-Forwarded-Host nominate the origin for a sameOrigin webhook', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'form4', 'sameOrigin', false, "<?php\n\nreturn function (\$ctx) { return true; };\n");

	expect(postJson('https://mysite.test/automations/form4', [], [
		'Origin'           => 'https://evil.test',
		'X-Forwarded-Host' => 'evil.test',
	])->getStatusCode())->toBe(403);
});

it('404s for an unknown webhook id', function (): void {
	expect(postJson('/automations/nope', [])->getStatusCode())->toBe(404);
});

it('returns a string handler result as html for an htmx request on a sync webhook', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'signup', 'none', true, "<?php\n\nreturn function (\$ctx) { return '<p class=\"ok\">Thanks, ' . htmlspecialchars((string)\$ctx->args['email']) . '</p>'; };\n");

	$response = post('/automations/signup', ['email' => 'joe@example.com'], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(200);
	expect($response->getHeaderLine('Content-Type'))->toContain('text/html');
	expect((string)$response->getBody())->toBe('<p class="ok">Thanks, joe@example.com</p>');
});

it('keeps json for the same sync webhook without the htmx header', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'signup2', 'none', true, "<?php\n\nreturn function (\$ctx) { return '<p>Thanks</p>'; };\n");

	$response = postJson('/automations/signup2', ['email' => 'joe@example.com']);

	expect($response->getStatusCode())->toBe(200);
	expect(json_decode((string)$response->getBody(), true)['return'])->toBe('<p>Thanks</p>');
});

it('renders a failing sync webhook as an error fragment for an htmx request', function (): void {
	saveWebhookAutomation($this->app->getContainer(), 'boom2', 'none', true, "<?php\n\nreturn function (\$ctx) { throw new \\RuntimeException('kaboom'); };\n");

	$response = post('/automations/boom2', [], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(500);
	expect($response->getHeaderLine('Content-Type'))->toContain('text/html');
	expect((string)$response->getBody())->toContain('cms-error-500');
});
