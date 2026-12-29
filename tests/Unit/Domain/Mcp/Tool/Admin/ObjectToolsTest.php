<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mcp\Tool\Admin;

use Illuminate\Support\Collection;
use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use TotalCMS\Domain\Auth\Access\Data\Decision;
use TotalCMS\Domain\Auth\Access\Data\Operation;
use TotalCMS\Domain\Auth\Access\Data\UserAuthority;
use TotalCMS\Domain\Auth\Access\Service\AccessGuard;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\OwnerPropertyResolver;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Tool\Admin\ObjectTools;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectPatcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

#[AllowMockObjectsWithoutExpectations]
final class ObjectToolsTest extends TestCase
{
	private MockObject $saver;
	private MockObject $patcher;
	private MockObject $schemaFetcher;
	private MockObject $objectFetcher;
	private Stub $collectionFetcher;
	private Stub $personaContext;
	private Stub $schemaResolver;
	private ObjectTools $tool;

	// Final review fix (Critical #1/#1b) test knobs. schemaResolver/
	// collectionFetcher are configured ONCE in setUp() via willReturnCallback
	// reading these properties — PHPUnit resolves stacked `->method(x)->
	// willReturn(y)` calls on the SAME method in REGISTRATION order (first
	// match wins), so a later `->method('isAccessibleTo')->willReturn(false)`
	// inside an individual test would silently lose to setUp()'s default and
	// never take effect. Mutating these properties from within a test is the
	// reliable way to change a mock's behavior after setUp() has run.
	private bool $exposureAccessible = true;

	private bool $collectionExists = true;

	/** Whether objectFetcher->existsObject() finds the object (see note above). */
	private bool $objectExists = true;

	/** @var list<string> */
	private array $hiddenProperties = [];

	/** The persona PersonaContext::current() reports (see note above). */
	private McpPersona $persona = McpPersona::ADMIN;

	/** Whether the collection exposedCollection() returns is owned (ownerProperty set). */
	private bool $owned = false;

	/** The request's actor: the system for the admin-persona tests. */
	private ActorContext $actors;

	protected function setUp(): void
	{
		$this->saver         = $this->createMock(ObjectSaver::class);
		$this->patcher       = $this->createMock(ObjectPatcher::class);
		$this->schemaFetcher = $this->createMock(SchemaFetcher::class);
		$this->objectFetcher = $this->createMock(ObjectFetcher::class);
		$this->objectFetcher->method('existsObject')
			->willReturnCallback(fn (): bool => $this->objectExists);
		$this->actors = systemActors();

		// Final review fix (Critical #1/#1b): requireExposed()/stripNonExposed()
		// deps. Default every test to the "wide open, nothing hidden" shape —
		// ADMIN persona, collection resolves, exposure check passes, nothing
		// stripped — so the pre-existing tests below (which exercise binary-field
		// handling / error translation, not the exposure gate itself) keep
		// behaving exactly as before. The exposure-gate / stripping tests below
		// flip the knob properties above to exercise the gate/stripping directly.
		$this->collectionFetcher = $this->createStub(CollectionFetcher::class);
		$this->collectionFetcher->method('fetchCollection')
			->willReturnCallback(fn (): ?CollectionData => $this->collectionExists ? new CollectionData() : null);
		$this->personaContext = $this->createStub(PersonaContext::class);
		$this->personaContext->method('current')->willReturnCallback(fn (): McpPersona => $this->persona);
		$this->personaContext->method('exposedCollection')->willReturnCallback(function (string $collection, string $hint = 'query'): CollectionData {
			if (!$this->collectionExists) {
				throw new ToolCallException(sprintf('Collection "%s" not found. Use list_collections to see available collections.', $collection));
			}
			if (!$this->exposureAccessible) {
				throw new ToolCallException(sprintf('Collection "%s" is not available to the current caller. Use list_collections to see what you can %s.', $collection, $hint));
			}

			$collectionData = new CollectionData();
			if ($this->owned) {
				$collectionData->ownerProperty = 'owner';
			}

			return $collectionData;
		});
		// The owner check runs for real: the guard over the stubbed fetchers,
		// for whichever actor the test signed in.
		$guard = $this->guard();
		$this->personaContext->method('mayChangeObject')->willReturnCallback(
			fn (string $collection, string $id): bool => $guard->ownerDecision($this->actors->current(), $collection, Operation::Update, $id) === Decision::Allow,
		);
		$this->schemaResolver = $this->createStub(McpSchemaResolver::class);
		$this->schemaResolver->method('forCollection')->willReturnCallback(
			static fn (CollectionData $c): array => ['access' => 'authenticated', 'owned' => $c->ownerProperty !== '', 'description' => null, 'resource' => false, 'titleProperty' => ''],
		);
		$this->schemaResolver->method('isAccessibleTo')
			->willReturnCallback(fn (): bool => $this->exposureAccessible);
		$this->schemaResolver->method('nonExposedProperties')
			->willReturnCallback(fn (): array => $this->hiddenProperties);

		$this->tool = new ObjectTools(
			$this->saver,
			$this->patcher,
			$this->schemaFetcher,
			$this->objectFetcher,
			$this->personaContext,
			$this->schemaResolver,
		);
	}

	/**
	 * The fetcher returns $stored for every object.
	 *
	 * @param array<string,mixed> $stored
	 */
	private function storedObject(array $stored): void
	{
		$obj = $this->createStub(ObjectData::class);
		$obj->method('toArray')->willReturn($stored);
		$this->objectFetcher->method('fetchObject')->willReturn($obj);
	}

