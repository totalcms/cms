<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Cache;

use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Infrastructure\Filesystem\FileUtils;
use TotalCMS\Support\Config;

/**
 * Reads how full OPcache is and says which php.ini settings to raise.
 *
 * OPcache belongs to the PHP service, not to a site: every site under the
 * same PHP-FPM master shares its memory, its file table and its restarts. So
 * the figures and the advice here are for the whole server, and only the
 * "site" part is about this install.
 *
 * Nothing is cached: the figures are live and cheap to read. Text is returned
 * as translation keys with their values, for the template to translate.
 */
readonly class OPcacheAdvisor
{
	private const int MB = 1048576;

	/** From this share of a limit the meter warns and a larger size is advised. */
	private const float HIGH = 80.0;

	/** From this share of a limit the meter shows an error. */
	private const float FULL = 95.0;

	/** A new size is chosen so that today's use fills about this much of it. */
	private const float TARGET = 0.7;

	/** Share of the memory held by changed files that is worth a warning. */
	private const float WASTED = 10.0;

	/** A cache emptied less than this many seconds ago is still filling. */
	private const int YOUNG = 3600;

	/**
	 * Above this many cached files the file list is not read: it costs about
	 * 0.8 KB of PHP memory per file (measured 2026-12-17, PHP 8.4).
	 */
	private const int FILE_LIST_LIMIT = 30000;

	/** opcache.memory_consumption values to advise, in MB. */
	private const array MEMORY_SIZES = [128, 192, 256, 384, 512, 768, 1024, 1536, 2048, 3072, 4096];

	/** opcache.interned_strings_buffer values to advise, in MB. */
	private const array STRING_SIZES = [8, 16, 32, 64, 128, 256];

	/**
	 * opcache.max_accelerated_files values to advise, with the file slots
	 * each one gives: PHP rounds the setting up to the next of its own primes.
	 */
	private const array FILE_SIZES = [
		10000   => 16229,
		20000   => 32531,
		50000   => 65407,
		100000  => 130987,
		200000  => 262237,
		500000  => 524521,
		1000000 => 1048793,
	];

	private const string MEMORY  = 'opcache.memory_consumption';
	private const string FILES   = 'opcache.max_accelerated_files';
	private const string STRINGS = 'opcache.interned_strings_buffer';

	public function __construct(
		private OPcacheService $opcache,
		private Config $config,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function analyze(): array
	{
		$settings = $this->opcache->settings();
		$status   = $this->opcache->status();

		if ($status === null) {
			return $this->withoutFigures($this->stateWithoutFigures($settings), $settings);
		}

		$use     = $this->use($status);
		$advised = $this->advise($use, $settings);

		return [
			'state'       => 'active',
			'meters'      => $this->meters($use),
			'hit_rate'    => round((float)($status['opcache_statistics']['opcache_hit_rate'] ?? 0), 1),
			'since'       => date('Y-m-d H:i', $use['since']),
			'restarts'    => ['memory' => $use['memoryRestarts'], 'files' => $use['fileRestarts'], 'manual' => $use['manualRestarts']],
			'site'        => $this->site($use['scripts']),
			'findings'    => $this->findings($use),
			'recommended' => $advised,
			'config'      => $this->configLines($advised),
			'settings'    => $this->settingRows($settings),
		];
	}

	/**
	 * @param array<string,string> $settings
	 */
	private function stateWithoutFigures(array $settings): string
	{
		if (!$this->opcache->isInstalled()) {
			return 'missing';
		}
		if ($this->opcache->isFileCacheOnly()) {
			return 'file_cache';
		}

		return self::isOn($settings['opcache.enable'] ?? '') ? 'hidden' : 'off';
	}

	/**
	 * @param array<string,string> $settings
	 *
	 * @return array<string,mixed>
	 */
	private function withoutFigures(string $state, array $settings): array
	{
		$installed = $state !== 'missing';
		$rows      = [];
		foreach ($installed ? [self::MEMORY, self::FILES, self::STRINGS] : [] as $setting) {
			$current = $settings[$setting] ?? '';
			$rows[]  = ['setting' => $setting, 'current' => $current, 'recommended' => $current, 'change' => false];
		}

		return [
			'state'       => $state,
			'meters'      => [],
			'hit_rate'    => null,
			'since'       => null,
			'restarts'    => ['memory' => 0, 'files' => 0, 'manual' => 0],
			'site'        => null,
			'findings'    => [],
			'recommended' => $rows,
			'config'      => $state === 'off' ? 'opcache.enable=1' : '',
			'settings'    => $installed && $state !== 'off' ? $this->settingRows($settings) : [],
		];
	}

	/**
	 * The numbers the rest of the analysis works from, in bytes and counts.
	 *
	 * @param array<string,mixed> $status
	 *
	 * @return array{
	 *     memoryTotal: int, memoryTaken: int, memoryWasted: int, memoryFull: bool,
	 *     files: int, fileSlots: int, scripts: int,
	 *     strings: int, stringsTotal: int,
	 *     memoryRestarts: int, fileRestarts: int, manualRestarts: int, since: int
	 * }
	 */
	private function use(array $status): array
	{
		$memory  = is_array($status['memory_usage'] ?? null) ? $status['memory_usage'] : [];
		$strings = is_array($status['interned_strings_usage'] ?? null) ? $status['interned_strings_usage'] : [];
		$stats   = is_array($status['opcache_statistics'] ?? null) ? $status['opcache_statistics'] : [];
		$used    = self::int($memory, 'used_memory');
		$wasted  = self::int($memory, 'wasted_memory');

		return [
			'memoryTotal'    => $used + $wasted + self::int($memory, 'free_memory'),
			// Memory held by changed files is not free until the next restart.
			'memoryTaken'    => $used + $wasted,
			'memoryWasted'   => $wasted,
			'memoryFull'     => ($status['cache_full'] ?? false) === true,
			'files'          => self::int($stats, 'num_cached_keys'),
			'fileSlots'      => self::int($stats, 'max_cached_keys'),
			'scripts'        => self::int($stats, 'num_cached_scripts'),
			'strings'        => self::int($strings, 'used_memory'),
			'stringsTotal'   => self::int($strings, 'buffer_size'),
			'memoryRestarts' => self::int($stats, 'oom_restarts'),
			'fileRestarts'   => self::int($stats, 'hash_restarts'),
			'manualRestarts' => self::int($stats, 'manual_restarts'),
			'since'          => max(self::int($stats, 'start_time'), self::int($stats, 'last_restart_time')),
		];
	}

	/**
	 * @param array<string,int|bool> $use
	 *
	 * @return list<array<string,mixed>>
	 */
	private function meters(array $use): array
	{
		$memory  = self::percent((int)$use['memoryTaken'], (int)$use['memoryTotal']);
		$files   = self::percent((int)$use['files'], (int)$use['fileSlots']);
		$strings = self::percent((int)$use['strings'], (int)$use['stringsTotal']);

		return [
			[
				'id'          => 'memory',
				'percent'     => $memory,
				'level'       => $use['memoryFull'] === true ? 'error' : self::level($memory),
				'used_human'  => FileUtils::formatBytes((int)$use['memoryTaken']),
				'total_human' => FileUtils::formatBytes((int)$use['memoryTotal']),
			],
			[
				'id'          => 'files',
				'percent'     => $files,
				'level'       => self::level($files),
				'used_human'  => number_format((int)$use['files']),
				'total_human' => number_format((int)$use['fileSlots']),
			],
			[
				'id'          => 'strings',
				'percent'     => $strings,
				'level'       => self::level($strings),
				'used_human'  => FileUtils::formatBytes((int)$use['strings']),
				'total_human' => FileUtils::formatBytes((int)$use['stringsTotal']),
			],
		];
	}

	/**
	 * What is wrong or worth knowing, worst first. A cache with nothing to
	 * report gets one line that says so.
	 *
	 * @param array<string,int|bool> $use
	 *
	 * @return list<array{level: string, key: string, params: array<string,string>}>
	 */
	private function findings(array $use): array
	{
		$memory   = self::percent((int)$use['memoryTaken'], (int)$use['memoryTotal']);
		$files    = self::percent((int)$use['files'], (int)$use['fileSlots']);
		$strings  = self::percent((int)$use['strings'], (int)$use['stringsTotal']);
		$wasted   = self::percent((int)$use['memoryWasted'], (int)$use['memoryTotal']);
		$age      = time() - (int)$use['since'];
		$findings = [];

		$checks = [
			['error', 'out_of_memory', (int)$use['memoryRestarts'] > 0, ['{count}' => (string)$use['memoryRestarts']]],
			['error', 'files_full', (int)$use['fileRestarts'] > 0, ['{count}' => (string)$use['fileRestarts']]],
			['error', 'full', $use['memoryFull'] === true, []],
			['warning', 'memory_high', $memory >= self::HIGH && $use['memoryFull'] !== true, ['{percent}' => (string)$memory]],
			['warning', 'files_high', $files >= self::HIGH, ['{percent}' => (string)$files]],
			['warning', 'strings_high', $strings >= self::HIGH, ['{percent}' => (string)$strings]],
			['warning', 'wasted', $wasted >= self::WASTED, ['{size}' => FileUtils::formatBytes((int)$use['memoryWasted']), '{percent}' => (string)$wasted]],
			['info', 'emptied_on_request', (int)$use['manualRestarts'] > 0, ['{count}' => (string)$use['manualRestarts']]],
			['info', 'still_filling', $age < self::YOUNG, ['{minutes}' => (string)max(1, intdiv($age, 60))]],
		];

		foreach ($checks as [$level, $name, $applies, $params]) {
			if ($applies) {
				$findings[] = ['level' => $level, 'key' => 'cache_sizing.opcache.finding.' . $name, 'params' => $params];
			}
		}

		if ($findings === []) {
			$findings[] = ['level' => 'success', 'key' => 'cache_sizing.opcache.finding.healthy', 'params' => []];
		}

		return $findings;
	}

	/**
	 * The three sizes, each with what it is now and what it should be. A size
	 * is never advised down: a server set larger than today's use needs stays
	 * as its owner set it.
	 *
	 * @param array<string,int|bool> $use
	 * @param array<string,string>   $settings
	 *
	 * @return list<array{setting: string, current: string, recommended: string, change: bool}>
	 */
	private function advise(array $use, array $settings): array
	{
		$stringsNow = (int)round((int)$use['stringsTotal'] / self::MB);
		$stringsNew = $this->stringsSize($use, $stringsNow);
		$memoryNow  = (int)round((int)$use['memoryTotal'] / self::MB);
		// The strings buffer comes out of the memory, so a bigger one counts.
		$memoryNew  = $this->memorySize($use, $memoryNow, ($stringsNew - $stringsNow) * self::MB);
		$filesNew   = $this->filesSize($use);

		return [
			self::row(self::MEMORY, $settings, $memoryNew > $memoryNow ? (string)$memoryNew : null),
			self::row(self::FILES, $settings, $filesNew === null ? null : (string)$filesNew),
			self::row(self::STRINGS, $settings, $stringsNew > $stringsNow ? (string)$stringsNew : null),
		];
	}

	/**
	 * @param array<string,int|bool> $use
	 */
	private function memorySize(array $use, int $now, int $extraBytes): int
	{
		$needed   = (int)$use['memoryTaken'] + $extraBytes;
		$mustGrow = (int)$use['memoryRestarts'] > 0 || $use['memoryFull'] === true;

		if (!$mustGrow && self::percent($needed, (int)$use['memoryTotal']) < self::HIGH) {
			return $now;
		}

		$target = $needed / self::TARGET / self::MB;
		if ($mustGrow) {
			// After a restart the cache is nearly empty, so its use says
			// little about what it needs.
			$target = max($target, $now * 2);
		}

		return max($now, self::sizeFor($target, self::MEMORY_SIZES));
	}

	/**
	 * @param array<string,int|bool> $use
	 */
	private function stringsSize(array $use, int $now): int
	{
		if (self::percent((int)$use['strings'], (int)$use['stringsTotal']) < self::HIGH) {
			return $now;
		}

		return max($now, self::sizeFor((int)$use['strings'] / self::TARGET / self::MB, self::STRING_SIZES));
	}

	/**
	 * The opcache.max_accelerated_files value to move to, or null to keep
	 * the one in use.
	 *
	 * @param array<string,int|bool> $use
	 */
	private function filesSize(array $use): ?int
	{
		$slots    = (int)$use['fileSlots'];
		$mustGrow = (int)$use['fileRestarts'] > 0;

		if (!$mustGrow && self::percent((int)$use['files'], $slots) < self::HIGH) {
			return null;
		}

		$target = max((int)$use['files'] / self::TARGET, $mustGrow ? $slots + 1 : 0);
		foreach (self::FILE_SIZES as $setting => $given) {
			if ($given >= $target) {
				return $given > $slots ? $setting : null;
			}
		}

		$largest = array_key_last(self::FILE_SIZES);

		return self::FILE_SIZES[$largest] > $slots ? $largest : null;
	}

	/**
	 * The smallest listed size that holds the target; past the list, the
	 * target rounded up to a whole GB.
	 *
	 * @param list<int> $sizes
	 */
	private static function sizeFor(float $targetMb, array $sizes): int
	{
		foreach ($sizes as $size) {
			if ($size >= $targetMb) {
				return $size;
			}
		}

		return (int)ceil($targetMb / 1024) * 1024;
	}

	/**
	 * @param array<string,string> $settings
	 *
	 * @return array{setting: string, current: string, recommended: string, change: bool}
	 */
	private static function row(string $setting, array $settings, ?string $new): array
	{
		$current = $settings[$setting] ?? '';

		return ['setting' => $setting, 'current' => $current, 'recommended' => $new ?? $current, 'change' => $new !== null];
	}

	/**
	 * @param list<array{setting: string, current: string, recommended: string, change: bool}> $advised
	 */
	private function configLines(array $advised): string
	{
		$lines = [];
		foreach ($advised as $row) {
			if ($row['change']) {
				$lines[] = $row['setting'] . '=' . $row['recommended'];
			}
		}

		return implode("\n", $lines);
	}

	/**
	 * How much of the cache this install holds. Its files are the ones under
	 * the project, its cache folder (compiled templates) and its data folder
	 * (extensions).
	 *
	 * @return array<string,mixed>|null
	 */
	private function site(int $cachedScripts): ?array
	{
		if ($cachedScripts > self::FILE_LIST_LIMIT) {
			return ['skipped' => true];
		}

		$scripts = $this->opcache->status(true)['scripts'] ?? null;
		if (!is_array($scripts)) {
			return null;
		}

		$folders = $this->siteFolders();
		$mine    = ['files' => 0, 'bytes' => 0];
		$others  = ['files' => 0, 'bytes' => 0];

		foreach ($scripts as $path => $script) {
			$file  = is_array($script) && is_string($script['full_path'] ?? null) ? $script['full_path'] : (string)$path;
			$bytes = is_array($script) ? self::int($script, 'memory_consumption') : 0;

			if (self::isUnder($file, $folders)) {
				$mine['files']++;
				$mine['bytes'] += $bytes;

				continue;
			}
			$others['files']++;
			$others['bytes'] += $bytes;
		}

		return [
			'skipped'           => false,
			'files'             => $mine['files'],
			'files_human'       => number_format($mine['files']),
			'bytes'             => $mine['bytes'],
			'bytes_human'       => FileUtils::formatBytes($mine['bytes']),
			'other_files'       => $others['files'],
			'other_files_human' => number_format($others['files']),
			'other_bytes'       => $others['bytes'],
			'other_bytes_human' => FileUtils::formatBytes($others['bytes']),
		];
	}

	/**
	 * @return list<string> each ending in a slash
	 */
	private function siteFolders(): array
	{
		$folders = [];
		foreach ([$this->config->root, $this->config->cachedir, $this->config->datadir] as $folder) {
			if ($folder === '') {
				continue;
			}
			// OPcache lists files by their real path.
			$real      = realpath($folder);
			$folders[] = rtrim(str_replace('\\', '/', $real === false ? $folder : $real), '/') . '/';
		}

		return array_values(array_unique($folders));
	}

	/**
	 * @param list<string> $folders
	 */
	private static function isUnder(string $file, array $folders): bool
	{
		$file = str_replace('\\', '/', $file);

		return array_any($folders, static fn (string $folder): bool => str_starts_with($file, $folder));
	}

	/**
	 * Settings that are not sizes but change how the cache behaves.
	 *
	 * @param array<string,string> $settings
	 *
	 * @return list<array{setting: string, value: string, key: string, params: array<string,string>}>
	 */
	private function settingRows(array $settings): array
	{
		$checks  = self::isOn($settings['opcache.validate_timestamps'] ?? '');
		$seconds = (string)(int)($settings['opcache.revalidate_freq'] ?? '0');
		$rule    = match (true) {
			!$checks         => 'never_checks',
			$seconds === '0' => 'checks_always',
			default          => 'checks_every',
		};

		$rows = [[
			'setting' => 'opcache.validate_timestamps',
			'value'   => $checks ? '1' : '0',
			'key'     => 'cache_sizing.opcache.setting.' . $rule,
			'params'  => $rule === 'checks_every' ? ['{seconds}' => $seconds] : [],
		]];

		$fileCache = $settings['opcache.file_cache'] ?? '';
		if ($fileCache !== '') {
			$rows[] = [
				'setting' => 'opcache.file_cache',
				'value'   => $fileCache,
				'key'     => 'cache_sizing.opcache.setting.file_cache',
				'params'  => [],
			];
		}

		return $rows;
	}

	private static function level(float $percent): string
	{
		return match (true) {
			$percent >= self::FULL => 'error',
			$percent >= self::HIGH => 'warning',
			default                => 'ok',
		};
	}

	private static function percent(int $part, int $whole): float
	{
		return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
	}

	private static function isOn(string $value): bool
	{
		return filter_var($value, FILTER_VALIDATE_BOOL);
	}

	/**
	 * @param array<array-key,mixed> $values
	 */
	private static function int(array $values, string $key): int
	{
		return is_numeric($values[$key] ?? null) ? (int)$values[$key] : 0;
	}
}
