<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Locale;

/**
 * A postal address as the `postal-address` schema stores it: `line1`,
 * `line2`, `city`, `region`, `postalCode` and `country` (a two-letter code).
 * `commerce-address` has the same six among its fields, so an order's
 * address reads the same way.
 *
 * One order of lines for every country: the street lines, the city with
 * its region and postal code, the country by name.
 */
final class PostalAddress
{
	/** @var list<string> */
	public const array PARTS = ['line1', 'line2', 'city', 'region', 'postalCode', 'country'];

	/**
	 * The parts that were filled in, each on one line of text, and a
	 * two-letter country in capitals. `[]` for no address, and for anything
	 * that is not one.
	 *
	 * @return array<string,string>
	 */
	public static function clean(mixed $address): array
	{
		if (!is_array($address)) {
			return [];
		}

		$clean = [];
		foreach (self::PARTS as $part) {
			$value = $address[$part] ?? '';
			$value = is_string($value) || is_int($value) ? trim((string)preg_replace('/\s+/u', ' ', (string)$value)) : '';
			if ($value !== '') {
				$clean[$part] = $part === 'country' && strlen($value) === 2 ? strtoupper($value) : $value;
			}
		}

		return $clean;
	}

	/**
	 * The address as the lines of a letter. `[]` when nothing was filled in.
	 *
	 * @param string|null $locale the language of the country's name; the site's when null
	 *
	 * @return list<string>
	 */
	public static function lines(mixed $address, ?string $locale = null): array
	{
		$address = self::clean($address);
		$part    = static fn (string $name): string => $address[$name] ?? '';
		$filled  = static fn (string $text): bool => $text !== '';
		// "Portland, OR 97201": the comma stands between a city and its region only.
		$place = implode(', ', array_filter([$part('city'), $part('region')], $filled));

		return array_values(array_filter([
			$part('line1'),
			$part('line2'),
			trim($place . ' ' . $part('postalCode')),
			CountryNames::name($part('country'), $locale),
		], $filled));
	}

	/**
	 * The address by its schema.org PostalAddress names, with only the
	 * parts that were filled in. The two street lines are one `streetAddress`.
	 *
	 * @return array<string,string>
	 */
	public static function schemaOrg(mixed $address): array
	{
		$address = self::clean($address);

		return array_filter([
			'streetAddress'   => implode(', ', array_filter([$address['line1'] ?? '', $address['line2'] ?? ''], static fn (string $line): bool => $line !== '')),
			'addressLocality' => $address['city'] ?? '',
			'addressRegion'   => $address['region'] ?? '',
			'postalCode'      => $address['postalCode'] ?? '',
			'addressCountry'  => $address['country'] ?? '',
		], static fn (string $value): bool => $value !== '');
	}
}
