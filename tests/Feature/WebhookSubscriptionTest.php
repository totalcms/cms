<?php

declare(strict_types=1);

use Tests\Fakes\OfflineHttpClient;
use Tests\Fakes\RecordingHttpClient;
use TotalCMS\Domain\ApiKey\Repository\ApiKeyRepository;
use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\ApiKey\Service\ApiKeyPermissionChecker;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Payload\ImportEventPayload;
use TotalCMS\Domain\Event\Payload\StockEventPayload;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\JobQueue\Data\JobData;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\License\Data\Edition;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\WebhookSubscription\Data\WebhookSubscriptionData;
use TotalCMS\Domain\WebhookSubscription\Repository\WebhookSubscriptionRepository;
use TotalCMS\Domain\WebhookSubscription\Service\AllowedWebhookHosts;
use TotalCMS\Domain\WebhookSubscription\Service\WebhookDeliveryJob;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpResponse;
use TotalCMS\Support\PublicHttpClient;

use function TotalCMS\Slim\Pest\delete;
use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\postJson;

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());

	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container = $this->app->getContainer();

	// The suite runs with auth off, which waves every request through; this
	// file is about what a key may do, so it needs auth on.
	$config         = $container->get(Config::class);
	$auth           = $config->auth;
	$auth['enable'] = true;
	$config->auth   = $auth;

	$container->get(CollectionSaver::class)->saveCollection(['id' => 'blog', 'name' => 'Blog', 'schema' => 'blog']);
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'news', 'name' => 'News', 'schema' => 'blog']);
	$container->get(JobRepository::class)->clearQueue();

	// Every host resolves to a public address, and no receiver answers: a
	// webhook can be registered, and one sent during the save fails and goes
	// to the queue, which is where most of these tests look for it.
	$container->set(PublicHttpClient::class, stubPublicHttp(new OfflineHttpClient()));

	$this->key = $container->get(ApiKeyCreator::class)
		->createApiKey('hooks', ['methods' => ['GET', 'POST', 'DELETE'], 'paths' => ['/webhooks', '/collections/blog']]);
	$this->headers = ['X-API-Key' => $this->key->key];
});

/**
 * @return list<JobData>
 */
function queuedWebhookJobs(object $container): array
{
	return array_values(array_filter(
		$container->get(JobRepository::class)->fetchPendingJobs(),
		static fn (JobData $job): bool => $job->type === JobData::TYPE_WEBHOOK,
	));
}

/**
 * @param array<string,list<string>> $dns
 */
function webhookJob(object $container, RecordingHttpClient $http, array $dns = []): WebhookDeliveryJob
{
	return new WebhookDeliveryJob(
		$container->get(WebhookSubscriptionRepository::class),
		$container->get(ApiKeyRepository::class),
		stubPublicHttp($http, $dns),
		$container->get(ApiKeyPermissionChecker::class),
		$container->get(AllowedWebhookHosts::class),
	);
}

it('registers a webhook and shows its secret once', function (): void {
	$response = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);

	expect($response->getStatusCode())->toBe(201);
	$created = json_decode((string)$response->getBody(), true)['data'];
	expect($created['id'])->toStartWith('wh_');
	expect($created['secret'])->toHaveLength(64);
	expect($created['events'])->toBe(['object.created']);

	$listed = json_decode((string)get('/api/webhooks', $this->headers)->getBody(), true)['data'];
	expect($listed)->toHaveCount(1);
	expect($listed[0]['id'])->toBe($created['id']);
	expect($listed[0])->not->toHaveKey('secret');
});

