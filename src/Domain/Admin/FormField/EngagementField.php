<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

/**
 * A field the site keeps from what visitors send: a rating kept from the
 * reviews, a comment count kept from the comments. Nobody edits it, so the
 * form shows a card to read with a link to the reviews or comments of the
 * object, and a hidden input that sends back the value it was given (the
 * server keeps its own either way: the property is server-only).
 */
abstract class EngagementField extends FormField
{
	protected string $defaultInputType = 'hidden';

	/** @var array<int|string,mixed> The stored value; empty when there is none, and on a new object. */
	protected array $stored = [];

	#[\Override]
	public function init(): void
	{
		parent::init();
		$this->icon = false;

		$value = $this->value;
		if (is_string($value) && str_starts_with($value, '{')) {
			$value = json_decode($value, true);
		}

		// A new object has no reviews or comments, whatever a copied form holds.
		$this->stored = is_array($value) && $this->form->isEditMode() ? $value : [];
	}

	#[\Override]
	public function buildFormField(): string
	{
		$input = $this->proxyInput([
			'type'  => 'hidden',
			'id'    => "field-{$this->uuid}",
			'name'  => $this->name,
			'value' => $this->stored === [] ? null : (string)json_encode($this->stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
		]);

		return $input . HTMLUtils::element('div', $this->card(), ['class' => 'engagement-card']);
	}

	/** What the card shows. */
	abstract protected function card(): string;

	/** A line of the card that is a remark, not a number. */
	protected function note(string $text): string
	{
		return HTMLUtils::element('p', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), ['class' => 'engagement-note']);
	}

	/** The line that sums the value up. */
	protected function summary(string $text): string
	{
		return HTMLUtils::element('span', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), ['class' => 'engagement-summary']);
	}

	/**
	 * The link to this object's reviews or comments: the collection's table,
	 * kept to the ones that name this object. Empty on a new object.
	 */
	protected function engagementLink(string $collection, string $label): string
	{
		if (!$this->form->isEditMode()) {
			return '';
		}

		// By the fields that name the object, not by its id as a word: an
		// id such as "5" is in most rows of any table.
		$url = "{$this->form->baseApi()}/admin/collections/" . rawurlencode($collection)
			. '?include=' . rawurlencode("targetCollection:{$this->form->collection},targetId:{$this->form->id}");

		return HTMLUtils::element('a', htmlspecialchars($label, ENT_QUOTES, 'UTF-8'), ['class' => 'engagement-link', 'href' => $url]);
	}

	/**
	 * A translated sentence with its numbers put in. The catalog is not given
	 * the values, so the English default is filled the same way.
	 *
	 * @param array<string,string> $values
	 */
	protected function phrase(string $key, string $default, array $values = []): string
	{
		return strtr($this->t($key, $default), $values);
	}

	/** A number without the zeros a whole or one-decimal value does not need: 4.42, 4.5, 4. */
	protected static function number(float $value, int $decimals = 2): string
	{
		$text = number_format($value, $decimals, '.', '');

		return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
	}
}
