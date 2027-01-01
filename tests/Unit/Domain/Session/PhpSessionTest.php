<?php

declare(strict_types=1);

use TotalCMS\Domain\Session\Exception\SessionException;
use TotalCMS\Domain\Session\Service\PhpSession;

// Core's own session class (3.7), in place of the odan/session package. These
// pin the behavior the rest of core was written against.

// Every PHP session setting a test touches is process-wide, and the folder
// is deleted on the way out: put each one back or a later test in this worker
// starts its session somewhere that no longer exists.
beforeEach(function (): void {
	// A test earlier in this worker may have left its session open. Which files
	// share a worker changes from run to run.
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_write_close();
	}
	$this->before = [
		'save_path'  => session_save_path(),
		'name'       => session_name(),
		'strict'     => (string)ini_get('session.use_strict_mode'),
		'samesite'   => (string)ini_get('session.cookie_samesite'),
		'limiter'    => session_cache_limiter(),
		'cookie'     => session_get_cookie_params(),
	];
	$this->folder = sys_get_temp_dir() . '/tcms-phpsession-' . uniqid();
	mkdir($this->folder, 0700);
	session_save_path($this->folder);
	ini_set('session.use_strict_mode', '0');
});

afterEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	session_id('');
	session_save_path((string)$this->before['save_path']);
	session_name((string)$this->before['name']);
	ini_set('session.use_strict_mode', $this->before['strict']);
	ini_set('session.cookie_samesite', $this->before['samesite']);
	session_cache_limiter($this->before['limiter']);
	$cookie = $this->before['cookie'];
	session_set_cookie_params($cookie['lifetime'], $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
	exec('rm -rf ' . escapeshellarg($this->folder));
});

test('before it starts it reads nothing and keeps what is written for the request', function (): void {
	$session = new PhpSession();

	expect($session->isStarted())->toBeFalse()
		->and($session->all())->toBe([])
		->and($session->get('user', 'nobody'))->toBe('nobody');

	$session->set('user', 'joe');

	expect($session->get('user'))->toBe('joe')
		->and($session->has('user'))->toBeTrue();
});

test('once started its values are PHP\'s session values', function (): void {
	$session = new PhpSession();
	$session->start();
	$session->set('user', 'joe');
	$session->setValues(['cart' => [1, 2], 'note' => null]);

	expect($session->isStarted())->toBeTrue()
		->and($_SESSION)->toBe(['user' => 'joe', 'cart' => [1, 2], 'note' => null])
		->and($session->all())->toBe($_SESSION)
		->and($session->has('note'))->toBeTrue()
		->and($session->get('note', 'default'))->toBe('default')
		->and($session->getId())->toBe(session_id())
		->and($session->getId())->not->toBe('');

	$session->delete('cart');
	expect($_SESSION)->toBe(['user' => 'joe', 'note' => null]);

	$session->clear();
	expect($_SESSION)->toBe([])
		->and($session->isStarted())->toBeTrue();
});

test('save writes the values to the session file and closes the session', function (): void {
	$session = new PhpSession();
	$session->start();
	$session->set('user', 'joe');
	$id = $session->getId();

	$session->save();

	expect($session->isStarted())->toBeFalse()
		->and((string)file_get_contents("{$this->folder}/sess_{$id}"))->toContain('joe');
});

test('a session saved earlier comes back under its id', function (): void {
	$first = new PhpSession();
	$first->start();
	$first->set('user', 'joe');
	$id = $first->getId();
	$first->save();

	$second = new PhpSession(['id' => $id]);
	$second->start();

	expect($second->getId())->toBe($id)
		->and($second->get('user'))->toBe('joe');
});

test('no name leaves PHP\'s own, and a name given is used', function (): void {
	$own = session_name();

	$session = new PhpSession(['name' => null]);
	$session->start();
	expect($session->getName())->toBe($own);
	$session->save();

	$named = new PhpSession(['name' => 'members']);
	$named->start();
	expect($named->getName())->toBe('members');
});

test('the cookie options are applied in full at start, and any other option is a session ini setting', function (): void {
	$session = new PhpSession([
		'lifetime'        => 600,
		'path'            => '/shop',
		'domain'          => '.example.com',
		'secure'          => true,
		'httponly'        => true,
		'cache_limiter'   => '',
		'cookie_samesite' => 'Strict',
	]);
	$session->start();

	$cookie = session_get_cookie_params();

	expect($cookie['lifetime'])->toBe(600)
		->and($cookie['path'])->toBe('/shop')
		->and($cookie['domain'])->toBe('.example.com')
		->and($cookie['secure'])->toBeTrue()
		->and($cookie['httponly'])->toBeTrue()
		->and($cookie['samesite'])->toBe('Strict')
		->and(session_cache_limiter())->toBe('');
});

test('a new id keeps the values and removes the old session file', function (): void {
	$session = new PhpSession();
	$session->start();
	$session->set('user', 'joe');
	$old = $session->getId();

	$session->regenerateId();

	expect($session->getId())->not->toBe($old)
		->and($session->get('user'))->toBe('joe')
		->and(file_exists("{$this->folder}/sess_{$old}"))->toBeFalse();
});

test('destroy ends the session and removes its file', function (): void {
	$session = new PhpSession();
	$session->start();
	$session->set('user', 'joe');
	$id = $session->getId();
	$session->save();
	$session = new PhpSession(['id' => $id]);
	$session->start();

	$session->destroy();

	expect($session->isStarted())->toBeFalse()
		->and(file_exists("{$this->folder}/sess_{$id}"))->toBeFalse();
});

test('destroy on a session that never started does nothing', function (): void {
	(new PhpSession())->destroy();

	expect(session_status())->toBe(PHP_SESSION_NONE);
});

test('starting twice, or a new id with no session, is refused', function (): void {
	$session = new PhpSession();

	expect(fn () => $session->regenerateId())->toThrow(SessionException::class, 'non-active');

	$session->start();

	expect(fn () => $session->start())->toThrow(SessionException::class, 'Already started');
});

test('flash messages are kept in the started session', function (): void {
	$session = new PhpSession();
	$session->start();

	$session->getFlash()->add('notice', 'Saved');

	expect($_SESSION['_flash'])->toBe(['notice' => ['Saved']])
		->and($session->getFlash()->get('notice'))->toBe(['Saved']);
});
