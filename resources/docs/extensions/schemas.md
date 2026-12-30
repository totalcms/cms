---
title: "Extension Schemas"
description: "How extensions can provide collection schemas in Total CMS, including read-only and installable approaches."
since: "3.5.0"
---

# Extension Schemas

Extensions can provide collection schemas in two ways: read-only schemas that live inside the extension, and installable schemas that are copied into the user's data directory.

Both approaches require **Pro edition or higher**.

An extension that keeps records (subscribers, bookings, submissions) keeps them in collections, not in its own files. See [Data](docs/extensions/guidelines#3-data) in the Developer Guidelines.

## Read-Only Schemas

Place JSON schema files in a `schemas/` directory inside your extension. These schemas are automatically discovered and available throughout Total CMS.

```
acme/seo-pro/
    extension.json
    Extension.php
    schemas/
        seo-metadata.json
```

**`schemas/seo-metadata.json`**:
```json
{
    "id": "seo-metadata",
    "description": "SEO metadata for pages",
    "category": "seo",
    "properties": {
        "title": {
            "type": "string",
            "field": "text",
            "label": "SEO Title",
            "maxLength": 60
        },
        "description": {
            "type": "string",
            "field": "text",
            "label": "Meta Description",
            "maxLength": 160
        },
        "canonical": {
            "type": "string",
            "field": "url",
            "label": "Canonical URL"
        }
    },
    "required": ["id", "title"],
    "index": ["id", "title"]
}
```

Read-only schemas:
- Are managed by the extension and stay in sync with extension updates
- Cannot be edited by the user through the admin UI
- Are removed when the extension is disabled or removed
- Appear in the schema list alongside built-in and custom schemas
- Can be chosen for a collection: the collection form lists them under **Extension Schemas**

The presence of a `schemas/` directory is auto-detected when the extension is enabled and surfaces as a `Schemas` capability on the extension's permission list. Admins can toggle this capability off to hide the extension's read-only schemas without uninstalling the extension. If you add a `schemas/` directory to an already-enabled extension, disable + re-enable so the capability is re-detected.

### Lookup Priority

When Total CMS looks up a schema, it checks in this order:

1. **Built-in schemas** (in `resources/schemas/`)
2. **Extension schemas** (in extension `schemas/` directories)
3. **Custom schemas** (in `tcms-data/.schemas/`)

The first match wins, so an extension schema cannot override a built-in schema, and a custom schema cannot override an extension schema: the extension's file is used and the custom one is ignored. Saving a custom schema under an extension schema's id is refused while the extension is enabled.

A custom copy with the same id is only of use to an install that does not have the extension, such as a second install sharing the data folder. It is safer to give every such install the same extensions: see [Shared Data](docs/operations/shared-data#what-stays-per-install).

## Installable Schemas

For schemas the user should be able to customize after installation, use `installSchema()` in the `boot()` method:

```php
public function boot(ExtensionContext $context): void
{
    $context->installSchema([
        'id' => 'product-reviews',
        'description' => 'Customer product reviews',
        'category' => 'commerce',
        'properties' => [
            'rating' => [
                'type' => 'number',
                'field' => 'number',
                'label' => 'Rating',
                'min' => 1,
                'max' => 5,
            ],
            'review' => [
                'type' => 'string',
                'field' => 'styledtext',
                'label' => 'Review',
            ],
            'author' => [
                'type' => 'string',
                'field' => 'text',
                'label' => 'Author Name',
            ],
        ],
        'required' => ['id', 'rating', 'review'],
        'index' => ['id', 'rating'],
    ]);
}
```

Installable schemas:
- Are copied into `tcms-data/.schemas/` on first boot
- Are skipped if a schema with the same ID already exists (no overwrites)
- Become user-owned after installation -- the user can edit them freely
- Persist after the extension is removed (the data belongs to the user)

`installSchema()` is gated to **Pro edition or higher**. On lower editions the call returns silently without copying anything, so the same boot code is safe to ship without an explicit edition check.

## Installing a Collection

A schema describes records; a collection holds them. When your extension keeps records of its own, create their collection with `installCollection()`, after the schema:

```php
public function boot(ExtensionContext $context): void
{
    $context->installSchema([...]);

    $context->installCollection([
        'id'               => 'product-reviews',
        'schema'           => 'product-reviews',
        'name'             => 'Product Reviews',
        'labelSingular'    => 'Review',
        'category'         => 'Commerce',
        'publicOperations' => [],
    ]);
}
```

It takes the settings a collection has in the admin, and needs `id` and `schema`. It returns a `CollectionInstall` (`TotalCMS\Domain\Extension\Data\CollectionInstall`) that says which of three things happened: `Created`, `Existing` or `Skipped`.

- It only creates. A collection of that id on the same schema is left exactly as it is, so a name or a setting the site owner changed stays changed, and the call returns `Existing`. It is safe to call on every request.
- A collection of that id on **another** schema is the site's own. The call throws a `DomainException` and your extension shows the error on the Extensions page, because it would otherwise write its records into somebody else's collection. Pick ids with your vendor name in them (`acme-reviews`) to stay clear of that.
- When your code depends on how the collection is stored, name the `format` (`json`, `markdown` or `sqlite`). A collection of that id stored another way is refused with a `DomainException`, as one on another schema is. Without a `format` any is taken.
- On a site that cannot have the schema (its edition is below Pro, so `installSchema()` skipped it) nothing is created, the call returns `Skipped`, and `extensions.log` says why. `->available()` is false for that outcome only, which is the test for "can I use this collection".
- The collection is created as the system, whoever's request `boot()` runs in, and it stays after the extension is removed: the records are the site's.

To add starting records, save them [as the system](docs/extensions/extension-points#writing-as-the-system) once the collection is there, and only when `installCollection()` returned `Created` (`->created()`) or the record is missing: a record the owner edited or deleted should not come back.

## When to Use Which

| Approach | Use When |
|---|---|
| **Read-only** (`schemas/` directory) | The schema is integral to the extension and must stay in sync with it |
| **Installable** (`installSchema()`) | The schema is a starting point the user should customize |

Most extensions should use read-only schemas. Use installable schemas only when you explicitly want the user to take ownership.
