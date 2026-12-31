<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Mailer\Data\InkyBuild;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Mailer\Service\InkyStatus;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Support\OperationResult;

use function TotalCMS\Slim\Pest\get;

/*
 * The mailer's Inky step as the app wires it: what a real send goes
 * through with and without Inky 2, and what the Server Check page says
 * about it. The step itself is in tests/Unit/Domain/Mailer/Service/InkyRendererTest.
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

		public function build(string $html, array $variables = [], bool $fragment = false): InkyBuild
		{
			return $this->fails === null ? new InkyBuild("<!-- inky2 -->{$html}") : throw $this->fails;
		}
	};
	// A site that has not installed the package, whatever this machine has.
	$this->noInky2 = fn (): Inky2 => new class extends Inky2 {
		public function installed(): bool
		{
			return false;
		}
	};
	/** A mailer template whose body is laid out with Inky tags. */
	$this->template = function (string $id = 'inky-engine-notice'): void {
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', [
			'id'       => $id, 'name' => 'Notice', 'active' => true,
			'to'       => 'owner@site.test', 'subject' => 'Hello',
			'bodyHtml' => '<container><row><columns><p>Hi {{ data.name }}</p></columns></row></container>',
			// The Inky step's own output: the email layout around it is in EmailLayoutTest.
			'layout'   => 'none',
		]);
	};
	$this->send = function (): array {
		$sent   = [];
		$sender = $this->createStub(EmailSender::class);
		$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
			$sent[] = $email;

			return OperationResult::success('sent');
		});
		$this->c->set(EmailSender::class, $sender);
		($this->template)();
		$result = $this->c->get(EmailService::class)->sendEmail('inky-engine-notice', ['name' => 'Jane']);
		expect($result->success)->toBeTrue($result->message);

		return $sent[0];
	};
});

test('a site without Inky 2 sends its mail as it is written', function (): void {
	$this->c->set(Inky2::class, ($this->noInky2)());
	$email = ($this->send)();

	expect($email['bodyHtml'])->toBe('<container><row><columns><p>Hi Jane</p></columns></row></container>')
		->and($this->c->get(InkyRenderer::class)->runs())->toBeFalse();
});

test('a site with Inky 2 sends its mail through it', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)());
	$email = ($this->send)();

	expect($email['bodyHtml'])->toStartWith('<!-- inky2 -->')->toContain('<p>Hi Jane</p>');
});

test('a mail Inky 2 fails on is sent all the same', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)(new \RuntimeException('inky native call failed (null result)')));
	$email = ($this->send)();

	expect($email['bodyHtml'])->toContain('<p>Hi Jane</p>')->not->toContain('inky2');
});

test('Server Check says that Inky 2 lays out email', function (): void {
	$this->c->set(Inky2::class, ($this->inky2)());
	($this->template)();

	expect($this->c->get(ServerChecker::class)->serverInfo()['Email Layout Engine'])->toBe('Inky 2 (2.0.0-test)')
		->and($this->c->get(InkyStatus::class)->status()['templates'])->toBe([]);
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
		->toBe('HTML only. Inky 2 is installed but cannot run here: Could not find libinky shared library');
});

/*
 * Core laid out Inky tags itself from 3.2 to 3.6. A template from then,
 * on a site without Inky 2, now goes out with its tags as written: the
 * Server Check names it, so nobody learns it from a customer.
 */
describe('mailer templates with Inky tags, where Inky 2 does not run', function (): void {
	beforeEach(function (): void {
		$this->c->set(Inky2::class, ($this->noInky2)());
	});

	test('are none on a site whose templates are HTML', function (): void {
		$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('mailer');
		$this->c->get(ObjectSaver::class)->saveObject('mailer', ['id' => 'plain', 'name' => 'Plain', 'to' => 'owner@site.test', 'subject' => 'Hi', 'bodyHtml' => '<h1>Hi</h1><p><a class="button" href="#">Go</a></p>']);

		expect($this->c->get(InkyStatus::class)->status())->toMatchArray(['runs' => false, 'templates' => [], 'badge' => 'HTML only', 'level' => 'muted', 'note' => 'Inky 2 is not installed.']);
	});

	test('are none on a site with no mailer collection, which is not made for the question', function (): void {
		expect($this->c->get(InkyStatus::class)->status()['templates'])->toBe([])
			->and($this->c->get(CollectionFetcher::class)->collectionExists('mailer'))->toBeFalse();
	});

	test('are named, as a warning', function (): void {
		($this->template)('order-notice');

		expect($this->c->get(InkyStatus::class)->status())->toMatchArray(['templates' => ['order-notice'], 'level' => 'warning', 'note' => 'Inky 2 is not installed. 1 mailer template uses Inky tags, which are sent as written: order-notice.'])
			->and($this->c->get(ServerChecker::class)->serverInfo()['Email Layout Engine'])
			->toBe('HTML only. Inky 2 is not installed. 1 mailer template uses Inky tags, which are sent as written: order-notice.');
	});

	test('are counted past the first five', function (): void {
		foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $id) {
			($this->template)("notice-{$id}");
		}
		$status = $this->c->get(InkyStatus::class)->status();

		expect($status['templates'])->toHaveCount(7)
			->and($status['note'])->toStartWith('Inky 2 is not installed. 7 mailer templates use Inky tags, which are sent as written: ')->toEndWith(' and 2 more.');
	});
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

	test('badges HTML amber, with the reason, when Inky 2 is installed and cannot run', function (): void {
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

		expect(($this->row)())->toBe('<span class="dash-badge sm warning">HTML only</span> Inky 2 is installed but cannot run here: Could not find &lt;libinky&gt;');
	});

	test('badges HTML gray on a site that has not installed Inky 2', function (): void {
		$this->c->set(Inky2::class, ($this->noInky2)());

		expect(($this->row)())->toBe('<span class="dash-badge sm muted">HTML only</span> Inky 2 is not installed.');
	});

	test('badges HTML amber and names the templates that use Inky tags', function (): void {
		$this->c->set(Inky2::class, ($this->noInky2)());
		($this->template)('order-notice');

		expect(($this->row)())->toBe('<span class="dash-badge sm warning">HTML only</span> Inky 2 is not installed. 1 mailer template uses Inky tags, which are sent as written: order-notice.');
	});
});
