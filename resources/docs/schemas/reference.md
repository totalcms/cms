---
title: "Schema Reference"
description: "Complete reference for Total CMS schema settings including inheritance, required fields, listing properties, form grid layout, and categories."
---

# Schema Reference

Schemas are the blueprints that define the structure of objects in Total CMS. They determine what properties (fields) are available, which are required, and how data is validated. Custom schemas are stored as JSON files in `/tcms-data/.schemas/`.

## Schema Settings

### id

**Type:** `string` (slug format)
**Required:** Yes

The unique identifier for this schema. Used to reference the schema from collections.

```json
{
    "id": "team-member"
}
```

**Constraints:**
- Must be URL-safe (lowercase, hyphens, no spaces)
- Cannot conflict with built-in schema IDs


### description

**Type:** `string`
**Required:** No

A description of the schema's purpose. Shown in the admin interface.

```json
{
    "description": "Team member profiles with bio, photo, and role."
}
```


### category

**Type:** `string`
**Required:** No

Groups schemas in the admin sidebar. Schemas with the same category appear together under a collapsible heading.

```json
{
    "category": "Content"
}
```



### properties

**Type:** `object`
**Required:** Yes

The property definitions that make up this schema. Each key is a property name, and the value is its definition including type, field, label, and validation rules.

```json
{
    "properties": {
        "title": {
            "type": "string",
            "field": "text",
            "label": "Title"
        },
        "content": {
            "type": "string",
            "field": "styledtext",
            "label": "Content"
        }
    }
}
```

See [Schema Validation](docs/schemas/validation) for validation options and [Field Settings](docs/fields/all-fields) for field configuration.



### required

**Type:** `array<string>`
**Required:** Yes

A list of property names that must be filled in when creating or editing objects.

```json
{
    "required": ["id", "title", "date"]
}
```

Required properties can reference both local properties and inherited properties. When inheritance is used, the `required` arrays from all parent schemas are merged with the child's `required` array (duplicates removed).



### index

**Type:** `array<string>`
**Required:** No
**Default:** `[]`

The properties a listing of the collection returns. The schema form calls it **Listing Properties**. A listing is what `cms.collection.objects()`, `cms.collection.query()`, the index and query endpoints and the admin table read: one row per object, without opening each object.

```json
{
    "index": ["id", "title", "date", "category"]
}
```

- **Leave it empty** and a listing returns every property. This is the simplest choice and suits most collections.
- **List properties** and a listing returns only those. Do this for a large collection: list what its listings filter, sort and display, and leave out long fields such as a post's body. `id` is always included.
- **List only `id`** and a listing returns only ids.

A filter or a sort reads the listing row, so a property that is left out of a non-empty list cannot be filtered or sorted on.

Every property is stored in the collection's table whatever this list says. The list only decides what a listing returns. Before 3.7 the list was required and had to name at least one property; a schema saved then still has its list and its listings are unchanged.

Like `required`, the `index` array can reference inherited properties and is merged with parent schemas during inheritance.

Password properties are never returned by a listing, with or without a list, and cannot be filtered or sorted on. Saving a schema removes any password property from `index`, and `tcms schema:lint` warns about one that is still listed (for example, an inherited one).

Two properties whose names differ only by case, such as `Title` and `title`, cannot be in one schema. Saving such a schema is refused: rename one of them.



### formgrid

**Type:** `string`
**Required:** No

A text-based grid layout for arranging form fields in the admin interface. Uses CSS Grid syntax with property names as grid area identifiers.

```json
{
    "formgrid": "id id id\ntitle title title\ncontent content content"
}
```

A schema that inherits from others and has no `formgrid` of its own gets its parents' layouts joined, in the order listed in `inheritFrom`. A field that no layout places is added by the form after it, full width. A schema with its own `formgrid` uses it exactly as written.

See [Form Grid Layout](docs/schemas/formgrid) for complete documentation.



### inheritFrom

**Type:** `array<string>`
**Required:** No
**Default:** `[]`

A list of schema IDs to inherit properties from. Schema inheritance allows you to share common properties across multiple schemas without duplicating definitions.

```json
{
    "inheritFrom": ["base-content"]
}
```

**How inheritance works:**

