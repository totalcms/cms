<?php

declare(strict_types=1);

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheService;
use TotalCMS\Domain\ImageWorks\Cache\Service\ImageCacheUsage;
use TotalCMS\Support\Config;

// ImageCacheService deletes directories under the data dir, which is where the
// customer's images live. It runs against a real temp filesystem here rather
// than a mocked one: the property worth proving is that it removes .cache and
// nothing else, and a mocked filesystem would only prove the calls it was told
// to expect.

/**
 * Lay out a data dir:
 *   {collection}/{object}/{property}/photo.jpg
 *   {collection}/{object}/{property}/.cache/{n}.jpg
 *
 * @param array<string,int> $objects object id => number of cached derivatives
 */
function imageCacheTree(string $datadir, string $collection, array $objects): void
{
	foreach ($objects as $object => $cachedFiles) {
		$dir = "$datadir/$collection/$object/image";
		mkdir($dir, 0700, true);
		file_put_contents("$dir/photo.jpg", 'original-bytes');

		if ($cachedFiles > 0) {
			mkdir("$dir/.cache", 0700, true);
			for ($i = 0; $i < $cachedFiles; $i++) {
				file_put_contents("$dir/.cache/derivative-$i.jpg", str_repeat('x', 1024));
			}
		}
	}
}

/**
 * @param array<string,mixed> $cached what getComputedData() returns
 * @param array<string,mixed> $imageworks the `imageworks` settings
 */
function imageCacheService(string $datadir, mixed $cached = null, ?CacheManager &$cache = null, array $imageworks = []): ImageCacheService
{
	$config             = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->datadir    = $datadir;
	$config->imageworks = $imageworks;

	$cache = test()->createMock(CacheManager::class);
	$cache->method('getComputedData')->willReturn($cached);
	$cache->method('storeComputedData')->willReturn(true);
	$cache->method('clearComputedData')->willReturn(true);

	return new ImageCacheService($config, $cache, new ImageCacheUsage($config));
}

/**
 * Say the site began to record what it serves this many days ago. Without
 * it the recording starts now, and nothing can be found unused yet.
 */
function imageCacheRecordingSince(string $datadir, int $daysAgo): void
{
	@mkdir("$datadir/.system/imageworks-cache", 0700, true);
	file_put_contents("$datadir/.system/imageworks-cache/since", (string)(time() - $daysAgo * 86400));
}

/** A render made `$madeDaysAgo` days ago and last served `$servedDaysAgo` days ago. */
function imageCacheAge(string $file, int $madeDaysAgo, ?int $servedDaysAgo = null): void
{
	touch($file, time() - $madeDaysAgo * 86400, time() - ($servedDaysAgo ?? $madeDaysAgo) * 86400);
	clearstatcache();
}

beforeEach(function (): void {
	$this->datadir = sys_get_temp_dir() . '/tcms-imgcache-' . uniqid('', true);
	mkdir($this->datadir, 0700, true);
});

afterEach(function (): void {
	exec('rm -rf ' . escapeshellarg($this->datadir));
});