it('refuses a webhook it cannot keep', function (array $body): void {
	expect(postJson('/api/webhooks', $body, $this->headers)->getStatusCode())->toBe(400);
})->with([
	'http url'           => [['url' => 'http://hooks.example.com/in', 'events' => ['object.created']]],
	'url with a login'   => [['url' => 'https://user:pass@hooks.example.com/in', 'events' => ['object.created']]],
	'no events'          => [['url' => 'https://hooks.example.com/in', 'events' => []]],
	'an event not sent'  => [['url' => 'https://hooks.example.com/in', 'events' => ['user.login']]],
	'a name too long'    => [['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'name' => str_repeat('n', 101)]],
	'unknown collection' => [['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['nope']]],
]);

it('refuses a key a webhook for collections the key cannot read', function (): void {
	$every = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created']], $this->headers);
	$other = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['news']], $this->headers);

	expect($every->getStatusCode())->toBe(403);
	expect($other->getStatusCode())->toBe(403);
});

it('answers 403 to a key that is not scoped to /webhooks, and 401 to a key the site does not know', function (): void {
	$key  = $this->app->getContainer()->get(ApiKeyCreator::class)->createApiKey('reader', ['methods' => ['GET', 'POST'], 'paths' => ['/collections']]);
	$body = ['url' => 'https://hooks.example.com/in', 'events' => ['object.created']];

	$unscoped = postJson('/api/webhooks', $body, ['X-API-Key' => $key->key]);
	$unknown  = postJson('/api/webhooks', $body, ['X-API-Key' => 'tcms_' . str_repeat('0', 64)]);

	expect($unscoped->getStatusCode())->toBe(403);
	expect(json_decode((string)$unscoped->getBody(), true)['error']['message'])->toContain('does not allow POST on this endpoint');
	expect($unknown->getStatusCode())->toBe(401);
	expect(json_decode((string)$unknown->getBody(), true)['error']['message'])->toBe('Invalid API key');
});

it('lets a key see and remove only its own webhooks', function (): void {
	$container = $this->app->getContainer();
	$mine      = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/mine', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];
	$other     = $container->get(ApiKeyCreator::class)->createApiKey('other', ['methods' => ['GET', 'POST', 'DELETE'], 'paths' => ['*']]);
	$theirs    = ['X-API-Key' => $other->key];

	expect(json_decode((string)get('/api/webhooks', $theirs)->getBody(), true)['data'])->toBe([]);
	expect(delete('/api/webhooks/' . $mine['id'], [], $theirs)->getStatusCode())->toBe(404);
	expect(delete('/api/webhooks/' . $mine['id'], [], $this->headers)->getStatusCode())->toBe(200);
	expect($container->get(WebhookSubscriptionRepository::class)->getAll())->toBe([]);
});

it('sends a signed POST for each event its webhook asked for', function (): void {
	$container = $this->app->getContainer();
	$webhook   = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created', 'object.deleted'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];

	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'hello', 'title' => 'Hello']);
	$container->get(ObjectUpdater::class)->updateObject('blog', 'hello', ['id' => 'hello', 'title' => 'Hello again']);
	$container->get(ObjectRemover::class)->deleteObject('blog', 'hello');

	$jobs = queuedWebhookJobs($container);
	expect($jobs)->toHaveCount(2);

	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'), new HttpResponse(204, ''));
	foreach ($jobs as $job) {
		webhookJob($container, $http)->run($job);
	}

	expect($http->requests)->toHaveCount(2);
	$byEvent = [];
	foreach ($http->requests as $request) {
		$byEvent[$request['options']['headers']['X-TotalCMS-Event']] = $request;
	}
	$sent    = $byEvent['object.created'];
	$body    = (string)$sent['options']['body'];
	$created = json_decode($body, true);
	expect($sent['method'])->toBe('POST');
	expect($sent['url'])->toBe('https://hooks.example.com/in');
	expect($sent['options']['headers']['X-TotalCMS-Signature'])->toBe('sha256=' . hash_hmac('sha256', $body, $webhook['secret']));
	expect($sent['options']['headers']['X-TotalCMS-Event'])->toBe('object.created');
	expect($created['event'])->toBe('object.created');
	expect($created['collection'])->toBe('blog');
	expect($created['id'])->toBe('hello');
	expect($created['object']['title'])->toBe('Hello');
	expect($created['actor'])->toHaveKeys(['kind', 'userId', 'apiKeyId']);

	$deleted = json_decode((string)$byEvent['object.deleted']['options']['body'], true);
	expect($deleted['event'])->toBe('object.deleted');
	expect($deleted['object'])->toBeNull();
	expect($deleted['previous']['title'])->toBe('Hello again');
});

it('queues nothing for a collection the webhook did not ask for', function (): void {
	$container = $this->app->getContainer();
	postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);

	$container->get(ObjectSaver::class)->saveObject('news', ['id' => 'note', 'title' => 'Note']);

	expect(queuedWebhookJobs($container))->toBe([]);
});

