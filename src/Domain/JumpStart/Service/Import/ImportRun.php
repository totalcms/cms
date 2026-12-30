<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Domain\JumpStart\Data\ImportReport;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\Schema\Data\SchemaData;

/**
 * One import in flight: its report, and what every section asks of it.
 *
 * `$upsert` is sync mode — the payload is authoritative and existing
 * objects are overwritten, which is also what gates the pre-overwrite
 * backups; a starter-kit import never overwrites and needs none.
 *
 * `$trust` is how far the caller trusts the file ({@see ImportTrust}). It
 * decides whether the import may write code-executing system collections
 * (`automations`, whose handler is unsandboxed PHP — a direct RCE vector)
 * and access groups, mirroring SystemCollectionGuardMiddleware's rule for
 * the generic write path, so every write surface enforces the same
 * "super-admin only" policy. A sync push with an API key that has the Sync
 * Manager permission counts: only a super-admin can create that key. It
 * also decides whether the files are held to {@see FileSection}'s count
 * and size: a zip somebody uploaded could otherwise unpack to more than
 * the disk holds.
 *
 * `$files` is where the definition's `files` list is read from, when the
 * JumpStart came with its files (a package zip, a starter folder). Null for
 * a definition on its own.
 */
final readonly class ImportRun
{
	public function __construct(
		public ImportReport $report,
		public bool $upsert,
		public ImportTrust $trust,
		public ?FileSource $files = null,
	) {
	}

	/**
	 * Refuse a write targeting a code-executing system collection unless
	 * this import was authorized for it. Records the error and returns true
	 * when the write must be skipped, so the rest of the import proceeds and
	 * the caller still sees a failure result.
	 */
	public function refuseSystemCollection(string $id, string $kind): bool
	{
		if ($this->trust->allowsCode() || !SchemaData::isSystemCollection($id)) {
			return false;
		}

		$this->report->error(sprintf(
			'%s %s: refused — the "%s" collection executes code and can only be imported by a super-admin',
			$kind,
			$id,
			$id,
		));

		return true;
	}
}
