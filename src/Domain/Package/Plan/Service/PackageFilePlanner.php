<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Plan\Service;

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\FileEntry;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\Import\FileSection;
use TotalCMS\Domain\JumpStart\Service\Import\FileSource;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Infrastructure\Filesystem\FileUtils;

/**
 * The images and files a JumpStart package carries, for the objects it adds.
 *
 * A file is kept only when its object is one this install will create: an
 * object the site already has keeps its own files, and an object that was
 * left out has none. A file of a kind the site refuses as an upload is left
 * out and counted. What is kept here is what the importer attaches, so the
 * preview and the install cannot differ.
 *
 * @phpstan-import-type PreviewItem from PackagePreview
 */
readonly class PackageFilePlanner
{
	public function __construct(
		private CollectionFetcher $collections,
		private ObjectFetcher $objects,
		private FileUploadValidator $uploads,
	) {
	}

	/**
	 * @param array<string,mixed> $definition the definition after its objects were planned
	 * @param list<PreviewItem>   $items
	 * @param list<string>        $warnings
	 * @param ImportTrust         $trust      the trust the import will run with: it holds the files to
	 *                                        FileSection's count and size as the run will, so the
	 *                                        plan and the run agree
	 *
	 * @throws PackageException when the files are more, or larger, than a package may bring
	 *
	 * @return array<string,mixed> the definition, its `files` cut down to what will be attached
	 */
	public function plan(array $definition, ?FileSource $source, array &$items, array &$warnings, ImportTrust $trust = ImportTrust::None): array
	{
		if (!array_key_exists('files', $definition)) {
			return $definition;
		}

		$entries             = is_array($definition['files']) ? array_values(array_filter($definition['files'], is_array(...))) : [];
		$definition['files'] = [];
		if ($entries === []) {
			return $definition;
		}
		if (!$source instanceof FileSource) {
			$warnings[] = sprintf('This file lists %s but does not carry them. Install the package\'s zip to get them.', $this->countOf(count($entries)));

			return $definition;
		}
		if ($trust->capsSize() && count($entries) > FileSection::MAX_FILES) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('This package lists %d images and files; a package may bring %d.', count($entries), FileSection::MAX_FILES));
		}

		$sorted = $this->sort($entries, $source, $this->objectsToCreate($definition));
		$total  = array_sum(array_column($sorted['counts'], 'bytes'));
		if ($trust->capsSize() && $total > FileSection::MAX_BYTES) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('This package\'s images and files unpack to %s; a package may bring %s.', FileUtils::formatBytes($total), FileUtils::formatBytes(FileSection::MAX_BYTES)));
		}

		$definition['files'] = $sorted['kept'];
		$this->report($sorted, $items, $warnings);

		return $definition;
	}

	/**
	 * Put each line of the list where it belongs: kept, refused for its
	 * name, missing from the package, unreadable, or (silently) for an
	 * object this install does not create.
	 *
	 * @param list<array<mixed>>  $entries
	 * @param array<string,true>  $created
	 *
	 * @return array{kept: list<array<mixed>>, counts: array<string,array{new: int, bytes: int, refused: int}>, missing: int, invalid: int}
	 */
	private function sort(array $entries, FileSource $source, array $created): array
	{
		$sorted = ['kept' => [], 'counts' => [], 'missing' => 0, 'invalid' => 0];

		foreach ($entries as $entry) {
			try {
				$file = FileEntry::fromArray($entry);
			} catch (\InvalidArgumentException) {
				$sorted['invalid']++;

				continue;
			}

			if (!isset($created[$file->objectKey()])) {
				continue;
			}

			$sorted['counts'][$file->collection] ??= ['new' => 0, 'bytes' => 0, 'refused' => 0];
			if (!$this->uploads->validateFilename($file->name())['valid']) {
				$sorted['counts'][$file->collection]['refused']++;

				continue;
			}

			$size = $source->size($file->file);
			if ($size === null) {
				$sorted['missing']++;

				continue;
			}

			$sorted['counts'][$file->collection]['new']++;
			$sorted['counts'][$file->collection]['bytes'] += $size;
			$sorted['kept'][] = $entry;
		}

		return $sorted;
	}

	/**
	 * @param array{kept: list<array<mixed>>, counts: array<string,array{new: int, bytes: int, refused: int}>, missing: int, invalid: int} $sorted
	 * @param list<PreviewItem>                                                                                                       $items
	 * @param list<string>                                                                                                            $warnings
	 */
	private function report(array $sorted, array &$items, array &$warnings): void
	{
		foreach ($sorted['counts'] as $collection => $count) {
			if ($count['new'] > 0) {
				$items[] = ['type' => 'files', 'id' => $collection, 'state' => PackagePreview::STATE_NEW, 'note' => sprintf('%s, %s', $this->countOf($count['new']), FileUtils::formatBytes($count['bytes']))];
			}
			if ($count['refused'] > 0) {
				$items[] = ['type' => 'files', 'id' => $collection, 'state' => PackagePreview::STATE_REFUSED, 'note' => sprintf('%d left out: this site does not accept files of that kind.', $count['refused'])];
			}
		}

		$missing = $sorted['missing'];
		if ($missing > 0) {
			$warnings[] = sprintf('The package lists %s that %s not in it. The rest of the package is complete.', $this->countOf($missing), $missing === 1 ? 'is' : 'are');
		}

		$invalid = $sorted['invalid'];
		if ($invalid > 0) {
			$warnings[] = sprintf('%d %s in the package\'s file list could not be read and %s left out.', $invalid, $invalid === 1 ? 'line' : 'lines', $invalid === 1 ? 'was' : 'were');
		}
	}

	/**
	 * The objects in the definition that the site does not have yet, keyed
	 * `collection/id`.
	 *
	 * @param array<string,mixed> $definition
	 *
	 * @return array<string,true>
	 */
	private function objectsToCreate(array $definition): array
	{
		$created = [];
		foreach (is_array($definition['objects'] ?? null) ? $definition['objects'] : [] as $object) {
			$collection = is_array($object) ? (string)($object['collection'] ?? '') : '';
			$id         = is_array($object) ? (string)($object['id'] ?? '') : '';
			if ($collection === '' || $id === '') {
				continue;
			}

			if (!($this->collections->collectionExists($collection) && $this->objects->existsObject($collection, $id))) {
				$created[$collection . '/' . $id] = true;
			}
		}

		return $created;
	}

	private function countOf(int $count): string
	{
		return $count === 1 ? '1 image or file' : sprintf('%d images and files', $count);
	}
}
