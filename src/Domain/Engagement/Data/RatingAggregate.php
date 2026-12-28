<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Data;

/**
 * What a rated object stores about its approved reviews: how many, their
 * sum, the average to two places and, on a scale of up to ten, how many gave
 * each value.
 */
final readonly class RatingAggregate
{
	/** The largest scale that keeps a count per value. */
	public const int HISTOGRAM_MAX = 10;

	/**
	 * @param list<int>|null $counts reviews per value, `counts[0]` for 1; null on a scale above {@see HISTOGRAM_MAX}
	 */
	public function __construct(
		public int $max,
		public int $total,
		public int $sum,
		public float $average,
		public ?array $counts,
	) {
	}

	/**
	 * Build the aggregate of a list of review values on a scale of 1 to $max.
	 *
	 * A value outside the scale (left from a time the scale was larger) is
	 * counted as the nearest value on it.
	 *
	 * @param array<int|string,mixed> $values
	 */
	public static function fromValues(int $max, array $values): self
	{
		$max    = max(1, $max);
		$counts = $max <= self::HISTOGRAM_MAX ? array_fill(0, $max, 0) : null;
		$sum    = 0;

		foreach ($values as $value) {
			$value = min($max, max(1, is_numeric($value) ? (int)$value : 1));
			$sum += $value;
			if ($counts !== null) {
				++$counts[$value - 1];
			}
		}

		$total = count($values);

		return new self($max, $total, $sum, $total > 0 ? round($sum / $total, 2) : 0.0, $counts === null ? null : array_values($counts));
	}

	/** The aggregate of an object nobody has reviewed. */
	public static function empty(int $max): self
	{
		return self::fromValues($max, []);
	}

	/**
	 * Read a stored aggregate back. Nothing stored is the empty aggregate on
	 * the field's scale; a stored `max` wins over $max, so an aggregate kept
	 * on an old scale does not compare equal to one on the new.
	 *
	 * @param array<int|string,mixed> $stored
	 */
	public static function fromArray(array $stored, int $max): self
	{
		if ($stored === []) {
			return self::empty($max);
		}

		$storedMax = $stored['max'] ?? null;
		$counts    = $stored['counts'] ?? null;

		return new self(
			is_int($storedMax) && $storedMax >= 1 ? $storedMax : max(1, $max),
			self::int($stored['total'] ?? 0),
			self::int($stored['sum'] ?? 0),
			is_numeric($stored['average'] ?? null) ? (float)$stored['average'] : 0.0,
			is_array($counts) ? array_map(self::int(...), array_values($counts)) : null,
		);
	}

	/**
	 * The shape stored on the object. `counts` is left out when there is none.
	 *
	 * @return array{max: int, total: int, sum: int, average: float, counts?: list<int>}
	 */
	public function toArray(): array
	{
		$array = ['max' => $this->max, 'total' => $this->total, 'sum' => $this->sum, 'average' => $this->average];

		if ($this->counts !== null) {
			$array['counts'] = $this->counts;
		}

		return $array;
	}

	public function equals(self $other): bool
	{
		return $this->toArray() === $other->toArray();
	}

	private static function int(mixed $value): int
	{
		return is_numeric($value) ? max(0, (int)$value) : 0;
	}
}
