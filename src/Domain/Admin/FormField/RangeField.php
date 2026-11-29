<?php

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

class RangeField extends FormField
{
	protected string $defaultInputType = 'range';
	protected string $defaultFieldType = 'range';

	#[\Override]
	public function init(): void
	{
		parent::init();

		$this->icon = false;
	}

	#[\Override]
	public function buildFormField(): string
	{
		$attributes = $this->formFieldAttributes();
		$input      = HTMLUtils::inlineElement('input', $attributes);

		$rangeValue = HTMLUtils::element('div', $this->value, [
			'class' => 'range-value',
			'id'    => 'value-' . $this->uuid,
		]);

		return $input . $rangeValue;
	}
}
