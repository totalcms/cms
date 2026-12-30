---
title: "Extension Points"
description: "All the ways extensions can add functionality to Total CMS: Twig functions, CLI commands, routes, admin pages, field types, events, and more."
since: "3.5.0"
---

# Extension Points

Extensions interact with Total CMS through the `ExtensionContext` object passed to `register()` and `boot()`. This page covers every available extension point.

## Naming Conventions

To avoid collisions with core T3 functions and other extensions, always prefix your Twig functions, filters, and CLI commands with your vendor name:

- Twig functions: `vendor_functionname` (e.g. `acme_seo_title`)
- Twig filters: `vendor_filtername` (e.g. `acme_readinglevel`)
- CLI commands: `vendor:commandname` (e.g. `acme:generate-sitemap`)

If a name collision is detected at boot time, a warning is logged to `extensions.log` and the last registered function/filter wins. Prefixing with your vendor name prevents this.

## Twig rendering model

Total CMS renders templates in **streaming (yield) mode** — the same mode Twig 4 uses exclusively. This is transparent to extensions, with one rule: your Twig functions and filters must **return** their output. Never `echo`, `print`, or open an output buffer (`ob_start()`) inside a function or filter — in streaming mode anything written directly to output bypasses the template stream and lands in the wrong place (or is lost entirely). Build a string and return it.

```php
// ✅ Correct — return the value; Twig places it in the stream
new TwigFunction('acme_banner', fn (): string => '<div class="banner">…</div>');

// ❌ Wrong — echo bypasses the render stream under yield mode
new TwigFunction('acme_banner', function (): void {
    echo '<div class="banner">…</div>';
});
```

Extensions register Twig **functions, filters, and globals** — never custom tags or nodes — so there is nothing else to do to be yield-ready.

