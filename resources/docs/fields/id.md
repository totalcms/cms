---
title: "ID"
description: "Auto-generate object IDs in Total CMS from field values using autogen templates with variables like uuid, date components, and custom formats."
---

# ID

The autogen setting can be used on the ID field to automatically generate IDs from
other field values. When used on the ID field, the generated value is automatically
slugified (lowercased, spaces replaced with hyphens, special characters removed).

For using autogen on non-ID fields (text, textarea, etc.), see the
[All Field Settings](docs/fields/all-fields) documentation.

```json
{
	"autogen" : "${title}-${now}"
}
```

## Snake Case IDs

By default, the ID field slugifies input using **hyphens** as the separator
(`Draft Post` → `draft-post`). Schemas can opt into **underscore** separators
by setting `snakeCase: true` under the field's settings:

```json
{
	"snakeCase" : true
}
```

With `snakeCase: true`, `Draft Post` slugifies to `draft_post` instead of
`draft-post`. The same transform applies on both sides of the form:

* **Client-side** — the form's identifier field auto-slugs to underscores as
  the operator types, so the preview matches what will actually be saved.
* **Server-side** — `ObjectFactory::createObject()` honours the same flag
  during slugification, ensuring API submissions get the same treatment as
  admin saves.

The pattern is enforced at JSON Schema validation time (rejects raw input
that wouldn't be a valid snake_case id even after slugification — e.g.
identifiers starting with a digit).

## A Slug on Another Property

The ID field is also the field for any other value that has to be a slug: a
member's handle, a product's short code. Give the property the slug type and
the `id` field:

```json
{
	"handle": {
		"$ref"     : "https://www.totalcms.co/schemas/properties/slug.json",
		"field"    : "id",
		"label"    : "Handle",
		"unique"   : true,
		"settings" : { "publicUniqueCheck" : true }
	}
}
```

How it differs from the object's own ID:

* **It may be empty**, unless you list it in the schema's `required`.
* **It stays editable.** Only the object's own `id` locks once the object
  exists. To lock another one, set `"readonly": true` in its settings.
* **It is slugged like the ID, in the form and again when it is saved**, so a
  value that arrives through the API, an import or a public form is stored
  the same way: `Joe Smith` is saved as `joe-smith`. Use the slug type
  (`$ref` above) for this. A plain `"type": "string"` with the `id` field is
  slugged by the form only.
* **With `unique`, the form says "Already in use" while a taken value is
  typed**, as it does for any unique property: see
  [The check while typing](docs/schemas/validation#the-check-while-typing).
  The check compares the slug of what was typed, so `Joe Smith` is taken when
  `joe-smith` is.

A unique slug is the natural key for a collection URL with no ID in it:
`/@{handle}` gives that member the address `/@joe-smith`. See
[URLs keyed on a unique field](docs/twig/object-linking#urls-keyed-on-a-unique-field).

*Before 3.7.0 a slug on another property could not be left empty, and its
input was read-only once it had a value.*

## Regenerate When a Toggle Turns On

`regenerateOn` names another field in the same form, usually a toggle. Each
time that field turns on, the form makes a new value from the `autogen`
pattern. It works on any `id`-type property except the object's own `id`,
which is locked once the object exists. A value someone typed over is kept.

```json
{
	"autogen"      : "${uid-32}",
	"regenerateOn" : "indexNowEnabled",
	"readonly"     : true
}
```

The Site SEO record uses this for its IndexNow key, so turning IndexNow on
shows a new key straight away. The setting only acts in the admin form. Code
that saves through the API decides the value for itself.

## Special Autogen Variables

* **now** - Current timestamp in milliseconds (e.g., 1692123456789)
* **timestamp** - Current date/time in ISO format without colons/dashes (e.g., 20230815T143056)
* **uuid** - Real UUID v4 format (e.g., 550e8400-e29b-41d4-a716-446655440000)
* **uid** - Short random alphanumeric string, 7 characters (e.g., a4k7m2x)
* **uid-N** - Random alphanumeric string of N characters (e.g., `uid-12` → a 12-character id)
* **oid** - Object ID counter (increments with each new object in collection)
* **oid-00000** - Zero-padded Object ID (e.g., oid-00001, oid-12345)
* **currentyear** - Full 4-digit year (e.g., 2025)
* **currentyear2** - 2-digit year (e.g., 25)
* **currentmonth** - Zero-padded month 01-12 (e.g., 01, 12)
* **currentday** - Zero-padded day 01-31 (e.g., 01, 31)

## Autogen Special Variables Examples

**Using timestamp for date-based IDs:**
```json
{
	"autogen" : "${title}-${timestamp}"
}
```
Generates: `my-post-20230815T143056`

**Using now for unique numeric IDs:**
```json
{
	"autogen" : "item-${now}"
}
```
Generates: `item-1692123456789`

**Using uuid for unique IDs:**
```json
{
	"autogen" : "${title}-${uuid}"
}
```
Generates: `my-post-550e8400-e29b-41d4-a716-446655440000`

**Using uid for short random IDs:**
```json
{
	"autogen" : "${title}-${uid}"
}
```
Generates: `my-post-a4k7m2x`

**Custom-length uid:** append `-N` to set the character count (the bare `${uid}` stays 7):
```json
{
	"autogen" : "${title}-${uid-12}"
}
```
Generates: `my-post-a4k7m2xq8r3z`

## OID (Object ID) Examples

The `oid` placeholder provides automatic sequential numbering based on the collection's object count:

```json
{
	"autogen" : "item-${oid}"
}
```
Generates: `item-1`, `item-2`, `item-3`, etc.

**Zero-padded OID:**
```json
{
	"autogen" : "product-${oid-00000}"
}
```
Generates: `product-00001`, `product-00002`, `product-00003`, etc.

**Different padding lengths:**
```json
{
	"autogen" : "${oid-000}"
}
```
Generates: `001`, `002`, `003`, etc.

**Combined with other placeholders:**
```json
{
	"autogen" : "${title}-${oid-00}"
}
```
Generates: `my-title-01`, `another-title-02`, etc.

The OID counter automatically increments each time a new object is created in the collection, ensuring unique sequential IDs.

> **Note:** `${oid}` is only supported for collection object IDs. It is not available for deck item IDs. Use `${uuid}` or `${uid}` for auto-generated deck item IDs instead. A deck item schema with no autogen rule uses `item_${uid}`.

## Date-Based ID Examples

The date variables are useful for creating time-based IDs that sort chronologically:

**Year-based membership IDs:**
```json
{
	"autogen" : "${currentyear}-${oid-000000}"
}
```
Generates: `2025-000001`, `2025-000002`, etc.

**Short date format:**
```json
{
	"autogen" : "${currentyear2}${currentmonth}${currentday}-${oid-000}"
}
```
Generates: `251107-001`, `251107-002`, etc. (YY-MM-DD-ID format)

**Invoice-style IDs:**
```json
{
	"autogen" : "INV-${currentyear}${currentmonth}-${oid-0000}"
}
```
Generates: `INV-202511-0001`, `INV-202511-0002`, etc.

**Membership cards:**
```json
{
	"autogen" : "26-${currentyear2}-${oid-000000}"
}
```
Generates: `26-25-000001`, `26-25-000002`, etc.
