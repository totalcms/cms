<?php

namespace Tests\Unit\Domain\Auth\Service;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Tests\Fakes\RecordingLogger;
use TotalCMS\Domain\Auth\Access\Data\FileDecision;
use TotalCMS\Domain\Auth\Access\Service\FileAccessManager;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Property\Data\DepotData;
use TotalCMS\Domain\Property\Data\FileData;
use TotalCMS\Domain\Property\Service\FileFetcher;
use TotalCMS\Domain\Property\Service\PropertyFetcher;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

#[AllowMockObjectsWithoutExpectations]
final class FileAccessManagerTest extends TestCase
{
	private FileAccessManager $fileAccessManager;
	private Stub $session;
	private MockObject $userValidator;
	private MockObject $loggerFactory;
	private MockObject $propertyFetcher;
	private MockObject $collectionFetcher;
	private Stub $fileFetcher;

	protected function setUp(): void
	{
		$this->session            = $this->createStub(SessionInterface::class);
		$this->userValidator      = $this->createMock(UserValidationService::class);
		$this->loggerFactory      = $this->createMock(LoggerFactory::class);
		$this->propertyFetcher    = $this->createMock(PropertyFetcher::class);
		$this->collectionFetcher  = $this->createMock(CollectionFetcher::class);
		$this->fileFetcher        = $this->createStub(FileFetcher::class);

		// Mock logger factory chain
		$logger = $this->createStub(LoggerInterface::class);
		$this->loggerFactory->expects($this->atLeastOnce())->method('channelLogger')
			->with(LogChannel::FileAccess)
			->willReturn($logger);

		$this->fileAccessManager = new FileAccessManager(
			$this->session,
			$this->userValidator,
			$this->loggerFactory,
			$this->propertyFetcher,
			$this->collectionFetcher,
			$this->fileFetcher,
		);
	}

	// ==================== Load File Tests ====================

	public function testLoadFileSuccessfully(): void
	{
		$fileData       = $this->createFileData();
		$collectionData = $this->createCollectionData();

		$this->propertyFetcher->expects($this->once())
			->method('fetchProperty')
			->with('documents', 'doc-1', 'attachment')
			->willReturn($fileData);

		$this->collectionFetcher->expects($this->once())
			->method('fetchCollection')
			->with('documents')
			->willReturn($collectionData);

		$this->fileAccessManager->loadFile('documents', 'doc-1', 'attachment');

		// If no exception was thrown, the test passes
		$this->assertTrue(true);
	}

	public function testLoadFileThrowsExceptionWhenFileNotFound(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Unable to locate object property attachment');

		$this->propertyFetcher->method('fetchProperty')
			->willThrowException(new \UnexpectedValueException('Unable to locate object property attachment'));

		$this->collectionFetcher->method('fetchCollection')
			->willReturn($this->createCollectionData());

		$this->fileAccessManager->loadFile('documents', 'doc-1', 'attachment');
	}

	public function testLoadFileThrowsExceptionWhenCollectionNotFound(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Unable to load file');

		$this->propertyFetcher->method('fetchProperty')
			->willReturn($this->createFileData());

		$this->collectionFetcher->method('fetchCollection')
			->willReturn(null); // Not a CollectionData instance

		$this->fileAccessManager->loadFile('documents', 'doc-1', 'attachment');
	}

	// ==================== Load Depot File Tests ====================

	public function testLoadDepotFileSuccessfully(): void
	{
		$depotData      = $this->createDepotData();
		$collectionData = $this->createCollectionData();

		$this->propertyFetcher->expects($this->once())
			->method('fetchProperty')
			->with('media', 'media-1', 'files')
			->willReturn($depotData);

		$this->collectionFetcher->expects($this->once())
			->method('fetchCollection')
			->with('media')
			->willReturn($collectionData);

		$this->fileAccessManager->loadDepotFile('media', 'media-1', 'files');

		// If no exception was thrown, the test passes
		$this->assertTrue(true);
	}

