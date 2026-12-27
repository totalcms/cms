<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Support\Config;
use TotalCMS\Support\OperationResult;

use function TotalCMS\Slim\Pest\get;

/*
 * The mailer's Inky step as the app wires it: the setting, the engine a real
 * send goes through, and what the Server Check page says about it. The
 * engine choice itself is in tests/Unit/Domain/Mailer/Service/InkyRendererTest.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	// A stand-in for foundation/inky: core does not require the package.
	$this->inky2 = fn (?\Throwable $fails = null): Inky2 => new class($fails) extends Inky2 {
		public function __construct(private ?\Throwable $fails)
		{
		}

		public function installed(): bool
		{
			return true;
		}

		public function whyUnavailable(): ?string
		{
			return null;
		}

		public function version(): string
		{
			return '2.0.0-test';
		}

		public function transform(string $html): string
		{
			return $this->fails === null ? "<!-- inky2 -->{$html}" : throw $this->fails;
		}
	};
	$this->send = function (): array {
		$sent   = [];
		$sender = $this->createStub(EmailSender::class);
		$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
			$sent[] = $email;

			return OperationResult::success('sent');
		});
		$this->c->set(EmailSender::class, $sender);
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', [
			'id'       => 'inky-engine-notice', 'name' => 'Notice', 'active' => true,
			'to'       => 'owner@site.test', 'subject' => 'Hello',
			'bodyHtml' => '<container><row><columns><p>Hi {{ data.name }}</p></columns></row></container>',
			// The engine's own output: the email layout around it is in EmailLayoutTest.
			'layout'   => 'none',
		]);
		$result = $this->c->get(EmailService::class)->sendEmail('inky-engine-notice', ['name' => 'Jane']);
		expect($result->success)->toBeTrue($result->message);

		return $sent[0];
	};
});

test('the engine is chosen automatically unless a site says otherwise', function (): void {
	expect($this->c->get(Config::class)->mailer['inkyEngine'])->toBe('auto')
		->and($this->c->get(InkyRenderer::class)->setting())->toBe('auto');
});

test('a site without Inky 2 sends its mail through Pinky, as before', function (): void {
	if (class_exists('Inky\\Inky')) {
		$this->markTestSkipped('foundation/inky is installed here.');
	}
	$email = ($this->send)();

	expect($email['bodyHtml'])->toContain('class="container"')->toContain('<p>Hi Jane</p>')->not->toContain('<container>')
		->and($this->c->get(InkyRenderer::class)->engine())->toBe('pinky');
});

test('a site with Inky 2 sends its mail through it', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)());
	$email = ($this->send)();

	expect($email['bodyHtml'])->toStartWith('<!-- inky2 -->')->toContain('<p>Hi Jane</p>');
});

test('a mail Inky 2 fails on is sent all the same', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)(new \RuntimeException('inky native call failed (null result)')));
	$email = ($this->send)();

	expect($email['bodyHtml'])->toContain('class="container"')->toContain('<p>Hi Jane</p>')->not->toContain('inky2');
});

test('a site pinned to Pinky keeps the old output with Inky 2 installed', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)());
	$config         = $this->c->get(Config::class);
	$config->mailer = ['inkyEngine' => 'pinky'] + $config->mailer;
	$email          = ($this->send)();

	expect($email['bodyHtml'])->toContain('class="container"')->not->toContain('inky2');
});

test('Server Check says which engine lays out email', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)());

	expect($this->c->get(ServerChecker::class)->serverInfo()['Email Layout Engine'])->toBe('Inky 2 (2.0.0-test)');
});

test('Server Check says why Inky 2 is not used when it is installed and cannot run', function (): void {
	$this->c->set(Inky2::class, new class extends Inky2 {
		public function installed(): bool
		{
			return true;
		}

		public function version(): string
		{
			throw new \RuntimeException('Could not find libinky shared library');
		}
	});

	expect($this->c->get(ServerChecker::class)->serverInfo()['Email Layout Engine'])
		->toBe('Pinky (Inky 1). Inky 2 is installed but cannot run here: Could not find libinky shared library');
});

describe('the Server Check page', function (): void {
	beforeEach(function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');
		$this->row = function (): string {
			$html = (string)get('/admin/utils/server-checker')->assertOk()->getBody();
			preg_match('/<td>Email Layout Engine<\/td>\s*<td>(.*?)<\/td>/s', $html, $found);

			return trim((string)preg_replace('/\s+/', ' ', $found[1] ?? ''));
		};
	});

	test('badges Inky 2 green when it lays out email', function (): void {
		$this->c->set(Inky2::class, ($this->inky2)());

		expect(($this->row)())->toBe('<span class="dash-badge sm success">Inky 2</span> 2.0.0-test');
	});

	test('badges the fallback amber, with the reason, when Inky 2 is installed and cannot run', function (): void {
		$this->c->set(Inky2::class, new class extends Inky2 {
			public function installed(): bool
			{
				return true;
			}

			public function version(): string
			{
				throw new \RuntimeException('Could not find <libinky>');
			}
		});

		expect(($this->row)())->toBe('<span class="dash-badge sm warning">Pinky</span> Inky 2 is installed but cannot run here: Could not find &lt;libinky&gt;');
	});

	test('badges Pinky gray on a site that has not installed Inky 2', function (): void {
		if (class_exists('Inky\\Inky')) {
			$this->markTestSkipped('foundation/inky is installed here.');
		}

		expect(($this->row)())->toBe('<span class="dash-badge sm muted">Pinky</span> Inky 2 is not installed.');
	});
});

test('Settings → Mailer offers the three choices', function (): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$html = (string)get('/admin/settings/mailer')->getBody();

	expect($html)->toContain('name="inkyEngine"')
		->toContain('value="auto"')->toContain('value="pinky"')->toContain('value="inky2"');
});
