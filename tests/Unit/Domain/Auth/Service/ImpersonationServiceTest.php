<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use Tests\Unit\Domain\Auth\Service\InMemorySession;
use TotalCMS\Domain\Auth\Account\Service\RegistrationCollections;
use TotalCMS\Domain\Auth\Login\Exception\ImpersonationException;
use TotalCMS\Domain\Auth\Login\Service\ImpersonationService;
use TotalCMS\Domain\Auth\Login\Service\SessionLogin;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

/**
 * @param array<string, mixed> $session
 * @param list<CollectionData> $collections every collection record; those with the toggle on may register
 * @param array<string, mixed> $settings    `authEnable` false switches sign-in off, `demo` true makes the site a demo
 *
 * @return array{0: ImpersonationService, 1: InMemorySession, 2: SessionLogin}
 */
function makeImpersonationService(array $session, callable $configure, array $collections = [], array $settings = []): array
{
	$sess      = new InMemorySession($session);
	$login     = test()->createMock(SessionLogin::class);
	$users     = test()->createStub(UserValidationService::class);
	$fetch     = test()->createStub(ObjectFetcher::class);
	$cfg       = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$cfg->auth = ['collection' => 'auth', 'publicRegistration' => ['members'], 'enable' => $settings['authEnable'] ?? true];
	$cfg->demo = ['enable' => $settings['demo'] ?? false];
	$lf        = test()->createStub(LoggerFactory::class);
	$lf->method('channelLogger')->willReturn(new NullLogger());

	$fetcher = test()->createStub(CollectionFetcher::class);
	$fetcher->method('fetchCollection')->willReturnCallback(static function (string $id) use ($collections): CollectionData {
		foreach ($collections as $collection) {
			if ($collection->id === $id) {
				return $collection;
			}
		}

		throw new RuntimeException('missing');
	});
	// The real isOrInherits(): an `auth`-schema collection resolves without a read.
	$schemas = test()->createPartialMock(SchemaFetcher::class, ['fetchRawSchema']);
	$schemas->method('fetchRawSchema')->willThrowException(new RuntimeException('no schema'));
	$registration = new RegistrationCollections($cfg, $fetcher, $schemas);

	$configure($users, $fetch, $login);
	$svc = new ImpersonationService($sess, $login, $users, $fetch, $cfg, $registration, $lf);

	return [$svc, $sess, $login];
}

test('start stashes the real identity and swaps to the target', function (): void {
	[$svc, $sess, $login] = makeImpersonationService(
		['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'],
		function ($users, $fetch, $login): void {
			$users->method('isSuperAdmin')->willReturnMap([['joe', 'auth', true], ['jane', 'members', false]]);
			$fetch->method('existsObject')->willReturn(true);
			$login->expects(test()->once())->method('establish')->with('jane', 'members', false);
		},
	);
	$svc->start('members', 'jane');
	expect($sess->get('totalcms.auth.impersonator'))->toBe(['userId' => 'joe', 'collection' => 'auth']);
});

test('start rejects a non-super-admin caller', function (): void {
	[$svc] = makeImpersonationService(
		['totalcms.auth.user' => 'jane', 'totalcms.auth.collection' => 'auth'],
		fn ($users) => $users->method('isSuperAdmin')->willReturn(false),
	);
	expect(fn () => $svc->start('members', 'bob'))->toThrow(ImpersonationException::class);
});

test('start rejects a super-admin target', function (): void {
	[$svc] = makeImpersonationService(
		['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'],
		function ($users, $fetch): void {
			$users->method('isSuperAdmin')->willReturnMap([['joe', 'auth', true], ['admin2', 'auth', true]]);
			$fetch->method('existsObject')->willReturn(true);
		},
	);
	expect(fn () => $svc->start('auth', 'admin2'))->toThrow(ImpersonationException::class);
});

test('start rejects nesting', function (): void {
	[$svc] = makeImpersonationService(
		['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth', 'totalcms.auth.impersonator' => ['userId' => 'joe', 'collection' => 'auth']],
		function ($users, $fetch): void {
			$users->method('isSuperAdmin')->willReturn(true);
			$fetch->method('existsObject')->willReturn(true);
		},
	);
	expect(fn () => $svc->start('members', 'jane'))->toThrow(ImpersonationException::class);
});

