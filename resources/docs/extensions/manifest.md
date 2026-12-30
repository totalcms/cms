---
title: "Extension Manifest Reference"
description: "Complete reference for the extension.json manifest file that every Total CMS extension requires."
since: "3.5.0"
---

# Extension Manifest Reference

Every extension requires an `extension.json` manifest file in its root directory. This file declares the extension's identity, requirements, and capabilities.

## Full Example

```json
{
    "id": "acme/seo-pro",
    "name": "SEO Pro",
    "description": "Advanced SEO tools for Total CMS",
    "reviewNote": "Adds SEO meta tags to your pages and registers a public sitemap endpoint. Uses only documented Total CMS APIs.",
    "version": "1.2.0",
    "icon": "icon.svg",
    "requires": {
        "totalcms": ">=3.5.0",
        "php": ">=8.4",
        "extensions": {
            "acme/analytics": ">=1.0.0"
        }
    },
    "min_edition": "standard",
    "entrypoint": "Extension.php",
    "autoload": {
        "psr-4": { "Acme\\SeoPro\\": "src/" }
    },
    "settings_schema": "settings-schema.json",
    "author": {
        "name": "Acme Corp",
        "url": "https://acme.example.com"
    },
    "links": [
        {"label": "Documentation", "url": "https://docs.example.com/seo-pro"},
        {"label": "Dashboard", "url": "/admin/ext/acme/seo-pro/dashboard"}
    ],
    "license": "proprietary"
}
```

## Fields

### `id` (required)

Unique identifier in `vendor/name` format. Must use lowercase alphanumeric characters and hyphens only.

```json
"id": "acme/seo-pro"
```

### `name` (required)

Human-readable name displayed in the admin UI and marketplace.

```json
"name": "SEO Pro"
```

### `version` (required)

Semantic version number (e.g. `1.0.0`, `2.1.3`).

```json
"version": "1.2.0"
```

### `description`

Short description of what the extension does.

```json
"description": "Advanced SEO tools for Total CMS"
```

### `reviewNote`

