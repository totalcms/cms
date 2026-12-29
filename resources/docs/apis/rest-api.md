---
title: "REST API Documentation"
description: "Complete Total CMS REST API reference for CRUD operations on collections, objects, images, files, and schemas with authentication and error handling."
related:
  - apis/api-keys
  - apis/index-filter
  - apis/php-api
---

# REST API Documentation

Total CMS provides a RESTful API for accessing content and schemas. This documentation covers all available endpoints with examples and response formats.

## API Overview

- **Base URL**: Your site's API root (e.g., `https://yoursite.com/api`)
- **Content Type**: `application/json`
- **Authentication**: API keys (Pro edition) or session-based

## Authentication

Total CMS supports two authentication methods for API access: **API Keys** (recommended for external applications, Pro edition required) and **Session Authentication** (for same-origin admin panel requests).

> **📖 For comprehensive API key documentation, see [API Keys Guide](docs/apis/api-keys)**

### API Key Authentication (Pro Edition)

API keys provide secure, token-based authentication ideal for headless CMS implementations, mobile apps, and third-party integrations.

**Using the X-API-Key header (recommended):**
```bash
curl -H "X-API-Key: tcms_1234567890abcdef1234567890abcdef" \
     -H "Content-Type: application/json" \
     https://yoursite.com/api/collections/blog
```

**Using the Authorization: Bearer header:**
```bash
curl -H "Authorization: Bearer tcms_1234567890abcdef1234567890abcdef" \
     -H "Content-Type: application/json" \
     https://yoursite.com/api/collections/blog
```

**Key Features:**
- **Scope-based permissions** - Control HTTP methods (GET, POST, PUT, DELETE, PATCH)
- **Path restrictions** - Limit access to specific collections or endpoints
- **Usage tracking** - Monitor last used timestamps
- **Easy revocation** - Delete keys to immediately revoke access

**Creating API Keys:**
Navigate to **Utilities** → **API Keys** in the admin interface, or visit `/admin/utils/api-keys`.

For detailed information on scopes, permissions, and best practices, see the [API Keys documentation](docs/apis/api-keys).

To be told when content changes instead of asking for it, register an [event webhook](docs/apis/event-webhooks).

### Session Authentication

For admin panel and same-origin requests using cookies:

```javascript
// Include CSRF token for session-based requests
fetch('/api/collections/blog', {
    headers: {
        'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content,
        'Content-Type': 'application/json'
    }
});
```

The CSRF token is **required** on state-changing requests (POST, PUT,
PATCH, DELETE) that authenticate via the session cookie — send it as the
`X-CSRF-Token` header or a `csrf_token` body field, or the request is
rejected with 403. GET requests, API-keyed requests, and OAuth Bearer
requests never need it. Scripted callers should use an API key instead
of a session cookie.

**When to use session authentication:**
- Admin panel JavaScript
- Same-origin web applications
- Browser-based tools running on the same domain

**When to use API keys:**
- Mobile applications
- Third-party integrations
- Headless CMS implementations
- Automated scripts and workflows

