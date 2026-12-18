<?php

declare(strict_types=1);

use TotalCMS\Domain\Cache\OPcacheAdvisor;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Support\Config;

/**
 * An OPcache that reports what the test gives it, and counts how often the
 * full file list was asked for.
 *
 * @param array<string,mixed>|null $status
 * @param array<string,string>     $settings
 */
function opcacheAdvisorFake(?array $status, array $settings = [], bool $installed = true, bool $fileCacheOnly = false): OPcacheService
{
	return new class($status, $settings, $installed, $fileCacheOnly) extends OPcacheService {
		public int $fileListReads = 0;

		/**
		 * @param array<string,mixed>|null $fakeStatus
		 * @param array<string,string>     $fakeSettings
		 */
		public function __construct(
			private readonly ?array $fakeStatus,
			private readonly array $fakeSettings,
			private readonly bool $fakeInstalled,
			private readonly bool $fakeFileCacheOnly,
		) {
		}

		#[Override]
		public function status(bool $withScripts = false): ?array
		{
			if ($this->fakeStatus === null) {
				return null;
			}
			if ($withScripts) {
				$this->fileListReads++;

				return $this->fakeStatus;
			}

			return array_diff_key($this->fakeStatus, ['scripts' => true]);
		}

		#[Override]
		public function settings(): array
		{
			return $this->fakeSettings + [
				'opcache.enable'                  => '1',
				'opcache.memory_consumption'      => '128',
				'opcache.max_accelerated_files'   => '10000',
				'opcache.interned_strings_buffer' => '8',
				'opcache.validate_timestamps'     => '1',
				'opcache.revalidate_freq'         => '2',
				'opcache.file_cache'              => '',
			];
		}

		#[Override]
		public function isInstalled(): bool
		{
			return $this->fakeInstalled;
		}

		#[Override]
		public function isFileCacheOnly(): bool
		{
			return $this->fakeFileCacheOnly;
		}
	};
}

/**
 * A healthy cache three days old: 60 of 128 MB, 2,400 of 16,229 file slots,
 * 4 of 8 MB of strings.
 *
 * @param array<string,mixed> $changes
 *
 * @return array<string,mixed>
 */
function opcacheAdvisorStatus(array $changes = []): array
{
	$mb = 1048576;

	return array_replace_recursive([
		'opcache_enabled' => true,
		'cache_full'      => false,
		'memory_usage'    => [
			'used_memory'   => 60 * $mb,
			'free_memory'   => 68 * $mb,
			'wasted_memory' => 0,
		],
		'interned_strings_usage' => [
			'buffer_size' => 8 * $mb,
			'used_memory' => 4 * $mb,
		],
		'opcache_statistics' => [
			'num_cached_scripts' => 2000,
			'num_cached_keys'    => 2400,
			'max_cached_keys'    => 16229,
			'start_time'         => time() - 3 * 86400,
			'last_restart_time'  => 0,
			'oom_restarts'       => 0,
			'hash_restarts'      => 0,
			'manual_restarts'    => 0,
			'opcache_hit_rate'   => 99.04,
		],
		'scripts' => [],
	], $changes);
}

function opcacheAdvisorFor(OPcacheService $opcache): OPcacheAdvisor
{
	$config           = new ReflectionClass(Config::class)->newInstanceWithoutConstructor();
	$config->root     = '/srv/site1';
	$config->cachedir = '/srv/site1/cache';
	$config->datadir  = '/srv/data1';

	return new OPcacheAdvisor($opcache, $config);
}

/**
 * @param array<string,mixed> $analysis
 *
 * @return list<string>
 */
function opcacheAdvisorFindings(array $analysis): array
{
	return array_column($analysis['findings'], 'key');
}

/**
 * @param array<string,mixed> $analysis
 *
 * @return array<string,mixed>
 */
function opcacheAdvisorSetting(array $analysis, string $setting): array
{
	foreach ($analysis['recommended'] as $row) {
		if ($row['setting'] === $setting) {
			return $row;
		}
	}

	return [];
}

