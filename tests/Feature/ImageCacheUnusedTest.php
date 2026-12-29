<?php

declare(strict_types=1);

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\ImageWorksPruneCommand;
use TotalCMS\Domain\JobQueue\Service\JobQueueUpkeep;
use TotalCMS\Support\Config;
use TotalCMS\TotalCMS;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\get;

/**
 * Clearing the image renders nobody requests any more, through each way in:
 * the API route, the Image Cache page, `tcms imageworks:prune` and the daily
 * upkeep of the job queue. What counts as unused is ImageCacheService's, and
 * is tested with it; here the renders are files with the times set by hand.
 */

/**
 * A render in Glide's layout, made `$madeDaysAgo` days ago and never served
 * since. Returns its path.
 */
function unusedTestRender(string $collection, string $object, string $hash, int $madeDaysAgo): string
{
	$dir = cmsDataDir() . "/$collection/$object/image/.cache/photo.jpg";
	if (!is_dir($dir)) {
		mkdir($dir, 0755, true);
		file_put_contents(dirname($dir, 2) . '/photo.jpg', 'original');
	}
	file_put_contents("$dir/$hash", str_repeat('x', 2048));
	touch("$dir/$hash", time() - $madeDaysAgo * 86400, time() - $madeDaysAgo * 86400);
	clearstatcache();

	return "$dir/$hash";
}

/** Say the site has recorded what it serves for this many days. */
function unusedTestRecordingSince(int $daysAgo): void
{
	@mkdir(cmsDataDir() . '/.system/imageworks-cache', 0755, true);
	file_put_contents(cmsDataDir() . '/.system/imageworks-cache/since', (string)(time() - $daysAgo * 86400));
}

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	$this->old   = unusedTestRender('snaps', 's1', 'old', 100);
	$this->newer = unusedTestRender('snaps', 's1', 'newer', 40);
	$this->fresh = unusedTestRender('snaps', 's1', 'fresh', 2);
	$this->other = unusedTestRender('prints', 'p1', 'old', 100);
});

describe('DELETE /api/cache/images/unused', function (): void {
	it('clears the renders unused for the days given, in every collection', function (): void {
		unusedTestRecordingSince(200);

		$response = deleteJson('/api/cache/images/unused', ['days' => 60]);
		$data     = json_decode((string)$response->getBody(), true);

		expect($response->getStatusCode())->toBe(200)
			->and($data['deleted'])->toBeTrue()
			->and($data['days'])->toBe(60)
			->and($data['files_removed'])->toBe(2)
			->and(array_keys($data['collections']))->toEqualCanonicalizing(['snaps', 'prints'])
			->and($data['collections']['snaps']['files_removed'])->toBe(1)
			->and(is_file($this->old))->toBeFalse()
			->and(is_file($this->other))->toBeFalse()
			->and(is_file($this->newer))->toBeTrue()
			->and(is_file($this->fresh))->toBeTrue()
			->and(is_file(cmsDataDir() . '/snaps/s1/image/photo.jpg'))->toBeTrue();
	});

	it('takes the days the form sends as text, and keeps to one collection when one is named', function (): void {
		unusedTestRecordingSince(200);

		$response = deleteJson('/api/cache/images/unused', ['days' => '30', 'collection' => 'snaps']);
		$data     = json_decode((string)$response->getBody(), true);

		expect($response->getStatusCode())->toBe(200)
			->and($data['files_removed'])->toBe(2)
			->and(is_file($this->other))->toBeTrue();
	});

	it('clears nothing on a site that has only just begun to record, and says when it can', function (): void {
		$response = deleteJson('/api/cache/images/unused', ['days' => 30]);
		$data     = json_decode((string)$response->getBody(), true);

		expect($response->getStatusCode())->toBe(200)
			->and($data['files_removed'])->toBe(0)
			->and($data['collections'])->toBe([])
			->and(strtotime($data['ready_at']) - strtotime($data['recording_since']))->toBe(30 * 86400)
			->and(is_file($this->old))->toBeTrue();
	});

	it('refuses days that are not a whole number of 1 or more', function (mixed $days): void {
		unusedTestRecordingSince(200);

		$response = deleteJson('/api/cache/images/unused', $days === null ? [] : ['days' => $days]);

		expect($response->getStatusCode())->toBe(400)
			->and(is_file($this->old))->toBeTrue();
	})->with([[null], [0], [-5], ['1.5'], ['soon'], [99999]]);

	it('refuses a path where a collection belongs', function (): void {
		unusedTestRecordingSince(200);

		expect(deleteJson('/api/cache/images/unused', ['days' => 30, 'collection' => '../snaps'])->getStatusCode())->toBe(400)
			->and(is_file($this->old))->toBeTrue();
	});
});