describe('ImageCacheService::clearCollectionImageCache', function (): void {
	it('removes .cache directories and leaves the originals untouched', function (): void {
		// The assertion that matters. Everything else in this class is
		// reporting; this is the part that deletes customer data.
		imageCacheTree($this->datadir, 'blog', ['post-1' => 3, 'post-2' => 2]);

		imageCacheService($this->datadir)->clearCollectionImageCache('blog');

		expect(is_dir($this->datadir . '/blog/post-1/image/.cache'))->toBeFalse();
		expect(is_dir($this->datadir . '/blog/post-2/image/.cache'))->toBeFalse();
		expect(file_exists($this->datadir . '/blog/post-1/image/photo.jpg'))->toBeTrue();
		expect(file_exists($this->datadir . '/blog/post-2/image/photo.jpg'))->toBeTrue();
		expect(file_get_contents($this->datadir . '/blog/post-1/image/photo.jpg'))->toBe('original-bytes');
	});

	it('leaves other collections alone', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2]);
		imageCacheTree($this->datadir, 'gallery', ['shoot-1' => 2]);

		imageCacheService($this->datadir)->clearCollectionImageCache('blog');

		expect(is_dir($this->datadir . '/blog/post-1/image/.cache'))->toBeFalse();
		expect(is_dir($this->datadir . '/gallery/shoot-1/image/.cache'))->toBeTrue();
	});

	it('succeeds on a collection that has nothing cached', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 0]);

		expect(imageCacheService($this->datadir)->clearCollectionImageCache('blog'))->toBeTrue();
		expect(file_exists($this->datadir . '/blog/post-1/image/photo.jpg'))->toBeTrue();
	});

	it('refuses a collection that does not exist', function (): void {
		expect(fn () => imageCacheService($this->datadir)->clearCollectionImageCache('nope'))
			->toThrow(RuntimeException::class, 'Collection directory does not exist');
	});

	it('refuses a collection name that walks out of the data dir', function (string $name): void {
		// The name came straight from the request body, and the path was a
		// plain join: `../` cleared every .cache folder under the data dir's
		// parent, and `../../..` walked the disk (security scan, 2026-10-30).
		$outside = dirname($this->datadir) . '/' . basename($this->datadir) . '-outside';
		imageCacheTree($outside, 'site', ['page' => 1]);
		$name = str_replace('{outside}', basename($outside), $name);

		try {
			expect(fn () => imageCacheService($this->datadir)->clearCollectionImageCache($name))
				->toThrow(InvalidArgumentException::class, 'Invalid collection');
			expect(fn () => imageCacheService($this->datadir)->getCollectionImageCacheStats($name))
				->toThrow(InvalidArgumentException::class, 'Invalid collection');
			expect(is_dir("$outside/site/page/image/.cache"))->toBeTrue();
		} finally {
			exec('rm -rf ' . escapeshellarg($outside));
		}
	})->with(['../{outside}', '..', '.', 'blog/../../{outside}', '..\\{outside}', '/{outside}', '']);

	it('invalidates the cached stats, which are now wrong', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 1]);

		$cache   = null;
		$service = imageCacheService($this->datadir, null, $cache);
		$cache->expects(test()->atLeastOnce())->method('clearComputedData')->with('image_cache_stats');

		$service->clearCollectionImageCache('blog');
	});
});

describe('ImageCacheService::getCollectionImageCacheStats', function (): void {
	it('counts cache directories, files and bytes', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 3, 'post-2' => 2]);

		$stats = imageCacheService($this->datadir)->getCollectionImageCacheStats('blog');

		expect($stats['exists'])->toBeTrue();
		expect($stats['collection'])->toBe('blog');
		expect($stats['cache_directories'])->toBe(2);
		expect($stats['cached_files'])->toBe(5);
		expect($stats['total_size_bytes'])->toBe(5 * 1024);
		expect($stats['total_size_mb'])->toBe(round(5 * 1024 / 1024 / 1024, 2));
	});

	it('reports a missing collection without throwing', function (): void {
		// The admin screen asks for stats on whatever it lists; a collection
		// that has gone away must not break the page.
		$stats = imageCacheService($this->datadir)->getCollectionImageCacheStats('nope');

		expect($stats['exists'])->toBeFalse();
		expect($stats['cached_files'])->toBe(0);
		expect($stats['total_size_bytes'])->toBe(0);
	});

	it('reports zeros for a collection with no cache', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 0]);

		$stats = imageCacheService($this->datadir)->getCollectionImageCacheStats('blog');

		expect($stats['exists'])->toBeTrue();
		expect($stats['cache_directories'])->toBe(0);
		expect($stats['cached_files'])->toBe(0);
	});
});

describe('ImageCacheService::getAllCollectionImageCacheStats', function (): void {
	it('returns the cached figures without touching disk', function (): void {
		$precomputed = [['collection' => 'blog', 'cached_files' => 99]];

		$stats = imageCacheService($this->datadir, $precomputed)->getAllCollectionImageCacheStats();

		expect($stats)->toBe($precomputed);
	});

	it('recomputes and stores when the cache is empty', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2]);

		$cache   = null;
		$service = imageCacheService($this->datadir, null, $cache);
		$cache->expects(test()->once())->method('storeComputedData')
			->with('image_cache_stats', test()->anything(), 3 * 60 * 60)
			->willReturn(true);

		$stats = $service->getAllCollectionImageCacheStats();

		expect($stats)->toHaveCount(1);
		expect($stats[0]['collection'])->toBe('blog');
	});

	it('bypasses a populated cache when asked to refresh', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2]);
		$stale = [['collection' => 'stale', 'cached_files' => 1]];

		$stats = imageCacheService($this->datadir, $stale)->getAllCollectionImageCacheStats(forceRefresh: true);

		expect($stats[0]['collection'])->toBe('blog');
	});

	it('lists only collections that actually have cached files', function (): void {
		// The admin screen is a list of things worth clearing; a collection with
		// nothing cached is noise.
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2]);
		imageCacheTree($this->datadir, 'pages', ['home' => 0]);

		$stats = imageCacheService($this->datadir)->getAllCollectionImageCacheStats();

		expect(array_column($stats, 'collection'))->toBe(['blog']);
	});

	it('sorts collections by name', function (): void {
		imageCacheTree($this->datadir, 'zebra', ['a' => 1]);
		imageCacheTree($this->datadir, 'alpha', ['a' => 1]);
		imageCacheTree($this->datadir, 'mango', ['a' => 1]);

		$stats = imageCacheService($this->datadir)->getAllCollectionImageCacheStats();

		expect(array_column($stats, 'collection'))->toBe(['alpha', 'mango', 'zebra']);
	});
});

