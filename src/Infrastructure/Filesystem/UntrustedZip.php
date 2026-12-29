<?php

declare(strict_types=1);

namespace TotalCMS\Infrastructure\Filesystem;

/**
 * A zip somebody supplied: an extension, a theme, a package or a JumpStart.
 *
 * Nothing here trusts the archive. `entries()` checks every name before a
 * caller sees one, and refuses the whole zip for a name that could leave the
 * folder it is unpacked into or for a symlink. An entry is only ever read by
 * name and streamed to a path the caller built: `ZipArchive::extractTo()` is
 * never used, so a crafted name cannot choose where it lands.
 *
 * Finder adds `__MACOSX/` and `.DS_Store` entries to a folder it compresses.
 * They are checked like the rest and then left out, so a right-click →
 * Compress zip reads cleanly.
 *
 * The limits are the caller's: how many entries a zip may hold and how large
 * a file may be read into memory differ between an extension and a theme.
 */
final class UntrustedZip
{
	/** The first bytes of a zip that holds at least one entry. */
	private const string MAGIC = "PK\x03\x04";

	private function __construct(private readonly \ZipArchive $zip)
	{
	}

	/** Whether the first bytes of the file are a zip's. */
	public static function isZip(string $path): bool
	{
		$handle = is_file($path) ? fopen($path, 'rb') : false;
		if ($handle === false) {
			return false;
		}
		$start = fread($handle, strlen(self::MAGIC));
		fclose($handle);

		return self::startsAsZip((string)$start);
	}

	/** The same question for a file that is not on disk yet, such as an upload. */
	public static function startsAsZip(string $firstBytes): bool
	{
		return str_starts_with($firstBytes, self::MAGIC);
	}

	/**
	 * Resource-fork and desktop-metadata entries that macOS adds to zips.
	 */
	public static function isIgnored(string $entryName): bool
	{
		return str_starts_with($entryName, '__MACOSX/') || basename(rtrim($entryName, '/')) === '.DS_Store';
	}

	/**
	 * @throws UnsafeZipException
	 */
	public static function open(string $path): self
	{
		$zip = new \ZipArchive();
		if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
			throw UnsafeZipException::refused('The file is not a zip, or it is damaged.');
		}

		return new self($zip);
	}

	public function close(): void
	{
		$this->zip->close();
	}

	/**
	 * Every entry of the zip but the ones macOS adds, each checked first.
	 *
	 * @throws UnsafeZipException for more than $maxEntries entries, an unsafe name or a symlink
	 *
	 * @return list<array{name: string, size: int}> folders end in `/` and have size 0
	 */
	public function entries(int $maxEntries): array
	{
		if ($this->zip->numFiles > $maxEntries) {
			throw UnsafeZipException::refused(sprintf('The zip has %d entries; the limit is %d.', $this->zip->numFiles, $maxEntries));
		}

		$entries = [];
		for ($i = 0; $i < $this->zip->numFiles; $i++) {
			$stat = $this->zip->statIndex($i);
			if ($stat === false) {
				throw UnsafeZipException::refused('The zip is damaged: an entry could not be read.');
			}

			$name = (string)$stat['name'];
			self::assertSafeName($name);
			$this->assertNotSymlink($i, $name);

			if (!self::isIgnored($name)) {
				$entries[] = ['name' => $name, 'size' => (int)$stat['size']];
			}
		}

		return $entries;
	}

	/**
	 * The names of `entries()`.
	 *
	 * @throws UnsafeZipException
	 *
	 * @return list<string>
	 */
	public function names(int $maxEntries): array
	{
		return array_column($this->entries($maxEntries), 'name');
	}

	/**
	 * Where `$file` sits: `''` at the root, `folder/` inside one top-level
	 * folder (a folder that was zipped), null when it is in neither place.
	 *
	 * @param list<string> $names
	 */
	public static function folderOf(array $names, string $file): ?string
	{
		return self::foldersOf($names, $file)[0] ?? null;
	}

	/**
	 * Every place `$file` sits, the root first. More than one means the zip
	 * holds two of what the caller expects one of.
	 *
	 * @param list<string> $names
	 *
	 * @return list<string>
	 */
	public static function foldersOf(array $names, string $file): array
	{
		$folders = in_array($file, $names, true) ? [''] : [];
		$pattern = '#^([^/]+)/' . preg_quote($file, '#') . '$#';
		foreach ($names as $name) {
			if (preg_match($pattern, $name, $m) === 1) {
				$folders[] = $m[1] . '/';
			}
		}

		return $folders;
	}

	/**
	 * Reject a name that could escape the folder it is unpacked into. Zip
	 * names use `/`; a backslash is never legitimate and would be a traversal
	 * on Windows.
	 *
	 * @throws UnsafeZipException
	 */
	public static function assertSafeName(string $name): void
	{
		$unsafe = $name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")
			|| in_array('..', explode('/', $name), true);
		if ($unsafe) {
			throw UnsafeZipException::refused("The zip holds an unsafe path: {$name}");
		}
	}

	/**
	 * One entry's bytes, for the small files a caller decodes in memory.
	 *
	 * @throws UnsafeZipException when the entry is missing, larger than $maxBytes or unreadable
	 */
	public function read(string $name, int $maxBytes): string
	{
		$stat = $this->zip->statName($name);
		if ($stat === false) {
			throw UnsafeZipException::refused("The zip has no {$name}.");
		}
		$size = (int)$stat['size'];
		if ($size > $maxBytes) {
			throw UnsafeZipException::refused("The zip's {$name} is too large to read.");
		}

		// Read no further than the size the zip declared: an entry that
		// unpacks to more than it said is cut off there.
		$content = $size === 0 ? '' : $this->zip->getFromName($name, $size);
		if ($content === false) {
			throw UnsafeZipException::refused("The zip is damaged: {$name} could not be read.");
		}

		return $content;
	}

	/**
	 * Stream one file entry to `$target`, a path the caller built from a name
	 * that `entries()` returned. Folders above it are made as needed.
	 *
	 * @throws UnsafeZipException
	 */
	public function extract(string $name, string $target): void
	{
		if (!FileUtils::ensureDirectory(dirname($target))) {
			throw UnsafeZipException::notWritten('Could not create ' . dirname($target) . '.');
		}

		$stream = $this->zip->getStream($name);
		if ($stream === false) {
			throw UnsafeZipException::refused("The zip is damaged: {$name} could not be read.");
		}

		$written = file_put_contents($target, $stream);
		fclose($stream);
		if ($written === false) {
			throw UnsafeZipException::notWritten("Could not write {$target}. Is the disk full?");
		}
		chmod($target, 0644);
	}

	/**
	 * libzip stores the unix mode in the high 16 bits of the external
	 * attributes; S_IFLNK there means the entry is a symlink. Once unpacked,
	 * a symlink could point anywhere on the server.
	 *
	 * @throws UnsafeZipException
	 */
	private function assertNotSymlink(int $index, string $name): void
	{
		$opsys = 0;
		$attrs = 0;
		if (!$this->zip->getExternalAttributesIndex($index, $opsys, $attrs)) {
			return;
		}

		if ($opsys === \ZipArchive::OPSYS_UNIX && ((($attrs >> 16) & 0170000) === 0120000)) {
			throw UnsafeZipException::refused("The zip holds a symlink ({$name}); symlinks are not allowed.");
		}
	}
}
