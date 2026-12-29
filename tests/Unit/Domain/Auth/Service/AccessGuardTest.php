<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Auth\Service;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use TotalCMS\Domain\AccessGroup\Data\AccessGroupData;
use TotalCMS\Domain\ApiKey\Data\ApiKeyData;
use TotalCMS\Domain\ApiKey\Service\ApiKeyGrants;
use TotalCMS\Domain\Auth\Access\Data\Decision;
use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Data\ReadScope;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Collection\Data\OwnerScope;
use TotalCMS\Domain\Collection\Service\OwnerPropertyResolver;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

final class AccessGuardTest extends TestCase
{
	private LoggerInterface $logger;

	private AccessGuard $guard;

	private bool $isSuperAdmin = false;

	protected function setUp(): void
	{
		$this->logger = $this->makeLogger();
	}

	/** @return list<array{level:mixed,message:string,context:array<string,mixed>}> */
	private function logRecords(): array
	{
		return $this->logger->records; // @phpstan-ignore-line anonymous class property
	}

	/**
	 * @param list<string>                     $props       schema property names (empty definitions)
	 * @param array<string,array<string,mixed>> $definitions property definitions merged over $props (e.g. ['draft' => ['protected' => ['value' => true]]])
	 * @param list<string>                     $inheritFrom
	 * @param array<string,mixed>|null          $existing    stored record, or null when it doesn't exist
	 */
	private function makePolicy(bool $isSuperAdmin, ?array $existing = null, array $props = ['groups', 'active', 'expiration', 'maxLoginCount', 'passkeys', 'loginCount', 'lastlogin', 'created', 'name', 'email'], string $schemaId = 'auth', array $inheritFrom = [], bool $authEnabled = true, array $definitions = [], string $ownerProperty = '', ?SchemaFetcher $schemaFetcher = null, string $ownerCollection = ''): self
	{
		$schema              = new SchemaData();
		$schema->id          = $schemaId;
		$schema->inheritFrom = $inheritFrom;
		$schema->properties  = array_merge(array_fill_keys($props, []), $definitions);

		if ($schemaFetcher === null) {
			$schemaFetcher = $this->createStub(SchemaFetcher::class);
			$schemaFetcher->method('fetchSchemaForCollection')->willReturn($schema);
			$schemaFetcher->method('isOrInherits')->willReturnCallback(
				static fn (string $id, string $target): bool => $id === $target || in_array($target, $inheritFrom, true),
			);
		}

		$this->isSuperAdmin = $isSuperAdmin;

		$objectFetcher = $this->createStub(ObjectFetcher::class);
		$objectFetcher->method('existsObject')->willReturn($existing !== null);
		if ($existing !== null) {
			$object = $this->createStub(ObjectData::class);
			$object->method('toArray')->willReturn($existing);
			$objectFetcher->method('fetchObject')->willReturn($object);
		}

		$ownerProperties = $this->createStub(OwnerPropertyResolver::class);
		$ownerProperties->method('resolve')->willReturn($ownerProperty);
		$ownerProperties->method('ownerCollection')->willReturn($ownerCollection);
		$ownerProperties->method('isOutsider')->willReturnCallback(static fn (string $collection, string $actorCollection, string $default): bool => $ownerCollection !== '' && ($actorCollection !== '' ? $actorCollection : $default) !== $ownerCollection);

		$config       = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->auth = ['enable' => $authEnabled, 'collection' => 'auth'];

		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn($this->logger);

		$this->guard = new AccessGuard($schemaFetcher, $objectFetcher, $ownerProperties, $config, $loggerFactory);

		return $this;
	}

	/**
	 * The guard's write path for a signed-in user (Admin when the policy was
	 * made with a super admin, Member otherwise) or anonymous ('').
	 *
	 * @param array<string,mixed> $incoming
	 *
	 * @return array<string,mixed>
	 */
	private function enforce(string $actorId, string $collection, string $objectId, array $incoming, string $actorCollection = ''): array
	{
		return $this->guard->applyWrite($this->actor($actorId, $actorCollection), $collection, $objectId, $incoming);
	}

	private function canWriteProperty(string $actorId, string $collection, string $property): bool
	{
		return $this->guard->canWriteProperty($this->actor($actorId), $collection, $property);
	}

	/**
	 * @param array<string,mixed> $data
	 *
	 * @return array<string,mixed>
	 */
	private function stripProtected(string $collection, array $data): array
	{
		return $this->guard->stripProtected($collection, $data);
	}

	/** @return list<string> */
	private function protectedFieldsFor(string $collection): array
	{
		return $this->guard->protectedFieldsFor($collection);
	}

	private function forgetRules(): void
	{
		$this->guard->forgetRules();
	}

	private function actor(string $actorId, string $actorCollection = ''): Actor
	{
		if ($actorId === '') {
			return Actor::anonymous();
		}

		return new Actor(
			kind: $this->isSuperAdmin ? ActorKind::Admin : ActorKind::Member,
			userId: $actorId,
			authCollection: $actorCollection !== '' ? $actorCollection : 'auth',
		);
	}