describe('ImageCacheService::clearAllCollectionImageCaches', function (): void {
	it('clears every collection and counts what it processed', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2]);
		imageCacheTree($this->datadir, 'gallery', ['shoot-1' => 3]);

		$result = imageCacheService($this->datadir)->clearAllCollectionImageCaches();

		expect($result['collections_processed'])->toBe(2);
		expect($result['errors'])->toBe([]);
		expect(is_dir($this->datadir . '/blog/post-1/image/.cache'))->toBeFalse();
		expect(is_dir($this->datadir . '/gallery/shoot-1/image/.cache'))->toBeFalse();
		expect(file_exists($this->datadir . '/blog/post-1/image/photo.jpg'))->toBeTrue();
	});

	it('counts the cache directories it removed, not just the collections', function (): void {
		// One collection, two objects, so two .cache directories. The summary
		// used to hardcode 0 here: clearCollectionImageCache() returns a bool,
		// so there was nothing to total. removeCacheDirectories() returns the
		// count that this now adds up.
		imageCacheTree($this->datadir, 'blog', ['post-1' => 5, 'post-2' => 5]);

		$result = imageCacheService($this->datadir)->clearAllCollectionImageCaches();

		expect($result['collections_processed'])->toBe(1);
		expect($result['cache_directories_cleared'])->toBe(2);
	});

	it('totals cache directories across every collection', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 2, 'post-2' => 1]);
		imageCacheTree($this->datadir, 'gallery', ['shoot-1' => 3]);
		imageCacheTree($this->datadir, 'pages', ['home' => 0]);

		$result = imageCacheService($this->datadir)->clearAllCollectionImageCaches();

		expect($result['collections_processed'])->toBe(3);
		// blog has two cached objects, gallery one, pages none.
		expect($result['cache_directories_cleared'])->toBe(3);
	});

	it('reports zero when there was nothing cached to clear', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post-1' => 0]);

		$result = imageCacheService($this->datadir)->clearAllCollectionImageCaches();

		expect($result['collections_processed'])->toBe(1);
		expect($result['cache_directories_cleared'])->toBe(0);
	});

	it('refuses to run when the data directory is missing', function (): void {
		$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->datadir = $this->datadir . '/gone';
		$service         = new ImageCacheService($config, test()->createStub(CacheManager::class), new ImageCacheUsage($config));

		expect(fn () => $service->clearAllCollectionImageCaches())
			->toThrow(RuntimeException::class, 'Data directory does not exist');
	});
});

describe('ImageCacheUsage', function (): void {
	it('starts recording once, and keeps the day it started', function (): void {
		$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->datadir = $this->datadir;
		$usage           = new ImageCacheUsage($config);

		$since = $usage->since();
		expect(time() - $since)->toBeLessThan(5)
			->and((int)file_get_contents($this->datadir . '/.system/imageworks-cache/since'))->toBe($since);

		imageCacheRecordingSince($this->datadir, 45);
		expect(time() - $usage->since())->toBeGreaterThanOrEqual(45 * 86400);
	});

	it('answers now when it cannot write, so nothing is ever found unused', function (): void {
		$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->datadir = '/dev/null/nowhere';

		expect(time() - (new ImageCacheUsage($config))->since())->toBeLessThan(5);
	});

	it('takes the later of made and served, and never a day before recording began', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 1]);
		$file = $this->datadir . '/blog/post/image/.cache/derivative-0.jpg';

		$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->datadir = $this->datadir;
		$usage           = new ImageCacheUsage($config);

		imageCacheAge($file, 90, 10);
		expect(time() - $usage->lastUsed(new SplFileInfo($file), 0))->toBeGreaterThanOrEqual(10 * 86400)->toBeLessThan(11 * 86400);

		// Recording began 3 days ago: what happened before that is not known.
		$since = time() - 3 * 86400;
		expect($usage->lastUsed(new SplFileInfo($file), $since))->toBe($since);
	});

	it('does nothing for a file that is not there', function (): void {
		$config          = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->datadir = $this->datadir;

		(new ImageCacheUsage($config))->served('blog/post/image/.cache/gone.jpg');

		expect(is_dir($this->datadir . '/.system'))->toBeFalse();
	});
});

