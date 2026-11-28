---
title: "Twig Collections Reference"
description: "Reference for the cms.collection namespace providing collection listing, object fetching, searching, URL generation, and navigation."
---

# cms.collection

The collection adapter provides access to collections and their objects, including listing, fetching, searching, URL generation, and navigation helpers.

## Listing Collections

### list()

Get all accessible collections (filtered by edition restrictions).

```twig
{% for col in cms.collection.list() %}
    <p>{{ col.name }} ({{ col.id }})</p>
{% endfor %}
```

### byCategory()

Get collections grouped by their category.

```twig
{% for category, collections in cms.collection.byCategory() %}
    <h3>{{ category }}</h3>
    {% for col in collections %}
        <p>{{ col.name }}</p>
    {% endfor %}
{% endfor %}
```

### get()

Get a single collection's metadata. Returns an empty array if the collection is inaccessible.

```twig
{% set blog = cms.collection.get('blog') %}
{% if blog %}
    <h1>{{ blog.name }}</h1>
    <p>{{ blog.description }}</p>
{% endif %}
```

### objectCount()

Get the number of objects in a collection using cached metadata. This is much more efficient than loading all objects and counting them.

```twig
<p>{{ cms.collection.objectCount('blog') }} blog posts</p>
<p>{{ cms.collection.objectCount('products') }} products</p>

{# Avoid this — loads entire index just to count #}
{# {{ cms.collection.objects('blog')|length }} #}
```

## Fetching Objects

### objects()

Get all objects from a collection. Takes the collection id and nothing else — to narrow the result, pipe it through the [`filterCollection`](docs/twig/collection-filtering) and sorting filters.

