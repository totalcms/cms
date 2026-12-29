<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Mcp\Tool\Admin;

use Mcp\Server\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Mcp\Auth\Data\McpPersona;
use TotalCMS\Domain\Mcp\Auth\Service\PersonaContext;
use TotalCMS\Domain\Mcp\Content\Service\McpSchemaResolver;
use TotalCMS\Domain\Mcp\Tool\Admin\CollectionTools;
use TotalCMS\Domain\Mcp\Tool\Service\ToolRegistry;

#[AllowMockObjectsWithoutExpectations]
final class CollectionToolsTest extends TestCase
{
	private MockObject $saver;
	private CollectionTools $tool;
	private PersonaContext $persona;

	protected function setUp(): void
	{
		$this->saver   = $this->createMock(CollectionSaver::class);
		$this->persona = new PersonaContext($this->createStub(CollectionFetcher::class), $this->createStub(McpSchemaResolver::class), mcpGuard($this), new ActorContext());
		$this->persona->set(McpPersona::ADMIN);
		$this->tool = new CollectionTools($this->saver, $this->persona);
	}

	private function collection(string $id, string $schema = 'blog'): CollectionData
	{
		$c         = new CollectionData();
		$c->id     = $id;
		$c->schema = $schema;
		$c->mcp    = ['access' => 'admin'];

		return $c;
	}

	// ─── Registration ────────────────────────────────────────────────────────

	public function testRegisterAddsCreateCollectionWithAdminAccess(): void
	{
		// Listing is handled by the public list_collections tool (admin sees
		// everything through it). This class is just the create surface today.
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$definition = $registry->get('create_collection');
		$this->assertNotNull($definition);
		$this->assertSame('admin', $definition->access);
	}

	/**
	 * Task 8 fix round, Important #4: pin the exact ToolRequirement triple —
	 * nothing previously asserted this, so a wrong domain string or flipped
	 * operation would silently deny-all and every other test would still pass.
	 */
	public function testCreateCollectionDeclaresTheExpectedRequirementTriple(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$requires = $registry->get('create_collection')->requires;
		$this->assertNotNull($requires);
		$this->assertSame('collections-meta', $requires->domain);
		$this->assertSame('create', $requires->operation);
		$this->assertSame('id', $requires->collectionArg);
	}

	public function testCreateCollectionAnnotatedAsWriteNonDestructive(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$ann = $registry->get('create_collection')->annotations;
		$this->assertNotNull($ann);
		$this->assertFalse($ann->readOnlyHint);
		$this->assertFalse($ann->destructiveHint);
		// Re-creating same id errors — not idempotent.
		$this->assertFalse($ann->idempotentHint);
	}

	// ─── create_collection ───────────────────────────────────────────────────

	public function testCreateDispatchesToSaverWithGivenShape(): void
	{
		$saved = $this->collection('reviews', 'review');
		$this->saver->expects($this->once())
			->method('saveCollection')
			->with($this->callback(static fn (array $data): bool => $data['id'] === 'reviews' && $data['schema'] === 'review'))
			->willReturn($saved);

		$result = $this->tool->createHandler(id: 'reviews', schema: 'review');

		$this->assertSame('reviews', $result['id']);
	}

	public function testCreatePassesOptionalExtraFieldsThrough(): void
	{
		$saved = $this->collection('reviews', 'review');
		$this->saver->expects($this->once())
			->method('saveCollection')
			->with($this->callback(static fn (array $data): bool => ($data['name'] ?? '') === 'Customer Reviews'
					&& ($data['url'] ?? '') === '/reviews/{id}'
					&& ($data['description'] ?? '') === 'Reviews from customers'))
			->willReturn($saved);

		$this->tool->createHandler(
			id: 'reviews',
			schema: 'review',
			extra: [
				'name'        => 'Customer Reviews',
				'url'         => '/reviews/{id}',
				'description' => 'Reviews from customers',
			],
		);
	}

	// ─── registration settings: admin callers only ──────────────────────────

	/** @return array<string,array{array<string,mixed>}> */
	public static function registrationExtras(): array
	{
		return [
			'publicRegistration' => [['publicRegistration' => true]],
			'registrationGroups' => [['registrationGroups' => ['admin']]],
			'loginPage'          => [['loginPage' => '/mine']],
			'forgotPasswordPage' => [['forgotPasswordPage' => '/mine']],
			'resetPasswordPage'  => [['resetPasswordPage' => '/mine']],
		];
	}

	/**
	 * A collections-meta create grantee reaches this tool as AUTHENTICATED;
	 * with the registration settings they could open registration that
	 * hands registrants a group of their choosing.
	 *
	 * @param array<string,mixed> $extra
	 */
	#[DataProvider('registrationExtras')]
	public function testCreateRefusesRegistrationSettingsFromANonAdminCaller(array $extra): void
	{
		$this->persona->set(McpPersona::AUTHENTICATED);
		$this->saver->expects($this->never())->method('saveCollection');

		$this->expectException(ToolCallException::class);
		$this->expectExceptionMessage('Only admin callers may set publicRegistration, registrationGroups, loginPage, forgotPasswordPage or resetPasswordPage.');

		$this->tool->createHandler(id: 'members', schema: 'auth', extra: $extra);
	}

	public function testCreateAcceptsOtherExtraFromANonAdminCaller(): void
	{
		$this->persona->set(McpPersona::AUTHENTICATED);
		$this->saver->expects($this->once())->method('saveCollection')->willReturn($this->collection('members', 'auth'));

		$result = $this->tool->createHandler(id: 'members', schema: 'auth', extra: ['name' => 'Members']);

		$this->assertSame('members', $result['id']);
	}

	/**
	 * @param array<string,mixed> $extra
	 */
	#[DataProvider('registrationExtras')]
	public function testCreateAcceptsRegistrationSettingsFromAnAdminCaller(array $extra): void
	{
		$this->saver->expects($this->once())
			->method('saveCollection')
			->with($this->callback(static fn (array $data): bool => array_intersect_key($data, $extra) === $extra))
			->willReturn($this->collection('members', 'auth'));

		$this->tool->createHandler(id: 'members', schema: 'auth', extra: $extra);
	}

	public function testCreateDescriptionNamesTheAdminOnlyRegistrationSettings(): void
	{
		$registry = new ToolRegistry();
		$this->tool->register($registry);

		$this->assertStringContainsString('publicRegistration, registrationGroups, loginPage, forgotPasswordPage and resetPasswordPage: admin callers only', $registry->get('create_collection')->description);
	}

	public function testCreateConvertsDuplicateIdToRecoveryHint(): void
	{
		// CollectionSaver throws \DomainException for "already exists". Should
		// surface as a tool error with the collision hint.
		$this->saver->method('saveCollection')
			->willThrowException(new \DomainException('Collection with id blog already exists'));

		try {
			$this->tool->createHandler(id: 'blog', schema: 'blog');
			$this->fail('Expected ToolCallException for duplicate collection.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('blog', $e->getMessage());
			$this->assertStringContainsString('exists', strtolower($e->getMessage()));
		}
	}

	public function testCreateConvertsUnexpectedValueToRecoveryHint(): void
	{
		$this->saver->method('saveCollection')
			->willThrowException(new \UnexpectedValueException('Schema (nonsense) does not exist'));

		try {
			$this->tool->createHandler(id: 'reviews', schema: 'nonsense');
			$this->fail('Expected ToolCallException.');
		} catch (ToolCallException $e) {
			$this->assertStringContainsString('nonsense', $e->getMessage());
		}
	}
}