describe('the Image Cache page', function (): void {
	it('offers the clearing, and shows what each number of days would free', function (): void {
		unusedTestRecordingSince(200);

		$response = get('/admin/utils/image-cache?refreshStats=1');
		$body     = (string)$response->getBody();

		expect($response->getStatusCode())->toBe(200)
			->and($body)->toContain('/cache/images/unused')
			->and($body)->toContain('Clear Unused Images')
			->and($body)->toContain('Unused 30 Days')
			->and($body)->toContain('Unused 90 Days')
			->and($body)->toMatch('/<option[^>]*value="60"[^>]*>\s*60 days/')
			// snaps: two of its three renders are unused for 30 days, one for 90.
			->and($body)->toMatch('/<strong>snaps<\/strong>.*?MB \(2\).*?MB \(1\).*?MB \(1\)/s')
			->and($body)->not->toContain('has recorded which images are requested since');
	});

	it('says when it can first find anything, on a site that has only just begun to record', function (): void {
		$response = get('/admin/utils/image-cache?refreshStats=1');
		$body     = (string)$response->getBody();

		expect($response->getStatusCode())->toBe(200)
			->and($body)->toContain('has recorded which images are requested since ' . date('M j, Y'))
			->and($body)->toContain('unused for 30 days from ' . date('M j, Y', time() + 30 * 86400))
			->and($body)->not->toMatch('/MB \(\d+\)/');
	});
});

describe('tcms imageworks:prune', function (): void {
	beforeEach(function (): void {
		$container = $this->app->getContainer();

		$totalcms = $this->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($container);
		$totalcms->config = $container->get(Config::class);

		$this->tester = new CommandTester(new ImageWorksPruneCommand($totalcms));
	});

	it('clears what is unused for 30 days when no number is given', function (): void {
		unusedTestRecordingSince(200);

		expect($this->tester->execute([]))->toBe(Command::SUCCESS)
			->and($this->tester->getDisplay())->toContain('Cleared 3 renders unused for 30 days')
			->and($this->tester->getDisplay())->toContain('snaps')
			->and(is_file($this->newer))->toBeFalse()
			->and(is_file($this->fresh))->toBeTrue();
	});

	it('takes its number of days from the setting when there is one', function (): void {
		unusedTestRecordingSince(200);
		$this->app->getContainer()->get(Config::class)->imageworks['cacheUnusedDays'] = 60;

		expect($this->tester->execute([]))->toBe(Command::SUCCESS)
			->and($this->tester->getDisplay())->toContain('Cleared 2 renders unused for 60 days');
	});

	it('counts without clearing on a dry run, for one collection', function (): void {
		unusedTestRecordingSince(200);

		expect($this->tester->execute(['collection' => 'prints', '--days' => '90', '--dry-run' => true, '--json' => true]))->toBe(Command::SUCCESS);

		$data = json_decode($this->tester->getDisplay(), true);
		expect($data['dryRun'])->toBeTrue()
			->and($data['files'])->toBe(1)
			->and($data['bytes'])->toBe(2048)
			->and(array_keys($data['collections']))->toBe(['prints'])
			->and(is_file($this->other))->toBeTrue();
	});

	it('says why it found nothing on a site that has only just begun to record', function (): void {
		expect($this->tester->execute([]))->toBe(Command::SUCCESS)
			->and($this->tester->getDisplay())->toContain('Cleared 0 renders unused for 30 days')
			->and($this->tester->getDisplay())->toContain('none can be found unused for 30 days before ' . date('Y-m-d', time() + 30 * 86400));
	});

	it('refuses a number of days it cannot use, and a collection that is not there', function (): void {
		expect($this->tester->execute(['--days' => '0']))->toBe(Command::FAILURE)
			->and($this->tester->execute(['--days' => 'soon']))->toBe(Command::FAILURE)
			->and($this->tester->execute(['collection' => 'nope']))->toBe(Command::FAILURE)
			->and(is_file($this->old))->toBeTrue();
	});
});

describe('the job queue upkeep', function (): void {
	it('clears unused renders once the setting names a number of days', function (): void {
		unusedTestRecordingSince(200);
		$container = $this->app->getContainer();

		// 0, the default: nothing is cleared.
		$container->get(JobQueueUpkeep::class)->run();
		expect(is_file($this->old))->toBeTrue();

		$container->get(Config::class)->imageworks['cacheUnusedDays'] = 60;
		$container->get(JobQueueUpkeep::class)->run();

		expect(is_file($this->old))->toBeFalse()
			->and(is_file($this->other))->toBeFalse()
			->and(is_file($this->newer))->toBeTrue();
	});
});