describe('state', function (): void {
	it('says OPcache is missing when PHP has no OPcache', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(null, [], installed: false))->analyze();

		expect($analysis['state'])->toBe('missing')
			->and($analysis['meters'])->toBe([]);
	});

	it('says OPcache is off, and how to switch it on', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(null, ['opcache.enable' => '0']))->analyze();

		expect($analysis['state'])->toBe('off')
			->and($analysis['config'])->toBe('opcache.enable=1');
	});

	it('knows a host that runs OPcache from files only', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(null, [], fileCacheOnly: true))->analyze();

		expect($analysis['state'])->toBe('file_cache')
			->and($analysis['meters'])->toBe([])
			->and($analysis['config'])->toBe('');
	});

	it('knows a host that keeps the figures to itself', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(null))->analyze();

		expect($analysis['state'])->toBe('hidden')
			->and($analysis['meters'])->toBe([])
			->and(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption')['current'])->toBe('128');
	});
});

describe('a cache with room', function (): void {
	it('reports how full memory, the file table and the strings buffer are', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus()))->analyze();

		expect($analysis['state'])->toBe('active')
			->and(array_column($analysis['meters'], 'percent', 'id'))->toBe(['memory' => 46.9, 'files' => 14.8, 'strings' => 50.0])
			->and(array_column($analysis['meters'], 'level', 'id'))->toBe(['memory' => 'ok', 'files' => 'ok', 'strings' => 'ok'])
			->and($analysis['hit_rate'])->toBe(99.0);
	});

	it('finds nothing to change', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus()))->analyze();

		expect(opcacheAdvisorFindings($analysis))->toBe(['cache_sizing.opcache.finding.healthy'])
			->and(array_column($analysis['recommended'], 'change'))->toBe([false, false, false])
			->and($analysis['config'])->toBe('');
	});

	it('never advises less than the server already has', function (): void {
		$mb       = 1048576;
		$status   = opcacheAdvisorStatus(['memory_usage' => ['used_memory' => 60 * $mb, 'free_memory' => 964 * $mb]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status, ['opcache.memory_consumption' => '1024']))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption'))
			->toMatchArray(['current' => '1024', 'recommended' => '1024', 'change' => false]);
	});
});

