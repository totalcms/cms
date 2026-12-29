<?php

declare(strict_types=1);

use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Auth\Access\Exception\AccessDeniedException;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Actor\Service\ActorResolver;
use TotalCMS\Domain\Object\Service\ObjectRemover;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\getJson;
use function TotalCMS\Slim\Pest\patchJson;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/**
 * Access control asserted over HTTP with authentication actually ON.
 *
 * tests/Feature/AccessMiddlewareTest.php looks like it covers this ground but
 * cannot: the suite disables auth, so every access middleware short-circuits
 * and that file's `toBeIn([200, 302])` assertions pass no matter what the
 * authorization layer does. These tests use signInAs(), which turns auth on
 * for the one app under test.
 *
 * `blogger` grants collections.allowed = ['blog'] and nothing else, so this
 * user has no rights at all on the `auth` collection — the shape of an
 * "Editor" who can only reach the blog.
 */
beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
});

/** The fixture record, with one ordinary field changed. */
function bloggerRecordWith(array $changes): array
{
	$record = json_decode((string)file_get_contents(cmsDataDir() . 'auth/blogger-user-test-com.json'), true);

	return array_merge((array)$record, $changes);
}

describe('self-profile writes', function (): void {
	// The regression. AUTH_COLLECTION is empty for anyone who signed in at the
	// plain /admin/login route, and the carve-out used to compare it literally
	// against the route's collection — so a user could not save their own
	// profile and got "Access denied ... on this collection".
	it('lets a user PUT their own record when AUTH_COLLECTION is empty', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		putJson('/api/collections/auth/blogger-user-test-com', bloggerRecordWith(['name' => 'Renamed By Self']))
			->assertOk();
	});

	it('lets a user PUT their own record when AUTH_COLLECTION is set', function (): void {
		signInAs($this->app, 'blogger-user-test-com', 'auth');

		putJson('/api/collections/auth/blogger-user-test-com', bloggerRecordWith(['name' => 'Renamed By Self']))
			->assertOk();
	});

	it('lets a user PATCH their own record', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		patchJson('/api/collections/auth/blogger-user-test-com', ['name' => 'Patched By Self'])
			->assertOk();
	});

	it('refuses a write to another users record', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		patchJson('/api/collections/auth/admin-user-test-com', ['name' => 'Hijacked'])
			->assertStatus(403);
	});
});

describe('privileged fields on a self-profile write', function (): void {
	it('neutralizes a self-assigned group without failing the save', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		patchJson('/api/collections/auth/blogger-user-test-com', [
			'name'   => 'Still Saved',
			'groups' => ['admin'],
		])->assertOk();

		$stored = json_decode((string)file_get_contents(cmsDataDir() . 'auth/blogger-user-test-com.json'), true);

		expect($stored['groups'])->toBe(['blogger']);
		expect($stored['name'])->toBe('Still Saved');
	});

	// maxLoginCount is enforced as `loginCount >= maxLoginCount`, so a writable
	// counter makes the ceiling meaningless.
	it('refuses to let a user rewind their own login counter', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		patchJson('/api/collections/auth/blogger-user-test-com', ['loginCount' => 0])->assertOk();

		$stored = json_decode((string)file_get_contents(cmsDataDir() . 'auth/blogger-user-test-com.json'), true);

		expect($stored['loginCount'])->toBe(2);
	});
});

describe('ordinary collection access still applies', function (): void {
	// Proves the harness is not simply allowing (or denying) everything: the
	// same signed-in user is granted one collection and refused another.
	beforeEach(function (): void {
		// `blogger` grants collections.allowed = ['blog'], so seed that
		// collection as an admin before dropping to the restricted user.
		signInAs($this->app, 'admin-user-test-com', 'auth');
		postJson('/api/collections', [
			'id'         => 'blog',
			'schema'     => 'text',
			'name'       => 'Blog',
			'url'        => '',
			'properties' => [
				'id'    => ['label' => 'ID', 'field' => 'id'],
				'title' => ['label' => 'Title', 'field' => 'input'],
			],
		])->assertOk();
	});

	it('allows a granted collection', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		getJson('/api/collections/blog')->assertOk();
	});

	it('refuses a collection the group does not grant', function (): void {
		signInAs($this->app, 'blogger-user-test-com', '');

		getJson('/api/collections/auth')->assertStatus(403);
	});
});

