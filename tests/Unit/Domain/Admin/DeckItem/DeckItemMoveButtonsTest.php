<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\DeckItem\DeckItem;
use TotalCMS\Domain\Admin\TotalForm;
use TotalCMS\Domain\Property\Service\PropertyMetaResolver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;

/**
 * A deck item is reordered by dragging its label, which nothing on the page
 * shows and a keyboard cannot do. Each item also carries a pair of buttons
 * that move it one place.
 */
describe('DeckItem move buttons', function (): void {
	beforeEach(function (): void {
		$form = $this->createStub(TotalForm::class);
		$form->method('getSchemaFetcher')->willReturn($this->createStub(SchemaFetcher::class));
		$form->method('getMetaResolver')->willReturn($this->createStub(PropertyMetaResolver::class));

		$item       = new DeckItem($form, 'item-1');
		$this->html = (new ReflectionClass($item))->getMethod('buildMoveButtons')->invoke($item);
	});

	test('there is one button for each direction', function (): void {
		expect(substr_count($this->html, '<button'))->toBe(2)
			->and($this->html)->toContain('move-up')
			->and($this->html)->toContain('move-down');
	});

	test('neither submits the form', function (): void {
		expect(substr_count($this->html, 'type="button"'))->toBe(2);
	});

	test('each says what it does, for a pointer and for a screen reader', function (): void {
		expect($this->html)->toContain('title="Move item-1 item up"')
			->and($this->html)->toContain('title="Move item-1 item down"')
			->and($this->html)->toContain('aria-label="Move item-1 item up"')
			->and($this->html)->toContain('aria-label="Move item-1 item down"');
	});

	test('the pair is one group, apart from the item\'s other buttons', function (): void {
		expect($this->html)->toStartWith('<div class="deck-item-move"');
	});
});
