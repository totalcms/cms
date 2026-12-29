# Site Builder reference

> This is a summary. For exhaustive detail, read the on-disk docs that ship with
> the package at `vendor/totalcms/cms/resources/docs/site-builder/` (or query the
> MCP server if connected).

Dynamic page system: a record in the `builder-pages` collection is served at request
time by the page router. **No build/generate step** — add a page, it's live.

## Starters

`vendor/bin/tcms builder:init <starter>` (`--list` to enumerate, `--force` to overwrite):
- `minimal` — bare layout + one page
- `blog` — blog index + post pages (uses the `blog` collection)
- `business` — multi-page marketing site (services in a `services` collection)
- `portfolio` — project gallery site (projects in a `projects` collection)

Add `--frontend` to also scaffold the Vite pipeline (see `frontend.md`).

## Template directories

Live on the filesystem under a project-root `builder/` directory when one
exists (git-managed: it wins, and the admin's template editor is read-only
unless `env` is `dev`),
otherwise under `tcms-data/builder/`:
- `layouts/` — page shells (`<html>`, head, nav, footer)
- `pages/` — per-page templates (referenced by a page's `template` field)
- `partials/` — reusable fragments (`{% include %}`)
- `macros/` — reusable `{% macro %}` definitions
- `email/` — email layouts (3.7.0+): the page around a mail, chosen in Settings → Mailer or on a mailer template; not routed. See the Mailer row in `features.md`

## builder-pages fields

| Field | Purpose |
|---|---|
| `id` | object id |
| `title` | page title |
| `route` | URL pattern; may contain `{id}`-style placeholders |
| `template` | path under `pages/` to render (e.g. `pages/page.twig`); empty = SEO-only record on a URL Total CMS does not serve |
| `description` | SEO meta description for the page |
| `image` | page image used for `og:image` social previews and optional hero rendering |
| `seo` | SEO card: title and social title (with `${property}` placeholders), description and social description, social image, noindex/nofollow, structured-data type. Empty = derive everything |
| `draft` | hide from routing when true |
| `nav` | include in `cms.builder.nav()` output (defaults to on) |
| `data` | free-form JSON, exposed in the template as `page.data.*` |
| `status` | HTTP status to return |
| `redirectTo` | target path for redirects |
| `sitemap` | include in generated sitemap |
| `middleware` | middleware to apply |
| `accessGroups` | access groups gating the page |

## Routing

- A `route` containing `{...}` placeholders (e.g. `/blog/{id}`) is **templated** and
  implicitly pretty; it dispatches through the object URL builder.
- The `prettyUrl` flag only applies to non-templated URL prefixes.
- `vendor/bin/tcms builder:routes` prints the full routing table and flags conflicts.
- A page with `status: 404` is the site's not-found page: it renders in place, at the
  visitor's URL, for any path that matches nothing. Collection URLs match drafts too, so a
  detail template that should not serve a record calls `cms.notFound()` — same answer,
  rendering stops. Not `cms.collection.redirectIfNotFound()`, which answers 302.
- A forwarding URL whose target depends on data calls `cms.redirect(url, status = 302)`:
  the router answers with the status and `Location`, nothing else renders. A fixed redirect
  belongs on the page record (`redirectTo`).

## SEO in layouts and detail pages

Every starter layout has `{% block seo %}{{ cms.seo.head(page|default(null)) }}{% endblock %}`
in `<head>`. That one call emits `<title>`, meta description, canonical, robots,
Open Graph/Twitter tags, verification tags and a JSON-LD graph, resolved from the
record's SEO card → the collection's field mapping → the Site SEO record. Rules:

- A hand-written layout adopting `cms.seo.head()` must **delete its own `<title>`
  and `<meta name="description">`** or the page ships two of each.
- A detail page (`/blog/{id}`) overrides the block to describe the object, not
  the page record: `{% block seo %}{{ cms.seo.head(post, {collection: 'blog'}) }}{% endblock %}`.
  Always set `collection` — an object array does not know where it came from.
- The collection needs its **URL** set or its objects get no canonical, no
  `og:url` and no Article node. The reserved `blog` collection ships with none.
- Site-wide values (site name, base URL, default image, verification tokens) live
  on the `seo-site` singleton collection, editable in the admin or via `object:patch`.
- Granular pieces: `cms.seo.title()`, `meta()`, `og()`, `canonical()`, `icons()`, `jsonld()`.
- Favicons come from the Site SEO record too: one square PNG **Icon** (≥512) feeds the
  32/192/512 icon links, the Apple touch icon and `/favicon.ico`; an optional
  **Touch Icon** (solid background — iOS blackens transparency), an optional SVG
  **file** at `/favicon.svg`, and a hex **Theme Color** for `meta theme-color`. A
  builder page routed `/manifest.webmanifest` is linked as the web app manifest.

Full reference: `vendor/totalcms/cms/resources/docs/site-builder/seo.md`.

## Twig helpers (global `cms`)

- `cms.seo.head(subject, {collection: id})` — the whole `<head>` metadata block (above)
- `cms.builder.nav()` — nav items from pages with `nav: true`
- `cms.builder.url(pageId, params)` — build a URL to another page
- `cms.builder.css('css/style.css')`, `cms.builder.js(...)`, `cms.builder.asset(...)`
  — emit asset URLs with mtime cache-busting
- General data access: `cms.collection.query(...)` for listings, `cms.collection.objects(...)`, `cms.image(...)`,
  `cms.config('key')`, `cms.env`. Exact signatures: `vendor/totalcms/cms/resources/docs/twig/`.

## Snapshots

`vendor/bin/tcms builder:history` lists and restores prior versions of a builder template.

## SEO on pages the router did not render

`cms.seo.head(page|default(null))` only knows the page when the page router
rendered the template. For a page served another way (Stacks, a hand-written
front end) either keep a template-less `builder-pages` record with the same
route as an SEO carrier and call `cms.seo.head(cms.builder.page())` — on a
collection URL (`/blog/{id}`) that call returns the object with `_collection`
set, so the same line serves post pages with no record — or describe the page
inline: `cms.seo.head({title: '…', description: '…', image: '/x.png', url: '/path'})`
— an array with no `id` is treated as a page; `seo: {…}` inside it overrides
like the SEO card. Details: `docs/site-builder/seo.md` → "Pages the router did
not render".