it('throws on a failed delivery so the queue retries, and switches the webhook off after enough of them', function (): void {
	$container = $this->app->getContainer();
	$webhook   = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];
	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'hello', 'title' => 'Hello']);
	$job      = queuedWebhookJobs($container)[0];
	$webhooks = $container->get(WebhookSubscriptionRepository::class);

	for ($attempt = 1; $attempt <= WebhookSubscriptionRepository::MAX_FAILURES; $attempt++) {
		expect(fn () => webhookJob($container, new RecordingHttpClient(new HttpResponse(500, 'down')))->run($job))->toThrow(RuntimeException::class);
		expect($webhooks->findById($webhook['id'])->failures)->toBe($attempt);
	}
	expect($webhooks->findById($webhook['id'])->enabled)->toBeFalse();

	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'));
	webhookJob($container, $http)->run($job);
	expect($http->requests)->toBe([]);
});

it('refuses to send to an address inside this server\'s network, though the host was public when it was registered', function (): void {
	$container = $this->app->getContainer();
	postJson('/api/webhooks', ['url' => 'https://internal.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);
	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'hello', 'title' => 'Hello']);

	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'));
	$job  = webhookJob($container, $http, ['internal.example.com' => ['10.0.0.5']]);

	expect(fn () => $job->run(queuedWebhookJobs($container)[0]))->toThrow(RuntimeException::class);
	expect($http->requests)->toBe([]);
});

it('removes a webhook when its receiver answers 410, or when its API key is gone', function (): void {
	$container = $this->app->getContainer();
	$webhooks  = $container->get(WebhookSubscriptionRepository::class);
	postJson('/api/webhooks', ['url' => 'https://hooks.example.com/gone', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);
	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'one', 'title' => 'One']);

	webhookJob($container, new RecordingHttpClient(new HttpResponse(410, '')))->run(queuedWebhookJobs($container)[0]);
	expect($webhooks->getAll())->toBe([]);

	$container->get(JobRepository::class)->clearQueue();
	postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);
	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'two', 'title' => 'Two']);
	$container->get(ApiKeyRepository::class)->delete($this->key->id);

	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'));
	webhookJob($container, $http)->run(queuedWebhookJobs($container)[0]);
	expect($http->requests)->toBe([]);
	expect($webhooks->getAll())->toBe([]);
});

it('refuses a visitor, and lets a signed-in super admin register one as the admin form does', function (): void {
	$body = ['url' => 'https://hooks.example.com/admin', 'events' => ['object.created'], 'collections' => []];

	expect(postJson('/api/webhooks', $body)->getStatusCode())->toBe(401);

	signInAs($this->app, 'admin', 'auth');
	$response = postJson('/api/webhooks', $body);

	expect($response->getStatusCode())->toBe(201);
	expect(json_decode((string)$response->getBody(), true)['data']['secret'])->toHaveLength(64);
	$stored = $this->app->getContainer()->get(WebhookSubscriptionRepository::class)->getAll();
	expect($stored)->toHaveCount(1);
	expect($stored[0]->apiKeyId)->toBe('');
	expect($stored[0]->collections)->toBe([]);
});

it('is a Pro feature: a lower edition is refused with or without an API key', function (): void {
	signInAs($this->app, 'admin', 'auth');
	$this->app->getContainer()->set(EditionFeatureService::class, editionsFor(Edition::STANDARD));
	$body = ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']];

	expect(postJson('/api/webhooks', $body)->getStatusCode())->toBe(403);
	expect(postJson('/api/webhooks', $body, $this->headers)->getStatusCode())->toBe(403);
	expect(get('/admin/utils/webhooks')->getStatusCode())->toBe(403);
	expect($this->app->getContainer()->get(WebhookSubscriptionRepository::class)->getAll())->toBe([]);
});

