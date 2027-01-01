<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;

// An auth collection can name the site's own login, forgot password and reset
// password pages. The built-in pages send visitors there, so every link, email
// and redirect that leads to a built-in page ends on the branded one.

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());

	$container    = $this->app->getContainer();
	$this->saver  = $container->get(CollectionSaver::class);
	$this->resets = $container->get(PasswordResetService::class);
	$this->forms  = $container->get(TotalFormFactory::class);

	$container->get(ActorContext::class)->set(Actor::system());
	$container->get(ObjectSaver::class)->saveObject('auth', [
		'id' => 'boss', 'name' => 'Boss', 'email' => 'boss@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['admin'],
	]);

	$this->clients = function (array $settings = []): void {
		$this->saver->saveCollection(['id' => 'clients', 'schema' => 'auth', 'name' => 'Clients'] + $settings);
		$this->app->getContainer()->get(ObjectSaver::class)->saveObject('clients', [
			'id' => 'ann', 'name' => 'Ann', 'email' => 'ann@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => [],
		]);
	};
	$this->branded = fn (): mixed => ($this->clients)([
		'loginPage'          => '/portal/login',
		'forgotPasswordPage' => '/portal/forgot',
		'resetPasswordPage'  => '/portal/reset',
	]);
	$this->token = fn (string $email = 'ann@example.test', string $collection = 'clients'): string => (string)$this->resets->createResetToken($email, $collection)->data['token'];
});

describe('login page', function (): void {
	it('sends visitors to the collection\'s own login page', function (): void {
		($this->branded)();

		$response = get('/admin/login/clients');

		expect($response->getStatusCode())->toBe(302)
			->and($response->getHeaderLine('Location'))->toBe('/portal/login');
	});

	it('brings the return address along, same site only', function (): void {
		($this->branded)();

		expect(get('/admin/login/clients?redirect=%2Fportal%2Ffiles%3Fa%3D1')->getHeaderLine('Location'))
			->toBe('/portal/login?redirect=%2Fportal%2Ffiles%3Fa%3D1')
			->and(get('/admin/login/clients?redirect=https%3A%2F%2Fevil.example%2F')->getHeaderLine('Location'))
			->toBe('/portal/login');
	});

	it('keeps the built-in page for a collection without one', function (): void {
		($this->clients)();

		expect(get('/admin/login/clients')->getStatusCode())->toBe(200);
	});

	it('keeps the built-in page of the default collection for anyone not sent from the site, the way back in', function (): void {
		$this->saver->patchCollection('auth', ['loginPage' => '/portal/login']);

		expect(get('/admin/login')->getStatusCode())->toBe(200)
			->and(get('/admin/login/auth')->getStatusCode())->toBe(200)
			->and(get('/admin/login?redirect=%2Fadmin%2Fcollections')->getStatusCode())->toBe(200);
	});

	it('sends a visitor of the default collection who came from a site page to its login page', function (): void {
		$this->saver->patchCollection('auth', ['loginPage' => '/portal/login']);

		expect(get('/admin/login?redirect=%2Fmembers')->getHeaderLine('Location'))->toBe('/portal/login?redirect=%2Fmembers')
			->and(get('/admin/login/auth?redirect=%2Fmembers')->getHeaderLine('Location'))->toBe('/portal/login?redirect=%2Fmembers');
	});

	// The session can still hold a site page from an earlier visit. Only the
	// address counts, or an admin could not get past a broken custom page.
	it('does not take a page remembered in the session as a sign of the site', function (): void {
		$this->saver->patchCollection('auth', ['loginPage' => '/portal/login']);
		$session = $this->app->getContainer()->get(PhpSession::class);
		if (!$session->isStarted()) {
			$session->start();
		}
		$session->set(SessionKeys::REQUEST_ORIGIN_URL, '/members');

		expect(get('/admin/login')->getStatusCode())->toBe(200);
	});

	// A login form's forgot password link carries the login page itself, so
	// "Back to login" asks for it with itself as the place to return to.
	it('stays on the branded page for a visitor coming back from the forgot password form', function (): void {
		($this->branded)();

		expect(get('/admin/login/clients?redirect=%2Fportal%2Flogin')->getHeaderLine('Location'))->toBe('/portal/login?redirect=%2Fportal%2Flogin');
	});

	it('shows the built-in page when the login page itself needs a login', function (): void {
		($this->branded)();

		// What a protected login page does: it sends the visitor straight
		// back here, with its whole address as the place to return to.
		$location = '/portal/login?redirect=%2Fportal%2Ffiles';
		$hops     = 0;
		do {
			$response = get('/admin/login/clients?' . http_build_query(['redirect' => $location]));
			$location = $response->getHeaderLine('Location');
		} while ($response->getStatusCode() === 302 && ++$hops < 5);

		expect($response->getStatusCode())->toBe(200);
	});

	it('brings a visitor connecting an AI client back to the approval screen', function (): void {
		($this->branded)();
		$session = $this->app->getContainer()->get(PhpSession::class);
		if (!$session->isStarted()) {
			$session->start();
		}
		$session->set(SessionKeys::REQUEST_ORIGIN_URL, '/oauth/authorize?client_id=abc');

		expect(get('/admin/login/clients')->getHeaderLine('Location'))
			->toBe('/portal/login?redirect=' . urlencode('/oauth/authorize?client_id=abc'));
	});
});

