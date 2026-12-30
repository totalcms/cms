<?php

declare(strict_types=1);

namespace TotalCMS\Domain\JumpStart\Service\Import;

use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\JumpStart\Data\FileEntry;
use TotalCMS\Domain\JumpStart\Data\ImportReport;
use TotalCMS\Domain\Media\Service\PropertyFileStore;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\Config;

/**
 * The `files` section of a JumpStart definition: the images and files that
 * travel beside it, put on the objects this import created.
 *
 * A definition's objects never carry a media field (binaries do not travel
 * inside JSON, see {@see \TotalCMS\Domain\JumpStart\Service\NestedMediaFields}).
 * A JumpStart that comes with its files, as a package zip or a starter
 * folder does, lists them here instead, and each is stored through
 * {@see PropertyFileStore}: the path an upload in the admin takes, so the
 * same names are refused and the same image data is read.
 *
 * Only an object this import created gets a file. One the site already had
 * was left alone, and so are its files; that also keeps an upsert (a sync
 * push) from ever replacing the destination's own media.
 */
readonly class FileSection
{
	public const int MAX_FILES = 2000;

	public const int MAX_BYTES = 500 * 1024 * 1024;

	public function __construct(
		private PropertyFileStore $store,
		private EventDispatcher $eventDispatcher,
		private Config $config,
	) {
	}

	/** @param array<mixed> $files */
	public function import(array $files, ImportRun $run): void
	{
		$files = array_values(array_filter($files, is_array(...)));
		if ($files === []) {
			return;
		}

		$source = $run->files;
		if (!$source instanceof FileSource) {
			$run->report->result(null, sprintf('Files: %d listed, but this JumpStart arrived without its files, so none were attached', count($files)));

			return;
		}
		if ($run->trust->capsSize() && count($files) > self::MAX_FILES) {
			$run->report->error(sprintf('Files: %d listed; the limit is %d. None were attached.', count($files), self::MAX_FILES));

			return;
		}

		$bytes = 0;
		foreach ($files as $entry) {
			try {
				$file = FileEntry::fromArray($entry);
			} catch (\InvalidArgumentException $e) {
				$run->report->error('File: ' . $e->getMessage());

				continue;
			}

			if (!$run->report->wasCreated($file->collection, $file->id)) {
				$run->report->result(null, sprintf('File %s: its object was not created by this import, skipping', $file->label()));

				continue;
			}

			$size = $source->size($file->file);
			if ($size === null) {
				$run->report->error(sprintf('File %s: %s did not come with this JumpStart', $file->label(), $file->file));

				continue;
			}

			$bytes += $size;
			if ($run->trust->capsSize() && $bytes > self::MAX_BYTES) {
				$run->report->error('Files: more than 500 MB in all. The rest were not attached.');

				return;
			}

			try {
				$name = $this->attach($file, $source);
				$run->report->result(ImportReport::FILES, sprintf('File %s: %s attached', $file->label(), $name));
			} catch (\Throwable $e) {
				$run->report->error(sprintf('File %s: %s', $file->label(), $e->getMessage()));
			}
		}
	}

	/**
	 * Copy the file out of its source and store it on the field.
	 *
	 * The collection's `object.updated` is held back while the file is
	 * stored, as it is for the object itself: the import's own
	 * `import.completed` reports the collection once, files included.
	 *
	 * @return string the name the file was stored under
	 */
	private function attach(FileEntry $file, FileSource $source): string
	{
		$this->store->assertFilename($file->name());

		// A folder of its own, so the copy keeps the file's name: the name
		// it is stored under comes from the path it is stored from.
		$folder = rtrim($this->config->tmpdir, '/') . '/jumpstart-files/' . bin2hex(random_bytes(8));
		if (!FileUtils::ensureDirectory($folder)) {
			throw new \RuntimeException('no room to unpack it: the temp folder cannot be written');
		}

		try {
			$local = $folder . '/' . $file->name();
			if (!$source->copyTo($file->file, $local)) {
				throw new \RuntimeException(sprintf('%s could not be read', $file->file));
			}

			$this->eventDispatcher->suspendForImport($file->collection);
			try {
				$stored = $this->store->store($file->collection, $file->id, $file->property, $local, $file->subpath);
				if ($file->meta !== []) {
					$this->store->describe($stored, $file->collection, $file->id, $file->property, $file->meta, $file->subpath);
				}
			} finally {
				$this->eventDispatcher->resumeForImport($file->collection);
			}

			return $stored->name;
		} finally {
			// The copy, or what a HEIC conversion left in its place.
			foreach (glob($folder . '/*') ?: [] as $left) {
				@unlink($left);
			}
			@rmdir($folder);
		}
	}
}
