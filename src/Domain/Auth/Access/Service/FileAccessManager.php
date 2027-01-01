<?php

namespace TotalCMS\Domain\Auth\Access\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\Auth\Access\Data\FileDecision;
use TotalCMS\Domain\Auth\Login\Service\UserValidationService;
use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Property\Data\DepotData;
use TotalCMS\Domain\Property\Data\FileData;
use TotalCMS\Domain\Property\Service\FileFetcher;
use TotalCMS\Domain\Property\Service\PropertyFetcher;
use TotalCMS\Domain\Session\Contract\SessionInterface;
use TotalCMS\Domain\Session\SessionUser;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;

class FileAccessManager
{
	private readonly LoggerInterface $logger;

	private FileData|DepotData $file;
	private CollectionData $collection;

	public function __construct(
		private readonly SessionInterface $session,
		private readonly UserValidationService $userValidator,
		private readonly LoggerFactory $loggerFactory,
		private readonly PropertyFetcher $propertyFetcher,
		private readonly CollectionFetcher $collectionFetcher,
		private readonly FileFetcher $fileFetcher,
	) {
		$this->logger = $this->loggerFactory->channelLogger(LogChannel::FileAccess);
	}

	public function loadDepotFile(string $collection, string $object, string $property): void
	{
		$depot      = $this->propertyFetcher->fetchProperty($collection, $object, $property);
		$collection = $this->collectionFetcher->fetchCollection($collection);

		if (!$depot instanceof DepotData || !$collection instanceof CollectionData) {
			throw new \RuntimeException('Unable to load file from depot');
		}

		$this->file       = $depot;
		$this->collection = $collection;
	}

	public function loadFile(string $collection, string $object, string $property, ?string $subpath = null): void
	{
		// Nested files (card child / deck-item child) live inside the parent
		// property's data — fetch via FileFetcher which walks the subpath.
		// Top-level files come back from the property fetcher directly.
		$file = $subpath === null || $subpath === ''
			? $this->propertyFetcher->fetchProperty($collection, $object, $property)
			: $this->fileFetcher->fetchFile($collection, $object, $property, $subpath);

		$collection = $this->collectionFetcher->fetchCollection($collection);

		if (!$file instanceof FileData || !$collection instanceof CollectionData) {
			throw new \RuntimeException('Unable to load file');
		}

		$this->file       = $file;
		$this->collection = $collection;
	}

	/**
	 * What a request for a file meets at its collection's access groups.
	 *
	 * Asked with the collection and whether the file answers to its groups,
	 * not with a loaded file, so anything that serves a file can ask: core's
	 * own links ask it of the file they loaded ({@see decideLoaded()}), and
	 * an extension that keeps its files elsewhere (S3 Uploads) asks it with
	 * its own "protected" answer. A file that is not protected, or whose
	 * collection has no groups, is open, and the session is never read.
	 *
	 * @param bool $protected whether the file answers to its collection's groups: a file field's
	 *                        `protected` flag, or whatever stands for it where the file is kept
	 */
	public function decide(string $collection, bool $protected): FileDecision
	{
		return $this->decideFor($protected ? $this->groupsOf($collection) : []);
	}

	/** The same decision, for the file loaded with loadFile() or loadDepotFile(). */
	public function decideLoaded(): FileDecision
	{
		return $this->decideFor($this->file->protected ? $this->collection->groups : []);
	}

	/**
	 * @param array<int|string,mixed> $groups the groups in front of the file; empty when nothing is
	 */
	private function decideFor(array $groups): FileDecision
	{
		if ($groups === []) {
			return FileDecision::Open;
		}

		$user = SessionUser::fromSession($this->session);
		if (!$user instanceof SessionUser) {
			return FileDecision::Login;
		}

		if ($this->isSuperAdmin()) {
			return FileDecision::Allow;
		}

		try {
			if ($this->userValidator->validateFileAccess($user->id, $groups, $user->collection)) {
				return FileDecision::Allow;
			}
		} catch (\Throwable $th) {
			$this->logger->error($th->getMessage(), ['exception' => $th]);
		}

		return FileDecision::Deny;
	}

	/** @return array<int|string,mixed> */
	private function groupsOf(string $collection): array
	{
		$info = $this->collectionFetcher->fetchCollection($collection);

		return $info instanceof CollectionData ? $info->groups : [];
	}

	public function isPasswordProtected(): bool
	{
		return $this->file->password->hash !== '';
	}

	public function verfiyPassword(string $password): bool
	{
		if ($this->isSuperAdmin()) {
			return true;
		}

		return password_verify($password, $this->file->password);
	}

	public function verfiyPasswordOnly(string $password): bool
	{
		return password_verify($password, $this->file->password);
	}

	/**
	 * Write a protected file's download to the file-access log, with the
	 * member who took it. Nothing is written when nobody is signed in. Needs
	 * no loaded file: the groups are the collection's.
	 */
	public function logDownload(string $collection, string $objectId, string $property, string $filename, ?string $subpath = null): void
	{
		$user = SessionUser::fromSession($this->session);
		if (!$user instanceof SessionUser) {
			return;
		}

		$logData = [
			'user_id'         => $user->id,
			'user_collection' => $user->collection,
			'collection'      => $collection,
			'object_id'       => $objectId,
			'property'        => $property,
			'filename'        => $filename,
			'subpath'         => $subpath,
			'timestamp'       => date('Y-m-d H:i:s'),
			'is_super_admin'  => $this->isSuperAdmin(),
			'user_groups'     => $this->groupsOf($collection),
		];

		$this->logger->info('Protected file downloaded', $logData);
	}

	private function isSuperAdmin(): bool
	{
		$user = SessionUser::fromSession($this->session);

		return $user instanceof SessionUser && $this->userValidator->isSuperAdmin($user->id, $user->collection);
	}
}
