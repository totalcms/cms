<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\postUpload;

// A media player does not ask for a file once. It sends a two-byte probe, then
// the file from its first byte, then one request for every seek. `/stream`
// counts the one that starts the file, so a play is one, not five.

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());

	$container = $this->app->getContainer();
	$container->get(CollectionSaver::class)->saveCollection(['id' => 'clips', 'name' => 'Clips', 'schema' => 'file']);
	$container->get(ObjectSaver::class)->saveObject('clips', ['id' => 'c1']);

	$fixture = sys_get_temp_dir() . '/stream-count-' . uniqid() . '.txt';
	file_put_contents($fixture, str_repeat('0123456789', 500));
	expect(postUpload('/api/collections/clips/c1/file', $fixture, 'text/plain', 'file')->getStatusCode())->toBe(200);
	unlink($fixture);

	$this->count = fn (): int => (int)($container->get(ObjectFetcher::class)->fetchObject('clips', 'c1')->toArray()['file']['count'] ?? 0);
});

it('counts a stream from the first byte, and not a probe or a seek', function (array $headers, int $status, int $count): void {
	$response = get('/stream/clips/c1/file', $headers);

	expect($response->getStatusCode())->toBe($status)
		->and(($this->count)())->toBe($count);
})->with([
	'the whole file'            => [[], 200, 1],
	'the whole file as a range' => [['Range' => 'bytes=0-'], 206, 1],
	'the first kilobyte'        => [['Range' => 'bytes=0-1023'], 206, 1],
	'the two-byte probe'        => [['Range' => 'bytes=0-1'], 206, 0],
	'a seek'                    => [['Range' => 'bytes=1000-'], 206, 0],
]);

it('counts one play for the requests a player sends', function (): void {
	get('/stream/clips/c1/file', ['Range' => 'bytes=0-1']);
	get('/stream/clips/c1/file', ['Range' => 'bytes=0-']);
	get('/stream/clips/c1/file', ['Range' => 'bytes=2000-2999']);
	get('/stream/clips/c1/file', ['Range' => 'bytes=4000-']);

	expect(($this->count)())->toBe(1);
});

it('still serves the bytes it does not count', function (): void {
	$response = get('/stream/clips/c1/file', ['Range' => 'bytes=1000-1009']);

	expect((string)$response->getBody())->toBe('0123456789')
		->and($response->getHeaderLine('Content-Range'))->toBe('bytes 1000-1009/5000');
});

it('sends no file.downloaded event: a stream is counted, a download is reported', function (): void {
	$heard = 0;
	$this->app->getContainer()->get(EventDispatcher::class)->listen(CoreEvent::FILE_DOWNLOADED, function () use (&$heard): void {
		$heard++;
	});

	get('/stream/clips/c1/file');
	expect($heard)->toBe(0);

	get('/download/clips/c1/file');
	expect($heard)->toBe(1)
		->and(($this->count)())->toBe(2);
});
