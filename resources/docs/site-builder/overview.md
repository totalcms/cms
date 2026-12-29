---
title: "Site Builder"
description: "Build complete websites within Total CMS using Twig templates, page routes, and automatic URL routing — no external tools required."
since: "3.5.0"
related:
  - site-builder/cli
  - site-builder/starters
  - site-builder/frontend
  - site-builder/twig
---

# Site Builder

The Site Builder lets you build a complete frontend website within Total CMS. Pages are defined as collection objects with URL routes and templates, and a middleware-based router handles all URL matching and rendering automatically.

## How It Works

1. **Page objects** live in the `builder-pages` collection — each defines a URL route, a template, and metadata (title, status, SEO card, etc.)
2. **Templates** live in `tcms-data/builder/` — layouts, page templates, partials, and macros
3. **A routing middleware** matches incoming URLs against page routes and collection URL patterns
4. **Page data is passed to templates automatically** — available as `page` and `params` in Twig (or `object` and `params` for collection-URL matches)

No separate router files or PHP stubs are generated. The middleware runs inside T3's Slim pipeline and handles routing dynamically.

## Page Routes

Each page object defines a `route` — the URL pattern it responds to:

| Route | Type | Example URL |
|-------|------|-------------|
| `/` | Static | Homepage |
| `/about` | Static | About page |
| `/products` | Static | Products listing |
| `/products/{id}` | Dynamic | Individual product page |
| `/blog/{category}/{slug}` | Dynamic | Blog post with category |
| `/docs/{path:.*}` | Catch-all | Multi-segment placeholder (matches across slashes) |

Static routes match exactly. Dynamic routes use `{param}` placeholders that capture URL segments and pass them to the template as `params.param`. A catch-all `{name:.*}` matches any number of segments — useful for documentation sites, file viewers, etc.

## How Routing Works

The `PageRouterMiddleware` wraps the entire Slim pipeline. When a request comes in:

