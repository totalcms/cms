<?php

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

class SelectField extends FormField
{
	protected string $defaultFieldType = 'select';
	protected string $defaultInputType = 'select';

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

	protected function placeholderOption(): string
	{
		if ($this->placeholder === '') {
			return '';
		}

		return HTMLUtils::option($this->placeholder, $this->value, [
			'class'    => 'placeholder',
			'value'    => '',
			'disabled' => '',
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
		$options .= $this->placeholderOption();

		return parent::buildOptions($options);
	}

	#[\Override]
	public function buildFormField(): string
	{
		$attributes = $this->formFieldAttributes();

		return HTMLUtils::element('select', $this->buildOptions(), $attributes);
	}
}
