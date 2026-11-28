<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Storage\Sqlite;

/**
 * How one property's value is stored in a column and read back.
 *
 * A collection's table has a column per schema property. A scalar is stored
 * as itself, so SQL can compare, sort and index it. Anything else is JSON
 * text. The one rule every kind keeps: a read returns exactly the value a save
 * was given, with its type. `'007'` stays a string, `2.0` stays a float, an
 * empty list stays an empty list, and a null is SQL NULL, never the text
 * `null`.
 */
enum ColumnKind: string
{
	case Text   = 'text';
	case Number = 'number';
	case Real   = 'real';
	case Bool   = 'bool';
	case Json   = 'json';

	/**
	 * Text that is not valid UTF-8 (a Markdown file saved as Windows-1252) is
	 * stored with the bad bytes replaced, not refused: one such value must
	 * not make a save or a whole rebuild fail.
	 */
	private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

	/**
	 * The kind of a property class, from the return type of its transform().
	 *
	 * Reflection and not a list of classes, so a field type that an extension
	 * adds gets the right kind without registering anything.
	 *
	 * @param class-string $class a PropertyData class
	 */
	public static function ofClass(string $class): self
	{
		$type = (new \ReflectionMethod($class, 'transform'))->getReturnType();

		if ($type instanceof \ReflectionNamedType) {
			return match ($type->getName()) {
				'string' => self::Text,
				'bool'   => self::Bool,
				'float'  => self::Real,
				'int'    => self::Number,
				default  => self::Json,
			};
		}

		if ($type instanceof \ReflectionUnionType) {
			$names = array_map(static fn (\ReflectionType $part): string => (string)$part, $type->getTypes());
			sort($names);

			return $names === ['float', 'int'] ? self::Number : self::Json;
		}

		return self::Json;
	}

	public function sqlType(): string
	{
		return match ($this) {
			self::Text, self::Json => 'TEXT',
			self::Number           => 'NUMERIC',
			self::Real             => 'REAL',
			self::Bool             => 'INTEGER',
		};
	}

	/**
	 * The value to bind for this column.
	 *
	 * A value of the wrong PHP type for the column (a hand-edited file may hold
	 * one) is stored as the nearest thing the column can hold, never refused:
	 * the table of a file-format collection is a copy, and a copy must not make
	 * a save fail.
	 *
	 * @throws \InvalidArgumentException for a value JSON cannot hold
	 */
	public function toSql(mixed $value): string|int|float|null
	{
		if ($value === null) {
			return null;
		}

		return match ($this) {
			self::Text   => is_scalar($value) ? (string)$value : self::encode($value),
			self::Bool   => (bool)$value ? 1 : 0,
			self::Real   => is_numeric($value) ? (float)$value : 0.0,
			self::Number => is_int($value) || is_float($value) ? $value : (is_numeric($value) ? $value + 0 : 0),
			self::Json   => self::encode($value),
		};
	}

	/**
	 * The PHP value of what the column holds.
	 */
	public function fromSql(mixed $value): mixed
	{
		if ($value === null) {
			return null;
		}

		return match ($this) {
			self::Text   => (string)$value,
			self::Bool   => (bool)$value,
			self::Real   => (float)$value,
			self::Number => is_int($value) || is_float($value) ? $value : (is_numeric($value) ? $value + 0 : 0),
			self::Json   => self::decode((string)$value),
		};
	}

	/**
	 * @throws \InvalidArgumentException for a value JSON cannot hold (INF, NAN, a structure nested too deep)
	 */
	private static function encode(mixed $value): string
	{
		try {
			return json_encode($value, self::JSON_FLAGS);
		} catch (\JsonException $exception) {
			throw new \InvalidArgumentException('The value cannot be stored: ' . $exception->getMessage(), 0, $exception);
		}
	}

	/**
	 * Text that is not JSON is returned as it is. A column that changed kind
	 * holds values of its old kind until the table is rebuilt, and a read in
	 * that window must not fail.
	 */
	private static function decode(string $json): mixed
	{
		try {
			return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return $json;
		}
	}
}
