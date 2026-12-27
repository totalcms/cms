<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

class IdField extends FormField
{
	protected string $defaultInputType = 'text';
	protected string $defaultFieldType = 'id';

	#[\Override]
	public function init(): void
	{
		parent::init();

		if ($this->name === 'id') {
			$this->required = true;
		}

		// Only the object's own id locks, and only once it has a value: an
		// id-type field on another property (a slug, such as a member's
		// handle) is an ordinary value that stays editable, as the form's
		// script already treats it. A schema locks one with `readonly`.
		// In duplicate mode, user needs to edit the ID before saving
		// Template forms support rename/move, so the ID must remain editable
		if ($this->name === 'id' && !empty($this->value) && !$this->form->isDuplicate && $this->form->getFormType() !== 'template') {
			$this->readonly = true;
		}
	}

	/** @return array<string,?string> */
	#[\Override]
	protected function formFieldAttributes(): array
	{
		$attributes                   = parent::formFieldAttributes();
		$attributes['data-1p-ignore'] = '';
		$attributes['data-lpignore']  = 'true';
		$attributes['autocomplete']   = 'off';
		$attributes['autocapitalize'] = 'off';

		return $this->withExtraAttributes($attributes);
	}
}