1. Slim tries to match the URL against API and admin routes first
2. If Slim returns a 404 (no API/admin route matched), the middleware intercepts
3. It checks builder page routes — static matches first, then dynamic patterns (catch-alls last)
4. If no builder page matches, it tries collection URL patterns
5. If nothing matches at all, the middleware looks for a page with `status=404` and renders that as a custom 404 (see [Custom 404 Page](#custom-404-page))
6. If no 404 page is configured, the original Slim 404 is returned

API routes (under `/api/`) and admin routes (under `/admin/`) always take priority. Builder pages only handle URLs that T3's API doesn't claim. You can safely create a builder page at `/collections` without conflicting with the API at `/api/collections`.

## Templates

Templates are organized into categories inside `tcms-data/builder/`:

### Layouts (`layouts/`)

Base HTML structure. Page templates extend layouts via Twig's `{% extends %}` tag. There's no `layout` field on the page — extend whichever layout the template needs directly.

```twig
<!DOCTYPE html>
<html lang="en">
<head>
    <title>{% block title %}{{ page.title }}{% endblock %}</title>
    <meta name="description" content="{{ page.seo.description }}">
</head>
<body>
    {% include 'partials/nav.twig' %}
    <main>{% block content %}{% endblock %}</main>
    {% include 'partials/footer.twig' %}
</body>
</html>
```

### Pages (`pages/`)

Page content templates. Each extends a layout and renders page-specific content. Multiple page objects can share the same template.

```twig
{% extends 'layouts/default.twig' %}

{% block content %}
<h1>{{ page.title }}</h1>
<p>Welcome to our site.</p>
{% endblock %}
```

### Partials (`partials/`)

Reusable fragments — navigation, footer, cards. Included via `{% include %}`.

### Macros (`macros/`)

Reusable Twig functions for repeated rendering patterns.

### Email layouts (`email/`)

The page around the emails your site sends: one template can give a receipt, a password reset and a form notification the same look. An email layout is not part of a web page and has no route. Choose one in **Settings → Mailer**, or in the **Layout** field of a mailer template. See [Your own email layout](docs/notifications/mailer#your-own-email-layout).

## Template Data

When a builder page route matches, the template receives:

### `page`

The full page object from the collection:

```twig
{{ page.title }}            {# Page Title #}
{{ page.route }}            {# URL pattern #}
{{ page.template }}         {# Template name #}
{{ page.status }}           {# HTTP status code #}
{{ page.seo.description }}  {# Meta description (SEO card) #}
{{ page.seo.image.alt }}    {# Social image alt (SEO card) #}
{{ page.data.hero }}        {# Custom JSON data — see Page Data #}
```

### `params`

Extracted URL parameters from dynamic routes:

```twig
{# Route: /products/{id} — URL: /products/widget-x #}
{{ params.id }}  {# "widget-x" #}

{# Route: /blog/{category}/{slug} — URL: /blog/tech/my-post #}
{{ params.category }}  {# "tech" #}
{{ params.slug }}      {# "my-post" #}
```

Use params to fetch collection data:

```twig
{% set product = cms.data.object('products', params.id) %}
<h1>{{ product.title }}</h1>
```

### Collection URL Matches Use `object`

When the request matches a **collection URL** (not a builder page), the template receives the matched record as `object` instead of `page`. The collection's template lives at `pages/{collection-id}.twig` and can read fields off the collection object directly:

```twig
{# pages/blog.twig — rendered when a /blog/* URL matches the blog collection #}
<article>
    <h1>{{ object.title }}</h1>
    <p>{{ object.summary }}</p>
    <div>{{ object.content | raw }}</div>
</article>
```

This convention keeps `page.*` reserved for builder-page records and `object.*` for collection-sourced records — it's clear at a glance which kind of route the template is serving.

## Page Data

The `data` field is a free-form JSON blob attached to a page, exposed to the template as `page.data.*`. Use it for one-off page content that doesn't justify creating a one-row collection — hero text, CTAs, feature lists, etc.

```json
{
    "hero": "Welcome to Acme",
    "cta": "Sign up free",
    "features": ["Fast", "Reliable", "Secure"]
}
```

```twig
<section class="hero">
    <h1>{{ page.data.hero }}</h1>
    <a class="cta" href="/signup">{{ page.data.cta }}</a>
</section>
<ul>
    {% for feature in page.data.features %}<li>{{ feature }}</li>{% endfor %}
</ul>
```

The `data` field is **not indexed** — it's only available when the full page is rendered. Editing happens in the admin's JSON editor on the page form.

## Page Description and Image

A page's description and social image live on its **SEO card** (`page.seo.description` and `page.seo.image`) — there are no separate top-level `description` and `image` fields. Sites upgrading from an earlier release get a one-time migration that copies both values (and the image's files) onto the card automatically.

`page.seo.image` is a standard image-property field with shape transforms — same as any image field in T3. Because it is nested inside the card, `imagePath()` needs the dotted property path:

```twig
{% set hero = cms.media.imagePath(page, {w:1920, h:1080}, {collection: 'builder-pages', property: 'seo.image'}) %}
{% if hero %}
<img src="{{ hero }}" alt="{{ page.seo.image.alt ?: page.title }}">
{% endif %}
```

For the social tags themselves, let `cms.seo.head(page)` do the work — it resolves the card image, falls back to the site default, and emits `og:image` with its alt. See [SEO](docs/site-builder/seo).

## HTTP Status Codes

Each page declares the HTTP status code it returns. The default is `200 OK`; other values change behavior:

| Status | Use Case |
|--------|----------|
| `200` | Standard published page (default) |
| `301` | Permanent redirect — see [Redirects](#redirects) |
| `302` | Temporary redirect |
| `404` | Universal Not Found page — see [Custom 404 Page](#custom-404-page) |
| `410` | Permanently removed content |
| `451` | Unavailable for legal reasons |
| `503` | Service unavailable (maintenance) |

The status flows through to the rendered response so search engines and clients see the right code.

## Custom 404 Page

To replace Slim's default 404 with a styled page from the admin, create a builder page and set its **HTTP Status** to `404`. Any URL that doesn't match a builder page or collection route renders this page — the same `status=404` field that drives the response code also marks the page as the universal fallback target.

Setup:

1. Create a builder page (e.g., title "Not Found", template `404`)
2. Set **HTTP Status** to `404`
3. The `route` field can be anything (e.g., `/404`) — it's the status that wires up the fallback, not the route

If multiple pages have status 404, the first one found wins. If no page has status 404, Slim's plain default is used.

A template can ask for the same answer itself. A collection URL matches every object, drafts included, so a page template that finds it has nothing to serve calls [`cms.notFound()`](docs/twig/totalcms#notfound): rendering stops and the 404 page renders in place, at the visitor's URL, with status `404`.

```twig
{% if object.draft %}{{ cms.notFound() }}{% endif %}
```

## Redirects

Set a page's status to `301` (permanent) or `302` (temporary) and fill in **Redirect To** with the destination. The middleware sends a `Location` header instead of rendering the template:

| Field | Example |
|-------|---------|
| Route | `/old-page` |
| Status | `301 Moved Permanently` |
| Redirect To | `/new-page` |

`Redirect To` accepts an absolute URL (`https://example.com/x`) or a same-site path (`/new-page`).

## Page Features (Middleware)

The **Features** field on a page (stored as `middleware` internally) is an opt-in list of named behaviors that run **before** the template renders. Each one can short-circuit the request — return a 401, a 302 redirect, a 429 rate-limit response — or pass through and let the page render normally.

Features run in the order listed. The first one to return a response wins; subsequent features do not run, and the page does not render.

### Choosing Features in the Admin

The page form's **Features** section is a checklist populated from the registry. Tick the ones you want to run on this page — typos aren't possible because you're picking from a fixed list. Install extensions to make additional features available.

### Built-in Features

| Name | Behavior |
|------|----------|
| `auth` | Requires a logged-in visitor. Redirects logged-out visitors to the login page (with `?redirect=` to bring them back): `/admin/login`, or the page's **Access Collection**. Optionally restricted to specific access groups via the **Access Groups** field — see below. |

Common uses for `auth`: legal documents that need a login, draft preview links, member-only pages.

### Restricting `auth` to Access Groups

When `auth` is enabled, an **Access Groups** field appears on the page form. It's a list picker driven by the configured access groups.

- **Empty (default)**: any logged-in user passes. Same as before access groups existed.
- **One or more groups**: only users in *any* of those groups pass. SuperAdmins always pass.

Failure responses:
- Logged-out visitors → 302 to login (same as before)
- Logged-in users who aren't in any of the listed groups → **403 Forbidden** (no login redirect — they're already logged in; sending them to login would loop)
- For JSON requests, both states return JSON error bodies (`401` or `403` respectively)

### Members in Their Own Auth Collection

The default login signs people in against the site's main auth collection. When a page's visitors live in another one (a `dealers` collection for a client portal), pick it in the page's **Access Collection** field, which appears next to Access Groups when `auth` is enabled. Signed-out visitors then go to `/admin/login/dealers`, and come back to the page after signing in.

Empty (the default) sends visitors to `/admin/login`. Protected *files* use the same idea, set on the file's collection instead: see [`accessCollection`](docs/collections/settings#accesscollection).

### Registering Middleware from an Extension

```php
// In an extension's register() method:
public function register(ExtensionContext $context): void
{
    $context->addContainerDefinition(MyGeoRedirect::class, fn ($c) => new MyGeoRedirect(
        $c->get(GeoIPService::class),
    ));
    $context->addPageMiddleware('geo-redirect', MyGeoRedirect::class);
}
```

The middleware class must implement `TotalCMS\Domain\Builder\PageMiddleware\PageMiddlewareInterface`:

```php
interface PageMiddlewareInterface
{
    /**
     * Return null to proceed; return a Response to short-circuit.
     */
    public function handle(ServerRequestInterface $request, PageData $page): ?ResponseInterface;
}
```

Names must be lowercase letters, digits, and hyphens (e.g. `geo-redirect`, `rate-limit`, `auth-staff-only`). The `page-middleware` capability appears in the extension permissions UI so admins can disable it without uninstalling.

### Failure Modes

- **Unknown name in a page's middleware list** (typo, uninstalled extension): the runner logs a warning and skips that name. The chain continues.
- **Middleware throws an exception**: the runner returns a 500 response. Auth/security middleware throwing has to fail closed — never silently let the page render.

### Scope

Per-page middleware applies only to **builder-page matches**. Collection-URL matches (where the rendered template is `pages/{collection-id}.twig` and the variable is `object.*`) don't run page features. To protect a collection's object pages, give them a builder page: see [Protecting Collection Pages](#protecting-collection-pages).

## Collection URL Routing

The middleware also matches collection URL patterns. If a collection has a `url` field set (e.g., `/blog` with pretty URLs enabled), visiting `/blog/my-post` automatically:

1. Matches the URL to the blog collection
2. Fetches the `my-post` object
3. Renders `pages/{collection-id}.twig` (e.g., `pages/blog.twig`)
4. Passes the object data as `object` and any URL placeholders as `params`

This works with simple URLs (`/blog`), Slim-style placeholders (`/blog/{id}`), and Twig-style template URLs (`/blog/{{ category }}/{{ id }}`). Slim and Twig syntaxes are equivalent — they're normalized internally.

## Linking to Collection Objects

A common pattern is a **list page** that shows collection objects in a grid, linking to a **detail page** rendered from a collection URL. Two ways to wire this up:

### Approach 1: Builder page list + collection-URL detail

Create one builder page for the list, and let the collection's URL drive the detail view:

| Source | Route | Template | Purpose |
|--------|-------|----------|---------|
| Builder page | `/blog` | `blog-index` | Lists all posts (variable: `page`) |
| Collection (`blog`) URL | `/blog` | `pages/blog.twig` | Single post (variable: `object`) |

The `/blog` builder page handles the listing. Visiting `/blog/my-post` goes through the collection-URL match and renders `pages/blog.twig` with `object.*` populated. The list template uses `cms.collection.objectUrl()` to generate links:

```twig
{# pages/blog-index.twig — list page (uses `page`) #}
{% set posts = cms.collection.query('blog', {sort: 'date:desc', limit: 20, page: getData.page|default(1)}).objects %}
{% for post in posts %}
    <article>
        <h2><a href="{{ cms.collection.objectUrl('blog', post) }}">{{ post.title }}</a></h2>
        <p>{{ post.summary }}</p>
    </article>
{% endfor %}
```

```twig
{# pages/blog.twig — detail page (uses `object`) #}
<h1>{{ object.title }}</h1>
<div>{{ object.content | raw }}</div>
```

### Approach 2: Two builder pages

Create both list and detail as builder pages. The detail page uses a dynamic route placeholder:

| Page | Route | Template |
|------|-------|----------|
| Blog | `/blog` | `blog-index` |
| Blog Post | `/blog/{id}` | `blog-post` |

Set the blog collection's URL to `/blog` (Pretty URLs enabled) so `objectUrl()` generates `/blog/my-post` matching the route.

```twig
{# pages/blog-post.twig — both `page` and `params.id` available #}
{% set post = cms.data.object('blog', params.id) %}

{% if post %}
    <h1>{{ post.title }}</h1>
    <div>{{ post.content | raw }}</div>
{% else %}
    <h1>Post Not Found</h1>
{% endif %}
```

The first approach is simpler when the detail page only renders one collection. The second approach is useful when the detail page needs the builder-page record (`page.title`, `page.data.*`) alongside the collection object — useful for SEO overrides, custom metadata, etc.

### Protecting Collection Pages

A collection URL serves every object to anyone. To put a collection's object pages behind a login (a members-only blog, a dealer portal's price sheets), use the second approach: a builder page always wins over the collection URL it shares a route with, and a builder page can turn on [`auth`](#restricting-auth-to-access-groups).

1. Create a page with the collection's route (`/blog/{id}`) and a template (`blog-post`).
2. Under **Features**, check `auth`. Optionally pick **Access Groups**, and an **Access Collection** if the members sign in to their own auth collection.
3. In the template, load the object and send a real 404 when there is nothing to show. A builder page renders for any id, and drafts are not hidden for you:

```twig
{# pages/blog-post.twig #}
{% set post = cms.data.object('blog', params.id) %}
{% if post is empty or post.draft %}{{ cms.notFound() }}{% endif %}

<h1>{{ post.title }}</h1>
<div>{{ post.content | raw }}</div>
```

4. Turn off the collection's [sitemap](docs/collections/sitemap-builder) and [RSS feed](docs/collections/rss-feed). The page gates the URL, but the sitemap and feed would still publish every post's title and link.

Links built with `objectUrl()` keep working: they point at the same `/blog/{id}` address, which the page now answers.

See [Object Linking](docs/twig/object-linking) for full documentation on URL templates, canonical URLs, and the `objectUrl()` function.

## Pages Collection

Page metadata is stored in the `builder-pages` collection using the `builder-page` schema.

### Page Schema Fields

| Field | Type | Description |
|-------|------|-------------|
| `id` | slug | Page identifier (auto-generated from title) |
| `title` | text | Page title |
| `route` | text | URL pattern (e.g., `/about` or `/products/{id}`) |
| `template` | text | Page template name from `builder/pages/`. Leave empty on a page Total CMS does not serve — the record then only carries SEO for [`cms.builder.page()`](docs/site-builder/seo#pages-the-router-did-not-render) |
| `data` | JSON | Free-form JSON exposed as `page.data.*` |
| `status` | select | HTTP status code returned (200, 301, 302, 404, 410, 451, 503) |
| `redirectTo` | text | Destination for 301/302 redirects |
| `middleware` | checklist | Page features (middleware) to run before render (e.g. `auth`) — see [Page Features](#page-features-middleware) |
| `accessGroups` | list | Restricts the `auth` feature to specific access groups (empty = any login) |
| `draft` | toggle | Exclude from routing |
| `nav` | toggle | Include in navigation menus (default: true) |
| `sitemap` | toggle | Include in `sitemap.xml` (default: true) |
| `changeFrequency` | select | Sitemap change frequency hint |
| `priority` | number | Sitemap priority (0.0 to 1.0) |
| `seo` | card | SEO card — page description, social image and title, canonical, noindex/nofollow |

> Hierarchy and ordering are stored separately in `tcms-data/{collection}/.order.json`, not as fields on the page record. See [Page Order](#page-order).

## Page Order

Page hierarchy and sort order live in a single file — `tcms-data/{collection}/.order.json` — instead of as `parent`/`sort` fields on each page. The file is a tree where each node is `{id, children: []}`:

```json
[
    {"id": "home", "children": []},
    {"id": "blog", "children": [
        {"id": "blog-post", "children": []}
    ]},
    {"id": "about", "children": []}
]
```

Order is implicit in the array index; hierarchy is implicit in the nesting. One small write replaces N page-record writes when reordering, and editing a page can never silently undo a reorder (the form doesn't carry that data).

The order file is reconciled against the page list on every read:

- IDs that no longer exist as pages are dropped
- Pages that exist but aren't in the order file are appended at the root
- If a parent page is deleted, its children are spliced into the parent's spot so grandchildren keep their structure

You don't edit `.order.json` directly — use the admin's drag-drop reorder mode (see [Builder Admin UI](docs/site-builder/admin#reordering-pages)). The file is created automatically on first read, migrating from any legacy `parent`/`sort` fields if present.

## Navigation

T3 provides Twig functions to build navigation menus from your pages collection. These functions automatically filter out draft pages and pages with `nav` set to false, and sort by the order file.

### Top-Level Navigation

```twig
{% for p in cms.builder.nav() %}
    <a href="{{ p.route }}">{{ p.title }}</a>
{% endfor %}
```

### Sub-Navigation

Get the children of a specific page:

```twig
{% for p in cms.builder.subnav('blog') %}
    <a href="{{ p.route }}">{{ p.title }}</a>
{% endfor %}
```

### Multi-Level Navigation Tree

Get the full page hierarchy with nested `children` arrays:

```twig
{% set tree = cms.builder.navTree() %}
{% for p in tree %}
    <a href="{{ p.route }}">{{ p.title }}</a>
    {% if p.children is not empty %}
    <ul>
        {% for child in p.children %}
            <li><a href="{{ child.route }}">{{ child.title }}</a></li>
        {% endfor %}
    </ul>
    {% endif %}
{% endfor %}
```

### Custom Collection

All three functions accept an optional collection ID to use a different pages collection:

```twig
{% set pages = cms.builder.nav('my-custom-pages') %}
{% set children = cms.builder.subnav('services', 'my-custom-pages') %}
{% set tree = cms.builder.navTree('my-custom-pages') %}
```

### Reverse Routing

`cms.builder.url()` resolves a page's URL by id, filling in any dynamic `{param}` placeholders. Use it to link to pages without hard-coding routes — if you rename `/blog/{id}` to `/posts/{id}` later, every link rebuilds itself.

```twig
{# Static page #}
<a href="{{ cms.builder.url('about') }}">About</a>

{# Dynamic route — params fill the placeholders #}
<a href="{{ cms.builder.url('blog-post', { id: post.id }) }}">{{ post.title }}</a>
```

Behavior:

- Returns the route prefixed with `cms.api` (the site's base URL).
- Missing pages return an empty string.
- Unfilled placeholders are left in the URL (e.g. `/blog/{id}`) so the broken reference is visible at render time, not at click time.
- URL-encodes param values automatically.
- Optional third argument selects a different pages collection: `cms.builder.url('about', {}, 'my-custom-pages')`.

`url()` returns a **relative** path. For canonical tags, `og:url` and redirects, use `cms.builder.canonicalUrl(page)` — it resolves scheme and domain from the site config, so no template needs a hard-coded host. See [cms.builder reference](docs/site-builder/twig).

### Draft vs Nav

The `draft` and `nav` toggles serve different purposes:

- **Draft** controls whether the page is routable — a draft page cannot be visited at all
- **Nav** controls whether the page appears in navigation — a page can be published (not draft) but hidden from menus (nav: false)

This is useful for pages like privacy policies, redirects, custom 404s, or dynamic sub-pages (e.g., `/blog/{id}`) that should be accessible but not listed in navigation.

## URL Structure

T3 uses the following URL structure:

| Path | Purpose |
|------|---------|
| `/api/*` | REST API endpoints (collections, schemas, templates, etc.) |
| `/admin/*` | Admin dashboard and auth pages (login, logout, etc.) |
| `/setup/*` | Setup wizard |
| `/*` | Builder pages and collection URLs |

API routes always take priority over builder pages.

## Serving Non-HTML Files (robots.txt, llms.txt, etc.)

The Site Builder isn't just for HTML pages. Any text-based file the web expects at a specific path — `robots.txt`, `llms.txt`, `ads.txt`, `security.txt`, `humans.txt`, `manifest.json`, custom RSS feeds — can be served as a builder page. Total CMS auto-detects the right `Content-Type` from the route's file extension.

For feeds specifically, `cms.feed.rss()` builds the document for you rather than writing the XML by hand — see [Feeds](docs/twig/feeds).

### How It Works

1. Create a builder page with a route like `/robots.txt`
2. Pick (or write) a template that renders the file's contents
3. Visit `/robots.txt` — served with the correct `Content-Type` header

The middleware inspects the route's extension and maps it to the appropriate MIME type:

| Extension | Content-Type |
|-----------|--------------|
| `.txt` | `text/plain` |
| `.xml` | `application/xml` |
| `.rss` | `application/rss+xml` |
| `.json` | `application/json` |
| `.md` | `text/markdown` |
| `.css` | `text/css` |
| `.js` | `application/javascript` |
| `.csv` | `text/csv` |
| `.svg` | `image/svg+xml` |
| _(none / unknown)_ | `text/html` |

There is one exception to the extension rule. A route whose last segment is
exactly `rss` — `/changelog/rss`, or `/rss` — is served as
`application/rss+xml` even though it has no extension, because feed URLs are
conventionally written that way. The match is exact, so `/rss-help` is still
an ordinary page, and no other type is matched this way: `/docs/css` and
`/support/txt` stay HTML.

That matters for more than the header. The Page Inspector overlay and the
live-reload snippet are injected into every `text/html` response, so a feed
that falls through to the HTML default gets that markup spliced into its XML
when an admin is logged in.

### Example: robots.txt

Create a builder page with route `/robots.txt` and a template like:

```twig
User-agent: *
Disallow: /admin/
Disallow: /api/

Sitemap: https://{{ cms.config('domain') }}/sitemap.xml
```

Visit `/robots.txt` and you get plain-text output with `Content-Type: text/plain; charset=utf-8`.

### Example: llms.txt

The [llms.txt](https://llmstxt.org/) standard tells AI crawlers how to navigate your site. Create a builder page with route `/llms.txt` and a template like:

```twig
# {{ cms.config('domain') }}

> {{ cms.config('description') }}

## Pages

{% for p in cms.builder.nav() %}
- [{{ p.title }}]({{ p.route }}): {{ p.seo.description }}
{% endfor %}
```

### Twig Is Available

Templates for non-HTML files have full Twig support — use `cms.config()`, `cms.builder.nav()`, collection lookups, etc. to make these files dynamic. The CMS doesn't post-process the output; whatever your template emits is what's served. **Make sure your template's output matches the file format** (no stray whitespace in `robots.txt` directives, valid JSON for `.json` routes, etc.).

If your template content includes literal `{{` or `{%` characters that you don't want Twig to evaluate, wrap them in `{% verbatim %}{% endverbatim %}` blocks.

## Coexistence with Stacks

For Stacks sites where T3 is installed at a subpath, Stacks-published pages are static PHP files that serve directly. Configure your `.htaccess` to route unmatched requests to T3:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ /path/to/tcms [QSA,L]
```

### Embedding Stacks Content in Builder Pages

`cms.builder.stacksPage()` reads a Stacks-published HTML file from the docroot so a Builder template can embed it. Use it for incremental migration — keep an existing Stacks page or section in service while you rebuild around it.

```twig
{# Embed an entire Stacks-rendered page #}
{{ cms.builder.stacksPage('/about')|raw }}

{# Pull only the inner <body> contents (drop Stacks' html/head wrappers) #}
{{ cms.builder.stacksPage('/about', 'body')|raw }}

{# Or any other tag — first <main>, first <nav>, etc. #}
{{ cms.builder.stacksPage('/legacy/header.html', 'nav')|raw }}
```

Resolution tries the path as-is, then with `.html`, then `/index.html`. Path traversal is blocked, missing files return an empty string. The second argument extracts the inner content of the first matching tag — handy for dropping a Stacks-rendered deck or section into a Builder layout without inheriting the surrounding `<html>`/`<head>` boilerplate.

## See Also

- [Frontend Assets](docs/site-builder/frontend) — Vite setup, CSS/JS compilation, and build tool configuration
- [Builder Twig Reference](docs/site-builder/twig) — `nav()`, `subnav()`, `navTree()`, `css()`, `js()`, `asset()`, `preload()`
- [Builder CLI Commands](docs/site-builder/cli) — `builder:init`, `builder:routes`, `builder:history`
- [Builder Admin UI](docs/site-builder/admin) — page management, drag-drop reorder, preview pane, snapshot history
- [Starter Templates](docs/site-builder/starters)
