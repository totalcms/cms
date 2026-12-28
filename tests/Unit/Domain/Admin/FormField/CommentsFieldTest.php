<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\FormField\CommentsField;
use TotalCMS\Domain\Admin\TotalForm;

/**
 * The comments field in the admin is a card to read: the count of approved
 * comments, the date of the newest, and a link to this object's comments.
 */
const COMMENTS_STORED   = ['total' => 42, 'latest' => '2026-09-05T14:02:11+00:00'];
const COMMENTS_SETTINGS = ['collection' => 'product-comments'];

beforeEach(function (): void {
	// A form stub: the object being edited, or a new one when $id is ''.
	$this->form = function (string $id = 'p1'): TotalForm {
		$form             = $this->createStub(TotalForm::class);
		$form->id         = $id;
		$form->collection = 'products';
		$form->method('isEditMode')->willReturn($id !== '');
		$form->method('baseApi')->willReturn('/base');
		// A stub answers t() with '', not with the English default the real form falls back to.
		$form->method('t')->willReturnCallback(
			fn (string $key, string $default = '', array $params = []): string => $default !== '' ? $default : $key
		);

		return $form;
	};

	$this->card = fn (mixed $value = COMMENTS_STORED, array $settings = COMMENTS_SETTINGS, string $id = 'p1'): string
		=> (new CommentsField(form: ($this->form)($id), name: 'comments', label: 'Comments', value: $value, settings: $settings))->build();
});

it('shows the count and the date of the newest comment', function (): void {
	expect(($this->card)())->toContain('42 comments, latest 5 Sep 2026');
});

it('links to the comments of this object', function (): void {
	expect(($this->card)())->toContain('<a class="engagement-link" href="/base/admin/collections/product-comments?include=targetCollection%3Aproducts%2CtargetId%3Ap1">View comments</a>');
});

it('carries the stored value in a hidden input', function (): void {
	expect(($this->card)())->toContain('type="hidden"')->toContain('name="comments"')
		->toContain('value="' . htmlspecialchars((string)json_encode(COMMENTS_STORED), ENT_QUOTES, 'UTF-8') . '"');
});

it('says one comment in the singular', function (): void {
	expect(($this->card)(['total' => 1, 'latest' => '2026-01-09T08:00:00+00:00']))
		->toContain('1 comment, latest 9 Jan 2026');
});

it('leaves the date out when none is stored', function (): void {
	expect(($this->card)(['total' => 3, 'latest' => '']))->toContain('3 comments<')
		->not->toContain(', latest');
});

it('leaves a date it cannot read out', function (): void {
	expect(($this->card)(['total' => 3, 'latest' => 'not a date']))->toContain('3 comments<')
		->not->toContain(', latest');
});

it('says so when there are no comments yet, and still links to the comments waiting', function (): void {
	expect(($this->card)(''))->toContain('No comments yet')
		->toContain('href="/base/admin/collections/product-comments?include=targetCollection%3Aproducts%2CtargetId%3Ap1"');
});

it('says the field is not set up when the collection names no comments collection', function (): void {
	expect(($this->card)(COMMENTS_STORED, []))
		->toContain('Comments are not set up for this collection')
		->not->toContain('engagement-link')
		->not->toContain('42 comments');
});

it('has no link and no numbers on a new object', function (): void {
	expect(($this->card)(COMMENTS_STORED, COMMENTS_SETTINGS, ''))
		->toContain('No comments yet')
		->not->toContain('engagement-link')
		// Not a bare '42': the field's generated id is hex and holds it now and then.
		->not->toContain('42 comments')
		->not->toContain('&quot;total&quot;');
});

it('reads a value that arrives as JSON text', function (): void {
	expect(($this->card)((string)json_encode(COMMENTS_STORED)))->toContain('42 comments');
});

it('keeps its label and help text', function (): void {
	$html = (new CommentsField(form: ($this->form)(), name: 'comments', label: 'Comments', help: 'Kept from the comments', value: COMMENTS_STORED, settings: COMMENTS_SETTINGS))->build();

	expect($html)->toContain('Comments')->toContain('Kept from the comments')
		->toContain('data-type="comments"')
		->toContain('comments-field');
});
