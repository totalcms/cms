<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use TotalCMS\Domain\ApiKey\Service\ApiKeyCreator;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Support\Config;

/**
 * An account in the `admin` group of the default auth collection is a super
 * admin. An import nobody with a super admin's authority stands behind
 * (ImportTrust::None) is refused automations and access groups; without this
 * rule it could make itself the account that may add both.
 */
beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->importer = $this->app->getContainer()->get(JumpStartImporter::class);
	$this->objects  = $this->app->getContainer()->get(ObjectFetcher::class);

	$this->account = static fn (string $id, mixed $groups, string $collection = 'auth'): array => [
		'name'    => 'Accounts',
		'objects' => [[
			'collection' => $collection,
			'id'         => $id,
			'data'       => ['name' => 'Mallory', 'email' => $id . '@example.com', 'password' => quickPasswordHash(), 'groups' => $groups],
		]],
	];
	$this->errors = static fn (object $result): string => implode("\n", $result->data['errors'] ?? []);
});

describe('an import no super admin stands behind', function (): void {
	it('refuses an account in the admin group, however the group is written', function (mixed $groups): void {
		$result = $this->importer->importFromDefinition(($this->account)('mallory', $groups), false, ImportTrust::None);

		expect($result->success)->toBeFalse()
			->and(($this->errors)($result))->toContain('Object auth/mallory: refused', 'admin')
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse();
	})->with([
		'a list'                     => [['admin']],
		'beside another group'       => [['editor', 'admin']],
		'in another case, with room' => [[' Admin ']],
		'a string the field splits'  => ['editor, admin'],
	]);

	it('still brings an account in any other group', function (): void {
		$result = $this->importer->importFromDefinition(($this->account)('mallory', ['editor']), false, ImportTrust::None);

		expect(($this->errors)($result))->not->toContain('refused')
			->and($this->objects->fetchObject('auth', 'mallory')->toArray()['groups'])->toBe(['editor']);
	});

	it('still brings an object with a group called admin into a collection nobody signs in to as an admin', function (): void {
		$definition                               = ($this->account)('mallory', ['admin'], 'blog');
		$definition['objects'][0]['data']['title'] = 'Not an account';
		$result                                   = $this->importer->importFromDefinition($definition, false, ImportTrust::None);

		expect(($this->errors)($result))->not->toContain('refused');
	});

	it('does not change an account that is an admin', function (): void {
		$before = $this->objects->fetchObject('auth', 'admin')->toArray();
		expect($before['groups'])->toContain('admin');

		// A sync push replaces what is there: without the rule this is the
		// admin's password, set by whoever sent the file.
		$result = $this->importer->importFromDefinition(($this->account)('admin', ['editor']), true, ImportTrust::None);

		expect($result->success)->toBeFalse()
			->and(($this->errors)($result))->toContain('Object auth/admin: refused')
			->and($this->objects->fetchObjectFresh('auth', 'admin')->toArray())->toBe($before);
	});

	it('keeps an admin account that is already there without a word, as it keeps any object', function (): void {
		$before = $this->objects->fetchObject('auth', 'admin')->toArray();
		$result = $this->importer->importFromDefinition(($this->account)('admin', ['admin']), false, ImportTrust::None);

		expect(($this->errors)($result))->not->toContain('refused')
			->and($this->objects->fetchObjectFresh('auth', 'admin')->toArray())->toBe($before);
	});

	it('does not make an admin of an account that is there', function (): void {
		$result = $this->importer->importFromDefinition(($this->account)('editor-user-test-com', ['editor', 'admin']), true, ImportTrust::None);

		expect(($this->errors)($result))->toContain('Object auth/editor-user-test-com: refused')
			->and($this->objects->fetchObjectFresh('auth', 'editor-user-test-com')->toArray()['groups'])->not->toContain('admin');
	});

	it('refuses a generated account in the admin group', function (): void {
		$result = $this->importer->importFromDefinition([
			'name'    => 'Accounts',
			'factory' => [['collection' => 'auth', 'id' => 'mallory', 'data' => ['email' => 'mallory@example.com', 'password' => quickPasswordHash(), 'groups' => ['admin']]]],
		], false, ImportTrust::None);

		expect($result->success)->toBeFalse()
			->and(($this->errors)($result))->toContain('Factory auth/mallory: refused')
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse();
	});

	it('refuses a batch of generated accounts, whose groups nobody can read ahead of time', function (): void {
		$accounts = static fn (): int => count((array)glob(cmsDataDir() . '/auth/*.json'));
		$before   = $accounts();
		$result = $this->importer->importFromDefinition([
			'name'    => 'Accounts',
			'factory' => [['collection' => 'auth', 'count' => 3, 'data' => ['groups' => ['admin']]]],
		], false, ImportTrust::None);

		expect($result->success)->toBeFalse()
			->and(($this->errors)($result))->toContain('Factory auth: refused')
			->and($before)->toBeGreaterThan(0)
			->and($accounts())->toBe($before);
	});
});

describe('an import a super admin stands behind', function (): void {
	it('brings an admin account', function (ImportTrust $trust): void {
		$result = $this->importer->importFromDefinition(($this->account)('mallory', ['admin']), false, $trust);

		expect(($this->errors)($result))->not->toContain('refused')
			->and($this->objects->fetchObject('auth', 'mallory')->toArray()['groups'])->toBe(['admin']);
	})->with([ImportTrust::Code, ImportTrust::WholeSite]);

	it('generates a batch of accounts', function (): void {
		$result = $this->importer->importFromDefinition([
			'name'    => 'Accounts',
			'factory' => [['collection' => 'auth', 'count' => 2, 'data' => []]],
		], false, ImportTrust::Code);

		expect(($this->errors)($result))->not->toContain('refused');
	});
});

describe('POST /import/jumpstart with an API key', function (): void {
	beforeEach(function (): void {
		// The suite runs with auth off, which skips every access check.
		$config         = $this->app->getContainer()->get(Config::class);
		$auth           = $config->auth;
		$auth['enable'] = true;
		$config->auth   = $auth;

		$this->send = function (string $key, array $definition): array {
			$factory  = new Psr17Factory();
			$response = $this->app->handle($factory->createServerRequest('POST', '/api/import/jumpstart')
				->withHeader('Content-Type', 'application/json')
				->withHeader('X-API-Key', $key)
				->withBody($factory->createStream((string)json_encode($definition))));

			return [$response->getStatusCode(), (string)$response->getBody()];
		};
		$this->key = fn (array $methods, array $paths): string => $this->app->getContainer()->get(ApiKeyCreator::class)->createApiKey('import', ['methods' => $methods, 'paths' => $paths])->key;
	});

	it('imports as a super admin for a key with every endpoint and every method', function (): void {
		[$status, $body] = ($this->send)(($this->key)(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], ['*']), ($this->account)('mallory', ['admin']));

		expect($status)->toBe(200)
			->and($body)->not->toContain('refused')
			->and($this->objects->fetchObject('auth', 'mallory')->toArray()['groups'])->toBe(['admin']);
	});

	it('refuses an admin account from a key limited to some endpoints', function (): void {
		[, $body] = ($this->send)(($this->key)(['GET', 'POST'], ['/import', '/collections']), ($this->account)('mallory', ['admin']));

		expect($body)->toContain('refused')
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse();
	});

	it('refuses an admin account from a key with every endpoint but not every method', function (): void {
		[, $body] = ($this->send)(($this->key)(['GET', 'POST'], ['*']), ($this->account)('mallory', ['admin']));

		expect($body)->toContain('refused')
			->and($this->objects->existsObject('auth', 'mallory'))->toBeFalse();
	});
});