it('sends an instant webhook during the save, and queues it only when that fails', function (): void {
	$container = $this->app->getContainer();
	$http      = new RecordingHttpClient(new HttpResponse(200, 'ok'), new HttpResponse(503, 'busy'));
	$container->set(PublicHttpClient::class, stubPublicHttp($http));
	$webhook = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/now', 'events' => ['object.created'], 'collections' => ['blog'], 'instant' => true], $this->headers)->getBody(), true)['data'];
	expect($webhook['instant'])->toBeTrue();

	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'first', 'title' => 'First']);
	expect($http->requests)->toHaveCount(1);
	expect($http->requests[0]['options']['timeout'])->toBe(2);
	expect($http->requests[0]['options']['headers']['X-TotalCMS-Signature'])->toBe('sha256=' . hash_hmac('sha256', (string)$http->requests[0]['options']['body'], $webhook['secret']));
	expect(queuedWebhookJobs($container))->toBe([]);

	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'second', 'title' => 'Second']);
	expect($http->requests)->toHaveCount(2);
	$jobs = queuedWebhookJobs($container);
	expect($jobs)->toHaveCount(1);
	expect(json_decode($jobs[0]->payload, true)['body']['id'])->toBe('second');
});

it('is instant for an API key unless the key asks for the queue, and queued for an admin unless asked', function (): void {
	$body    = ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']];
	$instant = static fn ($response): bool => json_decode((string)$response->getBody(), true)['data']['instant'];

	// A key is a program, nearly always a workflow tool that answers at once and expects the event at once.
	expect($instant(postJson('/api/webhooks', $body, $this->headers)))->toBeTrue();
	expect($instant(postJson('/api/webhooks', [...$body, 'instant' => false], $this->headers)))->toBeFalse();

	signInAs($this->app, 'admin', 'auth');
	expect($instant(postJson('/api/webhooks', $body)))->toBeFalse();
	expect($instant(postJson('/api/webhooks', [...$body, 'instant' => true])))->toBeTrue();
});

it('refuses a URL that cannot be reached from the public internet, when it is registered', function (string $url): void {
	$container = $this->app->getContainer();
	$container->set(PublicHttpClient::class, stubPublicHttp(new OfflineHttpClient(), [
		'n8n.internal'      => ['10.0.0.5'],
		'localhost'         => ['127.0.0.1'],
		'split.example.com' => ['93.184.216.34', '192.168.1.20'],
		'typo.example.com'  => [],
	]));

	$response = postJson('/api/webhooks', ['url' => $url, 'events' => ['object.created'], 'collections' => ['blog']], $this->headers);

	expect($response->getStatusCode())->toBe(400);
	expect(json_decode((string)$response->getBody(), true)['error']['message'])->toContain('public internet');
	expect($container->get(WebhookSubscriptionRepository::class)->getAll())->toBe([]);
})->with([
	'a private host'          => ['https://n8n.internal/webhook/abc'],
	'localhost'               => ['https://localhost:5678/webhook/abc'],
	'a private address'       => ['https://192.168.1.20/webhook/abc'],
	'the loopback address'    => ['https://[::1]/webhook/abc'],
	'one private record'      => ['https://split.example.com/webhook/abc'],
	'a host with no address'  => ['https://typo.example.com/webhook/abc'],
]);

it('registers and sends to a private host the operator named in webhooks.allowHosts, over http too', function (): void {
	$container        = $this->app->getContainer();
	$config           = $container->get(Config::class);
	$config->webhooks = ['allowHosts' => [' N8N.internal ', '192.168.1.20']];
	$dns              = ['n8n.internal' => ['10.0.0.5'], 'other.internal' => ['10.0.0.6']];
	$container->set(PublicHttpClient::class, stubPublicHttp(new OfflineHttpClient(), $dns));
	$body = ['events' => ['object.created'], 'collections' => ['blog'], 'instant' => false];

	expect(postJson('/api/webhooks', [...$body, 'url' => 'http://n8n.internal:5678/webhook/abc'], $this->headers)->getStatusCode())->toBe(201);
	expect(postJson('/api/webhooks', [...$body, 'url' => 'https://192.168.1.20/webhook/abc'], $this->headers)->getStatusCode())->toBe(201);
	// A host that is not named gets no pass: not for its address, and not for http.
	expect(postJson('/api/webhooks', [...$body, 'url' => 'https://other.internal/webhook/abc'], $this->headers)->getStatusCode())->toBe(400);
	expect(postJson('/api/webhooks', [...$body, 'url' => 'http://hooks.example.com/in'], $this->headers)->getStatusCode())->toBe(400);

	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'hello', 'title' => 'Hello']);
	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'), new HttpResponse(200, 'ok'));
	foreach (queuedWebhookJobs($container) as $job) {
		webhookJob($container, $http, $dns)->run($job);
	}

	expect(array_column($http->requests, 'url'))->toEqualCanonicalizing(['http://n8n.internal:5678/webhook/abc', 'https://192.168.1.20/webhook/abc']);

	// Taken off the list, the host is refused again when an event is sent.
	$config->webhooks = ['allowHosts' => []];
	$container->get(ObjectSaver::class)->saveObject('blog', ['id' => 'again', 'title' => 'Again']);
	$late = array_values(array_filter(queuedWebhookJobs($container), static fn (JobData $job): bool => json_decode($job->payload, true)['body']['id'] === 'again'));
	expect($late)->toHaveCount(2);
	expect(fn () => webhookJob($container, new RecordingHttpClient(new HttpResponse(200, 'ok')), $dns)->run($late[0]))->toThrow(RuntimeException::class);
});

