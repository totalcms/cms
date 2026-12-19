<?php

declare(strict_types=1);

use TotalCMS\Domain\Backup\Service\TextDifference;

// Which words of two texts differ, as parts a page can print with the changed
// ones marked, and a short form that keeps the change in view when the texts
// are too long for one line.

describe('TextDifference', function (): void {
	$join = fn (array $parts): string => implode('', array_column($parts, 'text'));

	test('marks the words that differ on each side, and leaves the rest', function (): void {
		$diff = TextDifference::words('The quick brown fox', 'The quick red fox');

		expect($diff['before'])->toBe([['text' => 'The quick ', 'changed' => false], ['text' => 'brown', 'changed' => true], ['text' => ' fox', 'changed' => false]])
			->and($diff['after'])->toBe([['text' => 'The quick ', 'changed' => false], ['text' => 'red', 'changed' => true], ['text' => ' fox', 'changed' => false]]);
	});

	test('words added show on one side only', function (): void {
		$diff = TextDifference::words('roast is.', 'roast is. HELLO');

		expect($diff['before'])->toBe([['text' => 'roast is.', 'changed' => false]])
			->and($diff['after'])->toBe([['text' => 'roast is. ', 'changed' => false], ['text' => 'HELLO', 'changed' => true]]);
	});

	test('changed words that follow each other are one mark, spaces between them included', function (): void {
		$diff = TextDifference::words('a slow brown dog here', 'a quick red fox here');

		expect($diff['after'])->toBe([['text' => 'a ', 'changed' => false], ['text' => 'quick red fox', 'changed' => true], ['text' => ' here', 'changed' => false]]);
	});

	test('a comma or a full stop after a word is not part of the word: an item added to a list leaves the others unmarked', function () use ($join): void {
		$diff = TextDifference::words('roasting', 'roasting, news, sourcing');

		expect($diff['before'])->toBe([['text' => 'roasting', 'changed' => false]])
			// The mark opens on the first word added, not on the comma before it.
			->and($diff['after'])->toBe([['text' => 'roasting, ', 'changed' => false], ['text' => 'news, sourcing', 'changed' => true]])
			// A time or a price keeps its punctuation: it is one word.
			->and(TextDifference::words('12 May 2026, 8:00 AM', '12 May 2026, 12:00 AM')['before'])->toBe([['text' => '12 May 2026, ', 'changed' => false], ['text' => '8:00', 'changed' => true], ['text' => ' AM', 'changed' => false]]);
	});

	test('punctuation alone is nothing in common', function (): void {
		expect(TextDifference::words('Hello, world', 'Goodbye, moon'))->toBe(['before' => [['text' => 'Hello, world', 'changed' => false]], 'after' => [['text' => 'Goodbye, moon', 'changed' => false]]]);
	});

	test('two values with nothing in common are not marked: all of it changed', function (): void {
		expect(TextDifference::words('49', '39'))->toBe(['before' => [['text' => '49', 'changed' => false]], 'after' => [['text' => '39', 'changed' => false]]])
			->and(TextDifference::words('', 'new'))->toBe(['before' => [], 'after' => [['text' => 'new', 'changed' => false]]]);
	});

	test('every part put together is the text, whatever it holds', function () use ($join): void {
		$before = "Zeile eins\nüber Maß  und\tZiel <b>x</b>";
		$after  = "Zeile zwei\nüber Maß  und\tZiel <i>x</i> 🙂";
		$diff   = TextDifference::words($before, $after);

		expect($join($diff['before']))->toBe($before)->and($join($diff['after']))->toBe($after);
	});

	test('texts too long to compare word by word still mark where they differ', function () use ($join): void {
		$before = implode(' ', array_map(fn (int $i): string => "old{$i}", range(1, 900)));
		$after  = implode(' ', array_map(fn (int $i): string => "new{$i}", range(1, 900)));
		$diff   = TextDifference::words("Start {$before} end", "Start {$after} end");

		expect($join($diff['after']))->toBe("Start {$after} end")
			->and($diff['after'][0])->toBe(['text' => 'Start ', 'changed' => false])
			->and($diff['after'][1]['changed'])->toBeTrue();
	});

	describe('brief', function () use ($join): void {
		test('short values are shown whole, with the words that differ marked', function () use ($join): void {
			$brief = TextDifference::brief('Autumn Sale', 'Winter Sale');

			expect($join($brief['before']))->toBe('Autumn Sale')
				->and($join($brief['after']))->toBe('Winter Sale')
				->and($brief['before'][0])->toBe(['text' => 'Autumn', 'changed' => true])
				->and($brief['after'][0])->toBe(['text' => 'Winter', 'changed' => true])
				->and(array_column($brief['after'], 'changed'))->toBe([true, false]);
		});

		test('short values with nothing in common are not marked: all of it changed', function (): void {
			expect(TextDifference::brief('449', '399'))->toBe(['before' => [['text' => '449', 'changed' => false]], 'after' => [['text' => '399', 'changed' => false]]]);
		});

		test('long values are cut around the change, so the one word that differs is in view', function () use ($join): void {
			$brief = TextDifference::brief("Light roast isn't sour. Underdeveloped roast is.", "Light roast isn't sour. Underdeveloped roast is. HELLO");

			expect(end($brief['after']))->toBe(['text' => 'HELLO', 'changed' => true])
				->and($join($brief['after']))->toStartWith('…')->toEndWith('roast is. HELLO')
				->and($join($brief['before']))->toStartWith('…')->toEndWith('roast is.')
				->and(mb_strlen($join($brief['after'])))->toBeLessThan(48);
		});

		test('a change in the middle keeps some of what is around it, and cuts the rest', function () use ($join): void {
			$brief = TextDifference::brief('The annual report for the northern region was approved by the board on Monday', 'The annual report for the southern region was approved by the board on Monday');

			expect($brief['after'])->toContain(['text' => 'southern', 'changed' => true])
				->and($join($brief['after']))->toStartWith('…')->toEndWith('…')->toContain('for the southern region')
				->and(mb_strlen($join($brief['after'])))->toBeLessThan(60);
		});

		test('both sides are cut at the same places, so what is around the change reads the same on each', function () use ($join): void {
			$brief = TextDifference::brief("Light roast isn't sour. Underdeveloped roast is.", "Light roast isn't sour. Underdeveloped roast is. HELLO there, everyone");

			expect($join($brief['before']))->toBe(rtrim($brief['after'][0]['text']))
				->and($brief['after'][1]['changed'])->toBeTrue();
		});

		test('a long change is itself cut', function () use ($join): void {
			$brief = TextDifference::brief(str_repeat('old words ', 30), str_repeat('new words ', 30));

			expect(mb_strlen($join($brief['after'])))->toBeLessThan(60)
				->and($join($brief['after']))->toContain('…');
		});
	});
});