test('start rejects a target in a collection that is not auth-enabled', function (): void {
	// 'blog' is neither the operator collection nor a public-registration collection,
	// so the server must refuse it even though the object exists.
	[$svc] = makeImpersonationService(
		['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'],
		function ($users, $fetch): void {
			$users->method('isSuperAdmin')->willReturnMap([['joe', 'auth', true]]);
			$fetch->method('existsObject')->willReturn(true);
		},
	);
	expect(fn () => $svc->start('blog', 'some-post'))->toThrow(ImpersonationException::class);
});

test('start accepts a collection opened to registration only by its toggle', function (): void {
	// 'partners' is not in the config list; its own publicRegistration toggle
	// makes it a member collection that may be impersonated.
	$partners                     = new CollectionData();
	$partners->id                 = 'partners';
	$partners->schema             = 'auth';
	$partners->publicRegistration = true;

	[$svc, $sess] = makeImpersonationService(
		['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'],
		function ($users, $fetch, $login): void {
			$users->method('isSuperAdmin')->willReturnMap([['joe', 'auth', true], ['pat', 'partners', false]]);
			$fetch->method('existsObject')->willReturn(true);
			$login->expects(test()->once())->method('establish')->with('pat', 'partners', false);
		},
		[$partners],
	);
	$svc->start('partners', 'pat');
	expect($sess->get('totalcms.auth.impersonator'))->toBe(['userId' => 'joe', 'collection' => 'auth']);
});

test('stop restores the real identity and clears the key regardless of target permissions', function (): void {
	[$svc, $sess, $login] = makeImpersonationService(
		['totalcms.auth.user'       => 'jane', 'totalcms.auth.collection' => 'members', 'totalcms.auth.impersonator' => ['userId' => 'joe', 'collection' => 'auth']],
		fn ($users, $fetch, $login) => $login->expects(test()->once())->method('establish')->with('joe', 'auth', false),
	);
	$svc->stop();
	expect($sess->has('totalcms.auth.impersonator'))->toBeFalse();
});

test('stop is a no-op when not impersonating', function (): void {
	[$svc, $sess, $login] = makeImpersonationService([], function ($u, $f, $login): void {
		$login->expects(test()->never())->method('establish');
	});
	$svc->stop();
	expect($sess->all())->toBe([]);
});

function impersonationCollection(string $id, string $schema = 'auth', bool $registers = false): CollectionData
{
	$record                     = new CollectionData();
	$record->id                 = $id;
	$record->schema             = $schema;
	$record->publicRegistration = $registers;

	return $record;
}

/** Stubs isSuperAdmin(): true for the named users of `auth`, false for everyone else. */
function impersonationAdmins(string ...$admins): Closure
{
	return static fn ($users) => $users->method('isSuperAdmin')->willReturnCallback(
		static fn (string $id, string $collection = ''): bool => $collection === 'auth' && in_array($id, $admins, true),
	);
}

test('the action is offered to a super admin in the default collection and in one that takes registrations', function (): void {
	$partners = impersonationCollection('partners', 'auth', true);
	[$svc]    = makeImpersonationService(['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'], impersonationAdmins('joe'), [$partners]);

	expect($svc->offeredIn(impersonationCollection('auth')))->toBeTrue();
	expect($svc->offeredIn(impersonationCollection('members')))->toBeTrue(); // on the config list
	expect($svc->offeredIn($partners))->toBeTrue();
	expect($svc->offeredIn(impersonationCollection('blog', 'blog')))->toBeFalse();
	expect($svc->offeredIn(impersonationCollection('staff')))->toBeFalse();
});

test('the action is offered to nobody else: a non-admin, a visitor, an admin who is impersonating', function (array $session): void {
	[$svc] = makeImpersonationService($session, impersonationAdmins('joe'));

	expect($svc->offeredIn(impersonationCollection('auth')))->toBeFalse();
})->with([
	'a non-admin'            => [['totalcms.auth.user' => 'jane', 'totalcms.auth.collection' => 'auth']],
	'a visitor'              => [[]],
	'an impersonating admin' => [['totalcms.auth.user' => 'jane', 'totalcms.auth.collection' => 'auth', 'totalcms.auth.impersonator' => ['userId' => 'joe', 'collection' => 'auth']]],
]);

