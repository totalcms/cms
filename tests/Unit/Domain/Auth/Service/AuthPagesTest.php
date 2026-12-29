<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Login\Service\AuthPages;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Support\Config;

// Which page of the site stands in for a built-in auth page, and never one
// that leaves the site or leads back to the built-in page itself.

function authPagesWith(string $loginPage, string $api = '', ?Throwable $failure = null): AuthPages
{
	$config       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->api  = $api;
	$config->auth = ['collection' => 'auth'];

	$collection                     = new CollectionData();
	$collection->id                 = 'clients';
	$collection->schema             = 'auth';
	$collection->loginPage          = $loginPage;
	$collection->forgotPasswordPage = '/portal/forgot';
	$collection->resetPasswordPage  = '/portal/reset';

	$fetcher = test()->createStub(CollectionFetcher::class);
	$failure instanceof Throwable
		? $fetcher->method('fetchCollection')->willThrowException($failure)
		: $fetcher->method('fetchCollection')->willReturnCallback(static fn (string $id): ?CollectionData => $id === 'gone' ? null : $collection);

	return new AuthPages($config, $fetcher);
}

it('gives the page, with the query it is sent', function (): void {
	expect(authPagesWith('/portal/login')->login('clients'))->toBe('/portal/login')
		->and(authPagesWith('/portal/login')->login('clients', ['redirect' => '/a b', 'email' => '']))->toBe('/portal/login?redirect=%2Fa+b')
		->and(authPagesWith('/login.php?lang=es')->login('clients', ['redirect' => '/x']))->toBe('/login.php?lang=es&redirect=%2Fx');
});

it('gives nothing once the login page has sent the visitor back to itself', function (): void {
	$pages = authPagesWith('/portal/login');
	$once  = '/portal/login?' . http_build_query(['redirect' => '/portal/login']);

	expect($pages->login('clients', ['redirect' => '/portal/login']))->toBe($once)
		->and($pages->login('clients', ['redirect' => $once]))->toBe('')
		->and($pages->login('clients', ['redirect' => 'https://example.test/portal/login/?redirect=' . rawurlencode('https://example.test/portal/login')]))->toBe('')
		->and($pages->login('clients', ['redirect' => '/other?redirect=%2Fportal%2Flogin']))->not->toBe('');
});

it('gives nothing for a page that is not usable', function (string $page, string $api): void {
	expect(authPagesWith($page, $api)->login('clients'))->toBe('');
})->with([
	'not set'                       => ['', ''],
	'another site'                  => ['//evil.example/login', ''],
	'a full address'                => ['https://evil.example/login', ''],
	'the built-in page'             => ['/admin/login/clients', ''],
	'the built-in page in a folder' => ['/tcms/admin/login/clients', '/tcms'],
]);

it('gives nothing for a collection it cannot read', function (): void {
	expect(authPagesWith('/portal/login')->login('gone'))->toBe('')
		->and(authPagesWith('/portal/login', '', new RuntimeException('unreadable'))->login('clients'))->toBe('');
});

// The default collection is where admins sign in. Its pages are the site's
// only for a visitor who brings a return address on the site; anyone else
// keeps the built-in pages, the way back in when a custom page is broken.
it('gives the default collection\'s pages only to a visitor who started on the site', function (string $redirect, bool $own): void {
	$pages = authPagesWith('/portal/login', '/tcms');
	$query = ['redirect' => $redirect];

	expect($pages->login('auth', $query) !== '')->toBe($own)
		->and($pages->login('', $query) !== '')->toBe($own)
		->and($pages->forgotPassword('auth', $query) !== '')->toBe($own)
		->and($pages->resetPassword('auth', $query) !== '')->toBe($own);
})->with([
	'no return address'                 => ['', false],
	'a page of the site'                => ['/members', true],
	'a full address of the site'        => ['https://example.test/members?a=1', true],
	'an admin page'                     => ['/tcms/admin/collections', false],
	'the admin itself'                  => ['https://example.test/tcms/admin', false],
	'a page that only starts like it'   => ['/tcms/administrators', true],
]);

it('carries the return address on to the default collection\'s page', function (): void {
	expect(authPagesWith('/portal/login')->login('auth', ['redirect' => '/members']))->toBe('/portal/login?redirect=%2Fmembers')
		->and(authPagesWith('/portal/login')->forgotPassword('auth', ['redirect' => '/members']))->toBe('/portal/forgot?redirect=%2Fmembers')
		->and(authPagesWith('/portal/login')->login('auth', ['redirect' => '/admin/collections']))->toBe('');
});

it('always gives another collection its pages', function (): void {
	expect(authPagesWith('/portal/login')->forgotPassword('clients'))->toBe('/portal/forgot')
		->and(authPagesWith('/portal/login')->resetPassword('clients', ['redirect' => '/admin/collections']))->toBe('/portal/reset?redirect=%2Fadmin%2Fcollections');
});

// A visitor who opens a site page directly brings no return address. The form
// on that page names the login page, so the next step stays on the site.
it('names the login page as the return address of a form on a site page', function (): void {
	$pages = authPagesWith('/portal/login', '/tcms');

	expect($pages->siteReturn('auth', '/portal/forgot'))->toBe('/portal/login')
		->and($pages->siteReturn('', '/portal/login?x=1'))->toBe('/portal/login')
		->and($pages->siteReturn('auth', '/tcms/admin/login'))->toBe('')
		->and($pages->siteReturn('auth', ''))->toBe('')
		->and($pages->siteReturn('clients', '/portal/forgot'))->toBe('')
		->and(authPagesWith('', '/tcms')->siteReturn('auth', '/portal/forgot'))->toBe('');
});

it('knows the default collection by its id or by no id', function (): void {
	expect(authPagesWith('')->isDefault(''))->toBeTrue()
		->and(authPagesWith('')->isDefault('auth'))->toBeTrue()
		->and(authPagesWith('')->isDefault('clients'))->toBeFalse();
});
