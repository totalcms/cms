---
title: "Starter Templates"
description: "Scaffold a complete working site in seconds with bundled starter templates for business, blog, portfolio, shop, and minimal sites."
since: "3.5.0"
---

# Starter Templates

Starters are pre-built site structures that give you a working site out of the box. Each one provides layouts, page templates, partials, a `builder-pages` collection, and page objects — everything needed for a working site immediately.

## Quick Start

```bash
# List available starters
tcms builder:init --list

# Scaffold a business site (templates + pages + demo content)
tcms builder:init business

# Scaffold + Vite frontend in one go
tcms builder:init business --frontend
```

That's it. There's no generation step — the page router serves your routes dynamically from the collection data. Visit your site and pages render immediately.

After scaffolding, every starter ships with a `/readme` page (hidden from navigation by default) that walks you through the next steps in your browser. Delete it whenever you're ready.

## Available Starters

### Minimal

The simplest starting point — a single homepage with a warm, soft look: cream paper, rounded corners and a picture of colored shapes.

**Pages:** Home

**Files created:**
```
tcms-data/builder/
  layouts/default.twig
  pages/index.twig
  pages/readme.twig
  partials/nav.twig
  partials/footer.twig
public/assets/css/
  style.css                  ← edit me (css/style.css with the Vite pipeline)
```

**Features:**
- A hero picture of colored shapes, stored as the `hero` object in the Images collection. Upload your own picture there.
- Colors kept as CSS variables at the top of `style.css`

**Best for:** Starting from scratch with maximum flexibility.

---

### Business

A professional business website in navy, blue and mint, with its services in a collection.

**Pages:** Home, About, Services, Contact

**Files created:**
```
tcms-data/builder/
  layouts/default.twig
  pages/index.twig
  pages/about.twig
  pages/services.twig
  pages/contact.twig
  pages/readme.twig
  partials/nav.twig
  partials/footer.twig
public/assets/css/
  style.css                  ← edit me (css/style.css with the Vite pipeline)
```

**Features:**
- A navy hero on the homepage, with the service cards rising into it
- Service cards and a Services page, both read from the `services` collection in the order set on each service
- A picture of colored shapes on each service
- Contact form template
- Professional navigation with dynamic page links

**Best for:** Small business sites, agency sites, service providers.

---

### Blog

A blog-focused site with post listing and individual post templates.

**Pages:** Home, Blog, Blog Post, About

**Files created:**
```
tcms-data/builder/
  layouts/default.twig
  pages/index.twig
  pages/about.twig
  pages/blog/index.twig
  pages/blog/post.twig
  pages/readme.twig
  partials/nav.twig
  partials/footer.twig
  partials/post-card.twig
  partials/post-lead.twig
  partials/post-row.twig
public/assets/css/
  style.css                  ← edit me (css/style.css with the Vite pipeline)
```

**Features:**
- Homepage leads with the newest post and its picture, then shows the next few as cards
- Blog index lists all posts with their pictures, ten to a page
- Post pages with a large picture and a drop cap on the first paragraph
- Reusable post card partial
- Serif typography for readability

The starter installs the `blog` collection with five sample posts, each with a photo. The templates still work, without pictures, for posts that have none.

**Best for:** Personal blogs, content-focused sites, writing platforms.

---

### Portfolio

A dark gallery site for showcasing projects, with the projects in a collection.

**Pages:** Home, Work, About, Contact

**Files created:**
```
tcms-data/builder/
  layouts/default.twig
  pages/index.twig
  pages/work.twig
  pages/about.twig
  pages/contact.twig
  pages/readme.twig
  partials/nav.twig
  partials/footer.twig
public/assets/css/
  style.css                  ← edit me (css/style.css with the Vite pipeline)
```

**Features:**
- The projects ticked Featured on the homepage, the first one large
- Every project on the Work page, from the `projects` collection in display order
- Skills tags on about page
- Contact form

**Best for:** Designers, developers, agencies, creatives.

---

### Shop

A store, with products, a cart, checkout, customer accounts and a membership. It needs the [Commerce add-on](docs/commerce/overview), with **Enable Commerce** switched on in **Settings → Commerce**.

```bash
tcms builder:init shop
```

**Pages:** Home, Shop, a page for each product (`/shop/{id}`), Cart, Create an account, Account, Members

**Files created:**
```
tcms-data/builder/
  layouts/default.twig
  pages/index.twig
  pages/shop/index.twig
  pages/shop/product.twig
  pages/cart.twig
  pages/register.twig
  pages/account.twig
  pages/members.twig
  pages/readme.twig
  pages/404.twig
  partials/nav.twig
  partials/footer.twig
  partials/product-card.twig
public/assets/css/
  style.css                  ← edit me (css/style.css with the Vite pipeline)
```

**Features:**
- A product grid and product pages, with the price each buyer pays worked out by the store
- A cart that slides in when something is added, and a cart page that holds the checkout form
- A sign-up page, and an account page with the customer's orders, downloads and subscriptions
- A members-only page, opened by a monthly membership
- Six sample products: one with sizes, one that counts its stock, one download and one membership

