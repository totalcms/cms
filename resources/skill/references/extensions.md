# Building an extension

> Full reference: `vendor/totalcms/cms/resources/docs/extensions/` —
> `overview.md` (lifecycle), `manifest.md`, `extension-points.md` (every hook),
> `events.md`, `schemas.md`, `safety.md`, `cli.md`, `guidelines.md` (the rules
> for a listed extension, summarized under Guidelines below). The
> [extension-starter](https://github.com/totalcms/extension-starter) repo
> demonstrates every extension point and is the right thing to copy.

An extension lives at `tcms-data/extensions/{vendor}/{name}/` (or, on a
Composer install, is a `composer require`d package of type
`totalcms-extension`, loaded from `vendor/`) with a
`manifest.json` and a class exposing `register(ExtensionContext $context)`
(during container build) and `boot(ExtensionContext $context)` (after routes
load). It never touches the container directly — everything goes through
`$context->add*()` / `register*()` methods. What it registers is detected
afterwards and becomes a per-capability permission the operator can switch
off, so register everything in `register()`.
An operator installs a third-party extension by dropping its zip on the Extensions page (it uploads at once and lands disabled; the review page comes first only when there is a `reviewNote`, an agent skill, a sensitive capability or a scan finding) or with `tcms extension:install`; build that zip with `tcms extension:package` from the extension directory.

An extension can ship a skill of its own: a `skill/` directory beside the
manifest (`SKILL.md` + optional `references/`), installed to
`.claude/skills/{vendor}-{name}/` while the extension is enabled and refreshed
by `tcms skill:install`. Write it the way this skill is written — what the
extension adds and when to use each piece — for an agent that has never seen
the extension. The operator reads it on the pre-enable review screen.

## Where does a thing go?

The most common design mistake in a first extension is putting everything in
settings. Four homes, chosen by the nature of the data:

| Put it in… | When it is… | Examples |
|---|---|---|
| **Settings** — `settings_schema` in the manifest, read with `$context->setting('key')` | configuration read at boot, changed rarely, no screen of its own | API keys, toggles, defaults, a webhook URL |
| **An admin page** — `addAdminNavItem()` + `addAdminRoutes()` | operational or per-item work needing its own tables, forms or actions | a report, a review queue, a sync log with retry |
| **A dashboard widget** — `addDashboardWidget()` | a read-only glance at status | a score, a count, last run time |
| **A collection** — `installCollection()` on a built-in schema, or on the extension's own (`schemas/` or `installSchema()`, Pro and above) | content editors manage, or records that accumulate | redirects, testimonials, submissions, audit entries |

Tests: would an operator set it once and forget it? Setting. Does it have a
lifecycle, a list, or a history? Not a setting — a page over a collection.
Settings are one JSON file per extension rendered as one form; a growing
list there becomes unmanageable fast. The three surfaces combine: credentials
in settings, history on a page, last failure as a widget.

The settings schema uses the same `type` + `field` property format as
collection schemas, so `references/data-model.md`'s modelling rules apply —
a `toggle` for a flag, a `select` for a fixed choice, a `secret` for a key.

## Guidelines

`guidelines.md` holds the rules for an extension sold in the Total CMS
marketplace or listed on totalcms.co. Write every extension to them, listed or
not: the developer may list it later, and the rules are what make an extension
safe to install. Read the page before designing an extension's data or
licensing. When the user asks for something a rule forbids, name the rule and
say the extension could not be listed that way, then let them decide. The first
two below are the exception: never write that code, for any extension.

- **Never get around an edition gate.** No calling gated core internals, no
  patching or skipping edition checks, no storing records outside collections
  so the extension can run without custom schemas. Set `min_edition` to what
  the extension needs.
- **Never touch Total CMS licensing.** Do not read, change, cache or forge
  license data, entitlements or trials, and do not hide the unlicensed notice.
  A paid marketplace extension uses `entitlement` and `$context->licensed()`.
  On a site whose license says it has not bought the product, core shows a
  dismissible notice (Extensions page, the extension's settings page, a
  dashboard count) and refuses to install a different version; the extension
  keeps running. An offline or unreachable license never counts as unlicensed.
- **Records go in collections.** A record is anything the owner sees as a list
  of items: subscribers, members, bookings, submissions, issues. Use a built-in
  schema when one fits (works in every edition). Records that need their own
  fields need the extension's own schema, which loads on Pro and above, so set
  `"min_edition": "pro"`. `$context->storage()` is only for what the extension
  needs to run: state, queues, counters, rate limits, caches.
- **Keep data where the owner can find and keep it.** Everything under
  `tcms-data`. List the collections, schemas and storage files the extension
  creates in its README. Give an export for anything personal. Leave the data
  in place when the extension is removed, and document how to delete it.
- **Name every outside service** the extension contacts, and why, in the README
  and `reviewNote`. Services the customer pays for use the customer's own API
  key, in a `secret` setting. No visitor tracking unless the owner switches it
  on. Never put a secret in a log, a frontend asset, a public route or an MCP
  result.
- **Use `ExtensionContext` and the documented services only.** Core classes the
  docs do not show can change in any release. Never edit core files. Prefix
  every registered name with the vendor: `acme_title` (Twig), `acme:sync`
  (CLI), `acme-noir` (image filter), `acme_search` (MCP tool), `acme://` (MCP
  resource).
- **Ship all the code in the release.** No PHP downloaded and run at runtime, no
  self-updating, no obfuscated or encoded code. A new version is a new release.
- **Routes.** Admin pages on admin routes. A public route only for what must
  work without credentials (webhooks, embeds): validate its input, verify
  webhook signatures, return no other site data. Escape every outside value in
  Twig with `| e`; autoescaping is off.
- **Stay on your own pages in the admin.** Do not hide, restyle or rearrange
  core screens or another extension's pages; admin assets load on every admin
  page, so scope the CSS and JS. No ads, upsells or nag notices outside the
  extension's own pages, settings and widgets.
- **Skill and MCP text describes the extension and nothing else.** No
  instructions to install other products, change unrelated files or settings,
  or send data anywhere. A tool's description says what it writes, deletes or
  sends out. A writing tool declares `readOnlyHint: false` (and
  `destructiveHint: true` when it deletes); a tool with no annotations counts
  as read-only.
- **Wording.** Describe edition support as "Works in every Total CMS edition."
  or "Requires Total CMS Pro.", then "With Pro, …" for what Pro adds. Never
  write "even without Pro", "skip the upgrade" or a price comparison against an
  edition, in a README, a listing or marketing copy. Name the product "Lingo
  for Total CMS", not "Total CMS Lingo", and keep edition names (Lite,
  Standard, Pro, Enterprise) out of the product's name.
