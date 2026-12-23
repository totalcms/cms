<?php

declare(strict_types=1);

use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\Auth\Data\Actor;
use TotalCMS\Domain\Auth\Service\ActorContext;
use TotalCMS\Domain\Auth\Service\ImpersonationServiceInterface;
use TotalCMS\Domain\Object\Service\ObjectSaver;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\postJson;

/**
 * The row menu of a collection that holds users offers Impersonate, by the
 * rules ImpersonationService::start() enforces: a super admin, a collection of
 * users, and a target who is neither the admin nor another admin.
 */
beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	$c      = $this->app->getContainer();
	$actors = $c->get(ActorContext::class);
	$actors->set(Actor::system());

	// `office` may do everything an access group can grant, and is not an admin.
	$c->get(AccessGroupRepository::class)->save(new AccessGroupData([
		'id'          => 'office',
		'description' => 'Everything but admin',
		'permissions' => ['collections' => ['all' => true, 'operations' => ['create', 'read', 'update', 'delete']]],
	]));
	$saver = $c->get(ObjectSaver::class);
	$saver->saveObject('auth', [
		'id' => 'office-one', 'name' => 'Office', 'email' => 'office@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['office'],
	]);
	$saver->saveObject('auth', [
		'id' => 'second-admin', 'name' => 'Second Admin', 'email' => 'second@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['admin'],
	]);
	$actors->set(Actor::anonymous());
});

$rows = static fn (string $collection): string => (string)get("/api/collections/{$collection}/query?format=table&_collection={$collection}&limit=50")
	->assertOk()
	->getBody();

/** The one row of $html that belongs to $id. */
$row = static function (string $html, string $id): string {
	preg_match('#<tr data-object-id="' . preg_quote($id, '#') . '">.*?</tr>#s', $html, $match);

	return $match[0] ?? '';
};

it('offers Impersonate on a user row to a super admin, as a form that posts with the CSRF token', function () use ($rows, $row): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$office = $row($rows('auth'), 'office-one');

	expect($office)->toContain('<li class="impersonate">');
	expect($office)->toContain('<form method="post" action="impersonate/auth/office-one">');
	expect($office)->toContain('name="csrf_token"');
	expect($office)->toContain('Impersonate User</button>');
});

it('leaves it off the admin\'s own row and off another admin\'s row', function () use ($rows, $row): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');

	$html = $rows('auth');

	expect($row($html, 'admin-user-test-com'))->not->toBe('')->not->toContain('impersonate/');
	expect($row($html, 'second-admin'))->not->toBe('')->not->toContain('impersonate/');
});

it('offers it to nobody who is not a super admin', function () use ($rows): void {
	signInAs($this->app, 'office-one', 'auth');

	$html = $rows('auth');

	expect($html)->toContain('data-object-id="blogger-user-test-com"');
	expect($html)->not->toContain('impersonate/');
});

it('offers it in a collection that takes registrations, and in no collection without users', function () use ($rows, $row): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	postJson('/api/collections', ['id' => 'members', 'schema' => 'auth', 'name' => 'Members', 'labelSingular' => 'Member', 'publicRegistration' => true])->assertOk();
	postJson('/api/collections/members', ['id' => 'pat', 'name' => 'Pat Member', 'email' => 'pat@example.test', 'password' => 'Correct-Horse-Battery-9'])->assertOk();
	// The same id as an admin, in a collection where nobody is one.
	postJson('/api/collections/members', ['id' => 'second-admin', 'name' => 'Namesake', 'email' => 'namesake@example.test', 'password' => 'Correct-Horse-Battery-9'])->assertOk();
	postJson('/api/collections', ['id' => 'blog', 'schema' => 'blog', 'name' => 'Blog'])->assertOk();
	postJson('/api/collections/blog', ['id' => 'hello', 'title' => 'Hello'])->assertOk();

	$members = $rows('members');

	expect($row($members, 'pat'))->toContain('action="impersonate/members/pat"')->toContain('Impersonate Member</button>');
	expect($row($members, 'second-admin'))->toContain('action="impersonate/members/second-admin"');
	expect($rows('blog'))->toContain('data-object-id="hello"')->not->toContain('impersonate/');
});

it('offers it on no row while the admin is already impersonating someone', function () use ($rows): void {
	signInAs($this->app, 'admin-user-test-com', 'auth');
	$this->app->getContainer()->get(ImpersonationServiceInterface::class)->start('auth', 'office-one');

	expect($rows('auth'))->toContain('data-object-id="blogger-user-test-com"')->not->toContain('impersonate/');
});