describe('forgot password page', function (): void {
	it('sends visitors to the collection\'s own page with what they brought', function (): void {
		($this->branded)();

		expect(get('/admin/forgot-password/clients')->getHeaderLine('Location'))->toBe('/portal/forgot')
			->and(get('/admin/forgot-password/clients?redirect=%2Fes&email=ann%40example.test')->getHeaderLine('Location'))
			->toBe('/portal/forgot?redirect=%2Fes&email=ann%40example.test');
	});

	it('works for the default collection too, for a visitor who started on the site', function (): void {
		$this->saver->patchCollection('auth', ['forgotPasswordPage' => '/staff/forgot']);

		expect(get('/admin/forgot-password?redirect=%2Fmembers')->getHeaderLine('Location'))->toBe('/staff/forgot?redirect=%2Fmembers')
			->and(get('/admin/forgot-password')->getStatusCode())->toBe(200)
			->and(get('/admin/forgot-password?redirect=%2Fadmin')->getStatusCode())->toBe(200);
	});
});

describe('reset password page', function (): void {
	it('checks the link, then opens the custom page without the token in the address', function (): void {
		($this->branded)();
		$token = ($this->token)();

		$location = get("/admin/reset-password/{$token}?collection=clients&redirect=%2Fes%2Fprivate")->getHeaderLine('Location');

		expect($location)->toBe('/portal/reset?redirect=%2Fes%2Fprivate')
			->and($location)->not->toContain($token);

		$form = $this->forms->resetPasswordForm();
		expect($form)->toContain("/admin/reset-password/{$token}\"")
			->and($form)->toContain('name="password"')
			->and($form)->toContain('name="password_confirm"')
			->and($form)->toContain('<input type="hidden" name="collection" value="clients"/>')
			->and($form)->toContain('<input type="hidden" name="redirect" value="/es/private"/>');
	});

	it('shows the built-in page when none is set', function (): void {
		($this->clients)();
		$token    = ($this->token)();
		$response = get("/admin/reset-password/{$token}");

		expect($response->getStatusCode())->toBe(200)
			->and((string)$response->getBody())->toContain("/admin/reset-password/{$token}\"")
			->and((string)$response->getBody())->toContain('name="password_confirm"');
	});

	it('opens the default collection\'s page only for a visitor who started on the site', function (): void {
		$this->saver->patchCollection('auth', ['resetPasswordPage' => '/staff/reset']);
		$token = ($this->token)('boss@example.test', 'auth');

		expect(get("/admin/reset-password/{$token}")->getStatusCode())->toBe(200)
			->and(get("/admin/reset-password/{$token}?redirect=%2Fmembers")->getHeaderLine('Location'))->toBe('/staff/reset?redirect=%2Fmembers');
	});

	it('changes the password and ends at the login page', function (): void {
		($this->branded)();
		$token = ($this->token)();
		get("/admin/reset-password/{$token}");

		$response = post("/admin/reset-password/{$token}", ['password' => 'brand-new-1', 'password_confirm' => 'brand-new-1', 'collection' => 'clients']);

		expect($response->getHeaderLine('Location'))->toEndWith('/admin/login/clients')
			// The link is spent: the form has nothing left to offer.
			->and($this->forms->resetPasswordForm())->not->toContain('name="password"');
	});

	it('returns a mistake to the form, with where the visitor started', function (): void {
		($this->branded)();
		$token = ($this->token)();

		$response = post("/admin/reset-password/{$token}", ['password' => 'one-1234', 'password_confirm' => 'two-1234', 'collection' => 'clients', 'redirect' => '/es/private']);

		expect($response->getHeaderLine('Location'))->toEndWith("/admin/reset-password/{$token}?collection=clients&redirect=%2Fes%2Fprivate");
	});

	it('stores the password that was typed', function (): void {
		($this->clients)();
		$token = ($this->token)();

		post("/admin/reset-password/{$token}", ['password' => 'brand-new-1', 'password_confirm' => 'brand-new-1', 'collection' => 'clients']);

		$stored = $this->app->getContainer()->get(ObjectFetcher::class)->fetchObjectFresh('clients', 'ann')->toArray()['password'];
		expect(password_verify('brand-new-1', $stored))->toBeTrue();
	});

	it('holds the new password to the length the collection\'s schema asks for', function (): void {
		($this->clients)();
		$token  = ($this->token)();
		$before = $this->app->getContainer()->get(ObjectFetcher::class)->fetchObjectFresh('clients', 'ann')->toArray()['password'];

		$response = post("/admin/reset-password/{$token}", ['password' => 'abc', 'password_confirm' => 'abc', 'collection' => 'clients']);

		$flash = $this->app->getContainer()->get(PhpSession::class)->getFlash()->get('error');
		expect($response->getHeaderLine('Location'))->toContain("/admin/reset-password/{$token}")
			->and(implode(' ', $flash))->toContain('at least 4 characters')
			->and($this->app->getContainer()->get(ObjectFetcher::class)->fetchObjectFresh('clients', 'ann')->toArray()['password'])->toBe($before)
			// The link is not spent: the visitor types a longer one.
			->and($this->resets->validateToken($token)->success)->toBeTrue();
	});
});

