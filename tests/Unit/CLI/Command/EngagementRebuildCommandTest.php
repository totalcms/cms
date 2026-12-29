<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\Engagement\EngagementRebuildCommand;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\TotalCMS;

beforeEach(function (): void {
	bootEngagementSite();

	$totalcms = $this->createStub(TotalCMS::class);
	$totalcms->method('container')->willReturn($this->keptApp->getContainer());

	$this->console = new Application();
	$this->console->addCommand(new EngagementRebuildCommand($totalcms));

	/** Run the command under a name, and give back its tester. */
	$this->run = function (array $input = [], string $name = 'engagement:rebuild'): CommandTester {
		$tester = new CommandTester($this->console->find($name));
		$tester->execute($input);

		return $tester;
	};
});

/** Store numbers on a product that its reviews do not give, as a restored backup would. */
function driftProductRating(string $id): void
{
	$product = (array)storedObject('products', $id);
	asTheSite(fn () => engagementService(ObjectUpdater::class)->updateObject(
		'products',
		$id,
		['rating' => ['max' => 5, 'total' => 99, 'sum' => 495, 'average' => 5.0, 'counts' => [0, 0, 0, 0, 99]]] + $product,
		silent: true,
		preserveDates: true,
	));
}

test('with no collection and no --all it says what to give', function (): void {
	$tester = ($this->run)();

	expect($tester->getStatusCode())->toBe(1)
		->and($tester->getDisplay())->toContain('Specify a collection or --all.');
});

test('a collection that holds no reviews or comments is refused', function (): void {
	driftProductRating('p1');

	$tester = ($this->run)(['collection' => 'products']);

	expect($tester->getStatusCode())->toBe(1)
		->and($tester->getDisplay())->toContain('Not a reviews or comments collection: products')
		->and(productRating('p1')['total'])->toBe(99);
});

test('a collection that does not exist is refused the same way', function (): void {
	$tester = ($this->run)(['collection' => 'blog']);

	expect($tester->getStatusCode())->toBe(1)
		->and($tester->getDisplay())->toContain('Not a reviews or comments collection: blog');
});

test('the first run puts the numbers right and the second finds nothing to do', function (): void {
	seedReview('r1', ['value' => 4]);
	driftProductRating('p1');

	$first  = ($this->run)(['collection' => 'product-reviews']);
	$second = ($this->run)(['collection' => 'product-reviews']);

	expect($first->getStatusCode())->toBe(0)
		->and($first->getDisplay())->toContain('product-reviews: 1 updated, 2 unchanged, 0 orphans')
		->and(productRating('p1')['total'])->toBe(1)
		->and($second->getStatusCode())->toBe(0)
		->and($second->getDisplay())->toContain('product-reviews: 0 updated, 3 unchanged, 0 orphans');
});

test('--json gives the numbers of each collection', function (): void {
	seedReview('r1', ['value' => 4]);
	seedReview('r2', ['target' => 'gone', 'user' => 'a']);
	driftProductRating('p1');

	$tester = ($this->run)(['collection' => 'product-reviews', '--json' => true]);

	expect($tester->getStatusCode())->toBe(0)
		->and(json_decode($tester->getDisplay(), true))->toBe([
			'collections' => ['product-reviews' => ['updated' => 1, 'unchanged' => 2, 'orphans' => 1, 'pruned' => 0]],
		]);
});

test('an orphan stays until --prune is given, which removes it', function (): void {
	seedReview('r1', ['value' => 4]);
	seedReview('r2', ['target' => 'gone', 'user' => 'a']);

	$kept = ($this->run)(['collection' => 'product-reviews']);

	expect($kept->getDisplay())->toContain('1 orphan')
		->and($kept->getDisplay())->toContain('--prune')
		->and(storedObject('product-reviews', 'r2'))->not->toBeNull();

	$pruned = ($this->run)(['collection' => 'product-reviews', '--prune' => true]);

	expect($pruned->getStatusCode())->toBe(0)
		->and($pruned->getDisplay())->toContain('1 orphan, 1 removed')
		->and(storedObject('product-reviews', 'r2'))->toBeNull()
		->and(storedObject('product-reviews', 'r1'))->not->toBeNull();
});

test('--all rebuilds every collection of reviews and comments', function (): void {
	seedReview('r1', ['value' => 4]);
	seedComment('c1');
	driftProductRating('p1');

	$tester = ($this->run)(['--all' => true, '--json' => true]);
	$report = json_decode($tester->getDisplay(), true);

	expect($tester->getStatusCode())->toBe(0)
		->and(array_keys($report['collections']))->toBe(['article-likes', 'article-stars', 'other-reviews', 'product-comments', 'product-reviews'])
		->and($report['collections']['product-reviews']['updated'])->toBe(1)
		->and($report['collections']['product-comments']['updated'])->toBe(0)
		->and(productRating('p1')['total'])->toBe(1);
});

test('ratings:rebuild and comments:rebuild are the same command', function (): void {
	seedReview('r1', ['value' => 4]);
	driftProductRating('p1');

	$ratings  = ($this->run)(['collection' => 'product-reviews'], 'ratings:rebuild');
	$comments = ($this->run)(['collection' => 'product-comments'], 'comments:rebuild');

	expect($ratings->getStatusCode())->toBe(0)
		->and($ratings->getDisplay())->toContain('product-reviews: 1 updated')
		->and($comments->getStatusCode())->toBe(0)
		->and($comments->getDisplay())->toContain('product-comments: 0 updated');
});

test('the command is part of the tcms application', function (): void {
	$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/CLI/CliApplication.php');

	expect($source)->toContain('Command\Engagement\EngagementRebuildCommand($totalcms)');
});
