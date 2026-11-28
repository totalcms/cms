<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\FileLock;

/*
 * An exclusive flock on a file under .system/locks, shared by everything that
 * reads, changes and writes back one thing. Other processes are the point, so
 * the holder in these tests is a child PHP process.
 */

beforeEach(function (): void {
	$this->dir = sys_get_temp_dir() . '/tcms-lock-' . bin2hex(random_bytes(4));
	mkdir($this->dir . '/posts', 0755, true);
	$this->lock = new FileLock($this->dir);
});

afterEach(function (): void {
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

test('withLock returns what the callback returns', function (): void {
	expect($this->lock->withLock('posts/.index.json', fn () => 42))->toBe(42);
});

test('the lock file is kept under .system/locks, not beside the file it guards', function (): void {
	$this->lock->withLock('posts/.meta.json', fn () => null);

	expect(is_file($this->dir . '/.system/locks/posts/.meta.json.lock'))->toBeTrue()
		->and(array_values(array_diff(scandir($this->dir . '/posts'), ['.', '..'])))->toBe([]);
});

test('a lock for something in .system is filed under system', function (): void {
	$this->lock->withLock('.system/apikeys.json', fn () => null);

	expect(is_file($this->dir . '/.system/locks/system/apikeys.json.lock'))->toBeTrue()
		->and(FileLock::lockPath('.system/apikeys.json'))->toBe('.system/locks/system/apikeys.json.lock');
});

test('file() names the lock file and makes its folder, for a caller that locks its own way', function (): void {
	$file = $this->lock->file(FileLock::JOBS);

	expect($file)->toBe($this->dir . '/.system/locks/system/processJobs.lock')
		->and(is_dir(dirname($file)))->toBeTrue()
		->and(is_file($file))->toBeFalse();
});

test('withLock waits while another process holds the lock', function (): void {
	[$proc, $pipes] = holdLockInChild($this->lock->file('posts/.index.json'), 1.0);

	$start = microtime(true);
	$this->lock->withLock('posts/.index.json', fn () => null);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($waited)->toBeGreaterThan(0.8);
});

test('withLock releases the lock when the callback throws', function (): void {
	expect(fn () => $this->lock->withLock('posts/.index.json', function (): never {
		throw new RuntimeException('boom');
	}))->toThrow(RuntimeException::class, 'boom');

	$code = sprintf('$h = fopen(%s, "c"); echo flock($h, LOCK_EX | LOCK_NB) ? "free" : "held";', var_export($this->lock->file('posts/.index.json'), true));
	expect(shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)))->toBe('free');
});

test('a record\'s lock file is kept out of its collection folder', function (): void {
	expect($this->lock->withRecordLock('posts', 'hello', fn () => 42))->toBe(42);

	expect(is_file($this->dir . '/.system/locks/posts/hello.lock'))->toBeTrue()
		->and(array_values(array_diff(scandir($this->dir . '/posts'), ['.', '..'])))->toBe([]);
});

test('withRecordLock waits while another process holds that record', function (): void {
	[$proc, $pipes] = holdLockInChild($this->lock->file('posts/hello'), 1.0);

	$start = microtime(true);
	$this->lock->withRecordLock('posts', 'other', fn () => null);
	$free = microtime(true) - $start;
	$this->lock->withRecordLock('posts', 'hello', fn () => null);
	$waited = microtime(true) - $start;

	fclose($pipes[1]);
	proc_close($proc);
	expect($free)->toBeLessThan(0.5)->and($waited)->toBeGreaterThan(0.8);
});

test('a record id cannot name a lock outside the locks folder', function (string $collection, string $id): void {
	expect(fn () => $this->lock->withRecordLock($collection, $id, fn () => null))->toThrow(InvalidArgumentException::class);
})->with([['posts', '../../escape'], ['../posts', 'a'], ['posts', ''], ['', 'a'], ['posts', 'a/b']]);


describe('the daily sweep of lock files nobody holds', function (): void {
	it('removes free lock files and keeps one that is held', function (): void {
		$this->lock->withRecordLock('orders', 'done-1', fn () => null);
		$this->lock->withRecordLock('orders', 'done-2', fn () => null);
		$this->lock->withLock('posts/.meta.json', fn () => null);
		[$proc, $pipes] = holdLockInChild($this->lock->file('orders/busy'), 1.0);

		$removed = $this->lock->sweep();

		fclose($pipes[1]);
		proc_close($proc);
		expect($removed)->toBe(3)
			->and(is_file($this->lock->file('orders/done-1')))->toBeFalse()
			->and(is_file($this->lock->file('posts/.meta.json')))->toBeFalse()
			->and(is_file($this->lock->file('orders/busy')))->toBeTrue()
			// The folders stay: a request may be about to make a file in one.
			->and(is_dir($this->dir . '/.system/locks/orders'))->toBeTrue();
	});

	it('runs at most once a day', function (): void {
		$this->lock->withRecordLock('orders', 'first', fn () => null);
		expect($this->lock->sweep())->toBe(1);

		$this->lock->withRecordLock('orders', 'second', fn () => null);
		expect($this->lock->sweep())->toBe(0)
			->and(is_file($this->lock->file('orders/second')))->toBeTrue();

		touch($this->dir . '/.system/locks/.swept', time() - 90000);
		expect($this->lock->sweep())->toBe(1);
	});

	it('keeps the locks the cron entry points take their own way', function (): void {
		touch($this->lock->file(FileLock::JOBS));
		touch($this->lock->file(FileLock::AUTOMATIONS));

		expect($this->lock->sweep())->toBe(0)
			->and(is_file($this->lock->file(FileLock::JOBS)))->toBeTrue()
			->and(is_file($this->lock->file(FileLock::AUTOMATIONS)))->toBeTrue();
	});

	it('does nothing, and does not fail, on a site with no lock folder', function (): void {
		expect($this->lock->sweep())->toBe(0);
	});
});

test('a lock taken on a file that was deleted while waiting for it is taken again on the file that is there', function (): void {
	// What a sweep can do to a waiting request: this process holds the lock, a
	// child opens the same file and waits for it, and the file is deleted and
	// made again before the lock is let go. The child's lock would then be on
	// a file nobody else can open; it must end up waiting on the new one.
	$path = $this->lock->file('orders/raced');
	$old  = fopen($path, 'c');
	flock($old, LOCK_EX);

	$code = sprintf(
		'require %s; echo "started\n"; (new %s(%s))->withLock("orders/raced", fn () => null); echo microtime(true), "\n";',
		var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
		FileLock::class,
		var_export($this->dir, true),
	);
	$child = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
	expect(trim((string)fgets($pipes[1])))->toBe('started');
	usleep(300_000); // the child is now waiting on the old file

	unlink($path);
	$new = fopen($path, 'c');
	flock($new, LOCK_EX);
	flock($old, LOCK_UN);
	fclose($old);
	$released = microtime(true);

	usleep(800_000);
	flock($new, LOCK_UN);
	fclose($new);

	$finished = (float)trim((string)fgets($pipes[1]));
	fclose($pipes[1]);
	proc_close($child);

	// It did not run on the old file's lock: it waited for the new file's.
	expect($finished - $released)->toBeGreaterThan(0.7);
});