	/** Collects log records so tests can assert on the audit trail. */
	private function makeLogger(): LoggerInterface
	{
		return new class extends AbstractLogger {
			/** @var list<array{level:mixed,message:string,context:array<string,mixed>}> */
			public array $records = [];

			/**
			 * @param array<string,mixed> $context
			 * @param mixed $level
			 */
			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
			}
		};
	}

	// -----------------------------------------------------------------------
	// auth.enable = false — there is no privilege model to enforce
	// -----------------------------------------------------------------------

	public function testEnforceIsNoOpWhenAuthIsDisabled(): void
	{
		// With auth off, both middlewares pass every request straight through and
		// no session user can ever resolve as a super-admin. Reverting privileged
		// fields would make them permanently unwritable — which is what silently
		// broke the Active toggle on a dev install running auth.enable = false.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['active' => false, 'groups' => ['viewer']],
			authEnabled: false,
		);

		$out = $policy->enforce('', 'auth', 'viewer-user', ['active' => true, 'groups' => ['admin'], 'name' => 'V']);

		expect($out['active'])->toBe(true);
		expect($out['groups'])->toBe(['admin']);
	}

	public function testCanWritePropertyAllowsPrivilegedPropsWhenAuthIsDisabled(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false, authEnabled: false);

		expect($policy->canWriteProperty('', 'auth', 'active'))->toBeTrue();
		expect($policy->canWriteProperty('', 'auth', 'groups'))->toBeTrue();
	}

	// -----------------------------------------------------------------------
	// Audit trail. The admin form PUTs the whole object, so privileged fields
	// ride along on every save whether or not anyone touched them. Only a value
	// that actually differs from what is stored is an attempted write — that
	// distinction is what keeps the log signal rather than noise.
	// -----------------------------------------------------------------------

	public function testDoesNotLogWhenPrivilegedFieldsRideAlongUnchanged(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['active' => true, 'groups' => ['viewer'], 'name' => 'Old'],
		);

		$out = $policy->enforce('viewer1', 'auth', 'viewer1', ['active' => true, 'groups' => ['viewer'], 'name' => 'New']);

		expect($out['name'])->toBe('New');
		expect($this->logRecords())->toBe([]);
	}

	public function testLogsWhenAPrivilegedFieldIsActuallyChanged(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['active' => true, 'groups' => ['viewer'], 'name' => 'Old'],
		);

		$out = $policy->enforce('viewer1', 'auth', 'viewer1', ['active' => false, 'groups' => ['viewer'], 'name' => 'New']);

		expect($out['active'])->toBe(true); // still reverted
		expect($out['name'])->toBe('New');  // ordinary field still saved

		$records = $this->logRecords();
		expect($records)->toHaveCount(1);
		expect($records[0]['context']['reverted'])->toBe(['active']);
		expect($records[0]['context']['actor'])->toBe('viewer1');
		expect($records[0]['context']['collection'])->toBe('auth');
		expect($records[0]['context']['object'])->toBe('viewer1');
	}

	public function testLogsStrippedFieldsOnCreate(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false);

		$policy->enforce('viewer1', 'auth', 'newuser', ['groups' => ['admin'], 'name' => 'X']);

		$records = $this->logRecords();
		expect($records)->toHaveCount(1);
		expect($records[0]['context']['stripped'])->toBe(['groups']);
	}

	public function testDoesNotLogForSuperAdmin(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: true, existing: ['active' => true]);

		$policy->enforce('admin', 'auth', 'u1', ['active' => false]);

		expect($this->logRecords())->toBe([]);
	}

	public function testDoesNotLogWhenAuthIsDisabled(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false, existing: ['active' => true], authEnabled: false);

		$policy->enforce('', 'auth', 'u1', ['active' => false]);

		expect($this->logRecords())->toBe([]);
	}

	public function testStripProtectedStillStripsWhenAuthIsDisabled(): void
	{
		// Deliberate exception. stripProtected() serves public registration, which
		// is reachable by anonymous callers and has no actor to trust. Letting it
		// through with auth off would bake `groups:['admin']` into records that
		// become live escalations the moment auth is switched back on.
		$policy = $this->makePolicy(isSuperAdmin: false, authEnabled: false);

		$out = $policy->stripProtected('auth', ['name' => 'x', 'groups' => ['admin'], 'active' => true]);

		expect($out)->toBe(['name' => 'x']);
	}

	public function testRevertsPrivilegedFieldsToStoredForNonAdmin(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member'], 'active' => true, 'name' => 'Old']);

		$out = $policy->enforce('u1', 'auth', 'u1', ['groups' => ['admin'], 'active' => false, 'name' => 'New']);

		expect($out['groups'])->toBe(['member']); // reverted
		expect($out['active'])->toBe(true);        // reverted
		expect($out['name'])->toBe('New');         // user field kept
	}

	public function testStripsPrivilegedFieldsOnCreateForNonAdmin(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false);

		$out = $policy->enforce('u1', 'auth', 'newuser', ['groups' => ['admin'], 'name' => 'X']);

		expect($out)->not->toHaveKey('groups');
		expect($out['name'])->toBe('X');
	}

	public function testLeavesDataUntouchedForSuperAdmin(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: true, existing: ['groups' => ['member']]);

		$out = $policy->enforce('admin', 'auth', 'u1', ['groups' => ['admin']]);

		expect($out['groups'])->toBe(['admin']);
	}

	public function testNoOpForCollectionWithoutPrivilegedFields(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false, existing: ['name' => 'x'], props: ['name', 'body']);

		$out = $policy->enforce('u1', 'auth', 'p1', ['name' => 'x']);

		expect($out)->toBe(['name' => 'x']);
	}

	public function testNoOpForNonAuthSchemaEvenWithCollidingFieldNames(): void
	{
		// A content collection (schema 'blog') that happens to have `active` and
		// `groups` fields must NOT have them treated as privileged.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['active' => true, 'groups' => ['x']],
			props: ['active', 'groups', 'title'],
			schemaId: 'blog',
		);

		$out = $policy->enforce('u1', 'blog', 'p1', ['active' => false, 'groups' => ['y'], 'title' => 'New']);

		expect($out)->toBe(['active' => false, 'groups' => ['y'], 'title' => 'New']);
	}

	public function testAppliesToSchemaInheritingFromAuth(): void
	{
		// A custom 'members' schema that inherits from auth IS protected.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['groups' => ['member']],
			props: ['groups', 'name'],
			schemaId: 'members',
			inheritFrom: ['auth'],
		);

		$out = $policy->enforce('u1', 'members', 'm1', ['groups' => ['admin'], 'name' => 'New']);

		expect($out['groups'])->toBe(['member']); // reverted via inheritance
		expect($out['name'])->toBe('New');
	}

	// ─── Managing the users of an auth collection that is not the default ───

	/**
	 * A signed-in member whose group grants $operations on every collection.
	 *
	 * @param list<string>      $operations
	 * @param list<string>|null $scopes     set for a bearer (an OAuth token)
	 */
	private function manager(array $operations = ['read', 'create', 'update'], ?array $scopes = null, string $authCollection = 'auth'): Actor
	{
		$group = new AccessGroupData(['id' => 'staff', 'permissions' => ['collections' => ['all' => true, 'operations' => $operations]]]);

		return new Actor(
			kind: ActorKind::Member,
			userId: 'staff1',
			authCollection: $authCollection,
			authority: new UserAuthority(isAdmin: false, groups: [$group]),
			scopes: $scopes,
		);
	}

	private function membersPolicy(?array $existing = ['groups' => ['member'], 'active' => true, 'name' => 'Old']): self
	{
		return $this->makePolicy(
			isSuperAdmin: false,
			existing: $existing,
			schemaId: 'members',
			inheritFrom: ['auth'],
		);
	}

	public function testAGrantOnAnotherAuthCollectionSetsItsUserFields(): void
	{
		$this->membersPolicy();

		$out = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => ['gold'], 'active' => false, 'maxLoginCount' => 5, 'name' => 'New']);

		expect($out['groups'])->toBe(['gold']);
		expect($out['active'])->toBeFalse();
		expect($out['maxLoginCount'])->toBe(5);
		expect($out['name'])->toBe('New');
		expect($this->logRecords())->toBe([]);
	}

	public function testTheSameGrantDoesNotSetThemOnTheDefaultAuthCollection(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member'], 'active' => true]);

		$out = $this->guard->applyWrite($this->manager(), 'auth', 'u2', ['groups' => ['gold'], 'active' => false, 'name' => 'New']);

		expect($out['groups'])->toBe(['member']);
		expect($out['active'])->toBeTrue();
		expect($out['name'])->toBe('New');
	}

	public function testTheDefaultAuthCollectionIsNotOpenedByAnotherSpellingOfItsName(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);

		$out = $this->guard->applyWrite($this->manager(), 'AUTH', 'u2', ['groups' => ['gold']]);

		expect($out['groups'])->toBe(['member']);
	}

	public function testAProfileSaveWithoutAGrantStillCannotSetThem(): void
	{
		$this->membersPolicy();

		// No authority: the member reaches their own record only through the
		// profile save.
		$out = $this->enforce('m1', 'members', 'm1', ['groups' => ['gold'], 'name' => 'New'], 'members');

		expect($out['groups'])->toBe(['member']);
		expect($out['name'])->toBe('New');
	}

	public function testABearerWithTheGrantStillCannotSetThem(): void
	{
		$this->membersPolicy();

		$out = $this->guard->applyWrite($this->manager(scopes: ['collections:write']), 'members', 'm1', ['groups' => ['gold']]);

		expect($out['groups'])->toBe(['member']);
	}

	public function testAnUpdateGrantAloneDoesNotSetThemOnCreate(): void
	{
		$this->membersPolicy(existing: null);

		$out = $this->guard->applyWrite($this->manager(['read', 'update']), 'members', 'm9', ['groups' => ['gold'], 'name' => 'New']);

		expect($out)->toBe(['name' => 'New']);
	}

	public function testACreateGrantSetsThemOnCreate(): void
	{
		$this->membersPolicy(existing: null);

		$out = $this->guard->applyWrite($this->manager(['create']), 'members', 'm9', ['groups' => ['gold'], 'active' => true, 'name' => 'New']);

		expect($out)->toBe(['groups' => ['gold'], 'active' => true, 'name' => 'New']);
	}

	public function testTheAdminGroupIsNeitherGivenNorTakenByAManager(): void
	{
		$this->membersPolicy();

		$given = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => ['gold', ' Admin ']]);
		expect($given['groups'])->toBe(['gold']);

		$this->membersPolicy(existing: ['groups' => ['admin', 'member']]);

		$taken = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => ['gold']]);
		expect($taken['groups'])->toBe(['gold', 'admin']);

		$kept = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => ['admin', 'gold']]);
		expect($kept['groups'])->toBe(['admin', 'gold']);

		$records = $this->logRecords();
		expect($records)->toHaveCount(2);
		expect($records[0]['context']['reverted'])->toBe(['groups']);
	}

	public function testTheAdminGroupIsNotGivenOnCreateEither(): void
	{
		$this->membersPolicy(existing: null);

		$out = $this->guard->applyWrite($this->manager(), 'members', 'm9', ['groups' => ['admin', 'gold']]);

		expect($out['groups'])->toBe(['gold']);
	}

	public function testGroupsThatAreNotAListAreNotTakenFromAManager(): void
	{
		$this->membersPolicy();

		$out = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => 'admin']);

		expect($out['groups'])->toBe(['member']);
	}

	public function testAFieldTheSchemaProtectsStaysAdminOnlyForAManager(): void
	{
		$this->makePolicy(
			isSuperAdmin: false,
			existing: ['groups' => ['member'], 'active' => true],
			schemaId: 'members',
			inheritFrom: ['auth'],
			definitions: ['groups' => ['protected' => true]],
		);

		$out = $this->guard->applyWrite($this->manager(), 'members', 'm1', ['groups' => ['gold'], 'active' => false]);

		expect($out['groups'])->toBe(['member']);
		expect($out['active'])->toBeFalse();
	}

	public function testAManagerMayWriteAUserFieldAsASingleProperty(): void
	{
		$this->membersPolicy();

		expect($this->guard->canWriteProperty($this->manager(), 'members', 'groups'))->toBeTrue();
		expect($this->guard->canWriteProperty($this->manager(), 'auth', 'groups'))->toBeFalse();
		expect($this->canWriteProperty('m1', 'members', 'groups'))->toBeFalse();

		// With no actor the list is for a caller nobody vouches for.
		expect($this->guard->protectedFieldsFor('members'))->toContain('groups');
		expect($this->guard->protectedFieldsFor('members', $this->manager()))->not->toContain('groups');
	}

	// ─── The default auth collection is written by admins ─────────────────

	public function testNoGrantWritesAnotherUserOfTheDefaultAuthCollection(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);
		$office = $this->manager(['read', 'create', 'update', 'delete']);

		foreach (['create', 'update', 'delete'] as $operation) {
			expect($this->guard->adminOnlyWrite($office, 'auth', $operation, 'u2'))->toBeTrue();
			expect($this->guard->groupAllows($office, 'auth', $operation, 'u2'))->toBeFalse();
		}

		foreach ([Operation::Create, Operation::Update, Operation::Delete, Operation::BulkDelete, Operation::Clone, Operation::Import] as $operation) {
			expect($this->guard->can($office, 'auth', $operation, 'u2'))->toBe(Decision::DenyAdminOnly);
		}
	}

	public function testReadingTheDefaultAuthCollectionStillFollowsTheGrant(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);

		expect($this->guard->adminOnlyWrite($this->manager(), 'auth', 'read', 'u2'))->toBeFalse();
		expect($this->guard->groupAllows($this->manager(), 'auth', 'read', 'u2'))->toBeTrue();
		expect($this->guard->groupAllows($this->manager(['create']), 'auth', 'read', 'u2'))->toBeFalse();
	}

	public function testAUserStillSavesTheirOwnRecordThereAndNothingElse(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);
		$member = $this->actor('u1');

		expect($this->guard->adminOnlyWrite($member, 'auth', 'update', 'u1'))->toBeFalse();
		expect($this->guard->groupAllows($member, 'auth', 'update', 'u1'))->toBeTrue();
		expect($this->guard->can($member, 'auth', Operation::Update, 'u1'))->toBe(Decision::Allow);

		// Their own record is theirs to save, not to delete, and no other id is theirs.
		expect($this->guard->adminOnlyWrite($member, 'auth', 'delete', 'u1'))->toBeTrue();
		expect($this->guard->adminOnlyWrite($member, 'auth', 'update', 'u2'))->toBeTrue();
		expect($this->guard->adminOnlyWrite($member, 'auth', 'update'))->toBeTrue();
	}

	public function testABearerDoesNotSaveEvenItsOwnRecordThere(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);
		$token = $this->manager(['read', 'create', 'update', 'delete'], ['cms:write']);

		expect($this->guard->adminOnlyWrite($token, 'auth', 'update', 'staff1'))->toBeTrue();
		expect($this->guard->groupAllows($token, 'auth', 'update', 'staff1'))->toBeFalse();
	}

	public function testAMemberOfAnotherAuthCollectionWithTheSameIdIsNotThatUser(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['admin']]);
		$member = $this->manager(['read', 'create', 'update', 'delete'], authCollection: 'members');

		expect($this->guard->adminOnlyWrite($member, 'auth', 'update', 'staff1'))->toBeTrue();
	}

	public function testAnotherSpellingOfTheDefaultCollectionIsAdminOnlyToo(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']]);

		expect($this->guard->adminOnlyWrite($this->manager(), 'AUTH', 'update', 'u2'))->toBeTrue();
		// Their own record under another spelling is not their own record.
		expect($this->guard->adminOnlyWrite($this->manager(), 'Auth', 'update', 'staff1'))->toBeTrue();
	}

	public function testNobodySignedInWritesThere(): void
	{
		$this->makePolicy(isSuperAdmin: false);

		expect($this->guard->adminOnlyWrite(Actor::anonymous(), 'auth', 'create'))->toBeTrue();
		expect($this->guard->adminOnlyWrite(Actor::anonymous(), 'auth', 'update', 'u2'))->toBeTrue();
	}

	public function testAdminsApiKeysAndTheSiteItselfStillWriteThere(): void
	{
		$this->makePolicy(isSuperAdmin: true, existing: ['groups' => ['member']]);

		foreach ([$this->actor('boss'), Actor::system(), Actor::apiKey('key1')] as $trusted) {
			expect($this->guard->adminOnlyWrite($trusted, 'auth', 'update', 'u2'))->toBeFalse();
			expect($this->guard->groupAllows($trusted, 'auth', 'delete', 'u2'))->toBeTrue();
		}
	}

	public function testAnotherAuthCollectionStillFollowsItsGrants(): void
	{
		$this->membersPolicy();

		expect($this->guard->adminOnlyWrite($this->manager(), 'members', 'update', 'm1'))->toBeFalse();
		expect($this->guard->groupAllows($this->manager(), 'members', 'update', 'm1'))->toBeTrue();
		expect($this->guard->can($this->manager(), 'members', Operation::Update, 'm1'))->toBe(Decision::Allow);
	}

	public function testTheRuleStandsDownWithAuthenticationOff(): void
	{
		$this->makePolicy(isSuperAdmin: false, existing: ['groups' => ['member']], authEnabled: false);

		expect($this->guard->adminOnlyWrite(Actor::anonymous(), 'auth', 'update', 'u2'))->toBeFalse();
	}

	public function testStripProtectedRemovesOnlySchemaPresentPrivilegedFields(): void
	{
		$policy = $this->makePolicy(isSuperAdmin: false);

		$out = $policy->stripProtected('auth', ['name' => 'x', 'groups' => ['admin'], 'active' => true]);

		expect($out)->toBe(['name' => 'x']);
	}

	public function testCanWritePropertyGatesPrivilegedPropsForNonAdmins(): void
	{
		expect($this->makePolicy(isSuperAdmin: false)->canWriteProperty('u1', 'auth', 'groups'))->toBeFalse();
		expect($this->makePolicy(isSuperAdmin: false)->canWriteProperty('u1', 'auth', 'name'))->toBeTrue();
		expect($this->makePolicy(isSuperAdmin: true)->canWriteProperty('admin', 'auth', 'groups'))->toBeTrue();
	}

	/**
	 * `maxLoginCount` was protected but `loginCount` — the counter it is
	 * measured against — was not, so a user at their quota could save their own
	 * profile with `loginCount: 0` and hand themselves unlimited logins.
	 * See LoginService::164 / PasskeyLoginAction::94.
	 */
	public function testANonAdminCannotResetTheirOwnLoginQuota(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['loginCount' => 5, 'maxLoginCount' => 5, 'name' => 'Old'],
		);

		$out = $policy->enforce('u1', 'auth', 'u1', ['loginCount' => 0, 'name' => 'New']);

		expect($out['loginCount'])->toBe(5);
		expect($out['name'])->toBe('New');
	}

	public function testANonAdminCannotForgeTheirAuditTrail(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['lastlogin' => '2026-01-01T00:00:00+00:00', 'created' => '2020-06-06T00:00:00+00:00'],
		);

		$out = $policy->enforce('u1', 'auth', 'u1', [
			'lastlogin' => '2026-09-04T00:00:00+00:00',
			'created'   => '1999-01-01T00:00:00+00:00',
		]);

		expect($out['lastlogin'])->toBe('2026-01-01T00:00:00+00:00');
		expect($out['created'])->toBe('2020-06-06T00:00:00+00:00');
	}

	/**
	 * A super-admin still needs to correct these by hand — e.g. clearing a
	 * login quota for a user who hit it legitimately.
	 */
	public function testASuperAdminMayStillSetTheCounterAndTimestamps(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: true,
			existing: ['loginCount' => 5, 'lastlogin' => '2026-01-01T00:00:00+00:00'],
		);

		$out = $policy->enforce('admin', 'auth', 'u1', ['loginCount' => 0, 'lastlogin' => 'now']);

		expect($out['loginCount'])->toBe(0);
		expect($out['lastlogin'])->toBe('now');
	}

	/** Public registration must not be able to seed a counter or a birth date. */
	public function testRegistrationStripsTheCounterAndTimestamps(): void
	{
		$out = $this->makePolicy(isSuperAdmin: false)->stripProtected('auth', [
			'name'       => 'x',
			'loginCount' => -100,
			'lastlogin'  => 'whenever',
			'created'    => '1999-01-01T00:00:00+00:00',
		]);

		expect($out)->toBe(['name' => 'x']);
	}

	// -----------------------------------------------------------------------
	// Schema-declared protection: `"protected": true` on any collection.
	// Same semantics as the privileged list — revert on update, strip on
	// create, log the neutralised attempt — but opt-in per property, so an
	// ordinary content collection can have an admin-only `featured` flag.
	// -----------------------------------------------------------------------

	public function testProtectedTrueRevertsOnUpdateForNonAdmin(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['featured' => false, 'title' => 'Old'],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true]],
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['featured' => true, 'title' => 'New']);

		expect($out['featured'])->toBeFalse();
		expect($out['title'])->toBe('New');
		expect($this->logRecords()[0]['context']['reverted'])->toBe(['featured']);
	}

	public function testProtectedTrueStripsOnCreateForNonAdmin(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true]],
		);

		$out = $policy->enforce('member1', 'showcase', '', ['featured' => true, 'title' => 'New']);

		expect($out)->not->toHaveKey('featured');
		expect($this->logRecords()[0]['context']['stripped'])->toBe(['featured']);
	}

	public function testProtectedTrueDoesNotBindSuperAdmin(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: true,
			existing: ['featured' => false],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true]],
		);

		$out = $policy->enforce('admin', 'showcase', 'site-1', ['featured' => true]);

		expect($out['featured'])->toBeTrue();
		expect($this->logRecords())->toBe([]);
	}

	// -----------------------------------------------------------------------
	// Forced values: `"protected": {"value": X}`. Every non-admin write sets
	// the property to X whether or not the client sent it — this is the
	// moderation rule (draft goes back to true on any member edit). It is the
	// configured behaviour rather than a neutralised attempt, so nothing is
	// logged.
	// -----------------------------------------------------------------------

	public function testForcedValueOverridesWhatANonAdminSent(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['draft' => false, 'title' => 'Old'],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['draft' => ['protected' => ['value' => true]]],
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['draft' => false, 'title' => 'New']);

		expect($out['draft'])->toBeTrue();
		expect($out['title'])->toBe('New');
		expect($this->logRecords())->toBe([]);
	}

	public function testForcedValueIsAddedToAPatchThatOmitsIt(): void
	{
		// An admin approved the site (draft: false). The member patches only the
		// title. The patch must still carry draft: true, or the approval survives
		// an edit nobody re-reviewed.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['draft' => false, 'title' => 'Approved'],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['draft' => ['protected' => ['value' => true]]],
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['title' => 'Edited']);

		expect($out)->toBe(['title' => 'Edited', 'draft' => true]);
	}

	public function testForcedValueIsSetOnCreate(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['draft' => ['protected' => ['value' => true]]],
		);

		$out = $policy->enforce('member1', 'showcase', '', ['title' => 'New', 'draft' => false]);

		expect($out['draft'])->toBeTrue();
	}

	public function testForcedValueMayBeAnyJsonValue(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['status' => ['protected' => ['value' => 'pending']]],
		);

		$out = $policy->enforce('member1', 'showcase', '', ['title' => 'New']);

		expect($out['status'])->toBe('pending');
	}

	public function testForcedValueDoesNotBindSuperAdmin(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: true,
			existing: ['draft' => true],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['draft' => ['protected' => ['value' => true]]],
		);

		$out = $policy->enforce('admin', 'showcase', 'site-1', ['draft' => false]);

		expect($out['draft'])->toBeFalse();
	}

	public function testInvalidProtectedShapeIsIgnoredAtRuntime(): void
	{
		// "protected": "yes" is a lint error, not a runtime one. The property
		// behaves as unprotected rather than taking the site down.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['featured' => false],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => 'yes'], 'rank' => ['protected' => ['default' => 1]]],
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['featured' => true, 'rank' => 5]);

		expect($out)->toBe(['featured' => true, 'rank' => 5]);
	}

	// -----------------------------------------------------------------------
	// Owner stamping. The collection's ownerProperty is protected by being
	// named: set to the actor on create, reverted on update, never writable
	// through the property routes.
	// -----------------------------------------------------------------------

	public function testOwnerIsStampedWithTheActorOnCreate(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('member1', 'showcase', '', ['title' => 'New', 'owner' => 'someone-else']);

		expect($out['owner'])->toBe('member1');
		expect($this->logRecords())->toBe([]);
	}

	public function testOwnerIsStampedWhenTheClientDidNotSendIt(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('member1', 'showcase', '', ['title' => 'New']);

		expect($out['owner'])->toBe('member1');
	}

	public function testRefusesToStampAnUnresolvedOwner(): void
	{
		// Safety net behind the access middleware: with the collection record
		// unreadable there is no owner property to stamp.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: OwnerPropertyResolver::UNRESOLVED,
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Collection "showcase" settings could not be read; refusing to write an owned object.');

		$policy->enforce('member1', 'showcase', '', ['title' => 'New']);
	}

	public function testAnonymousCreateStoresAnEmptyOwner(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('', 'showcase', '', ['title' => 'New', 'owner' => 'forged']);

		expect($out['owner'])->toBe('');
	}

	public function testOwnerIsRevertedOnUpdate(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['owner' => 'member1', 'title' => 'Old'],
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['owner' => 'member2', 'title' => 'New']);

		expect($out['owner'])->toBe('member1');
		expect($this->logRecords()[0]['context']['reverted'])->toBe(['owner']);
	}

	public function testListOwnerIsStampedWithTheActorAsAListOnCreate(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['owner' => ['type' => 'array', 'items' => ['type' => 'string']]],
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('alex', 'showcase', '', ['title' => 'New', 'owner' => ['alex', 'someone-else']]);

		expect($out['owner'])->toBe(['alex']);
	}

	public function testARefDeclaredListOwnerIsStampedAsAList(): void
	{
		// The usual list declaration: a $ref to list.json with no `type`.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['owner' => ['$ref' => 'https://www.totalcms.co/schemas/properties/list.json', 'field' => 'list']],
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('alex', 'showcase', '', ['title' => 'New']);

		expect($out['owner'])->toBe(['alex']);
	}

	public function testAnonymousCreateStoresAnEmptyListOwner(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['owner' => ['type' => 'array']],
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('', 'showcase', '', ['title' => 'New', 'owner' => ['forged']]);

		expect($out['owner'])->toBe([]);
	}

	public function testCreateByAnOutsiderOfTheOwnerCollectionStoresAnEmptyOwner(): void
	{
		// alex logged in at the plain /admin/login route: the default auth
		// collection `auth`, not the owner collection `members`.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
			ownerCollection: 'members',
		);

		expect($policy->enforce('alex', 'showcase', '', ['title' => 'New', 'owner' => 'alex'])['owner'])->toBe('');
		expect($policy->enforce('alex', 'showcase', '', ['title' => 'New'], 'partners')['owner'])->toBe('');
	}

	public function testCreateByAnOutsiderStoresAnEmptyListOwner(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['owner' => ['type' => 'array']],
			ownerProperty: 'owner',
			ownerCollection: 'members',
		);

		$out = $policy->enforce('alex', 'showcase', '', ['title' => 'New', 'owner' => ['alex']], 'partners');

		expect($out['owner'])->toBe([]);
	}

	public function testCreateByAMemberOfTheOwnerCollectionStampsTheActor(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
			ownerCollection: 'members',
		);

		$out = $policy->enforce('alex', 'showcase', '', ['title' => 'New'], 'members');

		expect($out['owner'])->toBe('alex');
	}

	public function testOwnerCollectionMatchesTheDefaultAuthCollectionForAnEmptyActorCollection(): void
	{
		// The test config's default auth collection is `auth`.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
			ownerCollection: 'auth',
		);

		expect($policy->enforce('alex', 'showcase', '', ['title' => 'New'])['owner'])->toBe('alex');
	}

	public function testUpdateByAnOutsiderStillRevertsTheOwner(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['owner' => 'member1', 'title' => 'Old'],
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
			ownerCollection: 'members',
		);

		$out = $policy->enforce('alex', 'showcase', 'site-1', ['owner' => 'alex', 'title' => 'New'], 'partners');

		expect($out['owner'])->toBe('member1');
	}

	public function testAPutThatLeavesOutTheOwnerAndProtectedFieldsKeepsThem(): void
	{
		// A front-end edit form PUTs only the fields it shows. Without the
		// stored values put back, the save cleared the owner stamp and every
		// protected field the form did not include.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['owner' => 'member1', 'featured' => true, 'title' => 'Old'],
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true]],
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('member1', 'showcase', 'site-1', ['title' => 'New']);

		expect($out['owner'])->toBe('member1');
		expect($out['featured'])->toBeTrue();
		expect($out['title'])->toBe('New');
		expect($this->logRecords())->toBe([]);
	}

	public function testListOwnerIsRevertedOnUpdateByAMember(): void
	{
		// Only admins and API keys change the owner list: a co-owner's edit to
		// it is reverted to the stored list, exactly as for a string owner.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['owner' => ['alex', 'sam'], 'title' => 'Old'],
			props: ['id', 'title'],
			schemaId: 'showcase',
			definitions: ['owner' => ['type' => 'array']],
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('sam', 'showcase', 'site-1', ['owner' => ['sam', 'kim'], 'title' => 'New']);

		expect($out['owner'])->toBe(['alex', 'sam']);
		expect($out['title'])->toBe('New');
		expect($this->logRecords()[0]['context']['reverted'])->toBe(['owner']);
	}

	public function testSuperAdminMayReassignTheOwner(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: true,
			existing: ['owner' => 'member1'],
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			ownerProperty: 'owner',
		);

		$out = $policy->enforce('admin', 'showcase', 'site-1', ['owner' => 'member2']);

		expect($out['owner'])->toBe('member2');
	}

	public function testProtectedFieldsForListsEveryKindOfProtection(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true], 'draft' => ['protected' => ['value' => true]]],
			ownerProperty: 'owner',
		);

		expect($policy->protectedFieldsFor('showcase'))->toEqualCanonicalizing(['featured', 'draft', 'owner']);
	}

	public function testCanWritePropertyDeniesForcedAndOwnerPropertiesForNonAdmins(): void
	{
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			props: ['id', 'title', 'owner'],
			schemaId: 'showcase',
			definitions: ['featured' => ['protected' => true], 'draft' => ['protected' => ['value' => true]]],
			ownerProperty: 'owner',
		);

		expect($policy->canWriteProperty('member1', 'showcase', 'featured'))->toBeFalse();
		expect($policy->canWriteProperty('member1', 'showcase', 'draft'))->toBeFalse();
		expect($policy->canWriteProperty('member1', 'showcase', 'owner'))->toBeFalse();
		expect($policy->canWriteProperty('member1', 'showcase', 'title'))->toBeTrue();
	}

	public function testPrivilegedListStillAppliesOnlyToAuthSchemas(): void
	{
		// `groups` on a content schema stays writable unless the schema says
		// `protected` — the auth privileged list must not leak to other schemas
		// now that the policy reads every collection.
		$policy = $this->makePolicy(
			isSuperAdmin: false,
			existing: ['groups' => ['x']],
			props: ['id', 'groups'],
			schemaId: 'teams',
		);

		$out = $policy->enforce('member1', 'teams', 't-1', ['groups' => ['y']]);

		expect($out['groups'])->toBe(['y']);
	}

	public function testEvaluatesTheRulesForACollectionOncePerRequest(): void
	{
		$schema             = new SchemaData();
		$schema->id         = 'notes';
		$schema->properties = ['title' => [], 'draft' => ['protected' => true]];

		$fetcher = $this->createMock(SchemaFetcher::class);
		$fetcher->expects($this->exactly(2))->method('fetchSchemaForCollection')->with('c')->willReturn($schema);

		$policy = $this->makePolicy(isSuperAdmin: false, schemaFetcher: $fetcher);

		$policy->protectedFieldsFor('c');
		$policy->protectedFieldsFor('c');
		$this->assertFalse($policy->canWriteProperty('u1', 'c', 'draft'));

		$policy->forgetRules();
		$policy->protectedFieldsFor('c');
	}

	// ─── readScope ─────────────────────────────────────────────────────────

	private function member(string $id, bool $grantsRead, string $collection = 'auth'): Actor
	{
		$groups = $grantsRead ? [new AccessGroupData([
			'id'          => 'members',
			'permissions' => ['collections' => ['operations' => ['read'], 'all' => false, 'allowed' => ['showcase']]],
		])] : [];

		return new Actor(ActorKind::Member, $id, $collection, new UserAuthority(isAdmin: false, groups: $groups));
	}

	public function testALimitedKeyReachesOnlyItsCollections(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner');
		$key = Actor::apiKey('k1', ApiKeyGrants::authority(new ApiKeyData([
			'id'     => 'k1', 'name' => 'Blog', 'key' => 'tcms_k1', 'created' => '2026-01-01T00:00:00Z',
			'scopes' => ['methods' => ['GET', 'PUT'], 'paths' => ['/mcp', '/collections/showcase']],
		])));

		$this->assertTrue($this->guard->groupAllows($key, 'showcase', 'update'));
		$this->assertFalse($this->guard->groupAllows($key, 'auth', 'read'));
		$this->assertTrue($this->guard->readScope($key, 'showcase')->isAll());
		$this->assertEquals(ReadScope::none(), $this->guard->readScope($key, 'auth'));
		$this->assertEquals(ReadScope::publishedOnly(), $this->guard->readScope($key, 'auth', publicRead: true));
	}

	// REST checks a key's paths itself and builds the actor with no grants:
	// the guard must not then refuse it for having no groups.
	public function testAnUnlimitedKeyReachesEveryCollection(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner');
		$key = Actor::apiKey('k1');

		$this->assertTrue($this->guard->groupAllows($key, 'showcase', 'update'));
		$this->assertTrue($this->guard->groupAllows($key, 'auth', 'delete'));
		$this->assertTrue($this->guard->groupAllows($key, '', 'create'));
	}

	public function testReadScopeIsEverythingForATrustedActor(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner');

		$this->assertTrue($this->guard->readScope(Actor::system(), 'showcase')->isAll());
		$this->assertTrue($this->guard->readScope(Actor::apiKey('k1'), 'showcase')->isAll());
	}

	public function testReadScopeWithoutAGrantIsPublishedOnlyWhenPublicElseNothing(): void
	{
		$this->makePolicy(false);

		$this->assertEquals(ReadScope::publishedOnly(), $this->guard->readScope(Actor::anonymous(), 'showcase', publicRead: true));
		$this->assertEquals(ReadScope::none(), $this->guard->readScope($this->member('alex', false), 'showcase'));
	}

	public function testReadScopeIsEverythingForAGrantOnAnUnownedCollection(): void
	{
		$this->makePolicy(false);

		$this->assertTrue($this->guard->readScope($this->member('alex', true), 'showcase')->isAll());
	}

	public function testReadScopeOnAnOwnedCollectionIsOwnPlusPublishedWhenPublic(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner');

		$scope = $this->guard->readScope($this->member('alex', true), 'showcase', publicRead: true);

		$this->assertEquals(new ReadScope(new OwnerScope('owner', 'alex'), published: true, drafts: false), $scope);
	}

	public function testReadScopeOnAnOwnedCollectionIsOwnOnlyWhenNotPublic(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner');

		$scope = $this->guard->readScope($this->member('alex', true), 'showcase');

		$this->assertEquals(new ReadScope(new OwnerScope('owner', 'alex'), published: false, drafts: false), $scope);
	}

	public function testReadScopeTreatsAnOutsiderOrAnUnresolvedOwnerAsNoGrant(): void
	{
		$this->makePolicy(false, ownerProperty: 'owner', ownerCollection: 'users');
		$this->assertEquals(ReadScope::publishedOnly(), $this->guard->readScope($this->member('alex', true, 'auth'), 'showcase', publicRead: true));
		$this->assertEquals(new ReadScope(new OwnerScope('owner', 'alex'), published: false, drafts: false), $this->guard->readScope($this->member('alex', true, 'users'), 'showcase'));

		$this->makePolicy(false, ownerProperty: OwnerPropertyResolver::UNRESOLVED);
		$this->assertEquals(ReadScope::none(), $this->guard->readScope($this->member('alex', true), 'showcase'));
	}

	public function testReadScopeIgnoresTheAuthSwitch(): void
	{
		// MCP authenticates its own callers, so an anonymous MCP read must stay
		// draft-free on an install that turned site authentication off.
		$this->makePolicy(false, authEnabled: false);

		$this->assertEquals(ReadScope::publishedOnly(), $this->guard->readScope(Actor::anonymous(), 'showcase', publicRead: true));
	}
}