A plain-language note shown to the operator on the [pre-enable review screen](docs/extensions/safety#the-pre-enable-review). The operator sees that screen before enabling whenever there is something to review: a sensitive capability (public routes, event listeners, automations, MCP tools/resources), high-risk code patterns, an agent skill — or this note itself. Your `reviewNote` leads it.

```json
"reviewNote": "Receives Stripe webhooks at a public endpoint to confirm payments, and watches new orders to send notifications. No data leaves your site except the Stripe calls you configure."
```

Write it for the site owner, not a developer: say what the extension does and why it needs each sensitive capability, be specific about public endpoints and data access, and keep it to a sentence or two. Optional — but on an extension that uses sensitive capabilities, a clear note turns a nervous "Enable" into a confident one. See [Stability & Safety](docs/extensions/safety) for the full picture.

### `requires`

Version constraints for Total CMS, PHP, and other extensions.

```json
"requires": {
    "totalcms": ">=3.5.0",
    "php": ">=8.4",
    "extensions": {
        "acme/analytics": ">=1.0.0"
    }
}
```

Extensions listed under `extensions` are loaded before this extension (dependency ordering).

If the running Total CMS or PHP version doesn't satisfy these constraints, the extension is **listed on the admin Extensions page but cannot be enabled**. A warning panel on the card explains which requirement failed (e.g. "Requires PHP >=8.4 (current: 8.2.10)"), and the Enable button is disabled. The CLI `tcms extension:enable` will exit with the same message. This means users can still see the extension and read its docs/links before upgrading their environment.

Constraint format: a comparison operator (`>=`, `>`, `<=`, `<`, `=`, `!=`) followed by a version. Constraints that don't match this pattern are treated as "no restriction" so a typo doesn't accidentally lock users out.

### `min_edition`

Minimum Total CMS edition required. The extension will not load on lower editions.

| Value | Description |
|---|---|
| `lite` | Available to all editions (default) |
| `standard` | Requires Standard or higher |
| `pro` | Requires Pro or higher |

```json
"min_edition": "pro"
```

### `entitlement`

For a paid extension: the id of the product a site must own to use it, in the store's `vendor/name` form. Leave it out for an extension that is not sold.

```json
"min_edition": "pro",
"entitlement": "acme/thing-pro"
```

It works together with `min_edition`. A site is licensed for the extension when its edition is high enough **and** its license carries the product. A Development license passes both, so you can build against a paid extension without buying it.

Total CMS does not stop an unlicensed extension from loading. The extension asks, and decides what to offer:

```php
public function register(ExtensionContext $context): void
{
	if (!$context->licensed()) {
		return; // register nothing on a site that has not bought it
	}
	// ...
}
```

`$context->licensed()` is safe to call inside `register()`. An extension with no `entitlement` is licensed by its `min_edition` alone.

What Total CMS does on its own, when a site's license says it has not bought the product:

- **A notice in the admin.** The extension's row on the Extensions page and its settings page say it is not licensed, with a link to buy it. A super admin can put the notice away for 30 days.
- **No updates.** Installing a different version of the extension over the one the site has is refused. The version it has keeps working.

Nothing else: the extension is never disabled, slowed down or changed. See [Paid Extensions](docs/extensions/overview#paid-extensions) for what a site owner sees.

### `icon`

Relative path to an icon image displayed on the extension's row in the admin UI. Supports PNG, JPG, GIF, WebP, and SVG formats. The file must be under 64KB. These icons are embedded inline onto the webpage. Please keep them as small as possible.

```json
"icon": "icon.svg"
```

If omitted, the card displays without an icon.

### `entrypoint`

Relative path to the PHP file containing the `ExtensionInterface` implementation. Defaults to `Extension.php`.

```json
"entrypoint": "Extension.php"
```

### `autoload`

Where the extension's own classes are, in the form a `composer.json` uses: a namespace and the folder inside the extension that holds it.

```json
"autoload": {
    "psr-4": { "Acme\\SeoPro\\": "src/" }
}
```

With it, `Acme\SeoPro\Report\Builder` loads from `src/Report/Builder.php`, and the entry file needs no `require_once` lines. It is for a copy Composer did not install: a zip in `tcms-data/extensions/`, or the site's own `extensions/` folder. An extension installed with `composer require` already gets this from its `composer.json`, so write the same block in both files and either install works.

Each namespace takes one folder, or a list of folders that are searched in order (`"Acme\\SeoPro\\": ["src/", "lib/"]`). A folder must be inside the extension, and the namespace must be your own: an extension that maps a folder outside itself, or a namespace under `TotalCMS\`, does not load, and the Extensions page shows why. An extension that ships Composer packages of its own still carries its `vendor/` folder; this block covers only your classes.

### `settings_schema`

Relative path to a JSON Schema file that defines the extension's settings. Used to render settings forms in the admin UI.

```json
"settings_schema": "settings-schema.json"
```

### `author`

Author information displayed in the admin UI and marketplace.

```json
"author": {
    "name": "Acme Corp",
    "url": "https://acme.example.com"
}
```

### `links`

Card-level links displayed on the extension's tile in the admin Extensions page. Useful for documentation, support, or quick access to admin pages your extension registers.

```json
"links": [
    {"label": "Documentation", "url": "https://docs.example.com/seo-pro"},
    {"label": "Support", "url": "https://example.com/support"},
    {"label": "Dashboard", "url": "/admin/ext/acme/seo-pro/dashboard"}
]
```

Each entry must have a `label` and a `url`. Malformed entries are silently dropped during parsing.

**External vs internal links:**

- URLs starting with `http://` or `https://` are treated as **external** and open in a new tab (`target="_blank"`). They are always shown — including when the extension is disabled or has unmet requirements — so users can read your documentation before deciding to enable.
- All other URLs are treated as **internal** (admin pages your extension registers) and open in the current tab. Internal links are only shown when the extension is **enabled**, since the routes wouldn't resolve otherwise.

If filtering leaves no visible links for the current state, the entire links row is hidden.

### `hidden`

When `true`, the extension is excluded from the admin Extensions page and the `tcms extension:list` CLI output. It still loads, registers, and boots normally — it just doesn't appear in the operator-facing management UI. Defaults to `false`.

```json
"hidden": true
```

Useful for bundled page-middleware extensions (like `protect`, `scheduled`, `maintenance`) that are enabled per-page via the Features field rather than globally via the Extension Manager. There's no toggle to show — the extension is always active; individual pages opt in.

Hidden extensions can still be targeted by `tcms extension:enable` and `tcms extension:disable` if you know the ID.

### `default_enabled`

**Bundled extensions only.** Setting this in an extension you install has no
effect — user-installed extensions always wait for an operator to enable them
in **Admin → Extensions**, and no manifest can declare itself bundled.

```json
"default_enabled": true
```

For the first-party extensions shipped inside the T3 package, `true` means the
extension is active on first discovery instead of waiting for someone to find
the toggle. Defaults to `false`, which is what every bundled extension but one
uses.

Being bundled is derived purely from where `ExtensionDiscovery` found the
manifest — `resources/extensions/` inside the package, versus
`tcms-data/extensions/`, a `totalcms-extension` Composer package in `vendor/`,
or the project's `extensions/` directory for anything installed afterwards.
The manifest is never consulted for it, so an extension anywhere else
declaring `"default_enabled": true` stays disabled until an operator says
otherwise. The same goes for the other origin flags: an extension cannot
declare itself a project or Composer extension, and a Composer extension's
version is the one Composer installed, whatever `version` says here.

A saved state record always wins over the default, in both directions:
disabling a `default_enabled` extension sticks, and it will not quietly turn
itself back on. The default is consulted only when no record exists yet — a
first boot, or a site that has never seen this extension ID.

Use it sparingly. It exists for bundled features that are pointless to ship
disabled: the [Total CMS Docs](docs/mcp/docs-tools) extension is the only one
that does, because documentation tools nobody switches on help nobody. It is
gated by `authenticated` MCP access rather than an enable toggle. See
[Bundled Extensions](docs/extensions/bundled) for the rest.

### `license`

License identifier (e.g. `MIT`, `proprietary`).

```json
"license": "MIT"
```

## Capabilities

Capabilities describe what an extension does — registering Twig functions, adding admin pages, listening to events, and so on. Unlike traditional plugin systems, **capabilities are not declared in the manifest**. They are auto-detected from the calls your extension makes in its `register()` method (and from filesystem markers like a `schemas/` directory).

When an extension is enabled, the system runs a trial registration to discover what it provides, then writes the detected capabilities to `tcms-data/.system/extensions.json`. Each capability becomes a toggleable **permission** that admins can switch on or off in the admin Extensions page. Toggling a permission off disables that part of the extension's functionality without uninstalling it.

| Capability key | Detection trigger | Description |
|---|---|---|
| `twig:functions` | `$context->addTwigFunction(...)` | Custom Twig functions |
| `twig:filters` | `$context->addTwigFilter(...)` | Custom Twig filters |
| `twig:globals` | `$context->addTwigGlobal(...)` | Twig global variables |
| `cli:commands` | `$context->addCommand(...)` | CLI commands |
| `routes:api` | `$context->addRoutes(...)` | Authenticated API endpoints |
| `routes:public` | `$context->addPublicRoutes(...)` | Unauthenticated public endpoints |
| `routes:admin` | `$context->addAdminRoutes(...)` | Admin pages |
| `admin:nav` | `$context->addAdminNavItem(...)` | Items in the admin sidebar |
| `admin:widgets` | `$context->addDashboardWidget(...)` | Dashboard widgets |
| `admin:assets` | `$context->addAdminAsset(...)` | CSS/JS loaded in the admin |
| `frontend:assets` | `$context->addFrontendAsset(...)` | CSS/JS loaded on public pages |
| `events:listen` | `$context->addEventListener(...)` | Content event subscribers |
| `fields` | `$context->addFieldType(...)` | Custom field types |
| `schemas` | `schemas/` directory exists in the extension | Read-only schemas (Pro+ only) |
| `container` | `$context->addContainerDefinition(...)` | DI container services |
| `page-middleware` | `$context->addPageMiddleware(...)` | Per-page middleware |
| `form-actions` | `$context->addFormAction(...)` | Custom form action types (Pro) |
| `imageworks:filters` | `$context->addImageFilter(...)` | ImageWorks photo filters for `filt` |

If a new version of an extension adds a capability it didn't have before, Total CMS detects it on update and adds it to the permissions list **turned off** — the operator opts into the new feature from the extension's settings. (For sideloaded extensions, an update whose code contains high-risk patterns disables the extension until the operator reviews it.) See [Stability & Safety](docs/extensions/safety) for how the review and update protections work.

For details on each capability and how to register it, see [Extension Points](docs/extensions/extension-points).
