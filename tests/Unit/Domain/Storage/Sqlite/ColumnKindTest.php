<?php

declare(strict_types=1);

use TotalCMS\Domain\Property\Data\BooleanData;
use TotalCMS\Domain\Property\Data\ColorData;
use TotalCMS\Domain\Property\Data\DateData;
use TotalCMS\Domain\Property\Data\ImageData;
use TotalCMS\Domain\Property\Data\IntegerData;
use TotalCMS\Domain\Property\Data\JsonData;
use TotalCMS\Domain\Property\Data\ListData;
use TotalCMS\Domain\Property\Data\MarkdownData;
use TotalCMS\Domain\Property\Data\NumberData;
use TotalCMS\Domain\Property\Data\PasswordData;
use TotalCMS\Domain\Property\Data\PriceData;
use TotalCMS\Domain\Property\Data\RatingData;
use TotalCMS\Domain\Property\Data\StringData;
use TotalCMS\Domain\Storage\Sqlite\ColumnKind;

/*
 * A column's kind says how one property's value is stored and read back. The
 * rule that matters: what a save was given is exactly what a read returns.
 */

it('takes the kind from the return type of transform()', function (string $class, ColumnKind $kind): void {
	expect(ColumnKind::ofClass($class))->toBe($kind);
})->with([
	'string'   => [StringData::class, ColumnKind::Text],
	'markdown' => [MarkdownData::class, ColumnKind::Text],
	'date'     => [DateData::class, ColumnKind::Text],
	'password' => [PasswordData::class, ColumnKind::Text],
	'boolean'  => [BooleanData::class, ColumnKind::Bool],
	'number'   => [NumberData::class, ColumnKind::Real],
	'price'    => [PriceData::class, ColumnKind::Real],
	'integer'  => [IntegerData::class, ColumnKind::Number],
	'image'    => [ImageData::class, ColumnKind::Json],
	'list'     => [ListData::class, ColumnKind::Json],
	'color'    => [ColorData::class, ColumnKind::Json],
	'json'     => [JsonData::class, ColumnKind::Json],
	'rating'   => [RatingData::class, ColumnKind::Json],
]);

it('gives back what it was given', function (ColumnKind $kind, mixed $value): void {
	expect($kind->fromSql($kind->toSql($value)))->toBe($value);
})->with([
	'text that looks like a number' => [ColumnKind::Text, '007'],
	'text that looks like JSON'     => [ColumnKind::Text, '[1]'],
	'empty text'                    => [ColumnKind::Text, ''],
	'null text'                     => [ColumnKind::Text, null],
	'false'                         => [ColumnKind::Bool, false],
	'true'                          => [ColumnKind::Bool, true],
	'null bool'                     => [ColumnKind::Bool, null],
	'whole number'                  => [ColumnKind::Number, 2],
	'fraction in a number column'   => [ColumnKind::Number, 2.5],
	'null number'                   => [ColumnKind::Number, null],
	'float with no fraction'        => [ColumnKind::Real, 2.0],
	'null real'                     => [ColumnKind::Real, null],
	'empty array'                   => [ColumnKind::Json, []],
	'nested array with a float'     => [ColumnKind::Json, ['a' => ['b' => 1.0]]],
	'a string in a JSON column'     => [ColumnKind::Json, 'red'],
	'false in a JSON column'        => [ColumnKind::Json, false],
	'null JSON'                     => [ColumnKind::Json, null],
]);

it('stores a null as SQL NULL in every kind, never as text', function (ColumnKind $kind): void {
	expect($kind->toSql(null))->toBeNull();
})->with(ColumnKind::cases());

it('keeps slashes and non-ASCII text readable in a JSON column', function (): void {
	expect(ColumnKind::Json->toSql(['url' => 'a/b', 'name' => 'ünï']))->toBe('{"url":"a/b","name":"ünï"}');
});

it('reads what SQLite hands back for each kind', function (ColumnKind $kind, mixed $stored, mixed $expected): void {
	expect($kind->fromSql($stored))->toBe($expected);
})->with([
	'a bool column holds 0'             => [ColumnKind::Bool, 0, false],
	'a bool column holds 1'             => [ColumnKind::Bool, 1, true],
	'a real column that held 2.0'       => [ColumnKind::Real, 2.0, 2.0],
	'a real column read as an integer'  => [ColumnKind::Real, 2, 2.0],
	'a number column that held 2'       => [ColumnKind::Number, 2, 2],
	'a text column that held a number'  => [ColumnKind::Text, 7, '7'],
]);

it('names the SQL type of each kind', function (): void {
	expect(array_map(fn (ColumnKind $kind): string => $kind->sqlType(), ColumnKind::cases()))
		->toBe(['TEXT', 'NUMERIC', 'REAL', 'INTEGER', 'TEXT']);
});