> **Note:** For a listing, prefer [`query()`](#query). It takes the same filter and sort rules as options, returns only the page you show along with the numbers pagination needs, and caches that page until the collection is next saved. `objects()` loads the whole index on every request, which is fine for a small collection but slows down every page as the collection grows. Keep `objects()` for when you really need every object, such as building a menu or grouping a small collection.

```twig
{% for post in cms.collection.objects('blog') %}
    <article>
        <h2>{{ post.title }}</h2>
        <p>{{ post.excerpt }}</p>
    </article>
{% endfor %}
```

**`objects()` returns listing rows, not full records.** When the schema's [`index`](docs/schemas/reference#index) list (Listing Properties) is empty, each entry holds every property except passwords. When the list names properties, each entry holds only those (plus `id`): a property that is not listed is simply absent from every entry, so `post.body` on an unlisted `body` prints nothing rather than erroring. Either add the property to the schema's `index`, or fetch the full record per object with `object()` when you need it:

```twig
{% for entry in cms.collection.objects('blog') %}
    {% set post = cms.collection.object('blog', entry.id) %}
    {{ post.body|raw }}
{% endfor %}
```

### query()

Get one page of a collection, filtered and sorted. Use it instead of `objects()` piped through filters: it reads only the objects of the page you ask for, however large the collection is, and the result is cached until the collection is next saved.

```twig
{% set result = cms.collection.query('blog', {
    filter: [
        {property: 'draft', operator: 'isfalse'},
        {property: 'category', value: 'news'}
    ],
    sort: 'date:desc',
    limit: 10,
    page: getData.page|default(1)
}) %}

{% for post in result.objects %}
    <h2><a href="{{ cms.collection.objectUrl('blog', post) }}">{{ post.title }}</a></h2>
{% endfor %}

{% if result.hasMore %}
    <a href="?page={{ result.page + 1 }}">Older posts</a>
{% endif %}
```

| Option | What it does |
|---|---|
| `search` | Text to search for, matched as [`search()`](#search) matches it: every word, `or` for any word, `field:value` for one field. Empty means no search, so a search page with no query lists everything. |
| `searchPriority` | A field name or a list of them. A match in an earlier field comes first. Used only when there is no `sort`. |
| `filter` | A list of rules, written exactly as for [`filterCollection`](docs/twig/collection-filtering). |
| `sort` | A sort string such as `'date:desc,title:asc'`, or a list of rules as for `sortCollection`. |
| `limit` | Objects per page. Leave it out to get every match. |
| `page` | The page to return, starting at 1. Needs a `limit`. |
| `offset` | The number of objects to skip, as an alternative to `page`. |

The result has `objects` (index data, like `objects()`), `total` (matches before paging), `limit`, `offset`, `page`, `pages` and `hasMore`.

A filter that depends on today's date, such as `past`, `today`, `thisMonth` or `before: 'now'`, is cached for one minute at most, so a scheduled post appears within a minute of its date.

#### What a query reads

Since 3.7 the filter, the sort and the page run in the collection's own table. A page of ten reads the ten objects it shows, not the collection, and the total is counted once for a filter and kept for its other pages. Every filter operator and every sort gives the result it gave before.

A rule that SQLite cannot decide by itself (a `contains` on a list of tags, a regular expression) is still tested against every object, one at a time, but without loading them all first.

Four kinds of query still read more than their page, because the order of their results is worked out in PHP:

- **A `search`** reads the collection's whole listing, as it always has. It ranks its matches.
- **A `shuffle`**, and a sort on a nested property (`seo.title`) or on a list, read every object that matches the filter, then order them.
- **A filter rule with several values** (`value: ['news', 'events']`) reads every match too. Its matches come back grouped by value, in the order you listed the values.
- **A sort on text that mixes numbers with words that look like numbers** (`10`, `9` and `10.1.1` or `12A`), such as version numbers or product codes, reads every match too. Add `:natural` to the sort (`'sku:asc:natural'`) to get a proper order for such values, and a query that reads only its page.

A filter or a sort can only use the properties in the schema's [Listing Properties](docs/schemas/reference#index), as before. A rule on any other property matches nothing.

> **Note:** Should a query ever return something different from what it returned before 3.7, set `'query' => ['sql' => false]` in `config/tcms.php`. Every query is then answered the old way, by reading the whole listing. Please report the query, because the two are meant to agree.

The search runs first, then the filter, the sort and the page. So a search page can show only published posts, newest first, ten at a time:

```twig
{% set result = cms.collection.query('blog', {
    search: getData.q,
    searchPriority: ['title', 'summary'],
    filter: [{property: 'draft', operator: 'isfalse'}],
    limit: 10,
    page: getData.page|default(1)
}) %}

<p>{{ result.total }} results</p>
{% for post in result.objects %}
    <h2><a href="{{ cms.collection.objectUrl('blog', post) }}">{{ post.title }}</a></h2>
{% endfor %}
{{ cms.render.paginationFull(result.total, result.page, result.limit, 'page') }}
```

The search text comes from visitors, so only the page is cached, and the text is made lowercase with single spaces and cut to 200 characters first. "Pasta " and "pasta" share one cache entry.

### object()
Get a single object by collection and ID. Returns the **full record** — every property, indexed or not — or an empty array if not found. `password` properties are never included: stored hashes do not reach templates.

```twig
{% set post = cms.collection.object('blog', 'my-post') %}
{% if post %}
    <h1>{{ post.title }}</h1>
    {{ post.content|markdown }}
{% endif %}
```

### property()

Get all unique values for a specific property across a collection. Useful for building filter lists.

```twig
{# Get all categories used in blog posts #}
{% set categories = cms.collection.property('blog', 'category') %}
<select>
    {% for cat in categories %}
        <option>{{ cat }}</option>
    {% endfor %}
</select>

{# Get all tags #}
{% set tags = cms.collection.property('blog', 'tags') %}
```

## Search

### search()

Search every field of a collection for a query string and return all the matches. Every word must match, as a whole word; put `or` between words to match any of them, or write `field:value` to search one field. The properties you pass only order the results: a match in the first property comes first. For a search page, prefer [`query()`](#query) with its `search` option, which pages the results and caches them.

```twig
{# Search a single property #}
{% set results = cms.collection.search('blog', 'php tutorial', 'title') %}

{# Search multiple properties in priority order #}
{% set results = cms.collection.search('blog', query, ['title', 'content', 'tags']) %}

{% for item in results %}
    <article>
        <h3>{{ item.title }}</h3>
        <p>{{ item.excerpt }}</p>
    </article>
{% endfor %}
```

| Parameter | Type | Description |
|-----------|------|-------------|
| `collection` | string | Collection to search |
| `query` | string | Search query string |
| `propertyPriorities` | string\|array | Property name or ordered array of properties. Matches in earlier properties come first. Every field is searched either way. |

### searchScored()

Relevance-ranked search: returns best-partial matches **first**, ranked by how many query terms each object matched (OR recall), instead of the all-or-nothing AND filter `search()` uses. Use it for descriptive, multi-word queries where returning the closest match beats returning nothing.

```twig
{% set results = cms.collection.searchScored('products', searchTerm) %}

{# Optional per-field weights (field => weight, default 1.0) boost important fields #}
{% set results = cms.collection.searchScored('products', searchTerm, {'name': 3, 'tags': 2}) %}

{% for item in results %}
    <a href="{{ cms.collection.objectUrl('products', item) }}">{{ item.name }}</a>
{% endfor %}
```

Results are plain object arrays in ranked order — the same shape `search()` returns.

| Parameter | Type | Description |
|-----------|------|-------------|
| `collection` | string | Collection to search |
| `query` | string | Search query string |
| `weights` | object | Optional per-field weights (`field => weight`); unlisted fields default to `1.0` |

**Differences from `search()`:**

- Ranks by term coverage, not field position, and returns partial matches instead of requiring every term.
- Does **not** support `field:value` scoped queries or explicit `and`/`or` operators — use `search()` for those.
- Opt-in and additive; `cms.collection.search()` is unchanged. See the [relevance ranking notes](docs/operations/search#relevance-ranking-mcp-programmatic-search).

## URL Generation

### objectUrl()

Get the URL for an object. Supports templated URL patterns with object data.

```twig
{# By ID #}
<a href="{{ cms.collection.objectUrl('blog', 'my-post') }}">Read More</a>

{# By object (recommended — avoids re-fetching for templated URLs) #}
{% set post = cms.collection.object('blog', 'my-post') %}
<a href="{{ cms.collection.objectUrl('blog', post) }}">{{ post.title }}</a>
```

### prettyUrl()

Convert a URL path to a pretty URL (strips `.php` extension, adds trailing slash).

```twig
<a href="{{ cms.collection.prettyUrl('/blog/post.php') }}">Link</a>
{# Outputs: /blog/post/ #}

{# With domain prefix #}
<a href="{{ cms.collection.prettyUrl('/blog/post.php', true) }}">Full URL</a>
{# Outputs: https://example.com/blog/post/ #}
```

### canonicalObjectUrl()

Get the absolute canonical URL for an object (includes the full domain).

```twig
{% set post = cms.collection.object('blog', 'my-post') %}
<link rel="canonical" href="{{ cms.collection.canonicalObjectUrl('blog', post) }}">
```

### hasTemplateUrl()

Check if a collection uses a templated URL pattern (e.g., `/blog/{slug}/`).

```twig
{% if cms.collection.hasTemplateUrl('blog') %}
    <p>This collection uses pretty URLs</p>
{% endif %}
```

### urlTemplateFields()

Get the list of field names used in a collection's URL template.

```twig
{% set fields = cms.collection.urlTemplateFields('blog') %}
{# e.g., ['category', 'slug'] for /blog/{category}/{slug}/ #}
```

### validateUrlTemplateFields()

Validate that URL template fields are properly configured in the schema.

```twig
{% set validation = cms.collection.validateUrlTemplateFields('blog') %}
{% if validation.notIndexed|length > 0 %}
    <p>Warning: fields not indexed: {{ validation.notIndexed|join(', ') }}</p>
{% endif %}
{% if validation.notRequired|length > 0 %}
    <p>Warning: fields not required: {{ validation.notRequired|join(', ') }}</p>
{% endif %}
{% if validation.prettyUrlDisabled %}
    <p>Warning: pretty URLs are disabled</p>
{% endif %}
```

**Returns:** `array` with keys:
- `notIndexed` — field names not marked as indexed in the schema
- `notRequired` — field names not marked as required
- `prettyUrlDisabled` — whether pretty URLs are disabled for the collection

### objectUrlHasEmptySegments()

Check if an object's generated URL has empty segments due to missing template data.

```twig
{% set post = cms.collection.object('blog', 'my-post') %}
{% if cms.collection.objectUrlHasEmptySegments('blog', post) %}
    <p>Warning: this object has incomplete URL data</p>
{% endif %}
```

## Navigation

### redirectIfNotFound()

Redirect to the 404 page if the provided object is empty or null. The visitor is sent to the 404 page's own address with a `302` — the URL they typed is lost, and a crawler records a redirect rather than a missing page. On a Site Builder site, prefer [`cms.notFound()`](docs/twig/totalcms#notfound), which renders the 404 page in place with a real `404` status.

```twig
{% set post = cms.collection.object('blog', id) %}
{{ cms.collection.redirectIfNotFound(post) }}

{# With custom redirect URL #}
{{ cms.collection.redirectIfNotFound(post, '/blog') }}

<h1>{{ post.title }}</h1>
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `object` | array\|string\|null | `[]` | Object to check |
| `redirectUrl` | string | `''` | Custom redirect URL (default: 404 page) |

### redirectToCanonicalUrl()

Redirect to the canonical URL if the current URL doesn't match. Supports multiple redirect methods.

```twig
{# Header redirect (default, recommended) #}
{{ cms.collection.redirectToCanonicalUrl('blog', post) }}

{# Meta refresh redirect #}
{{ cms.collection.redirectToCanonicalUrl('blog', post, 'meta') }}

{# JavaScript redirect #}
{{ cms.collection.redirectToCanonicalUrl('blog', post, 'js') }}

{# Custom HTTP status code #}
{{ cms.collection.redirectToCanonicalUrl('blog', post, 'header', 302) }}
```

| Parameter | Type | Default | Description |
|-----------|------|---------|-------------|
| `collectionId` | string | required | Collection identifier |
| `idOrObject` | string\|array | required | Object ID or full object data |
| `method` | string | `'header'` | Redirect method: `header`, `meta`, `js` |
| `httpStatus` | int | `301` | HTTP status code for header redirects |