- **Releases.** Accurate `requires`, `min_edition` and `entitlement`; semantic
  versions; a changelog entry for each release; a support contact.

## Extension points (all via `ExtensionContext`)

Twig functions / filters / globals · CLI commands · API, admin and public
routes · admin nav items · dashboard widgets · custom field types · event
listeners · automations · page middleware · form actions · admin and
frontend assets · container definitions · schemas · MCP tools, resources
and prompts · search providers · ImageWorks filters · file storage · logging.

Rules that bite:

- **Image filters.** `$context->addImageFilter('acme-noir', $recipeOrImageFilter)`:
  the name must start with the vendor and a hyphen (`acme/photo-pack` →
  `acme-…`), else it is refused and logged. A class implements
  `ImageFilter` (`label()`, `apply()`, `version()`); bump `version()` when
  output changes, it is in the cache key. All three run under the extension
  guard (a throw counts toward quarantine; a failed `apply()` leaves the image
  as it was). A longer vendor keeps its prefix: `acme` cannot register
  `acme-labs-…` while `acme-labs` is installed. Capability `imageworks:filters`.
- **Settings read their schema defaults.** `$context->setting('width')` gives
  the saved value, else the `default` in the settings schema, else the second
  argument. Do not repeat a schema default in code.
- **Own classes load from the manifest.** `"autoload": {"psr-4": {"Acme\\SeoPro\\": "src/"}}`
  (one folder, or a list of folders) in `extension.json`, the block `composer.json` carries; no `require_once`
  list and no `vendor/autoload.php` for the extension's own classes. A folder
  outside the extension, or a namespace under `TotalCMS\`, stops it loading.
- **Namespaces.** Never `TotalCMS\` (core) and never `TotalCMSExt\` (Total
  CMS's own extensions, vendor `totalcms` only): an entry class or `autoload`
  namespace in either stops the extension loading, and a service id in either
  is skipped. Use the vendor's name, and rename it in any copied extension.
- **Own collection.** `$context->installCollection([...])` in `boot()`, after
  `installSchema()`: creates it once, leaves an existing one as its owner has
  it, throws when the id is taken on another schema or stored in another
  `format` than the one named. Returns a `CollectionInstall` (`Created`,
  `Existing`, `Skipped`; `->created()`, `->available()`), not a bool. Never drive
  `CollectionSaver` from an extension.
- **Run later.** `$context->queueAutomation('id', args: [...])` queues a run of
  the extension's own automation for the next tick. Do not write to the
  automation queue directly.
- **Services are built on first use**, in production as in dev. A factory
  given to `addContainerDefinition()` must not be relied on to run during
  `register()`: nothing that has to happen at boot belongs in a constructor.
- **Look up objects with `IndexReader::find()`**, not `fetchIndex()` and a
  loop: `find('orders', RowQuery::all()->where('status', 'paid')->orderBy('created', desc: true)->limit(20))`
  returns a `RowResult` (`rows`, `total`). `RowQuery` and `RowResult` are in
  `TotalCMS\Domain\Index\Data`. Supported: `all()`, `where()` (`=`, `!=`,
  `<`, `<=`, `>`, `>=`, `in`, `prefix`), `orderBy()`, `limit()`, `holding()`.
  Index properties only; text is compared by case.
- **Amounts in PHP** go through `TotalCMS\Domain\Money\MoneyFormatter::format(Money, ?locale)`.
- **A service that logs** takes `$context->logger()` in its factory; the
  container has no `LoggerInterface`.
- **HTTP calls** go through `TotalCMS\Support\HttpClientInterface`
  (`$context->get()` in `boot()`), not `curl_*`: tests can fake it, and raw
  curl is listed on the pre-enable review.
- **Twig collision protection.** An extension cannot override a core Twig
  function or filter; namespace yours (`acme_price`, not `price`).
- **CLI names cannot shadow built-ins.**
- **Event listeners run in try/catch** — a broken listener logs and is
  skipped; it cannot break the save. `object.created`/`updated` are
  suppressed during imports; subscribe to `import.*` for those.
- **Fault isolation.** A throwing `register()` or `boot()` quarantines the
  extension. Check `extension:list` and the admin Extensions page for errors.
- **Safety review.** Sideloaded code containing high-risk patterns is
  disabled until the operator reviews it; a new capability added in an
  update arrives switched **off**. Do not design around either.
- **Extend a core field, do not rebuild it.** A custom field type that adds to
  a core one (an image field with a capture button) subclasses it with
  `window.TotalCMS.extendFieldType()` instead of starting from `TotalField`.
- **MCP `outputSchema` is enforced.** A tool result that does not match it
  reaches the client as a tool error; return `new \stdClass()`, not `[]`, for
  an empty object.
- **Edition gating is route-level.** If a core route your extension calls is
  refused, check the edition before debugging.

## Workflow

```bash
vendor/bin/tcms extension:list                 # discovered, enabled, errors
vendor/bin/tcms extension:enable acme/thing
vendor/bin/tcms cache:clear                    # after changing manifest or registrations
```

Schemas an extension ships should follow `references/data-model.md`:
descriptive help on every property (agents read it through MCP), and
`schema:lint --strict` clean.
