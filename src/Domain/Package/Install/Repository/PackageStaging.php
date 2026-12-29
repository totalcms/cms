<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Package\Install\Repository;

use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\Config;

/**
 * Holds a package between the admin's two steps: the operator is shown what
 * it would add, then says yes. The file that was checked and shown is the
 * file that is installed; it is not downloaded a second time.
 *
 * A staged file is known by a random token and lives in the temp folder for
 * an hour at most. The token is all the second step sends back, and it can
 * only name a file this class put there.
 *
 * Where the file came from is kept beside it: the address it was downloaded
 * from, or nothing for a file the operator chose. What a file may do goes by
 * that ({@see \TotalCMS\Domain\Package\Plan\Data\ImportChoices::forOrigin()}),
 * so it is read from here and never from the form.
 */
readonly class PackageStaging
{
	private const string FOLDER  = 'package-staging';
	private const int    MAX_AGE = 3600;

	public function __construct(private Config $config)
	{
	}

	/**
	 * Take over the file at $path (it is moved) and return its token.
	 *
	 * @param string $origin the address the file was downloaded from; '' for a file the operator chose
	 *
	 * @throws PackageException
	 */
	public function stage(string $path, string $origin = ''): string
	{
		$this->prune();

		$token = bin2hex(random_bytes(16));
		$kept  = FileUtils::ensureDirectory($this->folder(), 0700)
			// The origin first: a file is never waiting without it.
			&& ($origin === '' || file_put_contents($this->originFile($token), $origin) !== false)
			&& rename($path, $this->file($token));
		if (!$kept) {
			$this->discard($token);

			throw PackageException::of(PackageException::INVALID_PACKAGE, 'The package could not be kept for review: the temp folder is not writable.');
		}

		return $token;
	}

	/**
	 * The address a waiting file was downloaded from, or '' for one the
	 * operator chose.
	 *
	 * @throws PackageException when the token names nothing, or the file's hour is up
	 */
	public function origin(string $token): string
	{
		$this->path($token);
		$origin = is_file($this->originFile($token)) ? file_get_contents($this->originFile($token)) : '';

		return is_string($origin) ? $origin : '';
	}

	/**
	 * @throws PackageException when the token names nothing, or the file's hour is up
	 */
	public function path(string $token): string
	{
		if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1 || !is_file($this->file($token))) {
			throw PackageException::of(PackageException::EXPIRED, 'That package is no longer waiting to be installed. Start again from its link, or choose the file again.');
		}

		return $this->file($token);
	}

	public function discard(string $token): void
	{
		if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
			return;
		}
		foreach ([$this->file($token), $this->originFile($token)] as $file) {
			if (is_file($file)) {
				unlink($file);
			}
		}
	}

	/** Where an uploaded file can be moved to before it is staged. */
	public function incomingPath(): string
	{
		FileUtils::ensureDirectory($this->folder(), 0700);

		return $this->folder() . '/incoming-' . bin2hex(random_bytes(8));
	}

	private function prune(): void
	{
		foreach (glob($this->folder() . '/*') ?: [] as $file) {
			if (is_file($file) && (int)filemtime($file) < time() - self::MAX_AGE) {
				unlink($file);
			}
		}
	}

	private function folder(): string
	{
		return rtrim($this->config->tmpdir, '/') . '/' . self::FOLDER;
	}

	private function file(string $token): string
	{
		return $this->folder() . '/' . $token . '.pkg';
	}

	private function originFile(string $token): string
	{
		return $this->folder() . '/' . $token . '.origin';
	}
}