describe('memory', function (): void {
	it('advises more when the cache is nearly full', function (): void {
		$mb       = 1048576;
		$status   = opcacheAdvisorStatus(['memory_usage' => ['used_memory' => 110 * $mb, 'free_memory' => 18 * $mb]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		// 110 MB should fill about 70% of the cache: 157 MB, so the next size up.
		expect(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption'))
			->toMatchArray(['current' => '128', 'recommended' => '192', 'change' => true])
			->and(opcacheAdvisorFindings($analysis))->toBe(['cache_sizing.opcache.finding.memory_high'])
			->and($analysis['config'])->toBe('opcache.memory_consumption=192');
	});

	it('doubles the memory after OPcache ran out and emptied itself', function (): void {
		// Just after a restart the cache looks empty, so its use says nothing.
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['oom_restarts' => 3]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption'))
			->toMatchArray(['recommended' => '256', 'change' => true])
			->and($analysis['findings'][0])->toBe([
				'level'  => 'error',
				'key'    => 'cache_sizing.opcache.finding.out_of_memory',
				'params' => ['{count}' => '3'],
			])
			->and($analysis['restarts']['memory'])->toBe(3);
	});

	it('doubles the memory when the cache is full', function (): void {
		$mb       = 1048576;
		$status   = opcacheAdvisorStatus(['cache_full' => true, 'memory_usage' => ['used_memory' => 127 * $mb, 'free_memory' => $mb]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption')['recommended'])->toBe('256')
			->and(opcacheAdvisorFindings($analysis))->toBe(['cache_sizing.opcache.finding.full'])
			->and(array_column($analysis['meters'], 'level', 'id')['memory'])->toBe('error');
	});

	it('points out memory held by files that have changed', function (): void {
		$mb       = 1048576;
		$status   = opcacheAdvisorStatus(['memory_usage' => ['used_memory' => 60 * $mb, 'free_memory' => 48 * $mb, 'wasted_memory' => 20 * $mb]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect($analysis['findings'])->toBe([[
			'level'  => 'warning',
			'key'    => 'cache_sizing.opcache.finding.wasted',
			'params' => ['{size}' => '20 MB', '{percent}' => '15.6'],
		]]);
	});
});

describe('the file table', function (): void {
	it('advises the next size when it is nearly full', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['num_cached_keys' => 14000]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.max_accelerated_files'))
			->toMatchArray(['current' => '10000', 'recommended' => '20000', 'change' => true])
			->and(opcacheAdvisorFindings($analysis))->toBe(['cache_sizing.opcache.finding.files_high']);
	});

	it('sizes it for the files cached now, not one step at a time', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['num_cached_keys' => 30000, 'max_cached_keys' => 32531]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status, ['opcache.max_accelerated_files' => '20000']))->analyze();

		// 30,000 files should fill about 70% of the table: 42,857 slots.
		expect(opcacheAdvisorSetting($analysis, 'opcache.max_accelerated_files')['recommended'])->toBe('50000');
	});

	it('advises a bigger one after it filled and OPcache emptied itself', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['hash_restarts' => 2]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.max_accelerated_files'))
			->toMatchArray(['recommended' => '20000', 'change' => true])
			->and($analysis['findings'][0])->toBe([
				'level'  => 'error',
				'key'    => 'cache_sizing.opcache.finding.files_full',
				'params' => ['{count}' => '2'],
			]);
	});

	it('keeps a custom size that is already large enough', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['max_cached_keys' => 32531]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status, ['opcache.max_accelerated_files' => '30000']))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.max_accelerated_files'))
			->toMatchArray(['current' => '30000', 'recommended' => '30000', 'change' => false]);
	});
});

