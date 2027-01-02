<?php

namespace TotalCMS\Domain\Property\Data;

use Cake\Chronos\Chronos;
use TotalCMS\Support\Config;

/**
 * Date property data.
 */
class DateData extends PropertyData implements \Stringable
{
	public string $date;

	public const CREATION_DATE = 'onCreate';
	public const UPDATE_DATE   = 'onUpdate';

	/**
	 * Whether this field carries a real authored date. Imports use this to
	 * decide preservation: an authored date is source history and travels
	 * verbatim; an empty one goes through normal stamping.
	 *
	 * A simple empty check is sufficient because the constructor normalizes
	 * every value through cleanDate(), which returns '' for anything that
	 * doesn't parse as a date — so a non-empty $date is always a real one.
	 */
	public function hasAuthoredDate(): bool
	{
		return $this->date !== '';
	}

	public function __construct(string $date = '', public array $settings = [])
	{
		$this->date = $date === '' ? '' : self::cleanDate($date);
	}

	#[\Override]
	public static function defaultValue(mixed $value, mixed $default): mixed
	{
		// If value is empty, use the default (e.g., "now")
		if (isset($default) && ($value === null || $value === '')) {
			return self::cleanDate((string)$default);
		}

		return self::cleanDate($value);
	}

	public static function cleanDate(?string $date = 'now', string $format = 'c'): string
	{
		if ($date === null || $date === '') {
			return '';
		}

		try {
			$config   = Config::init();
			$timezone = new \DateTimeZone($config->timezone);

			// Use Chronos for smart date parsing with natural language support
			$chronosDate = Chronos::parse($date, $timezone);

			return $chronosDate->format($format);
		} catch (\Exception) {
			// Fallback to empty string if parsing fails
			return '';
		}
	}

	/**
	 * A stored date as the site's clock reads it. cleanDate() keeps the
	 * offset a date was written with (`07:43+00:00` stays 07:43), which is
	 * right for storing it and wrong for showing it beside dates written in
	 * the site's time. Empty when the date does not parse.
	 */
	public static function inSiteTime(string $date, string $format = 'c'): string
	{
		if ($date === '') {
			return '';
		}

		try {
			$timezone = new \DateTimeZone(Config::init()->timezone);

			return Chronos::parse($date, $timezone)->setTimezone($timezone)->format($format);
		} catch (\Exception) {
			return '';
		}
	}

	/**
	 * Convert a UTC datetime string (e.g. a SQLite CURRENT_TIMESTAMP value) to
	 * the given timezone for display.
	 *
	 * Unlike cleanDate(), which parses the input AS the target timezone, this
	 * interprets the input as UTC and converts. Returns the input unchanged if
	 * it can't be parsed.
	 */
	public static function utcToTimezone(string $utcDate, string $timezone, string $format = 'Y-m-d H:i:s'): string
	{
		if ($utcDate === '') {
			return '';
		}

		try {
			return new \DateTimeImmutable($utcDate, new \DateTimeZone('UTC'))
				->setTimezone(new \DateTimeZone($timezone !== '' ? $timezone : 'UTC'))
				->format($format);
		} catch (\Exception) {
			return $utcDate;
		}
	}

	#[\Override]
	public function transform(): string
	{
		return (string)$this;
	}

	#[\Override]
	public function __toString(): string
	{
		return $this->date;
	}
}