	/**
	 * Patch $edit into a `media` field of $type whose stored value is
	 * $stored; returns what reached the patcher for that field.
	 *
	 * @param array<mixed> $stored
	 * @param array<mixed> $edit
	 *
	 * @return array<mixed>
	 */
	private function patchMedia(string $type, array $stored, array $edit): array
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema(['id' => ['field' => 'id'], 'media' => ['field' => $type]]));
		$this->storedObject(['id' => 'home', 'media' => $stored]);

		$written = [];
		$this->patcher->method('patchObject')->willReturnCallback(function (string $c, string $id, array $data) use (&$written): ObjectData {
			$written = $data['media'] ?? [];

			return $this->blogObject('home');
		});

		$this->tool->patchHandler(collection: 'blog', id: 'home', data: ['media' => $edit]);

		return $written;
	}

	/** Every object the fetcher returns is owned by $owner. */
	private function storedObjectsOwnedBy(string $owner): void
	{
		$this->objectFetcher->method('fetchObject')->willReturnCallback(function (string $collection, string $id) use ($owner): ObjectData {
			$obj = $this->createStub(ObjectData::class);
			$obj->method('toArray')->willReturn(['id' => $id, 'owner' => $owner]);

			return $obj;
		});
	}

	/** Sign in as a member whose groups grant every collection operation. */
	private function actAsMember(string $userId): void
	{
		$this->persona = McpPersona::AUTHENTICATED;
		$this->actors->set(new Actor(ActorKind::Member, $userId, 'auth', new UserAuthority(isAdmin: false, groups: []), ['cms:write']));
	}

	/**
	 * The guard runs for real over the same stubbed schemaFetcher the handlers
	 * read: a schema with a `protected` property makes the collection protected.
	 */
	private function guard(): AccessGuard
	{
		$loggerFactory = $this->createStub(LoggerFactory::class);
		$loggerFactory->method('channelLogger')->willReturn(new NullLogger());
		$owners = $this->createStub(OwnerPropertyResolver::class);
		$owners->method('resolve')->willReturnCallback(fn (): string => $this->owned ? 'owner' : '');
		$owners->method('isOutsider')->willReturn(false);
		$config       = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->auth = ['enable' => true, 'collection' => 'auth'];

		return new AccessGuard(
			$this->schemaFetcher,
			$this->objectFetcher,
			$owners,
			$config,
			$loggerFactory,
		);
	}

	private function protectedSchema(): SchemaData
	{
		return $this->schema([
			'id'    => ['field' => 'id'],
			'title' => ['field' => 'text'],
			'draft' => ['field' => 'toggle', 'protected' => ['value' => true]],
		]);
	}

	/**
	 * @param array<string,array<string,mixed>> $properties
	 */
	private function schema(array $properties): SchemaData
	{
		$schema             = new SchemaData();
		$schema->id         = 'blog';
		$schema->properties = $properties;

		return $schema;
	}

	private function textOnlySchema(): SchemaData
	{
		// What a sync-friendly content schema looks like — every field is
		// either a primitive or a string. No image/file/gallery/depot, so
		// the tools accept it.
		return $this->schema([
			'id'      => ['field' => 'id'],
			'title'   => ['field' => 'text'],
			'body'    => ['field' => 'markdown'],
			'status'  => ['field' => 'select'],
			'draft'   => ['field' => 'toggle'],
		]);
	}

	private function blogObject(string $id): ObjectData
	{
		// Real ObjectData has a Collection of PropertyData, but the handlers
		// only call ->toArray() on the result. Stub a minimal instance that
		// satisfies that contract without dragging in PropertyData factories.
		$obj             = $this->createStub(ObjectData::class);
		$obj->id         = $id;
		$obj->properties = new Collection();
		$obj->method('toArray')->willReturn(['id' => $id]);

		return $obj;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function objectWith(string $id, array $data): ObjectData
	{
		$obj             = $this->createStub(ObjectData::class);
		$obj->id         = $id;
		$obj->properties = new Collection();
		$obj->method('toArray')->willReturn(['id' => $id] + $data);

		return $obj;
	}

	// ─── Registration ────────────────────────────────────────────────────────

	public function testRegisterAddsAllThreeToolsWithAdminAccess(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$create = $registry->get('create_object');
		$update = $registry->get('update_object');
		$patch  = $registry->get('patch_object');

		$this->assertNotNull($create);
		$this->assertNotNull($update);
		$this->assertNotNull($patch);
		$this->assertSame('admin', $create->access);
		$this->assertSame('admin', $update->access);
		$this->assertSame('admin', $patch->access);
	}

	/**
	 * Task 8 fix round, Important #4: pin the exact ToolRequirement triple
	 * each write tool declares — nothing previously asserted these, so a
	 * wrong domain string or flipped operation would silently deny-all and
	 * every other test would still pass.
	 */
	public function testWriteToolsDeclareTheExpectedRequirementTriple(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$expected = [
			'create_object' => ['objects', 'create', 'collection'],
			'update_object' => ['objects', 'update', 'collection'],
			// patch is update semantics (existing object, subset write).
			'patch_object'  => ['objects', 'update', 'collection'],
		];

		foreach ($expected as $name => [$domain, $operation, $collectionArg]) {
			$requires = $registry->get($name)->requires;
			$this->assertNotNull($requires, "Tool $name should declare a ToolRequirement");
			$this->assertSame($domain, $requires->domain, "Tool $name requirement domain");
			$this->assertSame($operation, $requires->operation, "Tool $name requirement operation");
			$this->assertSame($collectionArg, $requires->collectionArg, "Tool $name requirement collectionArg");
		}
	}

	public function testUpdateIsAnnotatedIdempotent(): void
	{
		// update_object: same payload twice produces the same end state.
		// create_object errors on the second call (id already exists), so it
		// is NOT idempotent. Annotation hints back this distinction.
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$createAnn = $registry->get('create_object')->annotations;
		$updateAnn = $registry->get('update_object')->annotations;

		$this->assertNotNull($createAnn);
		$this->assertNotNull($updateAnn);
		$this->assertFalse($createAnn->idempotentHint);
		$this->assertTrue($updateAnn->idempotentHint);
		// Neither tool is destructive — they don't remove anything.
		$this->assertFalse($createAnn->destructiveHint);
		$this->assertFalse($updateAnn->destructiveHint);
	}

	// ─── create_object happy paths ───────────────────────────────────────────

	public function testCreateDispatchesToSaverAndReturnsObjectArray(): void
	{
		$this->schemaFetcher->expects($this->atLeastOnce())->method('fetchSchemaForCollection')
			->with('blog')
			->willReturn($this->textOnlySchema());

		$saved = $this->blogObject('my-first-post');
		$this->saver->expects($this->once())
			->method('saveObject')
			->with('blog', $this->callback(static fn (array $data): bool => ($data['title'] ?? '') === 'My First Post'))
			->willReturn($saved);

		$result = $this->tool->createHandler(
			collection: 'blog',
			data: ['title' => 'My First Post', 'body' => '# Hello'],
		);

		$this->assertSame(['id' => 'my-first-post'], $result);
	}

	public function testCreateStampsExplicitIdIntoPayload(): void
	{
		// When the caller passes `id`, the tool merges it into the payload so
		// the factory uses it instead of running autogen. Without this stamp
		// the LLM's explicit choice would be silently overridden.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->saver->expects($this->once())
			->method('saveObject')
			->with('blog', $this->callback(static fn (array $data): bool => ($data['id'] ?? '') === 'custom-slug'))
			->willReturn($this->blogObject('custom-slug'));

		$this->tool->createHandler(
			collection: 'blog',
			data: ['title' => 'Hi'],
			id: 'custom-slug',
		);
	}

	// ─── create_object binary fields (payload-level) ─────────────────────────

	public function testCreateSucceedsWhenBinaryFieldExistsButIsOmitted(): void
	{
		// The schema has a top-level image field, but the payload doesn't set
		// it. The tool must write the text content and leave the image unset —
		// not refuse the whole collection.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'title'     => ['field' => 'text'],
				'thumbnail' => ['field' => 'image'],
			]));

		$this->saver->expects($this->once())
			->method('saveObject')
			->with('blog', $this->callback(static fn (array $data): bool => ($data['title'] ?? '') === 'Home'
					&& !array_key_exists('thumbnail', $data)))
			->willReturn($this->blogObject('home'));

		$result = $this->tool->createHandler(collection: 'blog', data: ['title' => 'Home']);

		$this->assertSame(['id' => 'home'], $result);
	}

	public function testCreateStripsEmptyBinaryEchoFromPayload(): void
	{
		// An agent that echoes a blank binary field back (thumbnail: "") is
		// allowed — the empty value is treated as "not writing" and stripped
		// before it reaches the saver.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'title'     => ['field' => 'text'],
				'thumbnail' => ['field' => 'image'],
			]));

		$this->saver->expects($this->once())
			->method('saveObject')
			->with('blog', $this->callback(static fn (array $data): bool => !array_key_exists('thumbnail', $data)))
			->willReturn($this->blogObject('home'));

		$this->tool->createHandler(collection: 'blog', data: ['title' => 'Home', 'thumbnail' => '']);
	}

	public function testCreateRefusesWhenPayloadSetsBinaryFields(): void
	{
		// When the payload actually puts values into binary fields, refuse and
		// name every offender in one error so the agent learns what to drop.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'       => ['field' => 'id'],
				'cover'    => ['field' => 'image'],
				'attached' => ['field' => 'file'],
				'pics'     => ['field' => 'gallery'],
			]));

		$this->saver->expects($this->never())->method('saveObject');

		try {
			$this->tool->createHandler(collection: 'asset-heavy', data: [
				'cover'    => 'photo.jpg',
				'attached' => 'doc.pdf',
				'pics'     => ['a.jpg'],
			]);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$msg = $e->getMessage();
			$this->assertStringContainsString('cover', $msg);
			$this->assertStringContainsString('attached', $msg);
			$this->assertStringContainsString('pics', $msg);
		}
	}

	// ─── create_object video fields (nested poster, payload-level) ───────────

	public function testCreateSucceedsWhenVideoFieldOnlySetsUrl(): void
	{
		// Writing `url` into a video field is fine — the save pipeline
		// (PropertyDataProcessor) resolves provider/thumbnail/etc from it.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$this->saver->expects($this->once())
			->method('saveObject')
			->with('clips', $this->callback(
				static fn (array $data): bool => ($data['promo']['url'] ?? '') === 'https://youtu.be/abc123',
			))
			->willReturn($this->blogObject('one'));

		$result = $this->tool->createHandler(collection: 'clips', data: [
			'promo' => ['url' => 'https://youtu.be/abc123'],
		]);

		$this->assertSame(['id' => 'one'], $result);
	}

	public function testCreateRefusesWhenVideoFieldPayloadSetsPoster(): void
	{
		// A video field's `poster` is an image upload, same reasoning as the
		// top-level binary fields above, just nested one level deeper.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$this->saver->expects($this->never())->method('saveObject');

		try {
			$this->tool->createHandler(collection: 'clips', data: [
				'promo' => ['url' => 'https://youtu.be/abc123', 'poster' => 'poster.jpg'],
			]);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('promo.poster', $e->getMessage());
		}
	}

	public function testCreateAllowsVideoFieldWithEmptyPosterEcho(): void
	{
		// An empty poster echo ('' / null / []) is treated as "not writing
		// it" — same convention as the top-level binary-field check.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$this->saver->expects($this->once())->method('saveObject')->willReturn($this->blogObject('one'));

		$this->tool->createHandler(collection: 'clips', data: [
			'promo' => ['url' => 'https://youtu.be/abc123', 'poster' => ''],
		]);
	}

	public function testUpdateRefusesWhenVideoFieldPayloadSetsPoster(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->updateHandler(collection: 'clips', id: 'one', data: [
				'promo' => ['url' => 'https://youtu.be/abc123', 'poster' => ['name' => 'poster.jpg']],
			]);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('promo.poster', $e->getMessage());
		}
	}

	public function testPatchRefusesWhenVideoFieldPayloadSetsPoster(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->patchHandler(collection: 'clips', id: 'one', data: [
				'promo' => ['poster' => ['name' => 'poster.jpg']],
			]);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('promo.poster', $e->getMessage());
		}
	}

	public function testCreateRefusesWhenVideoFieldDeclaredByTypeOnlyPayloadSetsPoster(): void
	{
		// PropertyFactory / PropertyDefinition::extractSchemaRef() also treat
		// `"type": "video"` (no `field` key) as a video property — the MCP
		// guard must key on the same union, not `field` alone.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['type' => 'video'],
			]));

		$this->saver->expects($this->never())->method('saveObject');

		try {
			$this->tool->createHandler(collection: 'clips', data: [
				'promo' => ['url' => 'https://youtu.be/abc123', 'poster' => ['name' => 'poster.jpg']],
			]);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('promo.poster', $e->getMessage());
		}
	}

	// ─── update/patch_object video poster preservation (final review fix #3) ─
	//
	// A video property's `poster` lives one level below the top-level binary
	// fields, and the merge replaces the whole video value. Writing only
	// `{promo: {url: '...'}}` (the only key an MCP write is allowed to set)
	// must not drop an existing uploaded poster.

	public function testUpdatePreservesExistingVideoPosterWhenPayloadOmitsIt(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$existingPoster = ['name' => 'poster.jpg', 'size' => 12345, 'mime' => 'image/jpeg'];
		$this->objectFetcher->expects($this->atLeastOnce())->method('fetchObject')
			->with('clips', 'one')
			->willReturn($this->objectWith('one', [
				'promo' => ['url' => 'https://youtu.be/old', 'poster' => $existingPoster],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'clips',
				'one',
				$this->callback(static fn (array $data): bool => ($data['promo']['url'] ?? '') === 'https://youtu.be/new'
						&& ($data['promo']['poster'] ?? null) === $existingPoster),
			)
			->willReturn($this->blogObject('one'));

		$this->tool->updateHandler(collection: 'clips', id: 'one', data: [
			'promo' => ['url' => 'https://youtu.be/new'],
		]);
	}

	public function testPatchPreservesExistingVideoPosterWhenPayloadOmitsIt(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$existingPoster = ['name' => 'poster.jpg', 'size' => 12345, 'mime' => 'image/jpeg'];
		$this->objectFetcher->expects($this->atLeastOnce())->method('fetchObject')
			->with('clips', 'one')
			->willReturn($this->objectWith('one', [
				'promo' => ['url' => 'https://youtu.be/old', 'poster' => $existingPoster],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'clips',
				'one',
				$this->callback(static fn (array $data): bool => ($data['promo']['url'] ?? '') === 'https://youtu.be/new'
						&& ($data['promo']['poster'] ?? null) === $existingPoster),
			)
			->willReturn($this->blogObject('one'));

		$this->tool->patchHandler(collection: 'clips', id: 'one', data: [
			'promo' => ['url' => 'https://youtu.be/new'],
		]);
	}

	// Final review follow-up (Residual #2): a `poster` key that IS present
	// but empty (null / []) passes refuseIfPayloadWritesVideoPoster()'s
	// emptiness check (it isn't a real write) but must still be treated like
	// an absent key here — otherwise it reaches the patcher verbatim
	// and wipes the stored poster instead of leaving it untouched.

	public function testUpdatePreservesExistingVideoPosterWhenPayloadSendsAnExplicitNullPoster(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$existingPoster = ['name' => 'poster.jpg', 'size' => 12345, 'mime' => 'image/jpeg'];
		$this->objectFetcher->expects($this->atLeastOnce())->method('fetchObject')
			->with('clips', 'one')
			->willReturn($this->objectWith('one', [
				'promo' => ['url' => 'https://youtu.be/old', 'poster' => $existingPoster],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'clips',
				'one',
				$this->callback(static fn (array $data): bool => ($data['promo']['poster'] ?? 'MISSING') === $existingPoster),
			)
			->willReturn($this->blogObject('one'));

		$this->tool->updateHandler(collection: 'clips', id: 'one', data: [
			'promo' => ['url' => 'https://youtu.be/new', 'poster' => null],
		]);
	}

	public function testPatchPreservesExistingVideoPosterWhenPayloadSendsAnEmptyArrayPoster(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'    => ['field' => 'id'],
				'promo' => ['field' => 'video'],
			]));

		$existingPoster = ['name' => 'poster.jpg', 'size' => 12345, 'mime' => 'image/jpeg'];
		$this->objectFetcher->expects($this->atLeastOnce())->method('fetchObject')
			->with('clips', 'one')
			->willReturn($this->objectWith('one', [
				'promo' => ['url' => 'https://youtu.be/old', 'poster' => $existingPoster],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'clips',
				'one',
				$this->callback(static fn (array $data): bool => ($data['promo']['poster'] ?? 'MISSING') === $existingPoster),
			)
			->willReturn($this->blogObject('one'));

		$this->tool->patchHandler(collection: 'clips', id: 'one', data: [
			'promo' => ['url' => 'https://youtu.be/new', 'poster' => []],
		]);
	}

	public function testUpdateDoesNotFetchExistingObjectWhenNoVideoPropertyIsPresent(): void
	{
		// Guard against a needless extra fetchObject() call on every plain
		// update when the schema has no video field at all.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->objectFetcher->expects($this->never())->method('fetchObject');
		$this->patcher->method('patchObject')->willReturn($this->blogObject('my-post'));

		$this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'New']);
	}

	public function testCreateMissingCollectionSurfacesDiscoveryHint(): void
	{
		// SchemaFetcher throws UnexpectedValueException for unknown
		// collections. The tool should translate it to a hint pointing at
		// list_collections instead of leaking the raw exception text.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willThrowException(new \UnexpectedValueException('Collection for Schema not found: nope'));

		try {
			$this->tool->createHandler(collection: 'nope', data: []);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('nope', $e->getMessage());
			$this->assertStringContainsString('list_collections', $e->getMessage());
		}
	}

	public function testCreateConvertsDuplicateIdToToolError(): void
	{
		// ObjectSaver throws DomainException when an object with the same
		// id already exists. Should bubble out as a ToolCallException so
		// the SDK surfaces it cleanly.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->saver->method('saveObject')
			->willThrowException(new \DomainException('Object with id my-post already exists in blog'));

		try {
			$this->tool->createHandler(collection: 'blog', data: ['title' => 'Dup'], id: 'my-post');
			$this->fail('Expected ToolCallException for duplicate id.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('blog', $e->getMessage());
			$this->assertStringContainsString('exists', strtolower($e->getMessage()));
		}
	}

	// ─── update_object ───────────────────────────────────────────────────────
	// update_object merges like patch_object (it was a full replace). These
	// pin that it goes through ObjectPatcher, so an omitted field — including
	// a binary field or a password an agent never sees — keeps its value.

	public function testUpdateMergesThroughThePatcherWithIdStamped(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'blog',
				'my-post',
				$this->callback(static fn (array $data): bool => ($data['id'] ?? '') === 'my-post'
						&& ($data['title'] ?? '') === 'Updated'),
			)
			->willReturn($this->blogObject('my-post'));

		$result = $this->tool->updateHandler(
			collection: 'blog',
			id: 'my-post',
			data: ['title' => 'Updated'],
		);

		$this->assertSame(['id' => 'my-post'], $result);
	}

	public function testUpdateLeavesAnOmittedBinaryFieldToTheMerge(): void
	{
		// Nothing is carried forward into the payload any more: the merge
		// keeps the stored image because the payload doesn't mention it.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'title'     => ['field' => 'text'],
				'thumbnail' => ['field' => 'image'],
			]));

		$this->objectFetcher->expects($this->never())->method('fetchObject');
		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'blog',
				'my-post',
				$this->callback(static fn (array $data): bool => ($data['title'] ?? '') === 'New'
						&& !array_key_exists('thumbnail', $data)),
			)
			->willReturn($this->blogObject('my-post'));

		$this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'New']);
	}

	public function testUpdateStripsAnEmptyBinaryEchoSoTheMergeCannotClearIt(): void
	{
		// An agent that fetched the object and blanked the image before
		// sending it back must not wipe the stored value.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'title'     => ['field' => 'text'],
				'thumbnail' => ['field' => 'image'],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with('blog', 'my-post', $this->callback(static fn (array $data): bool => !array_key_exists('thumbnail', $data)))
			->willReturn($this->blogObject('my-post'));

		$this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'New', 'thumbnail' => '']);
	}

	public function testUpdateRefusesAFileValueInABinaryField(): void
	{
		// A file name is an upload, not a metadata edit: still refused.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'thumbnail' => ['field' => 'image'],
			]));
		$this->storedObject(['id' => 'home', 'thumbnail' => ['name' => 'old.jpg', 'alt' => '']]);

		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->updateHandler(collection: 'blog', id: 'home', data: ['thumbnail' => 'new.jpg']);
			$this->fail('Expected ToolCallException for binary write.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('thumbnail', $e->getMessage());
		}
	}

	public function testUpdateReportsAMissingObjectUnderItsOwnName(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());
		$this->objectExists = false;
		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->updateHandler(collection: 'blog', id: 'missing-post', data: ['title' => 'X']);
			$this->fail('Expected ToolCallException for missing object.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('update_object', $e->getMessage());
			$this->assertStringContainsString('blog/missing-post', $e->getMessage());
		}
	}

	public function testUpdateConvertsAWriteFailureToToolError(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->patcher->method('patchObject')
			->willThrowException(new \UnexpectedValueException('Invalid Object data provided'));

		try {
			$this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'X']);
			$this->fail('Expected ToolCallException for a failed write.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('Could not update object "blog/my-post"', $e->getMessage());
		}
	}

	// ─── patch_object ────────────────────────────────────────────────────────

	public function testPatchDispatchesOnlyProvidedFieldsWithIdStamped(): void
	{
		// The whole point of patch: the handler passes ONLY the provided
		// fields (plus the stamped id) to ObjectPatcher, which merges them
		// over the stored object. No round-trip through the full body.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with(
				'blog',
				'my-post',
				$this->callback(static fn (array $data): bool => ($data['id'] ?? '') === 'my-post'
						&& ($data['title'] ?? '') === 'Patched'
						&& !array_key_exists('body', $data)),
			)
			->willReturn($this->blogObject('my-post'));

		$result = $this->tool->patchHandler(
			collection: 'blog',
			id: 'my-post',
			data: ['title' => 'Patched'],
		);

		$this->assertSame(['id' => 'my-post'], $result);
	}

	public function testPatchOverridesDivergentIdInPayload(): void
	{
		// An agent that slips a different id into the payload must not rename
		// the object (or trip the updater's equality assertion) — the route id
		// wins.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with('blog', 'my-post', $this->callback(static fn (array $data): bool => $data['id'] === 'my-post'))
			->willReturn($this->blogObject('my-post'));

		$this->tool->patchHandler(collection: 'blog', id: 'my-post', data: ['id' => 'other-post', 'title' => 'X']);
	}

	public function testPatchRefusesAFileValueInABinaryField(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'thumbnail' => ['field' => 'image'],
			]));
		$this->storedObject(['id' => 'home', 'thumbnail' => ['name' => 'old.jpg', 'alt' => '']]);

		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->patchHandler(collection: 'blog', id: 'home', data: ['thumbnail' => 'new.jpg']);
			$this->fail('Expected ToolCallException for binary write.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('thumbnail', $e->getMessage());
		}
	}

	public function testPatchStripsEmptyBinaryEchoSoMergeCannotClearIt(): void
	{
		// A blank binary echo (thumbnail: "") merged over the stored object
		// would CLEAR the existing image — update semantics preserve it, so
		// patch must strip the key before the merge.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->schema([
				'id'        => ['field' => 'id'],
				'title'     => ['field' => 'text'],
				'thumbnail' => ['field' => 'image'],
			]));

		$this->patcher->expects($this->once())
			->method('patchObject')
			->with('blog', 'home', $this->callback(static fn (array $data): bool => !array_key_exists('thumbnail', $data)))
			->willReturn($this->blogObject('home'));

		$this->tool->patchHandler(collection: 'blog', id: 'home', data: ['title' => 'New', 'thumbnail' => '']);
	}

	public function testPatchMissingObjectSurfacesCreateHint(): void
	{
		// Patch on a nonexistent object should not fall through to the merge
		// (array_merge over a fetch failure) — refuse with pointers at the
		// discovery and creation tools.
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());
		$this->objectExists = false;

		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->patchHandler(collection: 'blog', id: 'ghost', data: ['title' => 'X']);
			$this->fail('Expected ToolCallException for missing object.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('ghost', $e->getMessage());
			$this->assertStringContainsString('create_object', $e->getMessage());
		}
	}

	public function testPatchConvertsDomainErrorsToToolErrors(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')
			->willReturn($this->textOnlySchema());

		$this->patcher->method('patchObject')
			->willThrowException(new \DomainException('Schema Validation Failed. (/title) too long'));

		try {
			$this->tool->patchHandler(collection: 'blog', id: 'my-post', data: ['title' => 'X']);
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('blog/my-post', $e->getMessage());
			$this->assertStringContainsString('Schema Validation Failed', $e->getMessage());
		}
	}

	public function testPatchIsAnnotatedIdempotentAndNonDestructive(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$ann = $registry->get('patch_object')->annotations;

		$this->assertNotNull($ann);
		$this->assertTrue($ann->idempotentHint);
		$this->assertFalse($ann->destructiveHint);
		$this->assertFalse($ann->readOnlyHint);
	}

	// ─── Exposure gate (final review fix, Critical #1) ───────────────────────
	//
	// McpServerFactory::guardHandler() only checks scope + access-group grant
	// for objects/create and objects/update — it has no exposure carve-out to
	// apply the way objects/read does. Each handler now calls requireExposed()
	// itself before doing anything else, so a caller with a real group grant
	// still can't write into a collection the operator never turned on for
	// MCP. Feature-level coverage (real scope+group+exposure interplay over
	// HTTP) lives in tests/Feature/McpAuthenticatedPersonaTest.php Scenario
	// 18; these are the narrow unit-level checks that requireExposed() itself
	// is wired into all three handlers and fails closed.

	public function testCreateThrowsWhenCollectionExposureDeniesTheCaller(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->exposureAccessible = false;
		$this->saver->expects($this->never())->method('saveObject');

		try {
			$this->tool->createHandler(collection: 'blog', data: ['title' => 'Nope']);
			$this->fail('Expected ToolCallException for exposure denial.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('blog', $e->getMessage());
			$this->assertStringContainsString('not available', $e->getMessage());
		}
	}

	public function testUpdateThrowsWhenCollectionExposureDeniesTheCaller(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->exposureAccessible = false;
		$this->patcher->expects($this->never())->method('patchObject');

		try {
			$this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'Nope']);
			$this->fail('Expected ToolCallException for exposure denial.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('not available', $e->getMessage());
		}
	}

	public function testPatchThrowsWhenCollectionExposureDeniesTheCaller(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->exposureAccessible = false;
		$this->patcher->expects($this->never())->method('patchObject');
		// The exposure check runs before the existence check — a caller
		// without exposure gets the same opaque denial whether or not the
		// object actually exists.
		$this->objectFetcher->expects($this->never())->method('existsObject');

		try {
			$this->tool->patchHandler(collection: 'blog', id: 'my-post', data: ['title' => 'Nope']);
			$this->fail('Expected ToolCallException for exposure denial.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('not available', $e->getMessage());
		}
	}

	public function testCreateThrowsDiscoveryHintWhenCollectionFetcherFindsNothing(): void
	{
		// Defensive branch: schemaFetcher and collectionFetcher are separate
		// lookups. If a schema somehow resolves but the collection itself
		// doesn't, requireExposed() must still fail closed with a discovery
		// hint rather than passing a null CollectionData downstream.
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->collectionExists = false;
		$this->saver->expects($this->never())->method('saveObject');

		try {
			$this->tool->createHandler(collection: 'blog', data: ['title' => 'Nope']);
			$this->fail('Expected ToolCallException for missing collection.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('blog', $e->getMessage());
			$this->assertStringContainsString('not found', $e->getMessage());
		}
	}

	// ─── Non-exposed property stripping (final review fix, Critical #1b) ────

	public function testCreateStripsNonExposedPropertyFromReturnedObject(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->hiddenProperties = ['secret'];
		$this->saver->method('saveObject')
			->willReturn($this->objectWith('my-post', ['title' => 'Visible', 'secret' => 'hidden-value']));

		$result = $this->tool->createHandler(collection: 'blog', data: ['title' => 'Visible']);

		$this->assertSame(['id' => 'my-post', 'title' => 'Visible'], $result);
		$this->assertArrayNotHasKey('secret', $result);
	}

	public function testUpdateStripsNonExposedPropertyFromReturnedObject(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->hiddenProperties = ['secret'];
		$this->patcher->method('patchObject')
			->willReturn($this->objectWith('my-post', ['title' => 'Visible', 'secret' => 'hidden-value']));

		$result = $this->tool->updateHandler(collection: 'blog', id: 'my-post', data: ['title' => 'Visible']);

		$this->assertArrayNotHasKey('secret', $result);
	}

	public function testPatchStripsNonExposedPropertyFromReturnedObject(): void
	{
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->hiddenProperties = ['secret'];
		$this->patcher->method('patchObject')
			->willReturn($this->objectWith('my-post', ['title' => 'Visible', 'secret' => 'hidden-value']));

		$result = $this->tool->patchHandler(collection: 'blog', id: 'my-post', data: ['title' => 'Visible']);

		$this->assertArrayNotHasKey('secret', $result);
	}

	// ─── Owned and protected collections ──────────────────────────────────
	//
	// A member writes them like any collection: the storage layer applies the
	// field policy and stamps the owner (ObjectWriteGate, tested on its own),
	// so the saver and patcher are reached. An update of another member's
	// object answers like a missing object, so ids cannot be probed.

	public function testAMemberWritesAProtectedCollectionThroughTheStorageLayer(): void
	{
		$this->actAsMember('alex');
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->protectedSchema());
		$this->saver->expects($this->once())->method('saveObject')->willReturn($this->blogObject('post-1'));
		$this->patcher->expects($this->once())->method('patchObject')->willReturn($this->blogObject('post-1'));

		$this->tool->createHandler(collection: 'blog', data: ['title' => 'Hi', 'draft' => false]);
		$this->tool->updateHandler(collection: 'blog', id: 'post-1', data: ['draft' => false]);
	}

	public function testAMemberCreatesInAnOwnedCollectionAndUpdatesTheirOwnObject(): void
	{
		$this->actAsMember('alex');
		$this->owned = true;
		$this->storedObjectsOwnedBy('alex');
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->saver->expects($this->once())->method('saveObject')->willReturn($this->blogObject('alex-site'));
		$this->patcher->expects($this->once())->method('patchObject')->willReturn($this->blogObject('alex-site'));

		$this->tool->createHandler(collection: 'portfolio', data: ['title' => 'Hi']);
		$this->tool->patchHandler(collection: 'portfolio', id: 'alex-site', data: ['title' => 'Hi']);
	}

	public function testAMemberUpdatingAnotherMembersObjectIsToldItDoesNotExist(): void
	{
		$this->actAsMember('sam');
		$this->owned = true;
		$this->storedObjectsOwnedBy('alex');
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->patcher->expects($this->never())->method('patchObject');

		foreach (['updateHandler' => 'update_object', 'patchHandler' => 'patch_object'] as $handler => $tool) {
			try {
				$this->tool->{$handler}(collection: 'portfolio', id: 'alex-site', data: ['title' => 'Hijacked']);
				$this->fail("$handler wrote another member's object");
			} catch (ToolCallException $e) {
				$this->assertSame(sprintf('%s: object "portfolio/alex-site" not found. Use query_collection to discover ids, or create_object to create it.', $tool), $e->getMessage());
			}
		}
	}

	public function testAdminPersonaWritesAnOwnedCollection(): void
	{
		$this->owned = true;
		$this->storedObjectsOwnedBy('someone-else');
		$this->schemaFetcher->method('fetchSchemaForCollection')->willReturn($this->textOnlySchema());
		$this->saver->expects($this->once())->method('saveObject')->willReturn($this->blogObject('post-1'));
		$this->patcher->expects($this->once())->method('patchObject')->willReturn($this->blogObject('post-1'));

		$this->tool->createHandler(collection: 'portfolio', data: ['title' => 'Hi']);
		$this->tool->patchHandler(collection: 'portfolio', id: 'post-1', data: ['title' => 'Hi']);
	}

	// ─── Media metadata edits ───────────────────────────────────────────────

	public function testPatchMergesImageMetadataOverTheUploadedFile(): void
	{
		$written = $this->patchMedia(
			'image',
			['name' => 'team.jpg', 'size' => 900, 'alt' => '', 'exif' => ['title' => 'Old', 'make' => 'Sony'], 'focalpoint' => ['x' => 50, 'y' => 50]],
			['alt' => 'Team photo, 2026 offsite', 'exif' => ['title' => 'Offsite'], 'focalpoint' => ['x' => 40]],
		);

		$this->assertSame('team.jpg', $written['name']);
		$this->assertSame(900, $written['size']);
		$this->assertSame('Team photo, 2026 offsite', $written['alt']);
		$this->assertSame(['title' => 'Offsite', 'make' => 'Sony'], $written['exif']);
		$this->assertSame(['x' => 40, 'y' => 50], $written['focalpoint']);
	}

	public function testPatchAcceptsAnEchoedIdentityKeyButRefusesChangingOne(): void
	{
		$written = $this->patchMedia('image', ['name' => 'team.jpg', 'alt' => ''], ['name' => 'team.jpg', 'alt' => 'Team']);
		$this->assertSame('Team', $written['alt']);

		try {
			$this->patchMedia('image', ['name' => 'team.jpg', 'alt' => ''], ['name' => 'other.jpg']);
			$this->fail('Expected ToolCallException for a renamed file.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('cannot change [name]', $e->getMessage());
		}
	}

	public function testPatchRefusesFileProtectionOverMcp(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('cannot change [protected]');

		$this->patchMedia('file', ['name' => 'brochure.pdf', 'protected' => false], ['protected' => true]);
	}

	public function testPatchRefusesMetadataForAFieldWithNoUpload(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('has no uploaded file to describe yet');

		$this->patchMedia('image', [], ['alt' => 'Nothing here']);
	}

	public function testPatchEditsGalleryImagesByNameAndKeepsTheRest(): void
	{
		$written = $this->patchMedia(
			'gallery',
			[['name' => 'a.jpg', 'alt' => ''], ['name' => 'stage.jpg', 'alt' => ''], ['name' => 'c.jpg', 'alt' => 'C']],
			[['name' => 'stage.jpg', 'alt' => 'Main stage']],
		);

		$this->assertSame(['a.jpg', 'stage.jpg', 'c.jpg'], array_column($written, 'name'));
		$this->assertSame(['', 'Main stage', 'C'], array_column($written, 'alt'));
	}

	public function testPatchReordersAGalleryWhenEveryImageIsNamed(): void
	{
		$written = $this->patchMedia(
			'gallery',
			[['name' => 'a.jpg', 'alt' => ''], ['name' => 'b.jpg', 'alt' => 'B'], ['name' => 'c.jpg', 'alt' => '']],
			[['name' => 'c.jpg', 'alt' => 'C'], ['name' => 'a.jpg'], ['name' => 'b.jpg']],
		);

		$this->assertSame(['c.jpg', 'a.jpg', 'b.jpg'], array_column($written, 'name'));
		$this->assertSame(['C', '', 'B'], array_column($written, 'alt'));
	}

	public function testPatchKeepsGalleryOrderWhenAnImageIsLeftOut(): void
	{
		$written = $this->patchMedia(
			'gallery',
			[['name' => 'a.jpg'], ['name' => 'b.jpg'], ['name' => 'c.jpg']],
			[['name' => 'c.jpg'], ['name' => 'a.jpg']],
		);

		$this->assertSame(['a.jpg', 'b.jpg', 'c.jpg'], array_column($written, 'name'));
	}

	public function testPatchKeepsGalleryOrderWhenANameRepeats(): void
	{
		// Three items but only two distinct images: b.jpg is not named, so
		// this is an edit list, not a reorder.
		$written = $this->patchMedia(
			'gallery',
			[['name' => 'a.jpg'], ['name' => 'b.jpg'], ['name' => 'c.jpg']],
			[['name' => 'c.jpg'], ['name' => 'a.jpg'], ['name' => 'c.jpg']],
		);

		$this->assertSame(['a.jpg', 'b.jpg', 'c.jpg'], array_column($written, 'name'));
	}

	public function testPatchRefusesAGalleryImageThatIsNotStored(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('has no image named "new.jpg"; images here: a.jpg');

		$this->patchMedia('gallery', [['name' => 'a.jpg']], [['name' => 'new.jpg', 'alt' => 'X']]);
	}

	public function testPatchEditsADepotFileByItsPath(): void
	{
		$written = $this->patchMedia(
			'depot',
			['protected' => false, 'files' => [
				['name' => 'top.pdf', 'mime' => 'application/pdf', 'comments' => ''],
				['name' => 'docs', 'mime' => 'folder', 'files' => [
					['name' => 'guide.pdf', 'mime' => 'application/pdf', 'comments' => ''],
				]],
			]],
			[['path' => 'docs/guide.pdf', 'comments' => 'The 2026 guide']],
		);

		$this->assertSame('', $written['files'][0]['comments']);
		$this->assertSame('The 2026 guide', $written['files'][1]['files'][0]['comments']);
		$this->assertSame('guide.pdf', $written['files'][1]['files'][0]['name']);
	}

	public function testPatchRefusesADepotPathThatIsNotStored(): void
	{
		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('has no file at "docs/missing.pdf"');

		$this->patchMedia('depot', ['files' => [['name' => 'docs', 'mime' => 'folder', 'files' => []]]], [['path' => 'docs/missing.pdf', 'comments' => 'X']]);
	}
}
