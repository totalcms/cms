<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

use Psr\Log\LoggerInterface;
use TotalCMS\Domain\RewriteRules\Data\InstallResult;
use TotalCMS\Domain\RewriteRules\Data\ProbeResult;
use TotalCMS\Domain\RewriteRules\Data\RewriteBlock;
use TotalCMS\Domain\RewriteRules\Data\RewriteStatus;
use TotalCMS\Domain\Setup\Service\ServerConfigAdvisor;

/**
 * Reads and writes Total CMS's block in the .htaccess of the site's document
 * root: the setup wizard's last step and Utilities → Rewrite Rules.
 *
 * That file can take every page of the site down, the admin included, so:
 * the first write is tested in a folder of its own ({@see RewriteProbe}), the
 * file as it was is copied beside it, the site is asked for a file again
 * after the write and the old file put back when it no longer answers, and
 * only the lines between Total CMS's markers are ever changed.
 */
final readonly class RewriteRulesInstaller
{
	public function __construct(
		private ServerConfigAdvisor $advisor,
		private RewriteRuleBuilder $builder,
		private RewriteProbe $probe,
		private LoggerInterface $logger,
	) {
	}

	public function status(): RewriteStatus
	{
		$docRoot  = $this->advisor->documentRoot();
		$file     = $docRoot === null ? null : $docRoot . '/.htaccess';
		$exists   = $file !== null && is_file($file);
		$contents = $file !== null && $exists ? (string)file_get_contents($file) : '';
		$block    = HtaccessFile::read($contents);
		$catchAll = HtaccessFile::catchAllBefore($contents);

		$site = match (true) {
			$block?->siteRules === true                         => HtaccessFile::block($contents) === $this->builder->block($block) ? 'installed' : 'outdated',
			$catchAll !== null && $this->isTotalCms($catchAll) => 'manual',
			default                                             => 'missing',
		};

		$reason = match (true) {
			$this->advisor->detectServer() === 'nginx'                                      => 'nginx',
			$file === null || $this->advisor->layout() === 'unknown' || !$this->plainPaths() => 'layout',
			HtaccessFile::isDamaged($contents)                                              => 'damaged',
			!is_writable($exists ? $file : dirname($file))                                  => 'not_writable',
			default                                                                         => '',
		};

		return new RewriteStatus(
			server: $this->advisor->detectServer(),
			file: $file,
			exists: $exists,
			site: $site,
			prettyUrls: $block === null ? [] : $block->prettyUrls,
			blockedBy: $catchAll,
			canInstall: $reason === '',
			reason: $reason,
		);
	}

	/** What the block holds now; an empty one when the file has none. */
	public function current(): RewriteBlock
	{
		$file = $this->status()->file;

		return ($file !== null && is_file($file) ? HtaccessFile::read((string)file_get_contents($file)) : null) ?? new RewriteBlock();
	}

	/**
	 * Make the block hold exactly $wanted. An empty $wanted takes it out.
	 *
	 * @param string $baseUrl  The site's own address (scheme and host), for the test requests
	 * @param bool   $skipTest Write without the test: for a site that cannot be reached from its own server
	 */
	public function save(RewriteBlock $wanted, string $baseUrl, bool $skipTest = false): InstallResult
	{
		if (!$this->valid($wanted)) {
			return new InstallResult(false, 'invalid');
		}

		$status = $this->status();
		if ($status->file === null || $status->reason !== '') {
			return new InstallResult(false, $status->reason === '' ? 'layout' : $status->reason);
		}

		$file = $status->file;
		$old  = $status->exists ? (string)file_get_contents($file) : '';
		$new  = HtaccessFile::replace($old, $wanted->isEmpty() ? '' : $this->builder->block($wanted));
		if ($new === $old) {
			return new InstallResult(true, 'unchanged');
		}

		// With a block in the file the server has already taken these rules.
		$first  = HtaccessFile::block($old) === null;
		$tested = $first && !$skipTest;
		$probe  = $tested ? $this->probe->open(dirname($file)) : null;

		try {
			$result = ($tested ? $this->refusedByTest($probe, $baseUrl) : null)
				?? $this->replaceFile($file, $old, $new, $probe, $baseUrl);
		} finally {
			if ($probe !== null) {
				$this->probe->close($probe);
			}
		}

		if (!$result->ok) {
			return $result;
		}

		$code = match (true) {
			$wanted->isEmpty() => 'removed',
			$first             => 'installed',
			default            => 'updated',
		};
		$this->logger->info('Rewrite rules: .htaccess ' . $code, ['file' => $file, 'siteRules' => $wanted->siteRules, 'prettyUrls' => array_keys($wanted->prettyUrls)]);

		return new InstallResult(true, $code, $result->backup);
	}

	/** Every collection id and page path is one this class will write into a rule. */
	private function valid(RewriteBlock $wanted): bool
	{
		return array_all(
			$wanted->prettyUrls,
			static fn (string $path, int|string $collection): bool => PrettyUrlRule::isValidCollection((string)$collection) && PrettyUrlRule::isValidPath($path),
		);
	}

	/**
	 * Why the test stops the write, or null when the server applied the test rule.
	 *
	 * @param array{dir:string,name:string,token:string}|null $probe Null when the test folder could not be made
	 */
	private function refusedByTest(?array $probe, string $baseUrl): ?InstallResult
	{
		$tested = $probe === null ? ProbeResult::Unknown : $this->probe->rewriteWorks($probe, $baseUrl);

		return match ($tested) {
			ProbeResult::Works   => null,
			ProbeResult::Error   => new InstallResult(false, 'test_error'),
			ProbeResult::Ignored => new InstallResult(false, 'test_ignored'),
			ProbeResult::Unknown => new InstallResult(false, 'test_unknown'),
		};
	}

	/**
	 * Keep a copy of a file that has no Total CMS block yet, write the new
	 * contents, and put the old ones back when the site stops answering.
	 *
	 * @param array{dir:string,name:string,token:string}|null $probe The test folder, when the write was tested
	 */
	private function replaceFile(string $file, string $old, string $new, ?array $probe, string $baseUrl): InstallResult
	{
		$existed = is_file($file);
		$backup  = null;

		if ($existed && HtaccessFile::block($old) === null) {
			$backup = $file . '.tcms-backup-' . date('Ymd-His');
			if (!@copy($file, $backup)) {
				return new InstallResult(false, 'not_writable');
			}
		}

		if (!$this->write($file, $new, $existed)) {
			return new InstallResult(false, 'not_writable');
		}

		if ($probe !== null && $this->probe->fileServed($probe, $baseUrl) === ProbeResult::Error) {
			$this->write($file, $old, true);
			if ($backup !== null) {
				@unlink($backup);
			}
			$this->logger->error('Rewrite rules: the site stopped answering after .htaccess was written; the file was put back', ['file' => $file]);

			return new InstallResult(false, 'rolled_back');
		}

		return new InstallResult(true, 'written', $backup === null ? null : basename($backup));
	}

	/**
	 * Write the file whole, or not at all: to a file beside it, then moved
	 * into place. Contents with nothing in them remove the file, which is one
	 * Total CMS made and has now taken its block out of.
	 */
	private function write(string $file, string $contents, bool $existed): bool
	{
		if (trim($contents) === '') {
			return !is_file($file) || @unlink($file) || @file_put_contents($file, '') !== false;
		}

		$mode = $existed && is_file($file) ? fileperms($file) & 0o777 : 0o644;
		$temp = $file . '.tcms-' . bin2hex(random_bytes(6));

		if (@file_put_contents($temp, $contents) === strlen($contents) && @chmod($temp, $mode) && @rename($temp, $file)) {
			return true;
		}
		if (is_file($temp)) {
			@unlink($temp);
		}

		// A folder that takes no new files, around a file that can be written.
		return @file_put_contents($file, $contents, LOCK_EX) === strlen($contents);
	}

	/** Does a rule that takes every request send it to this install's front controller? */
	private function isTotalCms(string $target): bool
	{
		$target = ltrim(str_replace('%{ENV:TCMS_BASE}', '', $target), '/');

		return $target === ltrim($this->advisor->publicUrlPrefix() . '/index.php', '/');
	}

	/**
	 * The install's folders go into the rules as text. A space or a
	 * character with a meaning in a pattern would make a different rule, so
	 * such an install gets the rules to paste and adjust, not a button.
	 */
	private function plainPaths(): bool
	{
		return preg_match('#^[A-Za-z0-9._~/-]*$#D', $this->advisor->publicUrlPrefix() . $this->advisor->tcmsDataUrlPath()) === 1;
	}
}