describe('an expired reset link', function (): void {
	it('asks again for the collection it was made for', function (): void {
		($this->clients)();

		expect(get('/admin/reset-password/gone?collection=clients&redirect=%2Fes')->getHeaderLine('Location'))
			->toEndWith('/admin/forgot-password/clients?redirect=%2Fes');
	});

	it('ignores a collection that is not a plain id', function (): void {
		expect(get('/admin/reset-password/gone?collection=' . rawurlencode('../../evil'))->getHeaderLine('Location'))
			->toEndWith('/admin/forgot-password')
			->and(get('/admin/reset-password/gone?collection[]=clients')->getHeaderLine('Location'))
			->toEndWith('/admin/forgot-password');
	});

	it('says so once', function (): void {
		post('/admin/reset-password/gone', ['password' => 'brand-new-1', 'password_confirm' => 'brand-new-1', 'collection' => 'clients']);
		get('/admin/reset-password/gone?collection=clients');

		expect($this->app->getContainer()->get(PhpSession::class)->getFlash()->get('error'))
			->toBe(['This link has expired or was already used. Enter your email address and we will send you a new one.']);
	});
});

describe('the form tags', function (): void {
	afterEach(function (): void {
		unset($_SERVER['REQUEST_URI']);
	});

	// A member who opens the login page directly brings no return address,
	// and without one the default collection keeps its built-in pages.
	it('names the default collection\'s login page on a site page that was given no return address', function (): void {
		$this->saver->patchCollection('auth', ['loginPage' => '/portal/login', 'forgotPasswordPage' => '/portal/forgot']);
		$_SERVER['REQUEST_URI'] = '/portal/login';

		expect($this->forms->loginForm())->toContain('/admin/forgot-password?redirect=%2Fportal%2Flogin"')
			// Only the link: where a sign-in ends is still the template's to say.
			->and($this->forms->loginForm())->not->toContain('name="redirect"')
			->and($this->forms->forgotPasswordForm())->toContain('<input type="hidden" name="redirect" value="/portal/login"/>')
			->and($this->forms->resetPasswordForm())->toContain('/admin/forgot-password?redirect=%2Fportal%2Flogin"');
	});

	it('leaves a return address the template gave, another collection and the built-in pages alone', function (): void {
		($this->branded)();
		$this->saver->patchCollection('auth', ['loginPage' => '/portal/login']);
		$_SERVER['REQUEST_URI'] = '/portal/login';

		expect($this->forms->loginForm(['redirect' => '/members']))->toContain('/admin/forgot-password?redirect=%2Fmembers"')
			->and($this->forms->forgotPasswordForm(['redirect' => '/members']))->toContain('<input type="hidden" name="redirect" value="/members"/>')
			->and($this->forms->loginForm(['collection' => 'clients']))->toContain('/admin/forgot-password/clients"')
			->and($this->forms->forgotPasswordForm(['collection' => 'clients']))->not->toContain('name="redirect"');

		$_SERVER['REQUEST_URI'] = '/admin/login';

		expect($this->forms->loginForm())->toContain('/admin/forgot-password"')
			->and($this->forms->forgotPasswordForm())->not->toContain('name="redirect"');
	});

	it('renders a forgot password form for a collection', function (): void {
		$form = $this->forms->forgotPasswordForm(['collection' => 'clients', 'redirect' => '/es', 'submitLabel' => 'Send it', 'class' => 'mine', 'fieldIcons' => false]);

		expect($form)->toContain('/admin/forgot-password/clients"')
			->and($form)->toContain('/admin/login/clients?redirect=%2Fes"')
			->and($form)->toContain('<input type="hidden" name="redirect" value="/es"/>')
			->and($form)->toContain('name="email"')
			->and($form)->toContain('>Send it</button>')
			->and($form)->toContain('class="totalform mine"')
			->and($form)->not->toContain('form-group-icon');
	});

	it('drops a redirect that is a list and ignores options it does not know', function (): void {
		expect($this->forms->forgotPasswordForm(['redirect' => ['x'], 'nonsense' => true]))->not->toContain('name="redirect"');
	});

	it('shows the answer to the last submission', function (): void {
		post('/admin/forgot-password/clients', ['email' => 'nobody@example.test']);

		expect($this->forms->forgotPasswordForm(['collection' => 'clients']))->toContain('cms-twig-info');
	});

	it('points to the forgot password form when no reset link was followed', function (): void {
		$form = $this->forms->resetPasswordForm(['collection' => 'clients']);

		expect($form)->toContain('/admin/forgot-password/clients"')
			->and($form)->not->toContain('<form');
	});
});