**What it sets up besides pages:**

| What | Why |
|---|---|
| The store's collections | The same as running `tcms commerce:install`. |
| A `customers` collection, open to sign-ups | Where your customers' accounts are kept, apart from your admin users. New accounts are in no access group. |
| A `members` access group | Opens the members-only page. It grants nothing in the admin. |
| **Customer Accounts Collection** = `customers` | So a signed-in customer sees their orders. |
| **Groups a Product May Grant** = `members` | So the membership can give the group. |

The two settings are filled in only where you had not chosen. A choice you already made is kept.

On a site without Commerce the command says so and changes nothing.

Before it can take a payment the store needs a payment provider: enable [Stripe](docs/extensions/stripe), add your test keys and tick Stripe under **Settings → Commerce**. The starter's `/readme` page walks through it.

**Best for:** Small stores, digital products, paid memberships.

## What Every Starter Includes

### Layout (`layouts/default.twig`)

A complete HTML5 document with:
- `<meta charset>` and `<meta viewport>`
- `{% block title %}` defaulting to `cms.config('domain')`
- `{% block description %}` for SEO meta
- `{% block head %}` for additional head content
- `{% block content %}` for page body
- Nav and footer partials included automatically

### Navigation (`partials/nav.twig`)

Dynamic navigation using the builder nav function:

```twig
{% set pages = cms.builder.nav() %}
{% for p in pages %}
    <a href="{{ p.route }}">{{ p.title }}</a>
{% endfor %}
```

`cms.builder.nav()` returns top-level pages that are published (not draft) and have navigation enabled (`nav: true`), in the order defined by the order file (`.order.json`). Your nav updates automatically when you add, remove, or reorder pages in the admin.

