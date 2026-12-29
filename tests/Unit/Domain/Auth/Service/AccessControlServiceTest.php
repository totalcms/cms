<?php

declare(strict_types=1);

use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\AccessGroup\Repository\AccessGroupRepository;
use TotalCMS\Domain\Auth\Access\Service\AccessControlService;
use TotalCMS\Domain\OAuth\Data\OAuthUserRef;
use TotalCMS\Support\Config;

beforeEach(function (): void {
	// Use container to get properly configured service
	$container           = bootstrap()->getContainer();
	$this->accessControl = $container->get(AccessControlService::class);
});

describe('AccessControlService - Admin Access', function (): void {
	it('allows admin users full access to everything', function (): void {
		expect($this->accessControl->isAdmin('admin'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('admin', 'blog', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('admin', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('admin', 'blog', 'update'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('admin', 'blog', 'delete'))->toBeTrue();
		expect($this->accessControl->canAccessSchema('admin', 'blog', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessUtils('admin', 'jumpstart'))->toBeTrue();
		expect($this->accessControl->canAccessMailer('admin'))->toBeTrue();
		expect($this->accessControl->canAccessPlayground('admin'))->toBeTrue();
		expect($this->accessControl->canAccessDocs('admin'))->toBeTrue();
	});
});

describe('AccessControlService - Collections Access', function (): void {
	it('allows blogger full CRUD access to blog collection', function (): void {
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'blog', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'blog', 'update'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'blog', 'delete'))->toBeTrue();
	});

	it('denies blogger access to other collections', function (): void {
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'products', 'read'))->toBeFalse();
		expect($this->accessControl->canAccessCollection('blogger-user-test-com', 'news', 'create'))->toBeFalse();
	});

	it('allows viewer read-only access to all collections', function (): void {
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'products', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'news', 'read'))->toBeTrue();
	});

	it('denies viewer write access to collections', function (): void {
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'blog', 'create'))->toBeFalse();
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'blog', 'update'))->toBeFalse();
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'blog', 'delete'))->toBeFalse();
	});

	it('allows editor full access to all collections', function (): void {
		expect($this->accessControl->canAccessCollection('editor-user-test-com', 'blog', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('editor-user-test-com', 'products', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('editor-user-test-com', 'news', 'update'))->toBeTrue();
	});

	it('allows limited-blogger read-only access to blog', function (): void {
		expect($this->accessControl->canAccessCollection('limited-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollection('limited-user-test-com', 'blog', 'create'))->toBeFalse();
		expect($this->accessControl->canAccessCollection('limited-user-test-com', 'blog', 'update'))->toBeFalse();
		expect($this->accessControl->canAccessCollection('limited-user-test-com', 'blog', 'delete'))->toBeFalse();
	});

	it('denies limited-blogger access to other collections', function (): void {
		expect($this->accessControl->canAccessCollection('limited-user-test-com', 'news', 'read'))->toBeFalse();
	});
});

describe('AccessControlService - Collections Operation Access', function (): void {
	it('allows admin all collection operations', function (): void {
		expect($this->accessControl->canAccessCollectionsOperation('admin', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsOperation('admin', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsOperation('admin', 'update'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsOperation('admin', 'delete'))->toBeTrue();
	});

	it('allows viewer only read operation on collections', function (): void {
		expect($this->accessControl->canAccessCollectionsOperation('viewer-user-test-com', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsOperation('viewer-user-test-com', 'create'))->toBeFalse();
	});

	it('allows blogger all operations since they have collection access', function (): void {
		expect($this->accessControl->canAccessCollectionsOperation('blogger-user-test-com', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsOperation('blogger-user-test-com', 'delete'))->toBeTrue();
	});
});

describe('AccessControlService - Schemas Access', function (): void {
	it('allows editor read access to blog and news schemas', function (): void {
		expect($this->accessControl->canAccessSchema('editor-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessSchema('editor-user-test-com', 'news', 'read'))->toBeTrue();
	});

	it('denies editor access to other schemas', function (): void {
		expect($this->accessControl->canAccessSchema('editor-user-test-com', 'products', 'read'))->toBeFalse();
	});

	it('allows blogger read access to blog schema', function (): void {
		expect($this->accessControl->canAccessSchema('blogger-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessSchema('blogger-user-test-com', 'blog', 'create'))->toBeFalse();
		expect($this->accessControl->canAccessSchema('blogger-user-test-com', 'blog', 'update'))->toBeFalse();
	});

	it('allows viewer read access to all schemas', function (): void {
		expect($this->accessControl->canAccessSchema('viewer-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessSchema('viewer-user-test-com', 'products', 'read'))->toBeTrue();
	});
});

describe('AccessControlService - Schemas Operation Access', function (): void {
	it('allows admin all schema operations', function (): void {
		expect($this->accessControl->canAccessSchemasOperation('admin', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessSchemasOperation('admin', 'read'))->toBeTrue();
	});

	it('allows viewer only read operation on schemas', function (): void {
		expect($this->accessControl->canAccessSchemasOperation('viewer-user-test-com', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessSchemasOperation('viewer-user-test-com', 'create'))->toBeFalse();
	});

	it('allows blogger read operation on schemas', function (): void {
		expect($this->accessControl->canAccessSchemasOperation('blogger-user-test-com', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessSchemasOperation('blogger-user-test-com', 'create'))->toBeFalse();
	});
});

describe('AccessControlService - Utils Access', function (): void {
	it('allows admin access to all utils', function (): void {
		expect($this->accessControl->canAccessUtils('admin', 'jumpstart'))->toBeTrue();
		expect($this->accessControl->canAccessUtils('admin', 'cache-manager'))->toBeTrue();
		expect($this->accessControl->canAccessAnyUtils('admin'))->toBeTrue();
	});

	it('denies editor access to jumpstart (super-admin-only util)', function (): void {
		// jumpstart is in SUPER_ADMIN_ONLY_UTILS — no access-group can grant it.
		expect($this->accessControl->canAccessUtils('editor-user-test-com', 'jumpstart'))->toBeFalse();
		// The editor group still has access to other utils it is granted.
		expect($this->accessControl->canAccessUtils('editor-user-test-com', 'cache-manager'))->toBeFalse();
		expect($this->accessControl->canAccessAnyUtils('editor-user-test-com'))->toBeTrue();
	});

	it('denies blogger utils access', function (): void {
		expect($this->accessControl->canAccessUtils('blogger-user-test-com', 'jumpstart'))->toBeFalse();
		expect($this->accessControl->canAccessAnyUtils('blogger-user-test-com'))->toBeFalse();
	});

	it('denies viewer utils access', function (): void {
		expect($this->accessControl->canAccessUtils('viewer-user-test-com', 'jumpstart'))->toBeFalse();
		expect($this->accessControl->canAccessAnyUtils('viewer-user-test-com'))->toBeFalse();
	});
});

describe('AccessControlService - Mailer Access', function (): void {
	it('allows admin mailer access', function (): void {
		expect($this->accessControl->canAccessMailer('admin'))->toBeTrue();
	});

	it('denies non-admin mailer access', function (): void {
		expect($this->accessControl->canAccessMailer('editor-user-test-com'))->toBeFalse();
		expect($this->accessControl->canAccessMailer('blogger-user-test-com'))->toBeFalse();
		expect($this->accessControl->canAccessMailer('viewer-user-test-com'))->toBeFalse();
	});
});

describe('AccessControlService - Playground Access', function (): void {
	it('allows admin playground access', function (): void {
		expect($this->accessControl->canAccessPlayground('admin'))->toBeTrue();
	});

	it('allows editor playground access', function (): void {
		expect($this->accessControl->canAccessPlayground('editor-user-test-com'))->toBeTrue();
	});

	it('allows blogger playground access', function (): void {
		expect($this->accessControl->canAccessPlayground('blogger-user-test-com'))->toBeTrue();
	});

	it('denies viewer playground access', function (): void {
		expect($this->accessControl->canAccessPlayground('viewer-user-test-com'))->toBeFalse();
	});

	it('denies limited-blogger playground access', function (): void {
		expect($this->accessControl->canAccessPlayground('limited-user-test-com'))->toBeFalse();
	});
});

describe('AccessControlService - Builder Access', function (): void {
	it('allows admin builder access', function (): void {
		expect($this->accessControl->canAccessBuilder('admin'))->toBeTrue();
	});

	it('falls back to the templates permission for groups without a builder key', function (): void {
		// editor has templates=true and no builder key — legacy groups keep
		// the access that TemplateAccessMiddleware effectively granted them.
		expect($this->accessControl->canAccessBuilder('editor-user-test-com'))->toBeTrue();

		// viewer has templates=false and no builder key.
		expect($this->accessControl->canAccessBuilder('viewer-user-test-com'))->toBeFalse();
	});

	it('honors an explicit builder grant over the templates fallback', function (): void {
		// blogger has templates=false but builder=true.
		expect($this->accessControl->canAccessBuilder('blogger-user-test-com'))->toBeTrue();
	});

	it('denies limited-blogger builder access', function (): void {
		expect($this->accessControl->canAccessBuilder('limited-user-test-com'))->toBeFalse();
	});
});

describe('AccessControlService - Extensions Access', function (): void {
	it('allows admin access to any extension', function (): void {
		expect($this->accessControl->canAccessExtension('admin', 'test-vendor/hello-world'))->toBeTrue();
	});

	it('falls back to all-granted for groups without an extensions block', function (): void {
		// editor predates the extensions block — extension nav marked 'any'
		// was visible to every dashboard user, so upgrades preserve that.
		expect($this->accessControl->canAccessExtension('editor-user-test-com', 'test-vendor/hello-world'))->toBeTrue();
	});

	it('honors an explicit allowed list', function (): void {
		// blogger has extensions all=false, allowed=[test-vendor/hello-world].
		expect($this->accessControl->canAccessExtension('blogger-user-test-com', 'test-vendor/hello-world'))->toBeTrue();
		expect($this->accessControl->canAccessExtension('blogger-user-test-com', 'acme/other-ext'))->toBeFalse();
	});

	it('denies a group with all=false and an empty allowed list', function (): void {
		// viewer has extensions all=false, allowed=[].
		expect($this->accessControl->canAccessExtension('viewer-user-test-com', 'test-vendor/hello-world'))->toBeFalse();
	});
});

describe('AccessControlService - Docs Access', function (): void {
	it('allows all users docs access except limited-blogger', function (): void {
		expect($this->accessControl->canAccessDocs('admin'))->toBeTrue();
		expect($this->accessControl->canAccessDocs('editor-user-test-com'))->toBeTrue();
		expect($this->accessControl->canAccessDocs('blogger-user-test-com'))->toBeTrue();
		expect($this->accessControl->canAccessDocs('viewer-user-test-com'))->toBeTrue();
	});

	it('denies limited-blogger docs access', function (): void {
		expect($this->accessControl->canAccessDocs('limited-user-test-com'))->toBeFalse();
	});
});

describe('AccessControlService - Collection Metadata Access', function (): void {
	it('allows admin full collection metadata access', function (): void {
		expect($this->accessControl->canAccessCollectionMeta('admin', 'blog', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionMeta('admin', 'blog', 'read'))->toBeTrue();
	});

	it('allows editor read and update metadata for blog and image', function (): void {
		expect($this->accessControl->canAccessCollectionMeta('editor-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionMeta('editor-user-test-com', 'blog', 'update'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionMeta('editor-user-test-com', 'image', 'read'))->toBeTrue();
	});

	it('denies editor metadata access to other collections', function (): void {
		expect($this->accessControl->canAccessCollectionMeta('editor-user-test-com', 'products', 'read'))->toBeFalse();
	});

	it('allows blogger read-only metadata for blog', function (): void {
		expect($this->accessControl->canAccessCollectionMeta('blogger-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionMeta('blogger-user-test-com', 'blog', 'update'))->toBeFalse();
	});

	it('allows viewer read-only metadata for all collections', function (): void {
		expect($this->accessControl->canAccessCollectionMeta('viewer-user-test-com', 'blog', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionMeta('viewer-user-test-com', 'products', 'read'))->toBeTrue();
	});
});

describe('AccessControlService - Cross-Collection Super Admin Hardening', function (): void {
	// Seed a SECONDARY auth collection ('members') with a user whose id
	// COLLIDES with the default collection's 'admin' fixture id, but who is
	// NOT an admin there. A direct filesystem write mirrors how
	// ObjectFetcher/UserValidationService resolve objects — file existence,
	// no collection registration required.
	beforeEach(function (): void {
		$dir = cmsDataDir() . 'members';
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		file_put_contents($dir . '/admin.json', (string)json_encode([
			'id'       => 'admin',
			'active'   => true,
			'name'     => 'Colliding Member',
			'email'    => 'colliding-member@test.com',
			'password' => password_hash('irrelevant', PASSWORD_BCRYPT),
			'groups'   => ['viewer'],
		]));
	});

	afterEach(function (): void {
		@unlink(cmsDataDir() . 'members/admin.json');
	});

	it('does not treat a colliding id in a secondary collection as super admin', function (): void {
		expect($this->accessControl->isAdmin('admin', 'members'))->toBeFalse();
	});

	it('still recognizes the genuine admin when the collection matches the default', function (): void {
		expect($this->accessControl->isAdmin('admin', 'auth'))->toBeTrue();
	});

	it('authorityFor() denies admin authority for a colliding id in a secondary collection', function (): void {
		$ref       = OAuthUserRef::parse('members:admin', 'auth');
		$authority = $this->accessControl->authorityFor($ref);

		expect($authority->isAdmin)->toBeFalse();
	});

	it('authorityFor() grants admin authority for the genuine default-collection admin', function (): void {
		$ref       = OAuthUserRef::parse('auth:admin', 'auth');
		$authority = $this->accessControl->authorityFor($ref);

		expect($authority->isAdmin)->toBeTrue();
	});
});

describe('AccessControlService - userExists', function (): void {
	it('returns true for a user that exists', function (): void {
		$ref = OAuthUserRef::parse('auth:blogger-user-test-com', 'auth');

		expect($this->accessControl->userExists($ref))->toBeTrue();
	});

	it('returns true for the super admin', function (): void {
		$ref = OAuthUserRef::parse('auth:admin', 'auth');

		expect($this->accessControl->userExists($ref))->toBeTrue();
	});

	it('returns false for a user that no longer exists', function (): void {
		$ref = OAuthUserRef::parse('auth:deleted-user-does-not-exist', 'auth');

		expect($this->accessControl->userExists($ref))->toBeFalse();
	});
});

describe('AccessControlService - Collection Metadata Operations', function (): void {
	it('allows admin all collection metadata operations', function (): void {
		expect($this->accessControl->canAccessCollectionsMetaOperation('admin', 'create'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsMetaOperation('admin', 'delete'))->toBeTrue();
	});

	it('allows editor read and update operations on metadata', function (): void {
		expect($this->accessControl->canAccessCollectionsMetaOperation('editor-user-test-com', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsMetaOperation('editor-user-test-com', 'update'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsMetaOperation('editor-user-test-com', 'create'))->toBeFalse();
	});

	it('allows viewer only read operation on metadata', function (): void {
		expect($this->accessControl->canAccessCollectionsMetaOperation('viewer-user-test-com', 'read'))->toBeTrue();
		expect($this->accessControl->canAccessCollectionsMetaOperation('viewer-user-test-com', 'update'))->toBeFalse();
	});
});

describe('AccessControlService - Inline Editing', function (): void {
	beforeEach(function (): void {
		// One container for the whole case: bootstrap() builds a fresh app each
		// call, so the service and the Config it reads must come from the same
		// one or mutating the config here would not reach the service.
		$container           = bootstrap()->getContainer();
		$this->accessControl = $container->get(AccessControlService::class);
		$this->config        = $container->get(Config::class);
		$this->groupRepo     = $container->get(AccessGroupRepository::class);
		$this->savedAuth     = $this->config->auth;
		$this->savedDash     = $this->config->dashboard;
		$this->savedGroup    = $this->groupRepo->findById('blogger');

		// The rest of the suite runs with auth disabled, which short-circuits
		// every access check. Inline editing is a permission question, so turn
		// auth on for these cases and put it back afterwards.
		$auth               = $this->config->auth;
		$auth['enable']     = true;
		$this->config->auth = $auth;
	});

	afterEach(function (): void {
		$this->config->auth      = $this->savedAuth;
		$this->config->dashboard = $this->savedDash;
		if ($this->savedGroup instanceof AccessGroupData) {
			$this->groupRepo->save($this->savedGroup);
		}
	});

	it('denies everyone, super admin included, when the master switch is off', function (): void {
		$dashboard                  = $this->config->dashboard;
		$dashboard['inlineEditing'] = false;
		$this->config->dashboard    = $dashboard;

		expect($this->accessControl->canInlineEdit('admin', 'blog'))->toBeFalse();
		expect($this->accessControl->canInlineEdit('blogger-user-test-com', 'blog'))->toBeFalse();
	});

	it('grants a legacy group saved before the permission existed', function (): void {
		// The blogger fixture has no `inlineEdit` key at all — the upgrade
		// must be silent, so a missing key reads as granted.
		expect($this->savedGroup->permissions)->not->toHaveKey('inlineEdit');
		expect($this->accessControl->canInlineEdit('blogger-user-test-com', 'blog'))->toBeTrue();
	});

	it('denies a group that does not grant inline editing', function (): void {
		$permissions               = $this->savedGroup->permissions;
		$permissions['inlineEdit'] = false;
		$this->groupRepo->save(new AccessGroupData([
			'id'          => 'blogger',
			'description' => $this->savedGroup->description,
			'operations'  => $this->savedGroup->operations,
			'permissions' => $permissions,
		]));

		expect($this->accessControl->canInlineEdit('blogger-user-test-com', 'blog'))->toBeFalse();
	});

	it('denies a permitted group that cannot update the collection', function (): void {
		// viewer is read-only everywhere, and its legacy permissions grant
		// inline editing — the collection update check is what stops it.
		expect($this->accessControl->canAccessCollection('viewer-user-test-com', 'blog', 'update'))->toBeFalse();
		expect($this->accessControl->canInlineEdit('viewer-user-test-com', 'blog'))->toBeFalse();
	});

	it('grants when the switch, the permission and collection update all hold', function (): void {
		expect($this->accessControl->canInlineEdit('editor-user-test-com', 'blog'))->toBeTrue();
		expect($this->accessControl->canInlineEdit('admin', 'blog'))->toBeTrue();
	});

	it('denies a collection the group cannot reach at all', function (): void {
		expect($this->accessControl->canInlineEdit('blogger-user-test-com', 'products'))->toBeFalse();
	});

	it('denies, rather than throws, when there is no session user', function (): void {
		// An API-key caller asking for the table format has no session user,
		// so the renderer hands over an empty id. That is "no pencil", not a 500.
		expect($this->accessControl->canInlineEdit('', 'blog'))->toBeFalse();
	});
});