> **Security: Twig autoescaping is OFF.** Total CMS renders content fields as trusted author HTML/Markdown, so Twig does not escape output for you. Any value your extension prints that came from outside the admin — request input, anonymous submissions, third-party APIs — must be escaped explicitly with `{{ value | e }}` (or `| e('html_attr')` inside an attribute), or wrapped in `{% autoescape 'html' %}`. A handler that prints `{{ input }}` has no automatic XSS protection. See [Template Output Escaping](docs/operations/security#template-output-escaping-twig).

## Twig Functions

Add custom functions available in all Twig templates.

```php
use Twig\TwigFunction;

public function register(ExtensionContext $context): void
{
    $context->addTwigFunction(
        new TwigFunction('seo_title', function (string $title, ?string $suffix = null): string {
            return $suffix ? "{$title} | {$suffix}" : $title;
        })
    );
}
```

**Capability:** `twig:functions`

Usage in templates:
```twig
<title>{{ seo_title(post.title, 'My Site') }}</title>
```

## Twig Filters

Add custom filters for transforming values in templates.

```php
use Twig\TwigFilter;

public function register(ExtensionContext $context): void
{
    $context->addTwigFilter(
        new TwigFilter('reading_level', function (string $text): string {
            $words = str_word_count($text);
            return match (true) {
                $words < 100 => 'Quick read',
                $words < 500 => 'Medium read',
                default => 'Long read',
            };
        })
    );
}
```

**Capability:** `twig:filters`

Usage in templates:
```twig
<span class="reading-level">{{ post.content|reading_level }}</span>
```

## Twig Globals

Add global variables accessible in all templates.

```php
public function register(ExtensionContext $context): void
{
    $context->addTwigGlobal('seo', new SeoHelper());
}
```

**Capability:** `twig:globals`

Usage in templates:
```twig
{{ seo.metaTags(post) }}
```

## CLI Commands

Register custom commands for the `tcms` CLI tool. Commands must use namespaced names (`vendor:command`).

```php
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

public function register(ExtensionContext $context): void
{
    $context->addCommand(new class extends Command {
        protected function configure(): void
        {
            $this->setName('acme:generate-sitemap');
            $this->setDescription('Generate an XML sitemap');
        }

        protected function execute(InputInterface $input, OutputInterface $output): int
        {
            $output->writeln('Sitemap generated.');
            return Command::SUCCESS;
        }
    });
}
```

**Capability:** `cli:commands`

Usage:
```bash
tcms acme:generate-sitemap
```

## Routes

Extensions can register three types of routes, each with different authentication and URL prefixes.

Your registrar callback receives a `TotalCMS\Domain\Extension\Service\RouteCollector` — **not** a Slim `RouteCollectorProxy`. Extension routes are captured into a lookup table and dispatched by core at request time, so they are never handed to Slim directly. Type-hinting the Slim class makes the callback throw a `TypeError` the moment your extension is enabled. Type-hint `RouteCollector`, or leave the parameter untyped.

`RouteCollector` supports `get()`, `post()`, `put()`, `patch()`, `delete()` and `any()`, each taking `(string $path, mixed $handler, ?string $permission = null)`.

### API Routes

Register authenticated API routes under `/ext/{vendor}/{name}/`.

```php
use TotalCMS\Domain\Extension\Service\RouteCollector;

public function register(ExtensionContext $context): void
{
    $context->addRoutes(function (RouteCollector $group): void {
        $group->get('/status', StatusAction::class);
        $group->post('/analyze', AnalyzeAction::class);
    });
}
```

**Capability:** `routes:api`

The routes above are accessible at:
- `/ext/acme/seo-pro/status`
- `/ext/acme/seo-pro/analyze`

### Admin Routes

Register routes under `/admin/ext/{vendor}/{name}/`. These routes require a logged-in dashboard user and are **super-admin only by default**. Templates can extend `admin-dashboard.twig` for the admin layout.

```php
use TotalCMS\Domain\Extension\Service\RouteCollector;

public function register(ExtensionContext $context): void
{
    $context->addAdminRoutes(function (RouteCollector $group): void {
        $group->get('/dashboard', MyDashboardAction::class);
        $group->get('/settings', MySettingsAction::class);

        // Open a page to every logged-in dashboard user (not just admins)
        $group->get('/reports', MyReportsAction::class, permission: 'any');
    });
}
```

**Capability:** `routes:admin`

The routes above are accessible at:
- `/admin/ext/acme/seo-pro/dashboard`
- `/admin/ext/acme/seo-pro/settings`

Pass `permission: 'any'` per route to open a page to non-admin dashboard users; anything else means admin-only. Set the same value on the [admin navigation item](#admin-navigation) that links to the page — the nav `permission` controls who *sees the link*, the route `permission` controls who *can load the page*.

Operators have the final say over `'any'` surfaces: each access group has an **Extension Access** list (Utilities → Access Groups) that controls which extensions' nav items, widgets, and `'any'` pages its members can see and open. Groups default to all-extensions-granted; `admin` pages are unaffected (super admins only, always).

### Public Routes

Register unauthenticated routes under `/ext/{vendor}/{name}/`. These routes have no authentication — use for webhooks, embeds, and endpoints that must be accessible without credentials.

```php
use TotalCMS\Domain\Extension\Service\RouteCollector;

public function register(ExtensionContext $context): void
{
    $context->addPublicRoutes(function (RouteCollector $group): void {
        $group->post('/webhook', WebhookAction::class);
        $group->get('/embed/{id}', EmbedAction::class);
    });
}
```

**Capability:** `routes:public`

The routes above are accessible at:
- `/ext/acme/seo-pro/webhook`
- `/ext/acme/seo-pro/embed/{id}`

A `HEAD` request is answered by the matching `GET` route unless you register a `HEAD` route of your own. This holds for public, API and admin routes, so link checkers and podcast validators get the same status and headers as a `GET`.

#### Rate limiting public routes

Public routes take no middleware, so a handler that anyone can call should limit itself with `PublicRateLimiter`. `hit()` counts the request against a named per-address limit and returns `true` when the caller is over it:

```php
use TotalCMS\Domain\Security\RateLimit\PublicRateLimiter;

$context->addPublicRoutes(function (RouteCollector $group) use ($context): void {
    $group->post('/send', function ($request, $response) use ($context) {
        // Resolve at request time: $context->get() is not allowed in register().
        if ($context->get(PublicRateLimiter::class)->hit('acme-chat', $request, 30, 3600)) { // 30 per hour
            return $response->withStatus(429)->withHeader('Retry-After', '3600');
        }
        // ...
        return $response;
    });
});
```

Prefix the name with your vendor so it can't collide with another extension. The site owner can override your default in `$settings['rateLimits']['acme-chat']`, or turn it off with `'max' => 0`; document the name. `attempt()` takes the same arguments and returns the full result (`allowed`, `limit`, `remaining`, `window`, `retryAfter`) when you want accurate `Retry-After` and `X-RateLimit-*` headers.

#### Receiving webhooks

A public route is where another service's webhook lands. Three helpers cover what every webhook handler needs.

**Read the exact bytes.** A webhook is signed over the body exactly as it was sent. `$request->getParsedBody()` is no use for checking a signature: decoding JSON and encoding it again changes spacing and key order. `RawBody::of()` gives you the original bytes, whatever read the body before your handler.

**Check the signature.** `HmacSignature::matches()` compares in constant time. It takes the raw body, your secret, the signature the sender sent, and optionally the algorithm (`sha256` by default) and how the signature is written (`hex` by default, or `base64`).

**Handle each event once.** Senders repeat a webhook when they get no answer, sometimes days later. `ProcessedWebhooks` remembers the id of each one you handled for seven days.

```php
use TotalCMS\Domain\Webhook\HmacSignature;
use TotalCMS\Domain\Webhook\ProcessedWebhooks;
use TotalCMS\Domain\Webhook\RawBody;

$group->post('/webhook', function ($request, $response) use ($context) {
    $body = RawBody::of($request);

    if (!HmacSignature::matches($body, (string)$context->setting('webhookSecret'), $request->getHeaderLine('X-Acme-Signature'))) {
        return $response->withStatus(400);
    }

    $event = json_decode($body, true);

    // True the first time this event is seen, false every time after.
    if ($context->get(ProcessedWebhooks::class)->firstSeen('acme', (string)$event['id'])) {
        // ... handle it
    }

    return $response; // 200 either way: the sender should stop retrying
});
```

`firstSeen()` checks and remembers in one step. If losing an event would matter, do the two halves yourself: `seen($key)` first, handle the event, then `remember($key)` only when handling succeeded. A failed attempt is then not remembered, and the sender's retry gets another go. Answer the retry's sender with a 5xx in that case so it does retry.

A sender with a scheme of its own (a timestamp in the signed string, a certificate) can be wrapped in a class that implements `TotalCMS\Domain\Webhook\WebhookVerifier`: one method, `verify($request): bool`.

### Route placeholders

API, public, and admin routes all support Slim-style `{placeholder}` segments. A captured value is passed to the handler in its `$args` array, keyed by the placeholder name:

```php
$group->get('/embed/{id}', function ($request, $response, array $args) {
    $id = $args['id'];   // 'abc' for /ext/acme/seo-pro/embed/abc
    // ...
    return $response;
});
```

`{id}` matches a single path segment; add a regex constraint with `{id:\d+}` to restrict it (e.g. digits only). An exact static route (`/embed/list`) always wins over a placeholder route (`/embed/{id}`) on the same path, regardless of registration order.

## Admin Navigation

Add items to the admin sidebar.

```php
use TotalCMS\Domain\Extension\Data\AdminNavItem;

public function register(ExtensionContext $context): void
{
    $context->addAdminNavItem(new AdminNavItem(
        label: 'SEO Pro',
        icon: 'seo',
        url: '/ext/acme/seo-pro/dashboard',
        permission: 'admin',
        priority: 50,
    ));
}
```

**Capability:** `admin:nav`

The `icon` field takes raw SVG markup, or a stock admin icon by its CSS variable, such as `var(--icon-help)`.

The `priority` field controls ordering (lower numbers appear first). The `permission` field controls visibility (`admin` = admin users only).

## Dashboard Widgets

Add widgets to the admin home screen.

```php
use TotalCMS\Domain\Extension\Data\DashboardWidget;

public function register(ExtensionContext $context): void
{
    $context->addDashboardWidget(new DashboardWidget(
        id: 'seo-score',
        label: 'SEO Score',
        template: 'widgets/seo-score.twig',
        position: 'main',
        priority: 30,
    ));
}
```

**Capability:** `admin:widgets`

The template path is relative to the extension's `templates/` directory. Position is `main` or `sidebar`.

## Custom Field Types

Register new field types for use in collection schemas.

```php
public function register(ExtensionContext $context): void
{
    $context->addFieldType('colorpicker', Acme\Fields\ColorPickerField::class, 'color');
}
```

**Capability:** `fields`

The class must extend `TotalCMS\Domain\Admin\FormField\FormField`. The third
argument declares the default schema property type used when an author leaves
the property's `type` blank — should be one of `SchemaData::PROPERTY_TYPES`
(e.g. `string`, `color`, `array`). Defaults to `string` if omitted.

Once registered, the field type can be used in schemas:

```json
{
    "properties": {
        "accentColor": {
            "field": "colorpicker"
        }
    }
}
```

### The JavaScript side

The PHP class renders the field's HTML. What happens in the browser — reading
the value for a save, marking the form unsaved, validation, uploads — is a
JavaScript class, and the admin bundle builds one for every field from its
`data-type`. A type the bundle does not know falls back to the plain text
field behaviour, so a field that needs more registers its own class:

```js
// assets/scripts/admin.js — registered with $context->addAdminAsset('js', 'scripts/admin.js')
const { TotalField, registerFieldType } = window.TotalCMS;

class ColorPickerField extends TotalField {
	getValue() {
		return this.input.value.toLowerCase();
	}
}

registerFieldType('colorpicker', ColorPickerField);
```

`window.TotalCMS` carries `TotalForm`, `TotalField`, `registerFieldType` and `extendFieldType`.
Register at the module's top level: core admin scripts render before
extension admin scripts, and module scripts run in document order, so the
surface exists by the time your module runs and the registry is consulted
when each form is built. Keep the script at its default `body` position — a
`head` script runs before the core bundle and finds nothing to register with.
A core type name (`text`, `image`, …) cannot be replaced; the built-in class
wins before the registry is asked. `TotalField` is the base every core field
extends: `this.container` is the field's wrapper, `this.input` its control,
`getValue()` / `setValue()` / `clearValue()` / `validate()` are the methods a
subclass overrides, and `this.changed()` marks the form unsaved.

#### Building on a core field

To add to a core field rather than start from `TotalField` — an image field
with an extra button, say — subclass the core class with `extendFieldType()`.
On the PHP side extend the matching `FormField` class (`ImageField`, …) and
pass the core property type as `addFieldType()`'s third argument, so the value
is stored, uploaded and served exactly as the core field's is. The field's
wrapper class comes from its name (`screenshot-field`), so add the core one
too in `init()` to keep the core styles: `$this->class = trim($this->class . ' image-field');`.

```js
window.TotalCMS.extendFieldType('screenshot', 'image', ImageField => class extends ImageField {
	constructor(container, settings) {
		super(container, settings);
		// … your additions
	}
});
```

Pass a function from the core class to your subclass rather than the class
itself: on a public page the heavy field classes load only when a form shows
them, so the core class may not exist yet when your script runs. In the admin
the subclass is made at once; on a public page it is made when a form first
builds the field.

## Event Listeners

Subscribe to content events. See [Events](docs/extensions/events) for the full event reference.

```php
public function register(ExtensionContext $context): void
{
    $context->addEventListener('object.created', function (array $payload): void {
        // $payload contains: collection, id
        $this->notifyWebhook($payload);
    });
}
```

**Capability:** `events:listen`

## Automations

Ship a server-side [automation](docs/automations/overview) as part of your extension. Like the user-authored automations in the admin, an extension automation runs on a **schedule** or a content **event** — but its handler is the closure you register here, held in memory (never written to disk). The handler receives an `AutomationContext` with pre-injected services (`objectFetcher`, `objectSaver`, `objectUpdater`, `objectRemover`, `indexReader`, `mailer`, `config`, `logger`) plus the run payload (`trigger`, `args`, `event`).

```php
public function register(ExtensionContext $context): void
{
    $context->addAutomation(
        id: 'prune-drafts',
        label: 'Prune stale drafts',
        triggers: [
            ['type' => 'schedule', 'cron' => '0 3 * * *'],                 // daily at 03:00
            // ['type' => 'event', 'event' => 'object.created', 'collection' => 'members'],
        ],
        handler: function (\TotalCMS\Domain\Automation\Data\AutomationContext $ctx): array {
            $ctx->logger->info('[acme/starter] prune-drafts tick');
            // ... do work via $ctx->objectFetcher / $ctx->objectRemover ...

            return ['pruned' => 0];
        },
    );
}
```

Extension automations appear in the automations admin **read-only**, grouped under your extension's id in the sidebar and listed with their triggers, last run, and consecutive-failure count on the Automations landing page. Operators can **Run now** and reset a failure count there, but cannot edit the closure, since it lives in your code — there is no code field to show. To switch a whole extension's automations off, they use the `automations` capability toggle on your extension's settings page; a forbidden automation still appears, marked *permission off*, rather than vanishing. Returning a value records it on the run record; throwing marks the run failed.

Note that the failure guard applies to your automations too: five consecutive failures on Production auto-disables one, so a handler that throws every tick will stop being scheduled. The failure count and the reset button are how an operator sees and recovers from that.

To run one of your own automations later, and not in the current request, queue it:

```php
$runId = $context->queueAutomation('capture', args: ['attempt' => 2]);
```

The run starts on the next automations tick (the cron URL, or `tcms automations:process`). The handler gets the `args` you passed, an `event` payload if you gave one as the third argument, and a `trigger` of `['type' => 'queued']`. Use it for a retry, or for work a route or a command starts and should not wait for. It takes the id you gave `addAutomation()`, and throws for an id your extension did not register.

For **HTTP triggers**, register a [public route](#public-routes) rather than a `webhook` trigger — an extension automation's id (`vendor/name:id`) isn't a URL path, so webhook triggers stay reserved for user-authored automations.

**Capability:** `automations`

## Container Definitions

Register services in the DI container for dependency injection.

```php
public function register(ExtensionContext $context): void
{
    $context->addContainerDefinition(
        SeoAnalyzer::class,
        fn () => new SeoAnalyzer()
    );
}
```

Register services under your own vendor namespace. Core service IDs cannot be overridden — a definition whose ID belongs to Total CMS (the `TotalCMS\` namespace or any service the core container already defines) is skipped with a warning in `extensions.log`. The rest of your extension still loads.

A factory runs the first time its service is asked for, and once. A request that never uses the service never builds it, so registering many services costs nothing on the pages that do not need them. Two things follow. Do not rely on a factory running during `register()`: wire listeners, routes and Twig functions through the context, not inside a constructor. And a factory that throws does so where the service is first used, and takes down that use, not the whole extension.

Two namespaces are reserved. `TotalCMS\` is core, and `TotalCMSExt\` is the namespace of the extensions Total CMS publishes itself (`TotalCMSExt\Screenshots`), kept for the `totalcms` vendor. An extension whose entry class or [`autoload`](docs/extensions/manifest#autoload) block is in either does not load, and the reason is on its row in the Extensions page; a service registered in either is skipped. Use your own vendor name (`Acme\SeoPro`). This matters most when you start from a copy of one of our extensions: rename the namespace before you install the copy, or both would declare the same classes.

The container has no `Psr\Log\LoggerInterface` of its own, because core's logs are separate channels and each service is given the one it writes to. A service of yours that logs takes the extensions logger from the context, in its factory:

```php
$context->addContainerDefinition(
    SeoAnalyzer::class,
    fn () => new SeoAnalyzer($context->logger())
);
```

**Capability:** `container` — always-on infrastructure: it is applied whenever the extension is enabled and never appears as a permission toggle, since your other capabilities (routes, page middleware, Twig functions) resolve against these services.

## Page Middleware

Register middleware that builder pages can opt into via their `middleware` field. Useful for auth gates, rate limits, geo redirects, A/B splits, or anything else that needs to run before a page renders. The middleware can short-circuit (return a response — auth redirect, 429, etc.) or pass through (return null) and let the page render.

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Domain\Builder\Data\PageData;
use TotalCMS\Domain\Builder\PageMiddleware\PageMiddlewareInterface;

class GeoRedirect implements PageMiddlewareInterface
{
    public function __construct(private readonly GeoIPService $geo) {}

    public function handle(ServerRequestInterface $request, PageData $page): ?ResponseInterface
    {
        if ($this->geo->countryFor($request) === 'EU') {
            return (new \Nyholm\Psr7\Factory\Psr17Factory())
                ->createResponse(302)
                ->withHeader('Location', '/eu' . $request->getUri()->getPath());
        }

        return null;
    }
}
```

```php
public function register(ExtensionContext $context): void
{
    $context->addContainerDefinition(GeoRedirect::class, fn ($c) => new GeoRedirect(
        $c->get(GeoIPService::class),
    ));
    $context->addPageMiddleware('geo-redirect', GeoRedirect::class);
}
```

Once registered, `geo-redirect` shows up in the page form's middleware multiselect. Admins choose which pages use it; the runner invokes it in the order listed on each page.

**Naming**: lowercase letters, digits, hyphens (e.g. `geo-redirect`, `staff-only`, `rate-limit`). Names are stable contract — once shipped, a rename will break sites that have it in their page records.

**Failure modes**:
- An unknown name in a page's middleware list (typo, uninstalled extension) is logged and silently skipped.
- A middleware that throws causes the runner to return a 500 — fail-closed for security.

**Capability:** `page-middleware`

See the [Page Middleware section in the Builder overview](docs/site-builder/overview#page-features-middleware) for the user-facing perspective.

## Form Actions

Register custom form action types that fire after a form save. The JavaScript form processor dispatches the action to an extension-owned API route — no core JS changes needed per provider.

```php
use TotalCMS\Domain\Extension\Data\FormAction;

public function register(ExtensionContext $context): void
{
    // Register the action type — tells core "slack" is a valid form action
    $context->addFormAction('slack', new FormAction(
        name: 'slack',
        route: '/ext/acme/slack-notify/send',
        label: 'Slack Notification',
    ));

    // Register the API route that handles the action
    $context->addRoutes(function ($group): void {
        $group->post('/send', SlackNotifyAction::class);
    });
}
```

**Capability:** `form-actions`

**Edition requirement:** Extension form actions require the Pro edition. On lower editions, actions matching extension-registered types are silently filtered from the form's action list.

The action handler receives a POST with `{ data: <formData>, ...actionConfig }` — the form data plus all properties from the action's JSON config. For example, a collection's `.meta.json` might define:

```json
{
    "formSettings": {
        "newActions": [
            {
                "action": "slack",
                "channel": "#orders",
                "message": "New order from {{ data.name }}"
            }
        ]
    }
}
```

The handler receives `data` (the saved form fields), `channel`, `message`, and any other properties the operator configured. Parse what you need, ignore the rest.

**Naming:** Use your vendor name or a distinctive slug (e.g. `slack`, `discord`, `ntfy`). The name appears in collection action configs and must be stable once shipped.

See the bundled [Pushover extension](docs/extensions/pushover) for a complete working example.

## Assets (CSS / JS)

Extensions can register CSS or JavaScript files for the **admin interface** and/or **public pages**. Each surface has its own registration method and capability:

```php
public function register(ExtensionContext $context): void
{
    // Admin interface only
    $context->addAdminAsset('css', 'styles/admin.css');
    $context->addAdminAsset('js', 'scripts/admin.js');

    // Public pages only
    $context->addFrontendAsset('css', 'styles/widget.css');
    $context->addFrontendAsset('js', 'scripts/widget.js');
}
```

**Capabilities:** `admin:assets`, `frontend:assets`

Paths are relative to the extension's `assets/` directory. For example, the CSS file above would resolve to `tcms-data/extensions/acme/seo-pro/assets/styles/admin.css` and be served from `/ext/acme/seo-pro/assets/styles/admin.css` with an `mtime`-based cache-busting query string.

### Optional parameters

Both methods accept the same set of options:

```php
$context->addFrontendAsset(
    type: 'js',
    path: 'scripts/widget.js',
    position: 'body',   // 'head' | 'body' | null — null uses the default
    module: true,       // load as <script type="module"> (default true)
    preload: true,      // emit a <link rel="modulepreload"> hint in the head
    version: null,      // override the cache-bust query string (default: file mtime)
);
```

Defaults: CSS goes in the head, JS goes in the body, module scripts emit `type="module"`, no preload, mtime-based cache busting.

### Head meta tags

An extension can also put a `<meta>` tag in the head of public or dashboard pages — an origin-trial token, a verification tag. Attributes are escaped; there is no raw-HTML path.

```php
$context->addFrontendMeta(['http-equiv' => 'origin-trial', 'content' => $token]);
$context->addAdminMeta(['name' => 'my-extension', 'content' => 'on']);
```

They render through `cms.assetsHead()` / `cms.adminAssetsHead()` before any stylesheet, under the same `frontend:assets` / `admin:assets` capabilities.

### Where they render

Extension assets are merged with Total CMS core assets and emitted by these Twig helpers in your templates:

| Surface | Helper | Typical placement |
|---|---|---|
| Public pages | `{{ cms.assetsHead() }}` | inside `<head>` |
| Public pages | `{{ cms.assetsBody() }}` | just before `</body>` |
| Admin pages  | `{{ cms.adminAssetsHead() }}` | inside `<head>` (already wired by core admin templates) |
| Admin pages  | `{{ cms.adminAssetsBody() }}` | just before `</body>` (already wired) |

`cms.adminAssetsHead()` also emits the dashboard accent setting as a `--totalform-accent` rule after its stylesheets, so the admin styles on your page use the configured brand color (`cms.adminAccentStyle()` returns just that rule for a layout that writes its own tags). `cms.adminAssetsBody()` also defines `window.TCMS_TRANSLATIONS` (the JS translation catalog for the current user's locale) and `window.TCMS_CONFIG` (the dashboard settings the admin scripts read, such as `confirmCountdown`) ahead of the script tags, so an admin page you build yourself gets the same globals the dashboard has. The public `cms.assetsBody()` never emits them.

For the admin interface there's nothing to do — core admin templates already call the helpers. For public pages, your theme template needs to call `cms.assetsHead()` / `cms.assetsBody()` for extension frontend assets to render. A site can leave core frontend features it never renders out of those helpers, site-wide with `$settings['frontendAssets']['except']` or per call with `{except: [...]}` (see [Frontend Assets](docs/site-builder/frontend)); extension assets always render.

Within each helper, output ordering is:
1. Meta tags first (`cms.assetsHead()` / `cms.adminAssetsHead()` only — a meta tag has no body position).
2. Stylesheets next.
3. Preload hints (`<link rel="preload">` / `<link rel="modulepreload">`) — always emitted in the head regardless of the asset's own `position`.
4. Script tags last.

### Insert Image dialog tabs

Styled text and markdown fields share an **Insert Image** dialog with **Upload** and **Images** tabs. An admin script can add its own tab, as the bundled Stock Photos extension does. Push a tab onto `window.TotalCMS.imageDialogTabs`. Create the array if it is not there yet; the dialog reads it each time it opens, so the order your script loads in does not matter.

```js
window.TotalCMS ??= {};
window.TotalCMS.imageDialogTabs ??= [];
window.TotalCMS.imageDialogTabs.push({
	id    : "my-photos",
	label : "My Photos",
	render(panel, ctx) {
		// Runs once, the first time the tab is shown. Fill `panel`.
		// ctx.select(photo) picks a photo, ctx.select(null) clears it,
		// ctx.insert() inserts the selection (use it for double-click).
	},
});
```

A photo has the same shape as a [photo drop](docs/fields/image-gallery#adding-photos-from-another-source): `{url, filename, alt, credit, …}`. The `url` must be same-origin or send CORS headers. Selecting a photo fills the alt text box, unless the editor typed their own. On **Insert**, core downloads the photo, checks the field's upload rules, uploads it to the field and inserts it with the alt text, and with the credit (*Photo by Jane on Pixabay*) as its title. A tab that throws while rendering shows an error in its panel and leaves the rest of the dialog working.

## Which admin surface?

An extension has three ways to put something in front of an operator, and a
fourth place for data that is not the operator's at all. Choosing the wrong
one is the most common design mistake in a first extension.

| Put it in… | When it is… | Examples |
|---|---|---|
| **Settings** (`settings_schema`) | configuration read at boot, changed rarely, with no screen of its own | API keys, feature toggles, default values, a webhook URL |
| **An admin page** (`addAdminNavItem` + `addAdminRoutes`) | operational or per-item work that needs its own tables, forms or actions | a report, a review queue, a sync log with a retry button, anything an operator visits repeatedly |
| **A dashboard widget** (`addDashboardWidget`) | a read-only glance at status | a score, a count, the last run time, a warning |
| **A collection** ([`installSchema` + `installCollection`](docs/extensions/schemas#installing-a-collection)) | content that editors manage, or records that accumulate | redirects, testimonials, form submissions, audit entries |

Two tests settle most cases. If an operator would change the value once and
forget it, it is a setting. If the value has a lifecycle, a list, or a
history, it is not a setting: it is a page over a collection. Settings are
stored in a single JSON file per extension and rendered as one form, so a
list that grows there becomes unmanageable quickly.

Settings and pages are not exclusive. An extension that syncs with a
service keeps its credentials in settings, shows its sync history on an
admin page, and surfaces the last failure as a widget.

## Settings

Read per-extension settings. Settings are stored in `tcms-data/.system/extension-settings/`.

```php
public function boot(ExtensionContext $context): void
{
    $apiKey = $context->setting('api_key', '');
    $allSettings = $context->settings();
}
```

Settings access is not a separate capability — `$context->setting()` and `$context->settings()` are always available regardless of permission state.

Define a `settings_schema` in your manifest to enable a settings form in the admin UI. Settings are managed by admins through the extension settings page in the dashboard.

A setting nobody has saved yet reads as the `default` its property declares in the settings schema, which is the value the form shows for it. So `$context->setting('width')` returns `1600` on a new install when the schema says `"default": 1600`, and you do not repeat the default in code. The order is: the saved value, then the schema default, then the second argument of `setting()`. `settings()` returns the saved values over the schema defaults.

The form shows one field per row, in the order of `properties`. To group fields, give the schema a `formgrid`, written as in a [collection schema](docs/schemas/formgrid): columns, `---` dividers, `--- Title` section headers and `[[ ]]` fieldsets (accordions are not supported here). The extension's permission toggles keep the top row.

```json
{
  "formgrid": "[[ Library\ngalleries\n]]\n[[ Pixabay\npixabayKey\nsafeSearch\n]]",
  "properties": { "...": {} }
}
```

## File Storage

When your extension needs to persist files — generated secrets, caches, state — use the storage API instead of raw file functions:

```php
public function register(ExtensionContext $context): void
{
    $storage = $context->storage();

    $storage->write('state.json', json_encode($state));   // creates directories as needed
    $data   = $storage->read('state.json');               // null when missing
    $exists = $storage->exists('state.json');
    $storage->delete('state.json');
    $path   = $storage->path('state.json');               // absolute path, e.g. for streaming
}
```

Files land in `tcms-data/.system/extension-data/{vendor}/{name}/` — protected behind the web server's deny rules, excluded from version control, and **safe across application updates**. Directories are created `0700` and files `0600`. Paths are relative to your extension's directory; absolute paths and `..` traversal throw.

`write()` throws when the datadir isn't writable — let it propagate from `register()`/`boot()` so the failure is recorded as a visible extension error instead of a silent no-op.

Prefer this over `file_put_contents()`: raw file writes in your source are flagged on the pre-enable review screen (they're unconstrained — the operator deserves a heads-up), while storage API calls are not. Storage access is not a separate capability — like settings, it is always available.

## Service Resolution (Boot Phase)

During `boot()`, resolve any service from the DI container:

```php
public function boot(ExtensionContext $context): void
{
    $config = $context->get(\TotalCMS\Support\Config::class);
    $cache = $context->get(\TotalCMS\Domain\Cache\CacheManager::class);
}
```

Only use `$context->get()` in `boot()`, never in `register()`. The container is not fully built during registration.

## Writing as the System

Every object write is made for an actor: whoever is signed in, the API key or AI client that called, or an anonymous visitor. The storage layer applies that actor's rules to every save, whichever code makes it. For anyone but an admin, an API key or the system:

- a user of the default auth collection is not created, changed or deleted at all: the save throws `AccessDeniedException`. The one exception is a signed-in user saving their own record;
- on a user collection (schema `auth`, or one inheriting it), `groups`, `active`, `expiration` and the other account fields are dropped on create and kept at their stored values on update. A signed-in user whose group grants the write may set them on an auth collection other than the default one;
- fields marked `protected` in the schema are admin-only;
- on an owned collection, the owner field is stamped with the actor.

The refused fields are not an error. The rest of the save goes through, and `access.log` records a "Privileged field write neutralized" warning.

So when your extension writes on a member's behalf, the save follows that member's rules. That is usually right. When the extension itself decides the write is allowed, such as creating a member account once someone in your Leadership group approves an application, or any write to a user of the default auth collection that an admin did not make, run the save as the system actor:

```php
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Object\Service\ObjectSaver;

public function boot(ExtensionContext $context): void
{
    $this->actors = $context->get(ActorContext::class);
    $this->saver  = $context->get(ObjectSaver::class);
}

private function createMember(array $record): void
{
    // Check first: runAs() skips every access rule for the save inside it.
    if (!$this->approverIsLeadership()) {
        throw new \RuntimeException('Only Leadership can approve applications');
    }

    $this->actors->runAs(
        Actor::system(),
        fn () => $this->saver->saveObject('members', $record) // groups and active are kept
    );
}
```

`runAs()` puts the previous actor back afterwards, even when the save throws. Events fired inside it still name the member who started the work: the payload's `actor.initiator` is the approver, and the Activity Log shows the system acting for them.

Elevate only around the one write you have authorized yourself, never around a whole request handler. Code that runs as the system can change any field on any object.

## HTTP Requests

To call another service, use core's HTTP client and not `curl_*` or a client of your own:

```php
use TotalCMS\Support\HttpClientInterface;

public function boot(ExtensionContext $context): void
{
    $this->http = $context->get(HttpClientInterface::class);
}

private function lookUp(string $query): ?array
{
    $response = $this->http->request('GET', 'https://api.example.com/search?q=' . rawurlencode($query), [
        'headers' => ['Authorization: Bearer ' . $this->apiKey],
        'timeout' => 10,
    ]);

    return $response->isSuccess() ? $response->json() : null;
}
```

`request($method, $url, $options)` returns an `HttpResponse` with `statusCode`, `body`, `headers`, `json()` (null when the body is not JSON) and `isSuccess()` (a 2xx status). It throws a `RuntimeException` when the connection fails. The options are `headers` (a list of `"Name: value"` lines), `body`, `timeout` and `connect_timeout` in seconds, `follow_redirects`, `user_agent`, `sink` (a file path or stream to write the body to) and `max_bytes`.

Two reasons to use it: raw `curl_*` calls in your source are listed on the pre-enable review screen, and in your tests you can bind the interface to a fake so that no test reaches the network.

## Reading Collections

Core's reading services are yours to use from `boot()` onward, through `$context->get()`:

```php
use TotalCMS\Domain\Index\Data\RowQuery;
use TotalCMS\Domain\Index\Service\IndexReader;

$open = $context->get(IndexReader::class)->find('tickets', RowQuery::all()
    ->where('status', 'open')
    ->orderBy('created', desc: true)
    ->limit(20));
```

`IndexReader::find()` answers from the collection's index without reading all of it, so prefer it to `fetchIndex()` and a loop wherever a collection can grow. The query methods, and what can be filtered, are in [Finding Objects in an Index](docs/apis/php-api#finding-objects-in-an-index).

## Logging

Extensions can write to the shared `extensions.log` file (`tcms-data/.system/logs/extensions.log`) using the same logger Total CMS uses internally. Get it from the context with `$context->logger()` — it returns a `Psr\Log\LoggerInterface`.

```php
public function register(ExtensionContext $context): void
{
    $logger = $context->logger();

    $context->addEventListener('object.created', function (array $payload) use ($logger): void {
        $logger->info('[acme/starter] object.created', $payload);
    });
}

public function boot(ExtensionContext $context): void
{
    $context->logger()->debug('[acme/starter] booted');
}
```

PSR-3 levels are available: `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency`. Pass a context array as the second argument for structured fields — Monolog appends them to the formatted line.

Logger access is not a separate capability — `$context->logger()` is always available, in both `register()` and `boot()`.

Prefix log messages with your extension id (e.g. `[acme/starter]`) so multi-extension logs stay readable. All extensions share the `extensions` channel and the same rotating log file.

## MCP Prompts

Register prompts that the MCP server exposes to AI agents via `prompts/list` and `prompts/get`. Use when the extension ships prompts as PHP code rather than relying on operator-authored objects in the `mcp-prompt` collection.

```php
use Mcp\Schema\Content\PromptMessage;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Enum\Role;
use Mcp\Schema\Prompt;

public function register(ExtensionContext $context): void
{
    $context->registerMcpPrompt(
        new Prompt(
            name: 'acme_audit_links',
            description: 'Audit broken links on any page.',
            arguments: [
                new \Mcp\Schema\PromptArgument('url', 'The URL to audit', required: true),
            ],
        ),
        handler: fn (array $arguments = []): array => [
            new PromptMessage(
                Role::User,
                new TextContent('Check all links on: ' . ($arguments['url'] ?? '')),
            ),
        ],
        access: 'admin',
    );
}
```

**Capability:** `mcp:prompts`

**Access:** The optional third argument `$access` sets visibility — `'admin'` (default), `'authenticated'`, or `'public'`. The default keeps prompts private to admin-persona callers. Choose `'public'` only when the prompt body contains no site-private data.

**Collision policy:** If a prompt name collides with a collection-stored prompt, the collection-stored version wins — the extension's prompt is logged and skipped.

## Search Providers

Register a custom search provider that replaces or supplements T3's built-in text search. The provider handles indexing (on object create/update/delete events) and querying (from MCP search tools, future REST endpoints, or site-wide search).

```php
use TotalCMS\Domain\Search\Service\SearchProvider;
use TotalCMS\Domain\Search\Data\SearchQuery;
use TotalCMS\Domain\Search\Data\SearchResult;

class MySearchProvider implements SearchProvider
{
    public function id(): string { return 'my-search'; }
    public function label(): string { return 'My Search'; }

    public function search(SearchQuery $query): array
    {
        // Query your search backend, return list<SearchResult>
        return [];
    }

    public function index(string $collection, string $id, array $data): void
    {
        // Index one object in your backend
    }

    public function delete(string $collection, string $id): void
    {
        // Remove one object from your backend
    }

    public function isAvailable(): bool
    {
        // Fast health check — cache with short TTL (on the hot path)
        return true;
    }
}
```

```php
public function register(ExtensionContext $context): void
{
    $context->registerSearchProvider(new MySearchProvider());
}
```

**Capability:** `mcp:search`

Provider ids must be unique across all extensions + the built-in `text` provider. The registrar logs and skips collisions during boot. When `isAvailable()` returns false, SearchService silently falls back to text search. Throwing from `search()` also triggers the fallback. Throwing from `index()` or `delete()` enqueues a retry job.

See the bundled [Algolia Search extension](docs/extensions/algolia-search) for a complete working example.

## Image Filters

Register a photo filter that ImageWorks users pick with `filt`, in templates, presets and the admin ImageWorks tool. A filter is a recipe (an array) or a class.

```php
use Intervention\Image\Interfaces\ImageInterface;
use TotalCMS\Domain\ImageWorks\Contract\ImageFilter;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext;

public function register(ExtensionContext $context): void
{
    // A recipe: same format as imageworks.filters in tcms.php
    $context->addImageFilter('acme-noir', [
        'label' => 'Acme Noir',
        'steps' => [
            ['grayscale', 1],
            ['contrast', 1.25],
            ['vignette', 0.4],
        ],
    ]);

    // A class, for anything a recipe cannot do. The third argument is the admin group
    $context->addImageFilter('acme-grain', new GrainFilter(), 'effect');
}

final class GrainFilter implements ImageFilter
{
    public function label(): string { return 'Acme Grain'; }

    public function apply(ImageInterface $image, FilterContext $context): ImageInterface
    {
        // $context->driver is 'gd' or 'imagick'; $context->palette is the image's hex colors
        return $image;
    }

    public function version(): string { return '1'; }
}
```

**Capability:** `imageworks:filters` ("Image Filters")

- **The vendor prefix.** The name must start with the extension's vendor and a hyphen: `acme/photo-pack` may register `acme-noir`, never `noir`. Core filter names never contain a hyphen, so an extension can never replace a built-in. When one vendor's name is a prefix of another's, the longer vendor keeps its own: with `acme-labs/pack` installed, `acme/photo-pack` cannot register `acme-labs-noir`. A name without the prefix, a duplicate, or an invalid recipe is refused and logged, and the rest of the extension still loads.
- **Recipes** use the step reference in [ImageWorks](docs/twig/imageworks#your-own-filters). Their cache key follows the steps, so editing one re-renders automatically.
- **Classes** implement `ImageFilter`: `label()`, `apply(ImageInterface $image, FilterContext $context)` and `version()`. Work on both GD and Imagick, keep the alpha channel, and return the image. `version()` is part of the cache key: change it whenever the output changes, or visitors keep getting files rendered by the old look. Your `label()`, `apply()` and `version()` run under the extension guard, like your Twig functions and event listeners: a throw is logged against your extension and counts toward [auto-quarantine](docs/extensions/safety). A filter that throws is skipped and the image renders as it was before your filter ran, even if `apply()` changed it first. A throwing `label()` shows the filter's name in the admin, and a throwing `version()` keys the render under `err`. Class filters are not held to the `filterMaxPixels` limit; they own their cost.
- **Strength** (`filtamt`) is applied by ImageWorks around your filter. Do not implement it.
- **The image is an Intervention Image 4 object** since Total CMS 3.7. A class filter written for 3.6 needs its two imports changed before it loads at all, and then fails when it calls a method version 4 renamed. ImageWorks then serves the image without your filter and logs the error. See [Moving a filter to Intervention Image 4](#moving-a-filter-to-intervention-image-4).
- **In the admin**, your looks and duotones get their own row in the ImageWorks tool's filter strip, titled with your extension's `name` from `extension.json`. They are still picked one at a time along with the core looks. Your `effect` filters join the Extras row, where they stack on top of a look.
- An admin can switch the **Image Filters** capability off. The extension's filters are then unregistered, and their names drop out of URLs silently, serving the unfiltered image.

### Moving a filter to Intervention Image 4

Total CMS 3.7 changed two things for a class filter: where its two classes live, and the image library. A recipe filter needs no change.

**The classes moved.** Change the imports:

| Total CMS 3.6 | Total CMS 3.7 |
|---|---|
| `TotalCMS\Domain\ImageWorks\Filter\ImageFilter` | `TotalCMS\Domain\ImageWorks\Contract\ImageFilter` |
| `TotalCMS\Domain\ImageWorks\Filter\FilterContext` | `TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext` |

A filter that still names the old interface does not load on 3.7. PHP reports the interface as not found, the whole extension is skipped, and the error is logged.

**The image library moved from Intervention Image 3 to 4.** A class filter needs a change only if `apply()` calls a method from this table:

| Intervention Image 3 | Intervention Image 4 |
|---|---|
| `$image->greyscale()` | `$image->grayscale()` |
| `$image->place($other, $position, $x, $y, $opacity)` | `$image->insert($other, $x, $y, $position, $opacity / 100)` |
| `$image->pickColor($x, $y)` | `$image->colorAt($x, $y)` |
| `$image->toPng()`, `toJpeg()`, `toWebp()` and the others | `$image->encodeUsingFormat(Format::PNG)` |
| `$image->rotate($angle)` turns counter-clockwise | turns clockwise: pass `-$angle` to keep the old direction |
| `new Color($r, $g, $b, $alpha)` with alpha 0 to 255 | alpha 0 to 1 |
| `$image->drawRectangle($x, $y, fn ($r) => …)` | `$image->drawRectangle(fn ($r) => $r->at($x, $y)…)` |
| `$font->setAlignment()`, `setValignment()` | `setAlignmentHorizontal()`, `setAlignmentVertical()` |

Two of these fail silently. An opacity or an alpha on the old scale is accepted and draws the wrong thing, and a rotation turns the other way. Check them by looking at the result.

A filter that reads and writes pixels through `$image->core()->native()` (the GD image or the Imagick object) needs no change.

Change `version()` when you update the filter, so images cached with the old one are rendered again.

To support both 3.6 and 3.7 from one release, import the 3.7 names, give them to 3.6 before your filter class is loaded, and test for the new method in `apply()` (`method_exists($image, 'grayscale')`):

```php
use TotalCMS\Domain\ImageWorks\Contract\ImageFilter;
use TotalCMS\Domain\ImageWorks\Filter\Data\FilterContext;

// At the top of register(), before the filter class is named.
if (!interface_exists(ImageFilter::class)) {
	class_alias('TotalCMS\\Domain\\ImageWorks\\Filter\\ImageFilter', ImageFilter::class);
	class_alias('TotalCMS\\Domain\\ImageWorks\\Filter\\FilterContext', FilterContext::class);
}
```

## Commerce

On a site with [Commerce](docs/commerce/overview), an extension can add a way to pay, set a price that depends on the buyer, refuse a checkout, add a place to keep a product's download, and write its own data on an order:

```php
$context->addPaymentProvider($provider);
$context->addPriceResolver($resolver, priority: 10);
$context->addCheckoutValidator($validator);
$context->addDownloadSource($source);
$context->addOrderBuildingListener($listener);
```

Each is described, with examples, in [Commerce Events and Extensions](docs/commerce/events-and-extensions). They show in the extension's permissions as **Payment Provider**, **Checkout Validator**, **Download Source** and **Commerce Pricing**.

## Agent Skill

An extension can teach coding agents how to use it. Ship a `skill/` directory next to `extension.json`, in the layout the core skill uses:

```
acme/seo-pro/
    extension.json
    Extension.php
    skill/
        SKILL.md            # frontmatter (name, description) + the instructions
        references/         # optional supporting files
            twig.md
```

While the extension is enabled, `tcms skill:install` copies that directory to `.claude/skills/{vendor}-{name}/` in the project, next to the core skill in `.claude/skills/totalcms/`. Claude Code and other agents that read `.claude/skills/` then pick it up by its `description` line, the same way they pick up the core one. Enabling or disabling the extension in the admin or CLI installs or removes the folder at once; on a Composer install the plugin's post-update `skill:install` refreshes it with every `composer update`, and `skill:install --check` reports it stale exactly as it reports the core skill.

The copy is stamped with a fingerprint of your source and with the extension id, so a later sync knows which folders are its own: a folder in `.claude/skills/` that the sync did not write — the operator's own skill, say, that happens to share the name — is never overwritten or removed.

Write `SKILL.md` the way the core one is written: what the extension adds (Twig functions, CLI commands, settings, schemas), when to reach for each, and the mistakes an agent is likely to make. Paths such as `vendor/bin/tcms` are rewritten for zip installs on copy, so write for the Composer layout. There is no capability to declare and no permission toggle: the skill is text the agent reads, not code that runs. It is, though, instructions to an agent, which is why the [pre-enable review](docs/extensions/safety#the-pre-enable-review) shows the full `SKILL.md` to the operator before they consent — write it to be read by them too.