See [Navigation](docs/site-builder/overview#navigation) for `subnav()` and `navTree()` functions.

### Footer (`partials/footer.twig`)

A simple footer with dynamic copyright year via `{{ 'now' | date('Y') }}`, the domain name, and a "Powered by Total CMS" link from [`cms.badge.text()`](docs/twig/badges). Swap it for another badge or remove it.

### Stylesheet (`css/style.css`)

Each starter ships a real CSS file rather than dumping styles inline in the layout. With the Vite pipeline it lands at `css/style.css` in the project root. Without it, it lands at `public/assets/css/style.css`. The layout loads it the same way in both cases, with the `cms.builder.css()` Twig helper:

```twig
{{ cms.builder.css('css/style.css') }}
{# With Vite → <link rel="stylesheet" href="/assets/style-a1b2c3d4.css"> #}
{# Without   → <link rel="stylesheet" href="/assets/css/style.css?v=1714607400"> #}
```

The helper resolves the path against your configured assets directory and appends an mtime cache-buster automatically — so when you edit the file, browsers pick up the new version on next load without manual versioning.

Without a build, this works immediately *and* shows you exactly the pattern you'd use for any other CSS, JS, font, or image asset. When you outgrow plain CSS, swap it for one of:

- Sass/SCSS compiled by your build tool
- [Vite](docs/site-builder/frontend) (run `tcms builder:frontend` to install it)
- Tailwind CSS
- Any other pipeline that emits CSS files

T3 does not own your CSS build pipeline — it just helps you reference whatever ends up in `public/assets/`.

## Starter Data (`jumpstart.json`)

Every starter ships a `jumpstart.json` alongside its `manifest.json`. It is the single source of truth for everything the scaffold installs into your data store: page records, supporting schemas, supporting collections, and any sample objects.

| Starter | What jumpstart.json installs |
|---------|------------------------------|
| `minimal` | 3 pages (Home, Getting Started, 404) + the `image` collection with the home page's `hero` picture |
| `portfolio` | 6 pages (Home, Work, About, Contact, Getting Started, 404) + a `project` schema + a `projects` collection + 6 sample projects with photos |
| `blog` | 6 pages + the reserved `blog` collection + 5 sample posts with photos (featured + categories + tags populated) |
| `business` | 6 pages + a `service` schema + a `services` collection + 4 sample services with pictures (Strategy, Design, Development, Ongoing Support) |
| `shop` | 9 pages + a `customers` collection + a `members` access group + 6 sample products in the store's `products` collection. The products have no photos: add your own. |

The pictures are made during the import with [factory rules](docs/twig/factory): `image(1600,900)` downloads a photo from picsum.photos, and `imageShapes(1280,720,e8edff|3b5bdb|3dd6a0)` draws shapes in the starter's colors. A photo that can't be downloaded, on a server without internet access, is left out, and the pages show the post or project without it.

The pages appear in the nav and the admin sidebar in the order `jumpstart.json` lists them.

The import runs automatically as part of `tcms builder:init`. If it fails for any reason — schema conflict, disk error, etc. — the scaffold itself still succeeds (templates have already been copied) and you can re-run manually:

```bash
tcms jumpstart:import resources/builder/starters/blog/jumpstart.json
```

## Frontend Pipeline (`--frontend`)

Every starter's stylesheet works without any build step. To build it with Vite instead, add one flag during init:

```bash
tcms builder:init business --frontend
```

Or add it after the fact. Move the stylesheet out of `public/assets/` first, because the first build wipes that folder:

```bash
mkdir css && mv public/assets/css/style.css css/style.css
tcms builder:frontend
```

Both install the same Vite pipeline at the project root, and the layout doesn't change. See [`builder:frontend`](docs/site-builder/cli#builder-frontend) for the full reference.

## Customizing After Scaffolding

After running `builder:init`, you own all the template files. Common next steps:

1. **Edit the stylesheet** — open `css/style.css` and run `npm run build`, or edit `public/assets/css/style.css` if you don't use the Vite pipeline. The layout already loads it via `{{ cms.builder.css('css/style.css') }}`.
2. **Edit page templates** — replace placeholder content with `cms.*` calls to your collections
3. **Add more pages** — create new page objects in the admin under **Site Builder**
4. **Reorder pages** — use the admin's drag-drop reorder mode to set the navigation order (see [Reordering Pages](docs/site-builder/admin#reordering-pages))
5. **Create partials** — extract repeated patterns into `partials/` templates

No build or generate step is needed — the page router serves your routes from the live collection.

## Sharing a Whole Site as a Starter

The starters above scaffold templates and demo pages into a site you already installed. To share a finished site instead (templates, schemas, content and settings) as a project others install in one step, export it with [`tcms starter:export`](docs/site-builder/cli#starter-export):

```bash
tcms starter:export ~/Developer/starter-restaurant --name=yourname/starter-restaurant
```

Commit the output to its own repository and publish it on Packagist. Anyone can then install it with `composer create-project yourname/starter-restaurant mysite`, and the setup wizard creates their admin account on first visit.

To let people look around the finished site before they install it, put a copy online in [demo mode](docs/operations/demo-mode): anyone can open its admin without signing in, and nothing they change is saved.

## Themes from Outside Total CMS

A theme is a package somebody else made: templates, assets, pages and sample content in a zip. Install it from **Utilities → Package Installer** or with one command:

```bash
tcms package:install aurora.zip
```

Installing a theme builds your site from it, the way `builder:init` does from a starter. A theme only adds: a template, an asset or a page your site already has is kept. It is a one-time import, so the theme is not listed by `tcms builder:init --list`. See [Packages](docs/operations/packages#themes) for what a theme zip holds and how to make one.

## Creating Custom Starters

Starters live in `resources/builder/starters/{name}/`. Each starter needs:

### `manifest.json`

The manifest describes the starter for the picker UI — name, description, version:

```json
{
    "name": "My Starter",
    "description": "A description of what this starter provides",
    "version": "1.0.0"
}
```

A starter that needs the store adds `"requires": ["commerce"]`. Total CMS then installs Commerce's collections before it copies anything, and on a site without Commerce it refuses and says why.

### `jumpstart.json`

The starter's pages and any seed content live in `jumpstart.json`, in the standard [JumpStart](docs/operations/jumpstart) format. List the page records first, in the order you want them to appear in the navigation:

```json
{
    "name": "My Starter Data",
    "description": "Pages + sample content for the starter",
    "version": "1.0.0",
    "objects": [
        {
            "collection": "builder-pages",
            "id":         "home",
            "data":       { "id": "home",  "title": "Home",  "route": "/",      "template": "index", "draft": false, "nav": true, "data": {} }
        },
        {
            "collection": "builder-pages",
            "id":         "about",
            "data":       { "id": "about", "title": "About", "route": "/about", "template": "about", "draft": false, "nav": true, "data": {} }
        }
    ]
}
```

Each page object maps to a `builder-page` schema record. Required fields inside `data`: `id`, `title`, `template`. Useful optional fields: `route`, `draft`, `nav`. The inner `data: {}` is the page's free-form JSON data field (exposed at render time as `page.data.*`) — pass an empty object to satisfy schema validation, or fill it with per-page hero text / CTAs / etc. The schema also supports `description`, `image`, `status`, `redirectTo`, `sitemap`, `changeFrequency`, and `priority` — set them per page in the jumpstart if you want them pre-populated.

Page order in the admin sidebar follows the order of `objects` in `jumpstart.json` (the page router preserves insertion order in the collection index).

To install supporting schemas, collections, or other objects (e.g. a `services` collection alongside the pages), use the standard JumpStart sections — `schemas`, `collections`, and additional `objects` for non-page records. See the `business` starter for a worked example.

### Template Files

Organize templates in the standard directory structure:

```
my-starter/
  manifest.json
  jumpstart.json
  layouts/
    default.twig
  pages/
    index.twig
    about.twig
  partials/
    nav.twig
    footer.twig
```

Files are copied directly to `tcms-data/builder/{category}/`. Page templates use `{% extends 'layouts/default.twig' %}` directly — there's no `layout` field on pages.

## See Also

- [Site Builder Overview](docs/site-builder/overview)
- [Builder CLI Commands](docs/site-builder/cli)
- [Builder Admin UI](docs/site-builder/admin)
- [Commerce Overview](docs/commerce/overview)