- **Child properties take precedence**: If both the child and parent schema define a property with the same name, the child's definition is used.
- **Properties are merged**: Parent properties that don't exist in the child are added to the child schema.
- **Required and index arrays are merged**: The `required` and `index` arrays from all parent schemas are combined with the child's arrays (duplicates removed).
- **Multiple parents are supported**: You can inherit from more than one schema. When multiple parents define the same property, the first parent listed wins.
- **Parents of parents are followed**: A parent can itself inherit from other schemas, up to 5 levels deep. Parents are read depth first: each parent, then that parent's own parents, before the next parent. The nearest definition of a property wins. A schema that would be visited twice (a cycle) is skipped, and parents deeper than 5 levels are skipped with a warning in the log.
- **A missing parent stops saves**: If a parent schema is missing or cannot be read, the schema still loads without that parent's fields, so pages and forms keep working. Saving an object is refused, for a new object and an existing one, with an error that names the missing parent. A save built without those fields would remove their stored values. Converting the collection to another storage format is refused for the same reason. Put the parent back, or take it out of `inheritFrom`, and saves work again at once. A parent that ships with an extension is missing while that extension is switched off.
- **Objects are checked against inherited fields**: An object saved into a collection whose schema inherits is validated against the inherited properties and the inherited `required` names too, not only the schema's own.
- **Deletion protection**: A schema cannot be deleted if other schemas inherit from it.

**Example — Base content schema:**

```json
{
    "id": "base-content",
    "properties": {
        "title": {
            "type": "string",
            "field": "text",
            "label": "Title"
        },
        "author": {
            "type": "string",
            "field": "text",
            "label": "Author"
        },
        "date": {
            "$ref": "https://www.totalcms.co/schemas/properties/date.json",
            "label": "Date"
        }
    },
    "required": ["id", "title"],
    "index": ["id", "title", "date"]
}
```

**Example — Child schema inheriting from base:**

```json
{
    "id": "article",
    "inheritFrom": ["base-content"],
    "properties": {
        "content": {
            "type": "string",
            "field": "styledtext",
            "label": "Content"
        },
        "category": {
            "type": "string",
            "field": "select",
            "label": "Category",
            "options": [
                {"label": "News", "value": "news"},
                {"label": "Tutorial", "value": "tutorial"}
            ]
        }
    },
    "required": ["id", "content"],
    "index": ["id", "category"]
}
```

The resolved `article` schema will have properties: `title`, `author`, `date` (from `base-content`), plus `content` and `category` (its own). The `required` array becomes `["id", "title", "content"]` and `index` becomes `["id", "title", "date", "category"]`.

**Accessing inherited properties in Twig:**

```twig
{% set inherited = cms.schema.inheritedProperties('article') %}
{% for prop in inherited %}
    <p>{{ prop.field }} ({{ prop.type }}) — from {{ prop.source }}</p>
{% endfor %}
```

See [cms.schema.inheritedProperties()](docs/schemas/twig#inheritedproperties) for more details.



## Complete Schema Example

```json
{
    "$schema": "https://json-schema.org/draft/2020-12/schema",
    "$id": "https://www.totalcms.co/schemas/article.json",
    "id": "article",
    "type": "object",
    "description": "News articles and blog posts with categories and tags.",
    "category": "Content",
    "inheritFrom": ["base-content"],
    "formgrid": "id id date\ntitle title category\ncontent content content",
    "properties": {
        "content": {
            "type": "string",
            "field": "styledtext",
            "label": "Content"
        },
        "category": {
            "type": "string",
            "field": "select",
            "label": "Category",
            "options": [
                {"label": "News", "value": "news"},
                {"label": "Tutorial", "value": "tutorial"}
            ]
        },
        "tags": {
            "$ref": "https://www.totalcms.co/schemas/properties/list.json",
            "label": "Tags",
            "field": "list"
        }
    },
    "required": ["id", "content"],
    "index": ["id", "category"]
}
```



## See Also

- [Schema Validation](docs/schemas/validation) - Validation rules for schema properties
- [Form Grid Layout](docs/schemas/formgrid) - Arranging fields in the admin form
- [Collection Settings](docs/collections/settings) - Collection-level configuration
- [cms.schema](docs/schemas/twig) - Twig functions for accessing schemas