**API keys vs. OAuth Bearer tokens — different trust models.** Both authenticate via the `Authorization: Bearer` header (or `X-API-Key` for API keys), but they resolve authority differently. An **API key bypasses access-group checks entirely** — it's a trust-model exception, same reach as its configured scope regardless of who created it. An **OAuth Bearer token is checked against the approving user's access groups** on every request, the same group permissions that gate that user in the admin dashboard — a `cms:write`-scoped token can only write to the collections its approving user's groups actually allow, not every collection the scope's REST paths cover. See [OAuth Server → Scopes](docs/apis/oauth#scopes) for the full rule.

## Collections API

### Get All Collections

```http
GET /api/collections
```

Returns every collection with its settings.

**Response:**
```json
{
    "data": [
        {
            "id": "blog",
            "schema": "blog",
            "name": "Blog",
            "description": "A collection of blog objects that conform to the blog schema.",
            "url": "/blog",
            "labelPlural": "Posts",
            "labelSingular": "Post",
            "singleton": false,
            "totalObjects": 25,
            "lastUpdated": "2024-01-16T10:30:00-08:00"
        }
    ]
}
```

`id` is the collection's ID, the value to use for `{collection}` in every other endpoint. `schema` is the ID of its schema. `totalObjects` is the number of objects in the collection. Each entry also carries the collection's other settings, such as its access groups and public operations.

### Get Collection

```http
GET /api/collections/{collection}
```

Returns one collection's settings, in the same shape as an entry of the list above. It does not return the collection's objects: list those with the [Query API](#query-api).

**Example:**
```bash
curl https://yoursite.com/api/collections/blog
```

**Response:**
```json
{
    "data": {
        "id": "blog",
        "schema": "blog",
        "name": "Blog",
        "totalObjects": 25
    }
}
```

### Get Single Object

```http
GET /api/collections/{collection}/{id}
```

**Example:**
```bash
curl https://yoursite.com/api/collections/blog/my-first-post
```

Password fields are never included in a response, whatever the collection's read permissions are. A user record from an auth collection comes back without its `password`. This applies to every object response: fetch, create, update, patch, and the collection index.

**Response:**
```json
{
    "data": {
        "id": "my-first-post",
        "title": "My First Post",
        "content": "Post content here...",
        "author": "john-doe",
        "status": "published",
        "date": "2024-01-15",
        "tags": ["tutorial", "beginner"],
        "image": {
            "url": "/media/images/post-image.jpg",
            "alt": "Post featured image",
            "width": 1200,
            "height": 630
        },
        "created": "2024-01-15T09:00:00Z",
        "modified": "2024-01-16T10:30:00Z"
    }
}
```

### Create Object

```http
POST /api/collections/{collection}
```

**Request Body:**
```json
{
    "title": "New Blog Post",
    "content": "This is the content of my new blog post.",
    "author": "jane-doe",
    "status": "draft",
    "tags": ["announcement", "news"]
}
```

**Response (200 OK):**
```json
{
    "data": {
        "id": "new-blog-post",
        "title": "New Blog Post",
        "content": "This is the content of my new blog post.",
        "author": "jane-doe",
        "status": "draft",
        "tags": ["announcement", "news"],
        "created": "2024-01-20T14:30:00Z",
        "modified": "2024-01-20T14:30:00Z"
    }
}
```

### Update Object

```http
PUT /api/collections/{collection}/{id}
```

PUT **replaces the whole object** with the request body. Any field you leave out is reset to its default. To change a few fields, use [PATCH](#partial-update) instead.

**Request Body** (every field the object should keep):
```json
{
    "title": "Updated Blog Post Title",
    "content": "This is the content of my new blog post.",
    "author": "jane-doe",
    "status": "published",
    "tags": ["announcement", "news"]
}
```

**Response (200 OK):**
```json
{
    "data": {
        "id": "new-blog-post",
        "title": "Updated Blog Post Title",
        "content": "This is the content of my new blog post.",
        "author": "jane-doe",
        "status": "published",
        "tags": ["announcement", "news"],
        "created": "2024-01-20T14:30:00Z",
        "modified": "2024-01-20T15:45:00Z"
    }
}
```

**Passwords are the one exception.** Responses never include password fields, so a body built from a GET has no `password`. When a password key is missing from a PUT body, the stored password is kept rather than cleared, so fetching a user and sending it back does not lock them out. To set a new password, include the field with the new value.

### Partial Update

```http
PATCH /api/collections/{collection}/{id}
```

Updates only the fields you send and leaves everything else as stored. This is the right call for editing an object, including user records: a PATCH never touches a password unless the body includes one.

```json
{
    "status": "published"
}
```

On an owned collection, or when the schema marks fields [`protected`](docs/schemas/validation#protected), the server may change what you sent: protected fields keep their stored value, forced fields take their configured value, and the owner property is stamped on create. The same applies to the single-property routes (`PUT`/`PATCH /api/collections/{collection}/{id}/{property}`): forced values are written in the same save. The response shows what was stored.

### Delete Object

```http
DELETE /api/collections/{collection}/{id}
```

**Response (204 No Content)**

### Clone Object

```http
POST /api/collections/{collection}/{id}/clone
```

Creates a copy of an existing object. Optionally clone to a different ID or collection. Cloning into a different collection, and cloning any object in a collection that has protected properties or an owner property, is available to admins and API keys only; other callers receive 403.

**Request Body (optional):**
```json
{
    "id": "new-object-id",
    "collection": "other-collection"
}
```

Both fields are optional, and each defaults to the source's own value. Send at least one: a copy with the same ID in the same collection is refused with `400`, because that object already exists.

**Response (200 OK):** The new object, in the same `data` wrapper as every other object response.
```json
{
    "data": {
        "id": "new-object-id",
        "title": "My First Post",
        "content": "Post content here...",
        "created": "2024-01-20T14:30:00Z",
        "updated": "2024-01-20T14:30:00Z"
    }
}
```

### Check Collection Exists

```http
HEAD /api/collections/{collection}
```

Returns `200 OK` if the collection exists, `404 Not Found` if it does not. No response body.

### Check Object Exists

```http
HEAD /api/collections/{collection}/{id}
```

Returns `200 OK` if the object exists, `404 Not Found` if it does not. No response body.

### Get Collection Schema

```http
GET /api/collections/{collection}/schema
```

Returns the schema definition for a specific collection.

**Query Parameters:**
- `raw` - Set to `true` to return the raw (non-flattened) schema. Default returns the flattened schema.

**Response (200 OK):** The schema as JSON Schema, inside `data`. Each property carries `field` (the form field that edits it), `label` and `help`. The properties an object must have are listed once, in the top-level `required` array, not on each property. `index` lists the properties the collection index holds.
```json
{
    "data": {
        "$schema": "https://json-schema.org/draft/2020-12/schema",
        "$id": "https://www.totalcms.co/schemas/blog.json",
        "id": "blog",
        "type": "object",
        "description": "A schema for a Total CMS Blog object",
        "properties": {
            "title": {
                "type": "string",
                "label": "Title",
                "help": "Blog Post title",
                "field": "text"
            },
            "draft": {
                "type": "boolean",
                "label": "Draft",
                "help": "Mark this post as a draft",
                "field": "checkbox",
                "default": false
            }
        },
        "required": ["id", "title", "updated", "created"],
        "index": ["id", "title", "date", "draft"]
    }
}
```

## Query API

The query endpoint provides paginated access to collection objects with filtering, sorting, and multiple output formats.

### Query Objects

```http
GET /api/collections/{collection}/query
```

**Query Parameters:**
- `limit` - Items per page, from 1 to 100 (default: 20)
- `offset` - Pagination offset (default: 0)
- `sort` - Property to sort by. Put `-` in front for descending order (`-date`), or write `date:desc`. Separate several with commas. `shuffle` gives a random order.
- `search` - Full-text search term. A search ignores `include` and `exclude`.
- `include` - Keep only the objects that match every one of these filters, for example `draft:false,category:in:news|events`. See [Index Filtering](docs/apis/index-filter) for the syntax.
- `exclude` - Drop the objects that match any of these filters, for example `draft:true`
- `format` - Output format: `json` (default), `csv`, `html`

`include` and `exclude` filter which objects come back. They do not choose which properties each object has: every result holds the properties in the collection's index. Fetch an object by ID to get the rest.

**Example:**
```bash
# Paginated query, newest first
curl "https://yoursite.com/api/collections/blog/query?limit=10&offset=0&sort=-date"

# Search
curl "https://yoursite.com/api/collections/blog/query?search=tutorial"

# Published posts in a category
curl "https://yoursite.com/api/collections/blog/query?include=draft:false,categories:in:news"

# Export published posts as CSV
curl "https://yoursite.com/api/collections/blog/query?format=csv&include=draft:false"
```

**Response (JSON, default):**
```json
{
    "data": [
        {
            "id": "my-post",
            "title": "My Post",
            "date": "2024-01-15"
        }
    ],
    "meta": {
        "pagination": {
            "total": 25,
            "count": 10,
            "per_page": 10,
            "current_page": 1,
            "total_pages": 3
        }
    }
}
```

### Get Collection Index

```http
GET /api/collections/{collection}/index
```

Returns the full collection index. Supports filtering and sorting.

**Query Parameters:**
- `include` - Keep only the objects that match every one of these filters. See [Index Filtering](docs/apis/index-filter).
- `exclude` - Drop the objects that match any of these filters
- `sort` - Property name to sort by

### Rebuild Collection Index

```http
PUT /api/collections/{collection}/index
```

Rebuilds the collection index from scratch. No request body required. Returns the rebuilt index.

## Property Operations

Update, patch, or delete individual properties on an object without sending the entire object.

### Update Property

```http
PUT /api/collections/{collection}/{id}/{property}
```

Replaces the entire property value (PUT semantics).

**Request Body:** The new value for the property.
```json
"New title value"
```

**Response (200 OK):** The updated object.

### Patch Property

```http
PATCH /api/collections/{collection}/{id}/{property}
```

Merges into the existing property value (PATCH semantics). Useful for updating individual fields within a complex property.

**Request Body:** Fields to merge.
```json
{
    "alt": "Updated alt text"
}
```

**Response (200 OK):** The updated object.

### Delete Property

```http
DELETE /api/collections/{collection}/{id}/{property}
```

Removes the property from the object entirely.

A `DELETE` under `/api/collections/` whose URL ends in a slash is refused with `400`: the name of what to delete is missing.

**Response (200 OK):** The updated object with the property removed.

### Increment Property

```http
POST /api/collections/{collection}/{id}/{property}/increment
POST /api/collections/{collection}/{id}/{property}/increment/{amount}
```

Increments a numeric property value. Defaults to incrementing by 1.

**Examples:**
```bash
# Increment view count by 1
curl -X POST https://yoursite.com/api/collections/blog/my-post/views/increment

# Increment by 5
curl -X POST https://yoursite.com/api/collections/blog/my-post/views/increment/5
```

**Response (200 OK):** The property name and its new value. There is no `data` wrapper.
```json
{
    "property": "views",
    "value": 43
}
```

**Response (400 Bad Request):** The object has no such property, or the property is not numeric. On these two endpoints `error` is a plain string:
```json
{
    "error": "Property 'title' is not numeric"
}
```

A caller with no API key and no session (on a collection that allows the update publicly) may send 60 counter updates a minute from one IP address. See [Rate Limiting](#rate-limiting).

### Decrement Property

```http
POST /api/collections/{collection}/{id}/{property}/decrement
POST /api/collections/{collection}/{id}/{property}/decrement/{amount}
```

Decrements a numeric property value. Defaults to decrementing by 1. The responses and the limit are the same as for Increment Property.

### Check a Unique Value

*Since 3.7.0.*

```http
GET /api/collections/{collection}/unique/{property}?value={value}&except={id}
```

Says whether an object holds a value of a [`unique`](docs/schemas/validation#unique-values) property, without saving anything. Forms call it while a value is typed. `except` names the object being edited, which may keep its own value; leave it out for a new object.

```bash
curl -H "X-API-Key: $KEY" "https://yoursite.com/api/collections/members/unique/handle?value=joe"
```

**Response (200 OK):** There is no `data` wrapper.
```json
{
    "taken": true
}
```

The value is compared as a save would store and compare it: exactly, by case, after the property's own clean-up (a `textTransform`, an email's). An empty value, and a value the property would refuse, are not taken.

**Response (404 Not Found):** The property is not unique, is the `id`, or has nothing to compare (a password, a secret, a list).

**Who is answered.** A caller who may read the whole collection. Anyone else, signed in or not, only when the property's settings carry `publicUniqueCheck: true`; without it they get the usual 401 or 403. Callers answered by that setting alone may ask 30 times a minute from one IP address (`unique-check` in `rateLimits`).

## Property Metadata

Update metadata associated with individual files or items within a property (e.g., alt text on an image, captions on gallery items).

### Update Property Metadata

```http
PUT /api/collections/{collection}/{id}/{property}/{name}
```

Replaces the metadata for a specific item within a property.

**Query Parameters:**
- `path` - Subfolder path for depot files

**Request Body:** The metadata to set.
```json
{
    "alt": "Photo of sunset",
    "caption": "Taken in Hawaii"
}
```

### Patch Property Metadata

```http
PATCH /api/collections/{collection}/{id}/{property}/{name}
```

Merges into existing metadata for a specific item within a property.

**Query Parameters:**
- `path` - Subfolder path for depot files

**Request Body:** Fields to merge into existing metadata.

## Deck Items API

CRUD operations for items within a deck (repeatable sections) property. Deck is a Pro edition feature.

### Create Deck Item

```http
POST /api/collections/{collection}/{id}/{property}/deck
```

**Request Body:**
```json
{
    "id": "item-1",
    "title": "Slide 1",
    "image": "/media/slide1.jpg",
    "caption": "Welcome slide"
}
```

The `id` field is optional if the schema supports auto-generation.

**Response (201 Created):** The updated parent object including the new deck item.

### Get Deck Item

```http
GET /api/collections/{collection}/{id}/{property}/deck/{itemId}
```

**Response (200 OK):**
```json
{
    "id": "item-1",
    "title": "Slide 1",
    "image": "/media/slide1.jpg",
    "caption": "Welcome slide"
}
```

**Response (404 Not Found):** If the deck item does not exist.

### Update Deck Item

```http
PUT /api/collections/{collection}/{id}/{property}/deck/{itemId}
```

Replaces the deck item entirely.

**Request Body:**
```json
{
    "title": "Updated Slide 1",
    "image": "/media/slide1-new.jpg",
    "caption": "Updated caption"
}
```

**Response (200 OK):** The updated parent object.

### Delete Deck Item

```http
DELETE /api/collections/{collection}/{id}/{property}/deck/{itemId}
```

**Response (200 OK):** The updated parent object with the deck item removed.

## Ratings and Comments API

Reviews and comments are objects in collections of their own, but they are not created through the collection endpoints above. A `POST` of a new review or comment to `/api/collections/{collection}` is refused for everyone but a super admin or an API key. These routes create them instead, after working out who the author is. Reading, moderating (setting `status`) and deleting use the ordinary collection endpoints, with the ordinary access rules.

In each route, `{engagement}` is the reviews or comments collection, `{target}` is the collection of the object being rated or commented on, and `{targetId}` is that object's id. Ratings, reviews and comments need the Standard edition or above.

### Ratings and Reviews

```http
GET    /api/ratings/{engagement}/{target}/{targetId}
PUT    /api/ratings/{engagement}/{target}/{targetId}
DELETE /api/ratings/{engagement}/{target}/{targetId}
GET    /api/ratings/{engagement}/{target}/{targetId}/list
```

- `GET` returns the signed-in member's own review of the object.
- `PUT` saves it: a new review, or a change to the member's review. The body takes `value`, and optionally `title` and `body`.
- `DELETE` removes it.
- `GET .../list` returns the approved reviews a page at a time. It is public.

The first three need a signed-in member with a browser session. An API key or an OAuth token is refused with `403`.

Request fields, responses, statuses and the HTML answers for htmx are on [cms.rating: Routes](docs/twig/ratings#routes).

### Comments

```http
POST   /api/comments/{engagement}/{target}/{targetId}
PUT    /api/comments/{engagement}/{target}/{targetId}/{commentId}
DELETE /api/comments/{engagement}/{target}/{targetId}/{commentId}
GET    /api/comments/{engagement}/{target}/{targetId}/list
```

- `POST` adds a comment. It is open to visitors unless the field has `requireLogin` on. The body takes `body`, and for a visitor `name`, and optionally `email` and `website`.
- `PUT` changes the `body` of a comment the signed-in member wrote.
- `DELETE` removes a comment the signed-in member wrote.
- `GET .../list` returns the approved comments a page at a time. It is public.

`PUT` and `DELETE` need a signed-in member with a browser session. An API key or an OAuth token is refused with `403`.

Request fields, responses, statuses and the HTML answers for htmx are on [cms.comments: Routes](docs/twig/comments#routes).

## Reports API

Export collection data as CSV or JSON with field selection.

### Get Report Fields

```http
GET /api/report/collections/{collection}/fields
```

Returns the list of fields available for export.

**Query Parameters:**
- `format` - `json` or `html` (default)

**Response (JSON):**
```json
[
    {
        "name": "title",
        "label": "Title",
        "type": "string"
    },
    {
        "name": "status",
        "label": "Status",
        "type": "string"
    }
]
```

### Export CSV Report

```http
GET /api/report/collections/{collection}/csv
```

**Query Parameters:**
- `fields` (required) - Comma-separated field names to export. Use dot notation for deck fields: `name,items.value,items.status`
- `include` - Filter objects by property values
- `exclude` - Exclude objects by property values

**Example:**
```bash
curl "https://yoursite.com/api/report/collections/blog/csv?fields=title,date,status"
```

**Response:** CSV file download with `Content-Disposition: attachment`.

Deck fields expand into multiple rows per object — one row per deck item, with scalar fields repeated on each row.

### Export JSON Report

```http
GET /api/report/collections/{collection}/json
```

**Query Parameters:**
- `fields` (required) - Comma-separated field names to export. Supports dot notation for deck fields.
- `include` - Filter objects by property values
- `exclude` - Exclude objects by property values

**Example:**
```bash
curl "https://yoursite.com/api/report/collections/blog/json?fields=title,date,status"
```

**Response:** JSON file download. Deck fields remain nested (not expanded like CSV).

```json
[
    {
        "title": "My Post",
        "date": "2024-01-15",
        "status": "published"
    }
]
```

If any objects are skipped due to data errors, the response wraps the data:
```json
{
    "data": [...],
    "errors": ["object-id-1", "object-id-2"]
}
```

## Schemas API

### Get All Schemas

```http
GET /api/schemas
```

**Response:** Every schema on the site, each one complete, in a `data` array.
```json
{
    "data": [
        {
            "$schema": "https://json-schema.org/draft/2020-12/schema",
            "$id": "https://www.totalcms.co/schemas/blog.json",
            "id": "blog",
            "type": "object",
            "description": "A schema for a Total CMS Blog object",
            "properties": {},
            "required": ["id", "title", "updated", "created"],
            "index": ["id", "title", "date", "draft"]
        }
    ]
}
```

### Get Schema Definition

```http
GET /api/schemas/{id}
```

`{id}` is the schema's ID (`blog`), not a collection's.

**Response:** One schema, in the same shape as [Get Collection Schema](#get-collection-schema).
```json
{
    "data": {
        "$schema": "https://json-schema.org/draft/2020-12/schema",
        "$id": "https://www.totalcms.co/schemas/blog.json",
        "id": "blog",
        "type": "object",
        "description": "A schema for a Total CMS Blog object",
        "properties": {
            "title": {
                "type": "string",
                "label": "Title",
                "help": "Blog Post title",
                "field": "text"
            },
            "date": {
                "$ref": "https://www.totalcms.co/schemas/properties/date.json",
                "label": "Date",
                "help": "Blog Post date",
                "field": "date",
                "default": "now"
            }
        },
        "required": ["id", "title", "updated", "created"],
        "index": ["id", "title", "date", "draft"]
    }
}
```

A property is either a plain JSON Schema type or a `$ref` to one of the shared property definitions (date, image, gallery and so on).

## Property Files API

Save, move, delete, and manage files attached to a property on an object. These are the endpoints the admin UI uses behind every image, file, gallery, and depot field — and the ones to call from your own integrations.

Files are stored under `tcms-data/{collection}/{id}/{property}/[{path}/]{filename}` and served back over the public `imageworks` / `download` / `stream` endpoints documented in [File Downloads & Streaming](#file-downloads-streaming).

### Save a File to a Property

Upload a file to an `image`, `file`, `gallery`, or `depot` property. The same endpoint handles three input modes:

- **Direct upload** — `multipart/form-data` with the file under the property name (or, for nested fields, under the child field name — see the nested example below).
- **Chunked upload** — Dropzone-compatible chunking via `dzchunkindex` / `dztotalchunkcount` (or `chunkindex` / `totalchunkcount`) in the form body. Intermediate chunks return `{ "status": "chunk received" }`; the final chunk assembles and saves.
- **URL upload** — Instead of a file, POST a JSON body with the property name set to a URL. The server downloads the URL (subject to `maxDownloadSize` in `tcms.php`) and saves the result as if it had been uploaded directly.

```http
POST /api/collections/{collection}/{id}/{property}
POST /api/collections/{collection}/{id}/{property}/{path}
```

**Behavior:**

- HEIC images are auto-converted to JPEG before saving.
- The response is the updated object (same shape as `GET /api/collections/{collection}/{id}`) so clients see the new file in context.
- Nested-path uploads target card children, deck-item children, or depot subfolders. The form-field name in the request body must match the *last* segment of `{path}` (e.g., uploading to `…/mycard/image` puts the file under the form key `image`, not `mycard`).

**Direct upload example:**
```bash
curl -X POST https://yoursite.com/api/collections/blog/my-post/cover \
  -H "Authorization: Bearer tcms_1234567890abcdef1234567890abcdef" \
  -F "cover=@./hero.jpg"
```

**URL upload example:**
```bash
curl -X POST https://yoursite.com/api/collections/blog/my-post/cover \
  -H "Authorization: Bearer tcms_..." \
  -H "Content-Type: application/json" \
  -d '{"cover": "https://example.com/external-hero.jpg"}'
```

**Nested upload example** (image inside a card field):
```bash
curl -X POST https://yoursite.com/api/collections/blog/my-post/hero-card/image \
  -H "Authorization: Bearer tcms_..." \
  -F "image=@./photo.jpg"
```

**Response** (full object with updated file metadata):
```json
{
    "data": {
        "id": "my-post",
        "cover": {
            "name": "hero.jpg",
            "size": 245760,
            "alt": "",
            "focalpoint": { "x": 50, "y": 50 }
        }
    },
    "meta": { ... }
}
```

**Common errors:**
```json
{ "error": "No file found in request for property: cover" }
```
```json
{ "error": "File exceeds upload_max_filesize in php.ini" }
```

### Delete a File

Remove a single file from a gallery or depot, or delete the file held by an image/file field.

```http
DELETE /api/collections/{collection}/{id}/{property}/{path}
```

`{path}` is the file's name relative to the property — `photo.jpg` for a top-level file, `2026/photo.jpg` for a depot subfolder, or the child field key for a nested property delete (e.g., `mycard/image`).

**Example:**
```bash
curl -X DELETE https://yoursite.com/api/collections/blog/my-post/gallery/old-photo.jpg \
  -H "Authorization: Bearer tcms_..."
```

Response is the updated object after the delete.

### Delete Several Gallery Images

Remove several images from a gallery with one request. The object is saved once, so `object.updated` fires once, and automations, webhooks and search indexing run once rather than once per image. The gallery field's multi-delete uses this.

```http
POST /api/collections/{collection}/{id}/{property}/bulk/delete
```

**Request body:**
```json
{ "names": ["old-photo.jpg", "blurry.jpg"] }
```

**Response:**
```json
{ "deleted": ["old-photo.jpg"], "missing": ["blurry.jpg"] }
```

`missing` lists names the gallery does not hold, for example an image already deleted in another tab. They are not an error: the others are still deleted. A property that is not a gallery is refused with `400`; delete depot files one at a time. The access needed is the same as for deleting one file.

### Move a File

Move a file from one depot subfolder to another. Used by the depot field's drag-and-drop UI; the request body's `destination` is the new subfolder path.

```http
PUT /api/collections/{collection}/{id}/{property}/{name}/move
```

**Query parameters:**

- **path** — Current subfolder containing the file. Omit if the file is at the root of the property.

**Request body:**

- **destination** — Target subfolder path.

**Example:**
```bash
curl -X PUT "https://yoursite.com/api/collections/blog/my-post/files/report.pdf/move?path=2025" \
  -H "Authorization: Bearer tcms_..." \
  -H "Content-Type: application/json" \
  -d '{"destination": "2026/january"}'
```

**Response:**
```json
{ "moved": true }
```

### Create a Folder

Create a subfolder inside a depot property.

```http
POST /api/collections/{collection}/{id}/{property}/folder
```

**Request body:**

- **path** — Folder path to create. Forward slashes create nested folders in one call.

```bash
curl -X POST https://yoursite.com/api/collections/blog/my-post/files/folder \
  -H "Authorization: Bearer tcms_..." \
  -H "Content-Type: application/json" \
  -d '{"path": "2026/q1"}'
```

Response is the updated object showing the new folder structure.

### Rename a Folder

```http
PUT /api/collections/{collection}/{id}/{property}/folder/rename
```

**Query parameters:**

- **path** — Current folder path to rename.

**Request body:**

- **name** — New folder name (just the last segment, not a full path).

```bash
curl -X PUT "https://yoursite.com/api/collections/blog/my-post/files/folder/rename?path=2025/q4" \
  -H "Authorization: Bearer tcms_..." \
  -H "Content-Type: application/json" \
  -d '{"name": "archived-q4"}'
```

### Clear a Property's Image Cache

Force-regenerate every cached image derivative (ImageWorks output) for a property. Useful after changing image presets or watermark settings.

```http
DELETE /api/collections/{collection}/{id}/{property}/cache
```

**Response:**
```json
{ "deleted": 12 }
```

`deleted` is the number of cached files that were removed.

### Clear Cache for One File

Clear the cache for a single gallery item, or the cache that lives under a card / deck child property.

```http
DELETE /api/collections/{collection}/{id}/{property}/{path}/cache
```

The action picks the right cache to clear based on filesystem state: a gallery file name clears just that file's image derivatives; a child-property key clears the nested property's cache directory.

### Tiptap / Styled-Text Embedded Uploads

The styled-text (Tiptap) editor uses a separate, internal `/api/upload/*` namespace for inline image and file embeds inserted from the rich-text toolbar:

```http
POST   /api/upload/{collection}/{id}/{property}[/{path}]
GET    /api/upload/{collection}/{id}/{property}
GET    /api/upload/{collection}/{id}/{property}/{path}
DELETE /api/upload/{collection}/{id}/{property}/{path}
```

These behave similarly to the property-file endpoints above but return a single `link` URL (image/audio/video/file get routed to `imageworks` / `stream` / `download` respectively) rather than the full object. They're public-facing in the sense that the URLs need to remain stable for content embedded in saved HTML, but they're not the recommended integration surface — **prefer the `/api/collections/{collection}/{id}/{property}` endpoints above for any first-party file upload work.**

These routes require the same collection access as the property routes: a session user's access group must grant `update` on the collection to upload or delete, and `read` to list or fetch. On an [owned collection](docs/collections/settings#ownerproperty) the object must also belong to the user. Earlier releases checked only that the caller was authenticated. A group with `create` only (no `update`) can therefore no longer upload rich-text images through `/api/upload/*`; grant `update`, or use the form's own upload. A non-admin upload into a [protected](docs/schemas/validation#protected) property is refused with `403`.

## File Downloads & Streaming

### Download File (Forces Download)

Download a file from a specific collection with `Content-Disposition: attachment`.

```http
GET /download/{collection}/{id}/{property}
POST /download/{collection}/{id}/{property}
```

**Path Parameters:**
- `collection` - Collection name (e.g., 'files', 'documents')
- `id` - Object ID
- `property` - Property name containing the file

**Query Parameters:**
- `pwd` - Encrypted password for protected files

**Examples:**

```bash
# Basic file download
curl -O https://yoursite.com/download/files/manual/file

# Download with custom collection/property
curl -O https://yoursite.com/download/documents/guide/pdf

# Password-protected file (password must be encrypted)
curl -O "https://yoursite.com/download/private/secret/file?pwd=ENCRYPTED_PASSWORD"
```

### Download Depot File

Download a specific file from a depot (multi-file) property.

```http
GET /download/{collection}/{id}/{property}/{filename}
POST /download/{collection}/{id}/{property}/{filename}
```

**Path Parameters:**
- `collection` - Collection name
- `id` - Object ID
- `property` - Depot property name
- `filename` - Specific file to download

**Query Parameters:**
- `path` - Subfolder path within depot
- `pwd` - Encrypted password for protected files

**Examples:**

```bash
# Download specific depot file
curl -O https://yoursite.com/download/depot/assets/files/document.pdf

# Download from subfolder
curl -O "https://yoursite.com/download/depot/assets/files/image.jpg?path=photos/vacation"

# Password-protected depot file
curl -O "https://yoursite.com/download/depot/private/files/secret.zip?pwd=ENCRYPTED_PASSWORD"
```

### Stream File (Plays in Browser)

Stream a file with `Content-Disposition: inline` and HTTP range request support. Ideal for video/audio files.

A stream adds one to the file's download count when the file is requested from its first byte. A media player that seeks within the file, or checks its first two bytes before playing, is not counted again, so one play is one count.

```http
GET /stream/{collection}/{id}/{property}
```

**Path Parameters:**
- `collection` - Collection name
- `id` - Object ID
- `property` - Property name containing the file

**Query Parameters:**
- `pwd` - Encrypted password for protected files

**Headers:**
- `Range` - HTTP range request (e.g., "bytes=0-1023")

**Response Headers:**
- `Accept-Ranges: bytes`
- `Content-Range` - For partial content responses (206)
- `Content-Length` - File or range size

**Examples:**

```bash
# Stream video file
curl https://yoursite.com/stream/videos/movie/video

# Range request for video seeking
curl -H "Range: bytes=0-1023" https://yoursite.com/stream/videos/movie/video

# Password-protected streaming
curl "https://yoursite.com/stream/private/secret/video?pwd=ENCRYPTED_PASSWORD"
```

### Stream Depot File

Stream a specific file from a depot property.

```http
GET /stream/{collection}/{id}/{property}/{filename}
```

**Path Parameters:**
- `collection` - Collection name
- `id` - Object ID
- `property` - Depot property name
- `filename` - Specific file to stream

**Query Parameters:**
- `path` - Subfolder path within depot
- `pwd` - Encrypted password for protected files

**Examples:**

```bash
# Stream depot video
curl https://yoursite.com/stream/media/playlist/videos/movie.mp4

# Stream with subfolder path
curl "https://yoursite.com/stream/media/playlist/videos/song.mp3?path=albums/rock"
```

### HTML5 Media Integration

**Video Streaming:**
```html
<video controls>
    <source src="/stream/videos/movie/video" type="video/mp4">
</video>
```

**Audio Streaming:**
```html
<audio controls>
    <source src="/stream/audio/song/file" type="audio/mpeg">
</audio>
```

### Download vs Stream Comparison

| Feature | Download | Stream |
|---------|----------|--------|
| Content-Disposition | attachment | inline |
| Browser Behavior | Forces download dialog | Plays/displays in browser |
| Range Requests | No | Yes (HTTP 206) |
| Video/Audio Support | Basic | Full seeking/scrubbing |
| Safari Compatibility | Standard | Enhanced for media |
| Use Cases | Documents, archives | Video, audio, PDFs |

### Password Protection

Both download and stream endpoints support password protection:

1. **Frontend**: Use Twig functions that auto-encrypt passwords
2. **API**: Passwords must be encrypted using the Cipher class
3. **URLs**: Encrypted passwords are URL-encoded in query parameters

**Twig Examples:**
```twig
{# Auto-encrypts plain password #}
{{ cms.download('id', {pwd: 'plaintext'}) }}
{{ cms.stream('id', {pwd: 'plaintext'}) }}

{# Already encrypted passwords work too #}
{{ cms.download('id', {pwd: encrypted_pwd}) }}
```

## Image Processing (ImageWorks)

### Basic Image Manipulation

```http
GET /imageworks/{collection}/{id}/{property}.{format}
```

**Parameters:**
- `w` - Width in pixels
- `h` - Height in pixels
- `fit` - Resize mode: `crop`, `contain`, `cover`, `fill`, `inside`, `outside`
- `format` - Output format: `jpg`, `png`, `webp`, `avif`
- `quality` - JPEG quality (1-100)
- `blur` - Blur amount (1-100)
- `brightness` - Brightness (-100 to 100)
- `contrast` - Contrast (-100 to 100)
- `gamma` - Gamma correction (0.1 to 3.0)
- `sharpen` - Sharpen amount (1-100)
- `grayscale` - Convert to grayscale (true/false)
- `sepia` - Apply sepia effect (true/false)

**Examples:**

```bash
# Resize to 800x600
curl "https://yoursite.com/imageworks/gallery/hero/image.jpg?w=800&h=600"

# Crop to square thumbnail
curl "https://yoursite.com/imageworks/products/laptop/image.jpg?w=300&h=300&fit=crop"

# Convert to WebP with quality
curl "https://yoursite.com/imageworks/blog/featured/image.webp?quality=80"

# Apply filters
curl "https://yoursite.com/imageworks/portfolio/photo/image.jpg?grayscale=true&contrast=20"

# Responsive image with blur
curl "https://yoursite.com/imageworks/hero/banner/image.jpg?w=1200&blur=5"
```

### Gallery Images

```http
GET /imageworks/{collection}/{id}/{property}/{name}.{format}
```

Fetch a specific image from a gallery property.

### Dynamic Gallery Images

```http
GET /imageworks/{collection}/{id}/{property}/{action}
```

**Actions:**
- `first` - Get the first image
- `last` - Get the last image
- `random` - Get a random image
- `featured` - Get the featured image

## Error Handling

### Error Response Format

An error answers with the HTTP status and a JSON body that holds one message. The message often starts with the status text, as here.

```json
{
    "error": {
        "message": "400 Bad Request - Required field(s) cannot be empty: Title"
    }
}
```

There is no error code inside the body and no per-field list: read the HTTP status, and show the message. Two endpoints, Increment Property and Decrement Property, answer with `error` as a plain string.

### HTTP Status Codes

- `200 OK` - Successful request. Creating an object answers `200`.
- `201 Created` - A deck item or an event webhook was created
- `204 No Content` - Successful request with no response body
- `400 Bad Request` - Invalid request data, or a required field is missing
- `401 Unauthorized` - No API key and no session, or an API key the site does not know
- `403 Forbidden` - The caller is known but may not do this: an API key that does not allow the method or the endpoint, a collection the caller cannot reach, or a feature the site's edition does not include
- `404 Not Found` - Resource not found
- `429 Too Many Requests` - Rate limit exceeded
- `500 Internal Server Error` - Server error

A `401` and a `403` for an API key need different fixes. After a `401`, check the key itself. After a `403`, the key is right: add the method or the endpoint to it in **Utilities → API Keys**. (Before 3.7.0 both cases answered `401`.)

## Rate Limiting

Of the collection endpoints, three are rate limited. Increment Property and Decrement Property allow 60 calls a minute from one IP address when the caller has no API key and no session; a call with an API key or a signed-in session is not counted. Check a Unique Value allows 30 a minute from one IP address to callers answered only by the property's `publicUniqueCheck`; a caller who may read the collection is not counted.

**Headers on those responses:**
- `X-RateLimit-Limit` - Requests allowed in the window
- `X-RateLimit-Remaining` - Requests left in the window
- `X-RateLimit-Window` - Length of the window in seconds

**Example Response Headers:**
```
X-RateLimit-Limit: 60
X-RateLimit-Remaining: 45
X-RateLimit-Window: 60
```

Over the limit, the answer is `429` with a `Retry-After` header that gives the seconds to wait.

The [rating and comment routes](#ratings-and-comments-api) have limits of their own, counted for every caller: 30 rating saves and removals in 10 minutes from one IP address, and 5 comment posts, changes and removals in 10 minutes. The list routes and reading your own review are not limited. Both limits can be changed with the `ratings` and `comments` entries of [`rateLimits`](docs/operations/security#rate-limits).

## Pagination

The [Query API](#query-api) pages its results. The page details are in the body, under `meta.pagination`, not in response headers:

```json
{
    "data": [],
    "meta": {
        "pagination": {
            "total": 25,
            "count": 10,
            "per_page": 10,
            "current_page": 1,
            "total_pages": 3,
            "links": {
                "next": "/api/collections/blog/query?offset=10&limit=10"
            }
        }
    }
}
```

Ask for the next page with `offset` and `limit`, or follow `links.next` while it is present.

## CORS Support

The API supports Cross-Origin Resource Sharing (CORS) for browser-based requests:

```javascript
// Example browser request
fetch('https://yoursite.com/api/collections/blog', {
    method: 'GET',
    headers: {
        'X-API-Key': 'tcms_your_api_key_here',
        'Content-Type': 'application/json'
    }
});
```
