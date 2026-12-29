<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Export\Service;

use TotalCMS\Domain\Collection\Data\CollectionData;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionLister;
use TotalCMS\Domain\Export\Service\ZipBuilder;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JumpStart\Data\ExportFile;
use TotalCMS\Domain\JumpStart\Data\PackedFiles;
use TotalCMS\Domain\JumpStart\Service\Export\FileLimitException;
use TotalCMS\Domain\JumpStart\Service\Export\FilePacker;
use TotalCMS\Domain\JumpStart\Service\Export\ObjectContent;
use TotalCMS\Domain\JumpStart\Service\Import\JumpStartFile;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Export\Data\ShareRequest;
use TotalCMS\Domain\Package\Export\Data\ShareResult;
use TotalCMS\Domain\Package\Install\Data\PackageKind;
use TotalCMS\Domain\Package\Install\Data\PackageManifest;
use TotalCMS\Domain\Property\Data\SlugData;
use TotalCMS\Domain\Schema\Data\SchemaData;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * Pack collections somebody built into a JumpStart package they can hand to
 * anyone: the same zip the admin's JumpStart page and `tcms jumpstart:import
 * --add-only` take.
 *
 * The collections are picked; their schemas follow, with the schemas those
 * inherit from and the ones their cards and decks are made of. Content goes
 * only when asked for, and with it the images and files on it.
 *
 * What never goes is decided by {@see ShareRules} and {@see ObjectContent}:
 * no users, no orders, no site machinery, no access rules, no passwords or
 * secrets, no templates. That also means a share never needs the "this
 * package brings code" yes when it is installed.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") One over the limit, for JumpStartFile::DEFINITION: the other way to name the definition file is to spell it here a second time.
 */
readonly class PackageSharer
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
		private ObjectContent $content,
		private FilePacker $packer,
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
		$collections = $this->chosen($request->collections, $request->schemas !== []);

		$schemaIds   = $this->rules->schemasBehind([
			...array_map(static fn (CollectionData $collection): string => $collection->schema, $collections),
			...$request->schemas,
		]);
		if ($collections === [] && $schemaIds === []) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, 'Choose at least one collection or schema to share. Built-in schemas are on every site already.');
		}

		$definition = [
			'name'        => $manifest->name,
			'description' => $manifest->description,
			'version'     => $manifest->version,
			'schemas'     => array_map(fn (string $id): array => $this->schemas->fetchRawSchema($id)->toArray(), $schemaIds),
			'collections' => $this->collectionEntries($collections),
			'objects'     => [],
		];

		$notes                                       = [];
		[$definition['objects'], $files, $protected] = $this->objectsOf($collections, $request);
		if ($protected > 0) {
			$notes[] = sprintf('%s left out.', PackedFiles::countOf($protected, 'password-protected file was', 'password-protected files were'));
		}
		// Factory sample content is an order the installing site fills from the schema.
		$samples = 0;
		foreach ($collections as $collection) {
			$count = $request->choiceFor($collection->id)->sampleCount();
			if ($count > 0) {
				$definition['factory'][] = ['collection' => $collection->id, 'count' => $count];
				$samples += $count;
			}
		}

		$zip = ZipBuilder::temp('share');
		try {
			$packed = $files !== [] ? $this->pack($files, $zip) : new PackedFiles();
			array_push($notes, ...$packed->notes());
			if ($packed->entries !== []) {
				$definition['files'] = $packed->entries;
			}

			$flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
			$zip->addString(json_encode($manifest->toArray(), $flags), PackageManifest::FILE);
			$zip->addString(json_encode($definition, $flags), JumpStartFile::DEFINITION);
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
			files: count($packed->entries),
			bytes: $packed->bytes,
			notes: $notes,
			samples: $samples,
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
	private function chosen(array $ids, bool $schemasAlone = false): array
	{
		$ids = array_values(array_unique(array_filter(array_map(trim(...), $ids), static fn (string $id): bool => $id !== '')));
		if ($ids === [] && !$schemasAlone) {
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
			$builtIn                                     = $collection->id === $collection->schema && in_array($collection->schema, SchemaData::RESERVED_SCHEMAS, true);
			$entries[$builtIn ? 'reserved' : 'custom'][] = $this->rules->settings($collection);
		}

		return $entries;
	}

	/**
	 * @param list<CollectionData> $collections
	 *
	 * @throws PackageException
	 *
	 * @return array{0: list<array<string,mixed>>, 1: list<ExportFile>, 2: int} the objects, their files, and how many protected files were left out
	 */
	private function objectsOf(array $collections, ShareRequest $request): array
	{
		$objects   = [];
		$files     = [];
		$protected = 0;

		foreach ($collections as $collection) {
			$choice = $request->choiceFor($collection->id);
			if (!$choice->bringsObjects()) {
				continue;
			}
			$schema = $this->schemas->fetchSchema($collection->schema);

			foreach ($this->index->fetchIndex($collection->id)->objects as $row) {
				$id = (string)($row['id'] ?? '');
				if ($id === '' || !$choice->takes($id)) {
					continue;
				}
				if (count($objects) >= self::MAX_OBJECTS) {
					throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('These collections hold more than %s objects. A share carries sample content: share fewer collections, or share without content.', number_format(self::MAX_OBJECTS)));
				}

				$shared    = $this->content->of($collection->id, $id, $schema, $this->objects->fetchObject($collection->id, $id)->toArray());
				$objects[] = ['collection' => $collection->id, 'id' => $id, 'data' => $shared['data']];
				if ($choice->bringsFiles()) {
					array_push($files, ...$shared['files']);
					$protected += $shared['protected'];
				}
			}
		}

		return [$objects, $files, $protected];
	}

	/**
	 * Put the files in the zip.
	 *
	 * The limits are the ones an install holds a package to: a share that
	 * could not be installed whole is refused here, where the person who can
	 * do something about it is.
	 *
	 * @param list<ExportFile> $files
	 *
	 * @throws PackageException
	 */
	private function pack(array $files, ZipBuilder $zip): PackedFiles
	{
		try {
			return $this->packer->pack($files, $zip);
		} catch (FileLimitException) {
			throw PackageException::of(PackageException::INVALID_PACKAGE, sprintf('This content has more images and files than a package can hold (%s). Share fewer collections, or share without images and files.', FilePacker::limits()));
		}
	}
}
