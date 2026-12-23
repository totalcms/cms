<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

class SelectField extends FormField
{
	protected string $defaultFieldType = 'select';
	protected string $defaultInputType = 'select';

	/** Set while the options are built: true when the field's value matched none of them. */
	private bool $noOptionSelected = true;

	#[\Override]
	public function init(): void
	{
		parent::init();

		if ($this->disabled || $this->readonly) {
			$this->settings['clearValue'] = false;
		}
	}

	/** @return array<string,?string> */
	#[\Override]
	protected function formFieldAttributes(): array
	{
		$attributes = [
			'id'               => "field-{$this->uuid}",
			'name'             => $this->name,
			'required'         => $this->required ? '' : null,
			'disabled'         => $this->disabled ? '' : null,
			'readonly'         => $this->readonly ? '' : null,
			'multiple'         => $this->multiple ? '' : null,
			'size'             => $this->rows !== 0 ? (string)$this->rows : null,
			'aria-describedby' => $this->help === '' ? null : "help-{$this->uuid}",
		];

		// Remove null values from the attributes array
		$attributes = array_filter($attributes, fn (?string $x): bool => !is_null($x));

		return $this->withExtraAttributes($attributes);
	}

	/**
	 * The empty choice. It is selected whenever none of the options is: with
	 * no value, and also with a value that is not among the options (a
	 * default naming something not created yet, or an object since deleted).
	 * A browser shows the first option it can pick for a select with nothing
	 * selected, and the next save would store that option without anyone
	 * having chosen it.
	 */
	protected function placeholderOption(): string
	{
		if ($this->placeholder === '') {
			return '';
		}

		return HTMLUtils::element('option', $this->placeholder, [
			'value'    => '',
			'class'    => 'placeholder',
			'disabled' => '',
			'selected' => $this->noOptionSelected ? '' : null,
		]);
	}

	#[\Override]
	public function disable(): void
	{
		parent::disable();
		$this->settings['clearValue'] = false;
	}

	#[\Override]
	protected function buildOptions(string $options = ''): string
	{
		// The options come first: whether the placeholder is selected depends
		// on whether one of them is. HTMLUtils writes `selected` last, and
		// escapes labels and values, so the text below is only ever the attribute.
		$choices                = parent::buildOptions();
		$this->noOptionSelected = !str_contains($choices, ' selected>');

		return $options . $this->placeholderOption() . $choices;
	}

	#[\Override]
	public function buildFormField(): string
	{
		$attributes = $this->formFieldAttributes();

		return HTMLUtils::element('select', $this->buildOptions(), $attributes);
	}
}