it('sends a store event and an import as their payload, under data', function (): void {
	$container = $this->app->getContainer();
	$storeKey  = $container->get(ApiKeyCreator::class)
		->createApiKey('store', ['methods' => ['GET', 'POST', 'DELETE'], 'paths' => ['/webhooks', '/collections/products', '/collections/blog']]);
	$headers = ['X-API-Key' => $storeKey->key];
	expect(postJson('/api/webhooks', ['url' => 'https://hooks.example.com/stock', 'events' => ['stock.low', 'stock.out']], $headers)->getStatusCode())->toBe(201);
	expect(postJson('/api/webhooks', ['url' => 'https://hooks.example.com/import', 'events' => ['import.completed'], 'collections' => ['blog']], $headers)->getStatusCode())->toBe(201);

	$events = $container->get(EventDispatcher::class);
	$events->dispatch(CoreEvent::STOCK_LOW, new StockEventPayload('products', 'mug', '', 'Mug', 'MUG-1', 3, 2, StockEventPayload::SALE, 'order-1', 2));
	$events->dispatch(CoreEvent::STOCK_CHANGED, new StockEventPayload('products', 'mug', '', 'Mug', 'MUG-1', 3, 2, StockEventPayload::SALE, 'order-1', 2));
	$events->dispatch(CoreEvent::IMPORT_COMPLETED, new ImportEventPayload('blog', 2, ['a'], ['b']));
	$events->dispatch(CoreEvent::IMPORT_COMPLETED, new ImportEventPayload('news', 1, ['c']));

	$bodies = [];
	foreach (queuedWebhookJobs($container) as $job) {
		$body                   = json_decode($job->payload, true)['body'];
		$bodies[$body['event']] = $body;
	}
	expect(array_keys($bodies))->toEqualCanonicalizing(['stock.low', 'import.completed']);
	expect($bodies['stock.low'])->toMatchArray(['collection' => 'products', 'data' => [
		'productId' => 'mug', 'variantId' => '', 'title' => 'Mug', 'sku' => 'MUG-1', 'before' => 3, 'after' => 2, 'change' => -1, 'reason' => 'sale', 'orderId' => 'order-1', 'lowStockAt' => 2,
	]]);
	expect($bodies['stock.low'])->not->toHaveKey('object');
	expect($bodies['import.completed'])->toMatchArray(['collection' => 'blog', 'data' => ['count' => 2, 'created' => ['a'], 'updated' => ['b']]]);
});

it('asks a key for the collection a store event comes from, and for every collection when the event can come from any', function (): void {
	// This key reads blog only: not the orders an order event sends, and not every collection an import can run in.
	$order  = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['order.paid']], $this->headers);
	$import = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['import.completed']], $this->headers);

	expect($order->getStatusCode())->toBe(403);
	expect((string)$order->getBody())->toContain("'orders'");
	expect($import->getStatusCode())->toBe(403);
	expect((string)$import->getBody())->toContain('every collection');

	$storeKey = $this->app->getContainer()->get(ApiKeyCreator::class)
		->createApiKey('orders', ['methods' => ['GET', 'POST'], 'paths' => ['/webhooks', '/collections/orders']]);
	expect(postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['order.paid', 'order.refunded']], ['X-API-Key' => $storeKey->key])->getStatusCode())->toBe(201);
	expect(postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['order.paid', 'subscription.canceled']], ['X-API-Key' => $storeKey->key])->getStatusCode())->toBe(403);
});