describe('ImageCacheService::clearUnused', function (): void {
	it('clears the renders nobody asked for in the days given and keeps the rest', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 3]);
		imageCacheRecordingSince($this->datadir, 120);
		$cache = $this->datadir . '/blog/post/image/.cache';
		imageCacheAge("$cache/derivative-0.jpg", 100);        // made long ago, never served again
		imageCacheAge("$cache/derivative-1.jpg", 100, 5);     // made long ago, served this week
		imageCacheAge("$cache/derivative-2.jpg", 31);

		$result = imageCacheService($this->datadir)->clearUnused(30);

		expect($result['files'])->toBe(2)
			->and($result['bytes'])->toBe(2048)
			->and($result['collections'])->toBe(['blog' => ['files' => 2, 'bytes' => 2048]])
			->and($result['errors'])->toBe([])
			->and(is_file("$cache/derivative-0.jpg"))->toBeFalse()
			->and(is_file("$cache/derivative-1.jpg"))->toBeTrue()
			->and(is_file("$cache/derivative-2.jpg"))->toBeFalse()
			->and(is_file($this->datadir . '/blog/post/image/photo.jpg'))->toBeTrue();
	});

	it('removes the folders it leaves empty and no others', function (): void {
		imageCacheTree($this->datadir, 'blog', ['old' => 0, 'mixed' => 0]);
		imageCacheRecordingSince($this->datadir, 120);

		// Glide's layout: .cache/{file name}/{hash}
		foreach (['old' => ['a' => 90, 'b' => 90], 'mixed' => ['a' => 90, 'b' => 1]] as $object => $renders) {
			foreach ($renders as $name => $days) {
				mkdir("$this->datadir/blog/$object/image/.cache/$name.jpg", 0700, true);
				file_put_contents("$this->datadir/blog/$object/image/.cache/$name.jpg/hash", 'x');
				imageCacheAge("$this->datadir/blog/$object/image/.cache/$name.jpg/hash", $days);
			}
		}

		expect(imageCacheService($this->datadir)->clearUnused(30)['files'])->toBe(3)
			->and(is_dir("$this->datadir/blog/old/image/.cache"))->toBeFalse()
			->and(is_file("$this->datadir/blog/old/image/photo.jpg"))->toBeTrue()
			->and(is_dir("$this->datadir/blog/mixed/image/.cache/a.jpg"))->toBeFalse()
			->and(is_file("$this->datadir/blog/mixed/image/.cache/b.jpg/hash"))->toBeTrue();
	});

	it('finds nothing until it has recorded for that many days', function (): void {
		// A disk that never recorded a read: every render looks as old as the day it was made.
		imageCacheTree($this->datadir, 'blog', ['post' => 2]);
		foreach (glob($this->datadir . '/blog/post/image/.cache/*') ?: [] as $file) {
			imageCacheAge($file, 200);
		}

		$service = imageCacheService($this->datadir);
		$first   = $service->clearUnused(30);

		expect($first['files'])->toBe(0)
			->and($first['ready_at'] - $first['since'])->toBe(30 * 86400)
			->and($first['ready_at'])->toBeGreaterThan(time())
			->and(count(glob($this->datadir . '/blog/post/image/.cache/*') ?: []))->toBe(2);

		// 29 days of recording are not 30.
		imageCacheRecordingSince($this->datadir, 29);
		expect($service->clearUnused(30)['files'])->toBe(0);

		imageCacheRecordingSince($this->datadir, 31);
		expect($service->clearUnused(30)['files'])->toBe(2);
	});

	it('counts and deletes nothing on a dry run', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 2]);
		imageCacheRecordingSince($this->datadir, 120);
		foreach (glob($this->datadir . '/blog/post/image/.cache/*') ?: [] as $file) {
			imageCacheAge($file, 60);
		}

		$cache = null;
		$service = imageCacheService($this->datadir, null, $cache);
		$cache->expects($this->never())->method('clearComputedData');

		expect($service->clearUnused(30, null, true)['files'])->toBe(2)
			->and(count(glob($this->datadir . '/blog/post/image/.cache/*') ?: []))->toBe(2);
	});

	it('forgets the cached statistics when it cleared something, and only then', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 1]);
		imageCacheRecordingSince($this->datadir, 120);

		$cache   = null;
		$service = imageCacheService($this->datadir, null, $cache);
		$cache->expects($this->once())->method('clearComputedData');

		expect($service->clearUnused(30)['files'])->toBe(0);

		imageCacheAge($this->datadir . '/blog/post/image/.cache/derivative-0.jpg', 60);
		expect($service->clearUnused(30)['files'])->toBe(1);
	});

	it('clears one collection when one is named', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 1]);
		imageCacheTree($this->datadir, 'shop', ['item' => 1]);
		imageCacheRecordingSince($this->datadir, 120);
		imageCacheAge($this->datadir . '/blog/post/image/.cache/derivative-0.jpg', 60);
		imageCacheAge($this->datadir . '/shop/item/image/.cache/derivative-0.jpg', 60);

		$result = imageCacheService($this->datadir)->clearUnused(30, 'shop');

		expect(array_keys($result['collections']))->toBe(['shop'])
			->and(is_file($this->datadir . '/blog/post/image/.cache/derivative-0.jpg'))->toBeTrue();
	});

	it('refuses a number of days under 1, a path for a collection, and a collection that is not there', function (): void {
		$service = imageCacheService($this->datadir);

		expect(fn () => $service->clearUnused(0))->toThrow(InvalidArgumentException::class, 'Days must be 1 or more')
			->and(fn () => $service->clearUnused(30, '../elsewhere'))->toThrow(InvalidArgumentException::class, 'Invalid collection')
			->and(fn () => $service->clearUnused(30, 'nope'))->toThrow(RuntimeException::class, 'Collection directory does not exist');
	});

	it('counts in the statistics what each number of days would free', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 4]);
		imageCacheRecordingSince($this->datadir, 365);
		$cache = $this->datadir . '/blog/post/image/.cache';
		imageCacheAge("$cache/derivative-0.jpg", 100);
		imageCacheAge("$cache/derivative-1.jpg", 70);
		imageCacheAge("$cache/derivative-2.jpg", 40);
		imageCacheAge("$cache/derivative-3.jpg", 100, 2);

		$unused = imageCacheService($this->datadir)->getCollectionImageCacheStats('blog')['unused'];

		expect(array_keys($unused))->toBe(ImageCacheService::UNUSED_DAYS)
			->and($unused[30]['files'])->toBe(3)
			->and($unused[60]['files'])->toBe(2)
			->and($unused[90])->toBe(['files' => 1, 'bytes' => 1024, 'mb' => 0.0]);
	});
});