describe('the strings buffer', function (): void {
	it('advises a bigger one when it is nearly full', function (): void {
		$mb       = 1048576;
		$status   = opcacheAdvisorStatus(['interned_strings_usage' => ['used_memory' => (int)(7.5 * $mb)]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect(opcacheAdvisorSetting($analysis, 'opcache.interned_strings_buffer'))
			->toMatchArray(['current' => '8', 'recommended' => '16', 'change' => true])
			->and(opcacheAdvisorFindings($analysis))->toBe(['cache_sizing.opcache.finding.strings_high'])
			// The memory has room for 8 MB more, so it stays as it is.
			->and(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption')['change'])->toBeFalse()
			->and($analysis['config'])->toBe('opcache.interned_strings_buffer=16');
	});

	it('counts the bigger buffer against the memory, which it comes out of', function (): void {
		$mb     = 1048576;
		$status = opcacheAdvisorStatus([
			'memory_usage'           => ['used_memory' => 98 * $mb, 'free_memory' => 30 * $mb],
			'interned_strings_usage' => ['used_memory' => (int)(7.5 * $mb)],
		]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		// 98 MB is 77% of 128: fine alone. With 8 MB more for strings it is 83%.
		expect(opcacheAdvisorSetting($analysis, 'opcache.memory_consumption'))
			->toMatchArray(['recommended' => '192', 'change' => true])
			->and($analysis['config'])->toBe("opcache.memory_consumption=192\nopcache.interned_strings_buffer=16");
	});
});

describe('restarts', function (): void {
	it('mentions a cache that was emptied on request', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['manual_restarts' => 4]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect($analysis['findings'])->toBe([[
			'level'  => 'info',
			'key'    => 'cache_sizing.opcache.finding.emptied_on_request',
			'params' => ['{count}' => '4'],
		]])
			->and(array_column($analysis['recommended'], 'change'))->toBe([false, false, false]);
	});

	it('warns that a cache emptied minutes ago is still filling', function (): void {
		$emptied  = time() - 600;
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['last_restart_time' => $emptied]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect($analysis['findings'])->toBe([[
			'level'  => 'info',
			'key'    => 'cache_sizing.opcache.finding.still_filling',
			'params' => ['{minutes}' => '10'],
		]])
			->and($analysis['since'])->toBe(date('Y-m-d H:i', $emptied));
	});

	it('never says a cache was emptied 0 minutes ago', function (): void {
		$status   = opcacheAdvisorStatus(['opcache_statistics' => ['last_restart_time' => time() - 5]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect($analysis['findings'][0]['params'])->toBe(['{minutes}' => '1']);
	});
});

describe('this site\'s share', function (): void {
	it('counts only the files in this site\'s folders', function (): void {
		$status = opcacheAdvisorStatus(['scripts' => [
			'/srv/site1/vendor/a.php'       => ['full_path' => '/srv/site1/vendor/a.php', 'memory_consumption' => 1000],
			'/srv/site1/cache/twig/b.php'   => ['full_path' => '/srv/site1/cache/twig/b.php', 'memory_consumption' => 2000],
			'/srv/data1/extensions/c.php'   => ['full_path' => '/srv/data1/extensions/c.php', 'memory_consumption' => 4000],
			'/srv/site10/vendor/a.php'      => ['full_path' => '/srv/site10/vendor/a.php', 'memory_consumption' => 8000],
			'/srv/data1-old/extensions.php' => ['full_path' => '/srv/data1-old/extensions.php', 'memory_consumption' => 16000],
		]]);
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake($status))->analyze();

		expect($analysis['site'])->toMatchArray([
			'skipped'     => false,
			'files'       => 3,
			'bytes'       => 7000,
			'other_files' => 2,
			'other_bytes' => 24000,
		]);
	});

	it('leaves the file list alone on a server that caches a great many files', function (): void {
		$opcache  = opcacheAdvisorFake(opcacheAdvisorStatus(['opcache_statistics' => [
			'num_cached_scripts' => 30001,
			'num_cached_keys'    => 30001,
			'max_cached_keys'    => 130987,
		]]));
		$analysis = opcacheAdvisorFor($opcache)->analyze();

		expect($analysis['site'])->toBe(['skipped' => true])
			->and($opcache->fileListReads)->toBe(0);
	});

	it('reads the file list once for a server of ordinary size', function (): void {
		$opcache = opcacheAdvisorFake(opcacheAdvisorStatus());
		opcacheAdvisorFor($opcache)->analyze();

		expect($opcache->fileListReads)->toBe(1);
	});
});

describe('settings', function (): void {
	it('says how often PHP looks for changed files', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus(), ['opcache.revalidate_freq' => '60']))->analyze();

		expect($analysis['settings'][0])->toBe([
			'setting' => 'opcache.validate_timestamps',
			'value'   => '1',
			'key'     => 'cache_sizing.opcache.setting.checks_every',
			'params'  => ['{seconds}' => '60'],
		]);
	});

	it('says when PHP looks on every request', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus(), ['opcache.revalidate_freq' => '0']))->analyze();

		expect($analysis['settings'][0]['key'])->toBe('cache_sizing.opcache.setting.checks_always');
	});

	it('says when PHP never looks, so an update needs a reload', function (): void {
		$analysis = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus(), ['opcache.validate_timestamps' => '0']))->analyze();

		expect($analysis['settings'][0])->toMatchArray([
			'value' => '0',
			'key'   => 'cache_sizing.opcache.setting.never_checks',
		]);
	});

	it('says whether compiled code is also kept on disk', function (): void {
		$without = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus()))->analyze();
		$with    = opcacheAdvisorFor(opcacheAdvisorFake(opcacheAdvisorStatus(), ['opcache.file_cache' => '/var/cache/php']))->analyze();

		expect(array_column($without['settings'], 'key'))->not->toContain('cache_sizing.opcache.setting.file_cache')
			->and($with['settings'][1])->toBe([
				'setting' => 'opcache.file_cache',
				'value'   => '/var/cache/php',
				'key'     => 'cache_sizing.opcache.setting.file_cache',
				'params'  => [],
			]);
	});
});