describe('user fields in an auth collection that is not the default', function (): void {
	// `staff` may create, read and update every collection, and is not an
	// admin. `mia` is a member of the second auth collection, with no grant.
	beforeEach(function (): void {
		$c      = $this->app->getContainer();
		$actors = $c->get(ActorContext::class);
		$actors->set(Actor::system());

		$c->get(AccessGroupRepository::class)->save(new AccessGroupData([
			'id'          => 'staff',
			'description' => 'Looks after members',
			'permissions' => ['collections' => ['all' => true, 'operations' => ['create', 'read', 'update']]],
		]));
		$c->get(ObjectSaver::class)->saveObject('auth', [
			'id' => 'staff-one', 'name' => 'Staff', 'email' => 'staff@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['staff'],
		]);
		$actors->set(Actor::anonymous());

		signInAs($this->app, 'admin-user-test-com', 'auth');
		postJson('/api/collections', ['id' => 'members', 'schema' => 'auth', 'name' => 'Members'])->assertOk();
		postJson('/api/collections/members', [
			'id' => 'mia', 'name' => 'Mia', 'email' => 'mia@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['basic'],
		])->assertOk();
	});

	$stored = static fn (string $path): array => (array)json_decode((string)file_get_contents(cmsDataDir() . $path), true);

	it('lets a user whose group grants update there change the groups of a member', function () use ($stored): void {
		signInAs($this->app, 'staff-one', 'auth');

		patchJson('/api/collections/members/mia', ['groups' => ['gold'], 'active' => false])->assertOk();

		expect($stored('members/mia.json')['groups'])->toBe(['gold']);
		expect($stored('members/mia.json')['active'])->toBeFalse();
	});

	it('does not let that user hand out the admin group', function () use ($stored): void {
		signInAs($this->app, 'staff-one', 'auth');

		patchJson('/api/collections/members/mia', ['groups' => ['gold', 'admin']])->assertOk();

		expect($stored('members/mia.json')['groups'])->toBe(['gold']);
	});

	it('still keeps a member from their own groups', function () use ($stored): void {
		signInAs($this->app, 'mia', 'members');

		patchJson('/api/collections/members/mia', ['name' => 'Mia B', 'groups' => ['gold']])->assertOk();

		expect($stored('members/mia.json')['groups'])->toBe(['basic']);
		expect($stored('members/mia.json')['name'])->toBe('Mia B');
	});
});