describe('ImageCacheService::sweep', function (): void {
	it('clears nothing while the setting is 0, and starts the recording all the same', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 1]);
		imageCacheAge($this->datadir . '/blog/post/image/.cache/derivative-0.jpg', 400);

		expect(imageCacheService($this->datadir)->sweep())->toBe(0)
			->and(is_file($this->datadir . '/.system/imageworks-cache/since'))->toBeTrue()
			->and(is_file($this->datadir . '/.system/imageworks-cache/swept'))->toBeFalse()
			->and(is_file($this->datadir . '/blog/post/image/.cache/derivative-0.jpg'))->toBeTrue();
	});

	it('clears what is unused for the days in the setting, once a day', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 2]);
		imageCacheRecordingSince($this->datadir, 120);
		$cache = $this->datadir . '/blog/post/image/.cache';
		imageCacheAge("$cache/derivative-0.jpg", 50);

		$service = imageCacheService($this->datadir, null, $unused, ['cacheUnusedDays' => 45]);

		expect($service->sweep())->toBe(1)
			->and(is_file("$cache/derivative-0.jpg"))->toBeFalse();

		// The next tick of the cron, a minute later.
		imageCacheAge("$cache/derivative-1.jpg", 50);
		expect($service->sweep())->toBe(0)
			->and(is_file("$cache/derivative-1.jpg"))->toBeTrue();

		// The next day.
		file_put_contents($this->datadir . '/.system/imageworks-cache/swept', (string)(time() - 86401));
		expect($service->sweep())->toBe(1);
	});

	it('does not run at all when it cannot note that it ran', function (): void {
		imageCacheTree($this->datadir, 'blog', ['post' => 1]);
		imageCacheRecordingSince($this->datadir, 120);
		imageCacheAge($this->datadir . '/blog/post/image/.cache/derivative-0.jpg', 50);

		// A folder where the marker file should be: it cannot be written.
		mkdir($this->datadir . '/.system/imageworks-cache/swept');

		expect(imageCacheService($this->datadir, null, $unused, ['cacheUnusedDays' => 30])->sweep())->toBe(0)
			->and(is_file($this->datadir . '/blog/post/image/.cache/derivative-0.jpg'))->toBeTrue();
	});
});

allowMocksWithoutExpectations();