	public function testLoadDepotFileThrowsExceptionWhenDepotNotFound(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		$this->expectExceptionMessage('Unable to locate object property files');

		$this->propertyFetcher->method('fetchProperty')
			->willThrowException(new \UnexpectedValueException('Unable to locate object property files'));

		$this->collectionFetcher->method('fetchCollection')
			->willReturn($this->createCollectionData());

		$this->fileAccessManager->loadDepotFile('media', 'media-1', 'files');
	}

	// ==================== Decision Tests: a loaded file ====================

	public function testAFileThatIsNotProtectedIsOpenAndTheSessionIsNeverRead(): void
	{
		$session = $this->createMock(SessionInterface::class);
		$session->expects($this->never())->method('get');
		$manager = new FileAccessManager($session, $this->userValidator, $this->loggerFactory, $this->propertyFetcher, $this->collectionFetcher, $this->fileFetcher);

		$this->propertyFetcher->method('fetchProperty')->willReturn($this->createFileData(protected: false));
		$this->collectionFetcher->method('fetchCollection')->willReturn($this->createCollectionData(groups: ['editors']));
		$manager->loadFile('documents', 'doc-1', 'attachment');

		$this->assertSame(FileDecision::Open, $manager->decideLoaded());
	}

	public function testAProtectedFileInACollectionWithoutGroupsIsOpen(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: []));

		$this->assertSame(FileDecision::Open, $this->fileAccessManager->decideLoaded());
	}

	public function testAProtectedFileAsksAVisitorToLogIn(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: ['editors']));

		$this->assertSame(FileDecision::Login, $this->fileAccessManager->decideLoaded());
	}

	public function testAProtectedDepotAsksAVisitorToLogIn(): void
	{
		$this->loadFileWithData($this->createDepotData(protected: true), $this->createCollectionData(groups: ['editors']));

		$this->assertSame(FileDecision::Login, $this->fileAccessManager->decideLoaded());
	}

	public function testASuperAdminIsAllowedWithoutAGroupCheck(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: ['admins']));
		$this->setupSessionWithUser('admin-user', 'auth');

		$this->userValidator->expects($this->once())->method('isSuperAdmin')->with('admin-user')->willReturn(true);
		$this->userValidator->expects($this->never())->method('validateFileAccess');

		$this->assertSame(FileDecision::Allow, $this->fileAccessManager->decideLoaded());
	}

	public function testAMemberInTheGroupsIsAllowed(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: ['editors']));
		$this->setupSessionWithUser('user-123', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->expects($this->once())
			->method('validateFileAccess')
			->with('user-123', ['editors'], 'auth')
			->willReturn(true);

		$this->assertSame(FileDecision::Allow, $this->fileAccessManager->decideLoaded());
	}

	public function testAMemberOutsideTheGroupsIsDenied(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: ['admins']));
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateFileAccess')->willReturn(false);

		$this->assertSame(FileDecision::Deny, $this->fileAccessManager->decideLoaded());
	}

	public function testACheckThatFailsDenies(): void
	{
		$this->loadFileWithData($this->createFileData(protected: true), $this->createCollectionData(groups: ['editors']));
		$this->setupSessionWithUser('user', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->method('validateFileAccess')->willThrowException(new \Exception('Validation error'));

		$this->assertSame(FileDecision::Deny, $this->fileAccessManager->decideLoaded());
	}

	// ==================== Decision Tests: no loaded file ====================

	/** What a file kept outside core (S3 Uploads) asks: a collection, and its own "protected" answer. */
	public function testTheSameDecisionIsMadeForACollectionWithoutLoadingAFile(): void
	{
		$this->propertyFetcher->expects($this->never())->method('fetchProperty');
		$this->collectionFetcher->expects($this->once())->method('fetchCollection')->with('documents')->willReturn($this->createCollectionData(groups: ['editors']));
		$this->setupSessionWithUser('user-123', 'members');

		$this->userValidator->method('isSuperAdmin')->willReturn(false);
		$this->userValidator->expects($this->once())
			->method('validateFileAccess')
			->with('user-123', ['editors'], 'members')
			->willReturn(true);

		$this->assertSame(FileDecision::Allow, $this->fileAccessManager->decide('documents', true));
	}

	public function testAFileThatDoesNotAnswerToItsCollectionsGroupsIsOpen(): void
	{
		$this->collectionFetcher->expects($this->never())->method('fetchCollection');

		$this->assertSame(FileDecision::Open, $this->fileAccessManager->decide('documents', false));
	}

	public function testACollectionThatIsNotThereHasNoGroupsToAnswerTo(): void
	{
		$this->collectionFetcher->method('fetchCollection')->willReturn(null);

		$this->assertSame(FileDecision::Open, $this->fileAccessManager->decide('gone', true));
	}

	public function testOnlyThePassingDecisionsPassAndEachRefusalHasItsWords(): void
	{
		$this->assertTrue(FileDecision::Open->passes());
		$this->assertTrue(FileDecision::Allow->passes());
		$this->assertFalse(FileDecision::Login->passes());
		$this->assertFalse(FileDecision::Deny->passes());

		$this->assertFalse(FileDecision::Open->isProtected());
		$this->assertTrue(FileDecision::Allow->isProtected());

		$this->assertNull(FileDecision::Allow->refusal());
		$this->assertSame('Authentication required', FileDecision::Login->refusal());
		$this->assertSame('Access denied', FileDecision::Deny->refusal());
	}

	// ==================== Password Protection Tests ====================

	public function testIsPasswordProtectedReturnsTrueWhenPasswordSet(): void
	{
		$passwordHash   = password_hash('secret123', PASSWORD_DEFAULT);
		$fileData       = $this->createFileData(passwordHash: $passwordHash);
		$collectionData = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->assertTrue($this->fileAccessManager->isPasswordProtected());
	}

	public function testIsPasswordProtectedReturnsFalseWhenNoPassword(): void
	{
		$fileData       = $this->createFileData(passwordHash: '');
		$collectionData = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->assertFalse($this->fileAccessManager->isPasswordProtected());
	}

	public function testVerifyPasswordReturnsTrueWithCorrectPassword(): void
	{
		$password       = 'secret123';
		$passwordHash   = password_hash($password, PASSWORD_DEFAULT);
		$fileData       = $this->createFileData(passwordHash: $passwordHash);
		$collectionData = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->session->method('has')->willReturn(false); // Not logged in

		$this->assertTrue($this->fileAccessManager->verfiyPassword($password));
	}

	public function testVerifyPasswordReturnsFalseWithWrongPassword(): void
	{
		$correctPassword = 'secret123';
		$wrongPassword   = 'wrong';
		$passwordHash    = password_hash($correctPassword, PASSWORD_DEFAULT);
		$fileData        = $this->createFileData(passwordHash: $passwordHash);
		$collectionData  = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->session->method('has')->willReturn(false);

		$this->assertFalse($this->fileAccessManager->verfiyPassword($wrongPassword));
	}

	public function testVerifyPasswordBypassesCheckForSuperAdmin(): void
	{
		$passwordHash   = password_hash('secret123', PASSWORD_DEFAULT);
		$fileData       = $this->createFileData(passwordHash: $passwordHash);
		$collectionData = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->setupSessionWithUser('admin', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(true);

		// Super admin can access with any password (even wrong one)
		$this->assertTrue($this->fileAccessManager->verfiyPassword('wrong-password'));
	}

	public function testVerifyPasswordOnlyDoesNotBypassForSuperAdmin(): void
	{
		$correctPassword = 'secret123';
		$wrongPassword   = 'wrong';
		$passwordHash    = password_hash($correctPassword, PASSWORD_DEFAULT);
		$fileData        = $this->createFileData(passwordHash: $passwordHash);
		$collectionData  = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->setupSessionWithUser('admin', 'auth');

		$this->userValidator->method('isSuperAdmin')->willReturn(true);

		// verfiyPasswordOnly does not bypass for super admin
		$this->assertFalse($this->fileAccessManager->verfiyPasswordOnly($wrongPassword));
		$this->assertTrue($this->fileAccessManager->verfiyPasswordOnly($correctPassword));
	}

	// ==================== Log Download Tests ====================

	public function testLogDownloadRecordsWhoTookTheFileWithoutALoadedFile(): void
	{
		$logger  = new RecordingLogger();
		$loggers = $this->createStub(LoggerFactory::class);
		$loggers->method('channelLogger')->willReturn($logger);
		$manager = new FileAccessManager($this->session, $this->userValidator, $loggers, $this->propertyFetcher, $this->collectionFetcher, $this->fileFetcher);

		$this->collectionFetcher->method('fetchCollection')->willReturn($this->createCollectionData(groups: ['editors']));
		$this->setupSessionWithUser('user-123', 'auth');
		$this->userValidator->method('isSuperAdmin')->willReturn(false);

		$manager->logDownload('documents', 'doc-1', 'attachment', 'file.pdf', 'subfolder');

		$this->assertCount(1, $logger->records);
		$this->assertSame('Protected file downloaded', $logger->records[0]['message']);
		$this->assertSame([
			'user_id'         => 'user-123',
			'user_collection' => 'auth',
			'collection'      => 'documents',
			'object_id'       => 'doc-1',
			'property'        => 'attachment',
			'filename'        => 'file.pdf',
			'subpath'         => 'subfolder',
			'is_super_admin'  => false,
			'user_groups'     => ['editors'],
		], array_diff_key($logger->records[0]['context'], ['timestamp' => 1]));
	}

	public function testLogDownloadSkipsLoggingWhenNoUser(): void
	{
		$fileData       = $this->createFileData();
		$collectionData = $this->createCollectionData();

		$this->loadFileWithData($fileData, $collectionData);

		$this->session->method('has')->willReturn(false);

		// Should return early without logging
		$this->fileAccessManager->logDownload('documents', 'doc-1', 'attachment', 'file.pdf');

		$this->assertTrue(true);
	}

	// ==================== Helper Methods ====================

	private function setupSessionWithUser(string $userId, string $collection): void
	{
		$this->session->method('has')
			->willReturnMap([
				[SessionKeys::AUTH_USER, true],
				[SessionKeys::AUTH_COLLECTION, true],
			]);

		$this->session->method('get')
			->willReturnMap([
				[SessionKeys::AUTH_USER, null, $userId],
				[SessionKeys::AUTH_COLLECTION, null, $collection],
			]);
	}

	private function createFileData(bool $protected = false, string $passwordHash = ''): FileData
	{
		return new FileData([
			'name'      => 'test.pdf',
			'mime'      => 'application/pdf',
			'size'      => 1024,
			'protected' => $protected,
			'password'  => $passwordHash,
			'tags'      => [],
			'comments'  => 'Test file',
		]);
	}

	private function createDepotData(bool $protected = false, string $passwordHash = ''): DepotData
	{
		return new DepotData([
			'depotID'   => 'my-depot',
			'path'      => 'files',
			'protected' => $protected,
			'password'  => $passwordHash,
		]);
	}

	private function createCollectionData(array $groups = []): CollectionData
	{
		$collection              = new CollectionData();
		$collection->id          = 'documents';
		$collection->name        = 'Documents';
		$collection->schema      = 'document';
		$collection->description = 'Document collection';
		$collection->groups      = $groups;

		return $collection;
	}

	private function loadFileWithData(FileData|DepotData $fileData, CollectionData $collectionData): void
	{
		$this->propertyFetcher->method('fetchProperty')->willReturn($fileData);
		$this->collectionFetcher->method('fetchCollection')->willReturn($collectionData);

		if ($fileData instanceof FileData) {
			$this->fileAccessManager->loadFile('documents', 'doc-1', 'attachment');
		} else {
			$this->fileAccessManager->loadDepotFile('media', 'media-1', 'files');
		}
	}
}
