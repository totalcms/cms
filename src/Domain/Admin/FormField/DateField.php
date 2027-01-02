<?php

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Rendering\Utilities\HTMLUtils;

class DateField extends FormField
{
	protected string $defaultInputType = 'date';
	protected string $defaultFieldType = 'date';
	protected string $dateFormat       = 'Y-m-d';

	/**
	 * The date as the object holds it, to the second and with its offset.
	 * The input shows less (a day, or a minute), so the form sends this back
	 * for a date nobody changed: see date.js.
	 */
	private string $stored = '';

	#[\Override]
	public function init(): void
	{
		parent::init();

		if ((isset($this->settings[DateData::CREATION_DATE]) && $this->settings[DateData::CREATION_DATE] === true)
			 || (isset($this->settings[DateData::UPDATE_DATE]) && $this->settings[DateData::UPDATE_DATE] === true)) {
			$this->readonly = true;
		}

		// A full date only: a day or a word ("now") has nothing the input would lose.
		if (is_string($this->value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $this->value) === 1 && DateData::cleanDate($this->value) !== '') {
			$this->stored = $this->value;
		}

		// Handle smart defaults for date fields
		if (!empty($this->default) && ($this->value === null || $this->value === '')) {
			$this->value = DateData::cleanDate($this->default, $this->dateFormat);
		}

		// Process existing value with smart parsing
		if (!empty($this->value)) {
			$this->value = $this->shown((string)$this->value);
		}
	}

	/** What the input shows for a stored date: the day as it was written. */
	protected function shown(string $date): string
	{
		return DateData::cleanDate($date, $this->dateFormat);
	}

	/**
	 * @return array<string,?string>
	 */
	#[\Override]
	protected function formFieldAttributes(): array
	{
		$attributes = parent::formFieldAttributes();
		if ($this->stored !== '' && isset($attributes['value'])) {
			$attributes['data-stored'] = $this->stored;
		}

		return $attributes;
	}

	/**
	 * Safari and Chrome give a native date input no way to empty it once set,
	 * so an editable, optional date gets a button that clears it. CSS shows it
	 * only while the field holds a date. It goes last in the group, as the
	 * select's clear button does, so the input stays next to its icon.
	 */
	#[\Override]
	public function createFormGroup(string $content): string
	{
		if (!$this->clearable()) {
			return parent::createFormGroup($content);
		}

		$label = $this->t('date.clear', 'Clear date');

		// No text glyph: the icon is a CSS mask, the label is for assistive tech.
		return parent::createFormGroup($content . HTMLUtils::element('button', '', [
			'type'       => 'button',
			'class'      => 'date-clear',
			'title'      => $label,
			'aria-label' => $label,
		]));
	}

	/**
	 * @param array<string,string> $extraStyles
	 * @param list<string>         $extraClasses
	 *
	 * @return array<string,string>
	 */
	#[\Override]
	protected function buildFieldAttributes(array $extraStyles = [], array $extraClasses = []): array
	{
		if ($this->clearable() && empty($this->value)) {
			$extraClasses[] = 'date-empty';
		}

		return parent::buildFieldAttributes($extraStyles, $extraClasses);
	}

	private function clearable(): bool
	{
		return !$this->readonly && !$this->required;
	}
}
