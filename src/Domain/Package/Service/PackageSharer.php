<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Export\Service\ZipBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JumpStart\Service\Import\FileSection;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Data\PackageKind;
use TotalCMS\Domain\Package\Data\PackageManifest;
use TotalCMS\Domain\Package\Data\ShareFile;
use TotalCMS\Domain\Package\Data\ShareRequest;
use TotalCMS\Domain\Package\Data\ShareResult;
use TotalCMS\Domain\Package\PackageException;
use TotalCMS\Domain\Property\Data\SlugData;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Security\Upload\FileUploadValidator;
use TotalCMS\Support\Config;

/**
 * Pack collections somebody built into a JumpStart package they can hand to
 * anyone: the same zip `tcms package:install` and the Packages page take.
 *
 * The collections are picked; their schemas follow, with the schemas those
 * inherit from and the ones their cards and decks are made of. Content goes
 * only when asked for, and with it the images and files on it.
 *
 * What never goes is decided by {@see ShareRules} and {@see ShareContent}:
 * no users, no orders, no site machinery, no access rules, no passwords or
 * secrets, no templates. That also means a share never needs the "this
 * package brings code" yes when it is installed.
 */
final readonly class PackageSharer
{
	/** A share carries sample content, not a site. A whole site moves with a JumpStart export or `tcms push`. */
	public const int MAX_OBJECTS = 5000;

	public function __construct(
		private CollectionLister $lister,
		private CollectionFetcher $collections,
		private SchemaFetcher $schemas,
		private IndexReader $index,
		private ObjectFetcher $objects,
		private ShareRules $rules,
		private ShareContent $content,
		private FileUploadValidator $validator,
		private Config $config,
	) {
	}

	/**
	 * Every collection on the site, with why it cannot be shared when it
	 * cannot.
	 *
	 * @return list<array{id: string, name: string, schema: string, objects: int, reason: string}>
	 */
	public function candidates(): array
	{
		$list = [];
		foreach ($this->lister->listAllCollections() as $collection) {
			$list[] = [
				'id'      => $collection->id,
				'name'    => (string)($collection->toArray()['name'] ?? $collection->id),
				'schema'  => $collection->schema,
				'objects' => max($collection->totalObjects, 0),
				'reason'  => $this->rules->against($collection),
			];
		}
		usort($list, static fn (array $a, array $b): int => strcmp(strtolower($a['name']), strtolower($b['name'])));

		return $list;
	}

	/**
	 * Build the package. The file is in the temp folder; whoever asked sends
	 * it and deletes it.
	 *
	 * @throws PackageException when the request cannot be shared as it stands
	 */
	public function share(ShareRequest $request): ShareResult
	{
		$manifest    = $this->manifest($request);
		$collections = $this->chosen($request->collections);

		$schemaIds   = $this->rules->schemasBehind(array_map(static fn (CollectionData $collection): string => $collection->schema, $collections));

		$definition = [
			'name'        => $manifest->name,
			'description' => $manifest->description,
			'version'     => $manifest->version,
			'schemas'     => array_map(fn (string $id): array => $this->schemas->fetchRawSchema($id)->toArray(), $schemaIds),
			'collections' => $this->collectionEntries($collections),
			'objects'     => [],
		];

		$files = [];
		$notes = [];
		if ($request->content) {
			[$definition['objects'], $files, $protected] = $this->objectsOf($collections);
			if ($protected > 0) {
				$notes[] = sprintf('%s left out.', $this->countOf($protected, 'password-protected file was', 'password-protected files were'));
			}
		}

		$zip = ZipBuilder::temp('share');
		try {
			[$listed, $bytes] = $request->files ? $this->pack($files, $zip, $notes) : [[], 0];
			if ($listed !== []) {
				$definition['files'] = $listed;
			}

			$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
			$zip->addString(json_encode($manifest->toArray(), $flags), PackageManifest::FILE);
			$zip->addString(json_encode($definition, $flags), 'jumpstart.json');
		} catch (\Throwable $e) {
			$zip->discard();

			throw $e instanceof PackageException ? $e : PackageException::of(PackageException::INVALID_PACKAGE, 'The package could not be written: ' . $e->getMessage(), $e);
		}

		$slug = SlugData::slugify($manifest->name);

		return new ShareResult(
			path: $zip->close(),
			filename: sprintf('%s-%s.zip', $slug !== '' ? $slug : 'share', $manifest->version),
			manifest: $manifest,
			schemas: $schemaIds,
			collections: count($collections),
			objects: count($definition['objects']),
			files: count($listed),
			bytes: $bytes,
			notes: $notes,
		);
	}

	/** @throws PackageException */
	private function manifest(ShareRequest $request): PackageManifest
	{
		$name = trim($request->name);
		if ($name === '') {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Give the share a name.');
		}

		$id = strtolower(trim($request->id));
		if ($id !== '' && preg_match('#^[a-z0-9][a-z0-9-]*/[a-z0-9][a-z0-9-]*$#', $id) !== 1) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'The package id must look like vendor/name: lowercase letters, digits and dashes.');
		}

		$version = trim($request->version);

		return new PackageManifest(PackageKind::JumpStart, $name, $version !== '' ? $version : '1.0.0', trim($request->description), $id);
	}

	/**
	 * @param list<string> $ids
	 *
	 * @throws PackageException
	 *
	 * @return list<CollectionData>
	 */
	private function chosen(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map(trim(...), $ids), static fn (string $id): bool => $id !== '')));
		if ($ids === []) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose at least one collection to share.');
		}

		$chosen = [];
		foreach ($ids as $id) {
			$collection = $this->collections->fetchCollection($id);
			if (!$collection instanceof CollectionData) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('There is no collection "%s" on this site.', $id));
			}

			$reason = $this->rules->against($collection);
			if ($reason !== '') {
				throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('The collection "%s" cannot be shared. %s', $id, $reason));
			}

			$chosen[] = $collection;
		}

		return $chosen;
	}

	/**
	 * @param list<CollectionData> $collections
	 *
	 * @return array{reserved: list<array<string,mixed>>, custom: list<array<string,mixed>>}
	 */
	private function collectionEntries(array $collections): array
	{
		$entries = ['reserved' => [], 'custom' => []];
		foreach ($collections as $collection) {
			// A built-in collection (`blog` on the `blog` schema) is one the
			// receiving site provisions itself; these settings lie over it.
			$builtIn                                    = $collection->id === $collection->schema && in_array($collection->schema, SchemaData::RESERVED_SCHEMAS, true);
			$entries[$builtIn ? 'reserved' : 'custom'][] = $this->rules->settings($collection);
		}

		return $entries;
	}

	/**
	 * @param list<CollectionData> $collections
	 *
	 * @throws PackageException
	 *
	 * @return array{0: list<array<string,mixed>>, 1: list<ShareFile>, 2: int} the objects, their files, and how many protected files were left out
	 */
	private function objectsOf(array $collections): array
	{
		$objects   = [];
		$files     = [];
		$protected = 0;

		foreach ($collections as $collection) {
			$schema = $this->schemas->fetchSchema($collection->schema);

			foreach ($this->index->fetchIndex($collection->id)->objects as $row) {
				$id = (string)($row['id'] ?? '');
				if ($id === '') {
					continue;
				}
				if (count($objects) >= self::MAX_OBJECTS) {
					throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('These collections hold more than %s objects. A share carries sample content: share fewer collections, or share without content.', number_format(self::MAX_OBJECTS)));
				}

				$shared    = $this->content->of($collection->id, $id, $schema, $this->objects->fetchObject($collection->id, $id)->toArray());
				$objects[] = ['collection' => $collection->id, 'id' => $id, 'data' => $shared['data']];
				array_push($files, ...$shared['files']);
				$protected += $shared['protected'];
			}
		}

		return [$objects, $files, $protected];
	}

	/**
	 * Put the files in the zip and return their `files` list.
	 *
	 * The limits are the ones an install holds a package to: a share that
	 * could not be installed whole is refused here, where the person who can
	 * do something about it is.
	 *
	 * @param list<ShareFile> $files
	 * @param list<string>    $notes
	 *
	 * @throws PackageException
	 *
	 * @return array{0: list<array<string,mixed>>, 1: int} the list and the bytes it adds up to
	 */
	private function pack(array $files, ZipBuilder $zip, array &$notes): array
	{
		$listed  = [];
		$seen    = [];
		$bytes   = 0;
		$missing = 0;
		$refused = 0;

		foreach ($files as $file) {
			$source = rtrim($this->config->datadir, '/') . '/' . $file->source;
			$path   = $file->path();
			if (isset($seen[$path]) || !is_file($source)) {
				$missing += isset($seen[$path]) ? 0 : 1;

				continue;
			}
			if (!$this->validator->validateFilename($file->name)['valid']) {
				$refused++;

				continue;
			}

			$bytes += (int)filesize($source);
			if (count($listed) >= FileSection::MAX_FILES || $bytes > FileSection::MAX_BYTES) {
				throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('This content has more images and files than a package can hold (%s files, 500 MB). Share fewer collections, or share without images and files.', number_format(FileSection::MAX_FILES)));
			}

			$seen[$path] = true;
			$zip->addFile($source, $path);
			$listed[] = $file->toEntry();
		}

		if ($missing > 0) {
			$notes[] = sprintf('%s not on disk and left out.', $this->countOf($missing, 'file was', 'files were'));
		}
		if ($refused > 0) {
			$notes[] = sprintf('%s left out: a package cannot carry scripts or programs.', $this->countOf($refused, 'file was', 'files were'));
		}

		return [$listed, $bytes];
	}

	private function countOf(int $count, string $one, string $many): string
	{
		return number_format($count) . ' ' . ($count === 1 ? $one : $many);
	}
}