test('with sign-in switched off the action is offered to whoever uses the admin, signed in or not', function (array $session): void {
	[$svc] = makeImpersonationService($session, impersonationAdmins('joe'), [], ['authEnable' => false]);

	expect($svc->offeredIn(impersonationCollection('auth')))->toBeTrue();
	expect($svc->offeredIn(impersonationCollection('members')))->toBeTrue();
	expect($svc->offeredIn(impersonationCollection('blog', 'blog')))->toBeFalse();
	// The rules about the target stay: no admin, and not yourself.
	expect($svc->canTarget('auth', 'joe', ['admin']))->toBeFalse();
	expect($svc->canTarget('members', 'jane', []))->toBe(($session['totalcms.auth.user'] ?? '') !== 'jane');
})->with([
	'nobody signed in'   => [[]],
	'a member signed in' => [['totalcms.auth.user' => 'jane', 'totalcms.auth.collection' => 'members']],
]);

test('with sign-in switched off it is still offered to nobody on a demo, or while impersonating', function (array $session, array $settings): void {
	[$svc] = makeImpersonationService($session, function ($users, $fetch): void {
		$users->method('isSuperAdmin')->willReturn(false);
		$fetch->method('existsObject')->willReturn(true);
	}, [], $settings);

	expect($svc->offeredIn(impersonationCollection('auth')))->toBeFalse();
	expect(fn () => $svc->start('members', 'pat'))->toThrow(ImpersonationException::class);
})->with([
	// Demo mode switches sign-in off by itself, whatever auth.enable says.
	'a demo'        => [[], ['demo' => true]],
	'impersonating' => [['totalcms.auth.user' => 'jane', 'totalcms.auth.collection' => 'members', 'totalcms.auth.impersonator' => ['userId' => '', 'collection' => 'auth']], ['authEnable' => false]],
]);

test('with sign-in switched off start stashes nobody, and stop signs the session out again', function (): void {
	[$svc, $sess, $login] = makeImpersonationService([], function ($users, $fetch, $login): void {
		$users->method('isSuperAdmin')->willReturn(false);
		$fetch->method('existsObject')->willReturn(true);
		$login->expects(test()->once())->method('establish')->with('jane', 'members', false);
		$login->expects(test()->once())->method('forget');
	}, [], ['authEnable' => false]);

	$svc->start('members', 'jane');
	expect($sess->get('totalcms.auth.impersonator'))->toBe(['userId' => '', 'collection' => 'auth']);
	expect($svc->isImpersonating())->toBeTrue();

	$svc->stop();
	expect($sess->has('totalcms.auth.impersonator'))->toBeFalse();
});

test('a session that names no collection is read as the default one', function (): void {
	[$svc] = makeImpersonationService(['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => ''], impersonationAdmins('joe'));

	expect($svc->offeredIn(impersonationCollection('auth')))->toBeTrue();
	expect($svc->canTarget('auth', 'joe', []))->toBeFalse();
});

test('a user can be the target unless they are the admin or another admin', function (): void {
	[$svc] = makeImpersonationService(['totalcms.auth.user' => 'joe', 'totalcms.auth.collection' => 'auth'], impersonationAdmins('joe', 'boss'));

	expect($svc->canTarget('auth', 'jane', ['editor']))->toBeTrue();
	expect($svc->canTarget('auth', 'joe', ['admin']))->toBeFalse();
	expect($svc->canTarget('auth', 'boss', ['editor', 'admin']))->toBeFalse();
	// Without the groups in hand, the record is read.
	expect($svc->canTarget('auth', 'boss'))->toBeFalse();
	expect($svc->canTarget('auth', 'jane'))->toBeTrue();
	// Admins exist only in the default collection: the same id, or the word
	// `admin` in a group list, makes nobody one anywhere else.
	expect($svc->canTarget('members', 'joe', ['admin']))->toBeTrue();
	expect($svc->canTarget('members', 'boss'))->toBeTrue();
});

allowMocksWithoutExpectations();