describe('users of the default auth collection', function (): void {
	// `office` may create, read, update and delete every collection, and is
	// not an admin: the widest grant an access group can give.
	beforeEach(function (): void {
		$c      = $this->app->getContainer();
		$actors = $c->get(ActorContext::class);
		$actors->set(Actor::system());

		$c->get(AccessGroupRepository::class)->save(new AccessGroupData([
			'id'          => 'office',
			'description' => 'Everything but admin',
			'permissions' => ['collections' => ['all' => true, 'operations' => ['create', 'read', 'update', 'delete']]],
		]));
		$c->get(ObjectSaver::class)->saveObject('auth', [
			'id' => 'office-one', 'name' => 'Office', 'email' => 'office@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['office'],
		]);
		$actors->set(Actor::anonymous());
	});

	$stored = static fn (string $id): array => (array)json_decode((string)file_get_contents(cmsDataDir() . "auth/{$id}.json"), true);

	it('refuses a change to another user, whatever the group grants', function () use ($stored): void {
		$before = $stored('blogger-user-test-com');
		signInAs($this->app, 'office-one', 'auth');

		patchJson('/api/collections/auth/blogger-user-test-com', ['name' => 'Renamed By Office'])->assertStatus(403);
		putJson('/api/collections/auth/blogger-user-test-com', bloggerRecordWith(['name' => 'Renamed By Office']))->assertStatus(403);

		expect($stored('blogger-user-test-com'))->toBe($before);
	});

	it('refuses a new password and email for an admin', function () use ($stored): void {
		$before = $stored('admin-user-test-com');
		signInAs($this->app, 'office-one', 'auth');

		patchJson('/api/collections/auth/admin-user-test-com', ['password' => 'Taken-Over-123!', 'email' => 'taken@example.test'])->assertStatus(403);

		expect($stored('admin-user-test-com'))->toBe($before);
	});

	it('refuses a new user and a deleted one', function (): void {
		signInAs($this->app, 'office-one', 'auth');

		postJson('/api/collections/auth', ['id' => 'made-by-office', 'name' => 'New', 'email' => 'new@example.test', 'password' => 'Made-By-Office-123!'])->assertStatus(403);
		deleteJson('/api/collections/auth/blogger-user-test-com')->assertStatus(403);

		expect(file_exists(cmsDataDir() . 'auth/made-by-office.json'))->toBeFalse();
		expect(file_exists(cmsDataDir() . 'auth/blogger-user-test-com.json'))->toBeTrue();
	});

	it('still lets that user read the collection', function (): void {
		signInAs($this->app, 'office-one', 'auth');

		getJson('/api/collections/auth/blogger-user-test-com')->assertOk();
	});

	it('still lets that user save their own record, but not their own groups', function () use ($stored): void {
		signInAs($this->app, 'office-one', 'auth');

		patchJson('/api/collections/auth/office-one', ['name' => 'Office Renamed', 'groups' => ['admin']])->assertOk();

		expect($stored('office-one')['name'])->toBe('Office Renamed');
		expect($stored('office-one')['groups'])->toBe(['office']);
	});

	it('still lets an admin change any user', function () use ($stored): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');

		patchJson('/api/collections/auth/blogger-user-test-com', ['name' => 'Renamed By Admin', 'groups' => ['office']])->assertOk();

		expect($stored('blogger-user-test-com')['name'])->toBe('Renamed By Admin');
		expect($stored('blogger-user-test-com')['groups'])->toBe(['office']);
	});

	it('shows that user a refusal instead of a form for another user or a new one', function (): void {
		signInAs($this->app, 'office-one', 'auth');

		$other = (string)get('/admin/collections/auth/blogger-user-test-com')->assertOk()->getBody();
		$add   = (string)get('/admin/collections/auth/add')->assertOk()->getBody();
		$own   = (string)get('/admin/collections/auth/office-one')->assertOk()->getBody();

		expect($other)->toContain(TotalForm::ADMIN_ONLY_REFUSAL)->not->toContain('blogger-user@test.com');
		expect($add)->toContain(TotalForm::ADMIN_ONLY_REFUSAL);
		expect($own)->not->toContain(TotalForm::ADMIN_ONLY_REFUSAL)->toContain('office@example.test');
	});

	it('still shows an admin the form for any user', function (): void {
		signInAs($this->app, 'admin-user-test-com', 'auth');

		$page = (string)get('/admin/collections/auth/blogger-user-test-com')->assertOk()->getBody();

		expect($page)->not->toContain(TotalForm::ADMIN_ONLY_REFUSAL)->toContain('name="groups');
	});

	it('refuses the write at storage too, for an entry point that forgot to ask', function () use ($stored): void {
		$before = $stored('blogger-user-test-com');
		// signInAs() is also what switches authentication on for this app.
		signInAs($this->app, 'office-one', 'auth');
		$c      = $this->app->getContainer();
		$office = $c->get(ActorResolver::class)->forUser('office-one', 'auth');
		$c->get(ActorContext::class)->set($office);

		expect(fn () => $c->get(ObjectUpdater::class)->updateObject('auth', 'blogger-user-test-com', array_merge($before, ['name' => 'Past The Door'])))
			->toThrow(AccessDeniedException::class);
		expect(fn () => $c->get(ObjectSaver::class)->saveObject('auth', ['id' => 'past-the-door', 'email' => 'door@example.test', 'password' => quickPasswordHash()]))
			->toThrow(AccessDeniedException::class);
		expect(fn () => $c->get(ObjectRemover::class)->deleteObject('auth', 'blogger-user-test-com'))
			->toThrow(AccessDeniedException::class);

		expect($stored('blogger-user-test-com'))->toBe($before);
	});
});