it('sends nothing from a collection the webhook\'s key can no longer read', function (): void {
	$container = $this->app->getContainer();
	// As after an admin narrowed the key: its webhook still names news, which the key does not allow.
	$container->get(WebhookSubscriptionRepository::class)->save(new WebhookSubscriptionData([
		'id' => 'wh_narrowed', 'url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['news'], 'secret' => 'secret', 'apiKeyId' => $this->key->id,
	]));
	$container->get(ObjectSaver::class)->saveObject('news', ['id' => 'story', 'title' => 'Story']);
	$jobs = queuedWebhookJobs($container);
	expect($jobs)->toHaveCount(1);

	$http = new RecordingHttpClient(new HttpResponse(200, 'ok'));
	webhookJob($container, $http)->run($jobs[0]);

	expect($http->requests)->toBe([]);
	expect($container->get(WebhookSubscriptionRepository::class)->findById('wh_narrowed')?->failures)->toBe(0);
});

it('watches several collections with one webhook, and needs a key that reads each of them', function (): void {
	$container = $this->app->getContainer();
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'notes', 'name' => 'Notes', 'schema' => 'blog']);
	$key = $container->get(ApiKeyCreator::class)
		->createApiKey('two', ['methods' => ['GET', 'POST'], 'paths' => ['/webhooks', '/collections/blog', '/collections/news']]);
	$headers = ['X-API-Key' => $key->key];

	$both = postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog', 'news']], $headers);
	expect($both->getStatusCode())->toBe(201);
	expect(json_decode((string)$both->getBody(), true)['data']['collections'])->toBe(['blog', 'news']);
	expect(postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog', 'notes']], $headers)->getStatusCode())->toBe(403);

	foreach (['blog', 'news', 'notes'] as $collection) {
		$container->get(ObjectSaver::class)->saveObject($collection, ['id' => 'one', 'title' => 'One']);
	}

	$from = array_map(static fn (JobData $job): string => json_decode($job->payload, true)['body']['collection'], queuedWebhookJobs($container));
	expect($from)->toEqualCanonicalizing(['blog', 'news']);
});

it('keeps the name a webhook is given', function (): void {
	$named = json_decode((string)postJson('/api/webhooks', ['name' => ' Newsletter sync ', 'url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];

	expect($named['name'])->toBe('Newsletter sync');
	expect(json_decode((string)get('/api/webhooks', $this->headers)->getBody(), true)['data'][0]['name'])->toBe('Newsletter sync');
});

it('shows a signing secret again to a signed-in site owner, and to nobody else', function (): void {
	$webhook = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];
	$path    = '/api/webhooks/' . $webhook['id'] . '/secret';

	// Not a visitor, and not the key that registered it: a leaked key must not read secrets back.
	expect(get($path)->getStatusCode())->toBe(401);
	expect(get($path, $this->headers)->getStatusCode())->toBe(403);
	expect((string)get($path, $this->headers)->getBody())->not->toContain($webhook['secret']);

	signInAs($this->app, 'admin', 'auth');
	$shown = get($path);
	expect($shown->getStatusCode())->toBe(200);
	expect(json_decode((string)$shown->getBody(), true)['data']['secret'])->toBe($webhook['secret']);
	expect($shown->getHeaderLine('Cache-Control'))->toBe('no-store');
	expect(get('/api/webhooks/wh_missing/secret')->getStatusCode())->toBe(404);
});

it('does not show a signing secret to an OAuth token, whoever it stands for', function (): void {
	// A token of the site's own super admin, with the widest scope there is.
	// No scope reaches /webhooks today, so the scope check refuses it first;
	// the route's own session-only rule keeps this true if one ever does.
	// Set up before the first request: the bearer check is built once.
	$token   = acceptOAuthToken($this->app, 'admin');
	$webhook = json_decode((string)postJson('/api/webhooks', ['url' => 'https://hooks.example.com/in', 'events' => ['object.created'], 'collections' => ['blog']], $this->headers)->getBody(), true)['data'];

	$shown = get('/api/webhooks/' . $webhook['id'] . '/secret', $token);

	expect($shown->getStatusCode())->toBe(403);
	expect((string)$shown->getBody())->not->toContain($webhook['secret']);
});
