<?php

declare(strict_types=1);

use TotalCMS\Domain\Storage\Sqlite\SqliteSupportCheck;

/*
 * Before a collection may keep its objects in a database, the data folder
 * has to be able to hold one: create it, write, reopen, read the row back
 * and pass SQLite's integrity check.
 */

beforeEach(function (): void {
	$this->dir = tcmsTestTempDir('sqlite-check');
	mkdir($this->dir, 0755, true);
});

afterEach(function (): void {
	@chmod($this->dir, 0755);
	exec('/bin/rm -rf ' . escapeshellarg($this->dir));
});

it('passes in a writable folder and leaves nothing behind', function (): void {
	expect((new SqliteSupportCheck($this->dir))->failure())->toBeNull();
	expect(array_values(array_diff(scandir($this->dir), ['.', '..'])))->toBe([]);
});

it('gives the reason when the folder is not there', function (): void {
	expect((new SqliteSupportCheck('/nonexistent/folder'))->failure())->toContain('could not');
});

it('gives the reason when the folder cannot be written to, and leaves nothing behind', function (): void {
	chmod($this->dir, 0555);

	expect((new SqliteSupportCheck($this->dir))->failure())->toContain('could not');

	chmod($this->dir, 0755);
	expect(array_values(array_diff(scandir($this->dir), ['.', '..'])))->toBe([]);
});

it('can be asked more than once', function (): void {
	$check = new SqliteSupportCheck($this->dir);

	expect($check->failure())->toBeNull()->and($check->failure())->toBeNull();
});
