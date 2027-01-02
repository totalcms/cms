<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Property\Data\DateData;

class DatetimeField extends DateField
{
	protected string $defaultInputType = 'datetime-local';
	protected string $defaultFieldType = 'datetime';
	protected string $dateFormat       = 'Y-m-d\\TH:i';

	/**
	 * A time is shown on the site's clock, whatever offset it was stored
	 * with: what is typed into the input is read on that clock when it is
	 * saved. A date an import wrote as `07:43+00:00` used to show as 07:43
	 * on a site seven hours behind, and the next save stored 07:43 there.
	 */
	#[\Override]
	protected function shown(string $date): string
	{
		return DateData::inSiteTime($date, $this->dateFormat);
	}
}
