# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

Total CMS is a modern PHP-based Content Management System using flat-file JSON storage. Built with Slim 4 framework, it provides a RESTful API with Twig templating and a comprehensive admin interface. The product is in production with 200+ sites. Version 3.5 (shipped 2026-08-26) added the CLI, extension system, event system, Composer distribution, Site Builder, public registration, platform-installation flow, built-in MCP server, and Automations. Active development is on `develop` toward 3.6.

### Related Projects
- **Total CMS License API** ([totalcms/license.totalcms.co](https://github.com/totalcms/license.totalcms.co)): License validation and trial management with similar Slim 4 architecture
- **Total CMS 3 Stacks**: Stacks plugin for the Stacks platform
- **Documentation Site** ([totalcms/docs.totalcms.co](https://github.com/totalcms/docs.totalcms.co)): Public docs at docs.totalcms.co (Astro Starlight). Source of truth is `/resources/docs/` in this repo; synced to the docs site via the build script
- **Marketing Site**: totalcms.co — built with Total CMS itself (Site Builder), so it doubles as the dogfood install (local: `~/Websites/totalcms.co`)
- **Extension Starter** ([totalcms/extension-starter](https://github.com/totalcms/extension-starter)): Template repo for building T3 extensions, demonstrates every extension point
- **Official Docs Connector**: `https://totalcms.co/mcp` — the marketing site's own MCP server serves the T3 documentation to AI agents (`docs_search`, `docs_get`, `docs_lookup`) via a private extension. Successor to the retired standalone mcp.totalcms.co app.
- **Project Repo** ([totalcms/totalcms-project](https://github.com/totalcms/totalcms-project)): Composer project template for installing T3 via `composer create-project`

### Planning, Audit, and Release Docs
Specs, plans, audits, and release write-ups live outside this repo, in the Obsidian `Total CMS` folder: `~/Library/Mobile Documents/iCloud~md~obsidian/Documents/KnowledgeBase/Total CMS/`. Read and write them there, and do not recreate these folders under `docs/`.

- **`planning/`**: specs and plans, one folder per target release (`3.6/`, `3.7/`, `3.8/`), plus `future/` (no release assigned) and `done/` (shipped). `planning/README.md` is the index.
- **`audits/`**: security and performance audits.
- **`releases/`**: release notes, blog posts, community posts, and newsletters for each version.

Older code comments cite `docs/planning/...`; those paths now mean the `planning/` folder above.

## Technology Stack

- **Backend**: PHP 8.4+, Slim 4, Twig 3, PHP-DI 7, PSR-7/PSR-15
- **Frontend**: ESBuild, Sass/SCSS, TypeScript/ES6+, HTMX 4.x, Node.js with pnpm via Vite+ (`vp`)
- **Rich Text**: Tiptap editor (replaced Froala)
- **Search**: `SearchProvider` abstraction — built-in `text` provider by default, optional Algolia (`algolia/algoliasearch-client-php`)
- **Testing**: Pest (PHP testing), PHPStan Level 8, PHP-CS-Fixer, PHPMD, Rector; Vitest + Oxlint for JS, both run through `vp`

## Common Development Commands

### Build and Development

You do not need to worry about frontend asset building (primary development command).
There is a watch script in dev that will autobuild all front end assets and
rebuild the bundle integrity manifest (`resources/bundle`) on every change.

```bash
# Development with file watching (typically runs in background)
bin/watch.sh

# Full application build (manual release builds only)
composer run build

# JS toolchain: Vite+ (`vp`, install with `curl -fsSL https://vite.plus | bash`)
# fronts pnpm (pinned in package.json#devEngines), Vitest and Oxlint. The
# esbuild build itself is unchanged — vp only replaced Yarn and the test/lint
# runners. There is no yarn.lock any more; pnpm-lock.yaml is the lockfile.
vp install            # dependencies (bin/build-assets.sh runs this)
vp run test:js        # Vitest, ~5s
vp run lint:js        # Oxlint over javascript/, warnings fail (.oxlintrc.json)
vp run lint:js:fix    # Oxlint safe auto-fixes; also part of `composer run clean`

# Create distribution bundle (manual release builds only)
composer run bundle
```

### Code Quality and Testing
```bash
# Static analysis (PHPStan Level 8)
composer run stan

# Code style checking and fixing
composer run cs
composer run cs:fix

# Run tests — bin/runtests.sh is the normal entry point.
# No args: every check CI runs (~85s): dependencies vs. what CI resolves,
# composer validate, bundle:check, stan, md, docs:validate, JS lint, JS tests
# with the coverage gate, PHP tests, golden snapshots. The quick gates run
# first; dependencies, md, docs and the JS checks then run in the background
# (at low priority) beside the PHP suite and report after it. -v runs them in order.
# With a filter: ONLY the matching PHP tests, for a fast edit-run loop.
# composer.lock is gitignored, so CI installs the newest versions composer.json
# allows; the Dependencies step fails when vendor/ is behind (a newer PHPStan
# once failed CI on code that was clean locally) — run `composer update`.
bin/runtests.sh                          # everything; skipped when nothing changed since it last passed
bin/runtests.sh --affected               # only the PHP tests that run the files changed since then
bin/runtests.sh SomeTest                 # tests matching a name
bin/runtests.sh tests/Feature/Foo.php    # a single file (one process, no parallel start-up) or directory
bin/runtests.sh --map                    # rebuild the test map --affected reads
bin/runtests.sh --force                  # run the battery even if nothing changed
bin/runtests.sh --lint                   # also run phplint (~36s)
bin/runtests.sh --serial                 # PHP suite serially, as each CI shard runs it (~11 min)

# The underlying Composer scripts, if you need one directly:
composer run test                                # serial, ~11 min
composer run test:parallel                       # parallel, ~85s (~77s on the RAM disk)
composer run test:parallel -- --filter=SomeTest  # parallel + filter
composer run test:all:parallel                   # stan + docs + PHP + JS
composer run test:arch                           # architecture rules (tests/Arch, ~15s)
composer run test:mutate                         # mutation scores of 7 critical classes (~90s, needs pcov)
composer run test:shards                         # re-time tests/.pest/shards.json (serial, ~11 min)
composer run test:solo -- tests/Unit/FooTest.php # one file in one process, in its own sandbox
composer run test:ramdisk                        # macOS: mount the tests' RAM disk (bin/runtests.sh does it for you)
composer run test:ramdisk:eject                  # put the sandboxes back in the system temp folder

# Verify the bundle integrity manifest is current (~0.3s).
# Run this after editing anything under config/, resources/templates/,
# or the covered src/ files — a stale manifest breaks writes at runtime
# with 400 "installation has been corrupted", and the test suite does NOT
# catch it. See "Bundle integrity" under Testing Best Practices.
# `bin/watch.sh` rebuilds it for you while it is running; this is the check
# for when it was not.
composer run bundle:check

# Run all quality checks
composer run test:all
```

`composer.json` defines ~40 scripts; the others worth knowing are `quality` /
`quality:full`, `docs:validate`, `rector` / `rector:fix`, and `mcp:inspect`.

### Mess detection (PHPMD)

`composer run md` runs PHPMD 3 over `src/` and `config/` with `phpmd.yml` and
reports only violations **not in `phpmd.baseline.xml`** — the baseline holds the
structural debt accepted when the gate was set up (large methods, high
coupling, etc.), keyed by rule + file + method so line edits do not disturb it.
It is part of `bin/runtests.sh` and `test:build`, so a new over-complex method,
unused variable or superglobal fails CI. When you refactor something that is in
the baseline, delete its `<violation>` line from `phpmd.baseline.xml` by hand and
run `composer run md` — a still-needed entry resurfaces as a violation. Do NOT run
`composer run md:baseline`: under PHPMD 3.0.0 `--update-baseline` keeps only the
violations it reports, which are the ones the baseline does not cover, so it
empties the file (verified 2026-10-17, with and without the PDepend cache). Prefer a `@SuppressWarnings("PHPMD.Rule")`
docblock with a reason over a baseline entry for anything deliberate.
`pdepend.yml.dist` runs PDepend with its cache in memory: the on-disk cache in
`~/.cache/pdepend` has produced both phantom violations and (2026-10-17) a clean
local run for code CI then failed, so the local gate now always recomputes.

## Architecture Overview

### Directory Structure
- **`/src/Action/`** - HTTP action handlers organized by domain (Admin, Auth, Collection, Extension, Upload, etc.)
- **`/src/Domain/`** - Business logic layer with services, repositories, and data objects
  - **`/src/Domain/Extension/`** - Extension system: discovery, lifecycle, permissions, settings, route collection
  - **`/src/Domain/Event/`** - Core event dispatcher (used by extensions and internal services)
  - **`/src/Domain/Automation/`** - Automations: schedule/webhook/event triggers, queue, runner, state store
  - **`/src/Domain/DataView/`** - Data Views: saved cross-collection queries (Pro+ edition feature)
  - **`/src/Domain/Search/`** - Search provider abstraction, indexing jobs, reindex listeners
  - **`/src/Domain/XmlRpc/`** - WordPress-compatible XML-RPC publishing endpoint (off by default)
  - **`/src/Domain/JumpStart/`** - JumpStart data import/export system
  - **`/src/Domain/Import/`** - CMS import systems (Alloy, Total CMS 1, Wordpress, CSV, JSON, RSS, URL)
  - **`/src/Domain/Factory/`** - Factory system for generating test data using Faker
  - **`/src/Domain/ImageWorks/`** - Image processing with watermarking, font management, and caching
  - **`/src/Domain/Twig/`** - Twig templating system with adapters, extensions, and custom functions
  - **`/src/Domain/Mailer/`** - Transactional + bulk mailer (bulk is edition-gated)
  - **`/src/Domain/AccessGroup/`** + **`/src/Domain/ApiKey/`** + **`/src/Domain/OAuth/`** - Authorization credentials and grouping
  - **`/src/Domain/Sync/`** - `tcms push` / `tcms pull` collection sync (6-collection allowlist)
  - **`/src/Domain/Visualizer/`** - Collection + object relationship diagrams (Mermaid)
  - *(53 domains total — the above are the high-traffic ones; browse `src/Domain/` for the rest)*
- **`/src/CLI/`** - Symfony Console CLI application and commands
- **`/src/Middleware/`** - HTTP middleware for auth, CORS, licensing, edition gating, validation
- **`/src/Renderer/`** - Response rendering (JSON, XML, Twig, Raw)
- **`/src/Infrastructure/`** - Framework wiring, diagnostics, server checks
- **`/src/Composer/`** - Composer plugin (ships the agent skill, install hooks)
- **`/src/Handler/`**, **`/src/Support/`**, **`/src/Traits/`**, **`/src/Transformer/`** - Cross-cutting helpers
- **`/src/Utils/`** - Utility classes for file handling, image processing, QR codes
- **`/config/`** - Hierarchical PHP configuration and route definitions
- **`/tcms-data/`** - JSON-based flat-file storage for collections
- **`/tcms-data/extensions/`** - Third-party extensions installed as `{vendor}/{name}/`
- **`/resources/schemas/`** - JSON schemas for data validation
- **`/resources/templates/`** - Twig templates for admin interface
- **`/resources/docs/`** - Documentation files (source of truth for docs.totalcms.co)
- **`/resources/fonts/`** - Centralized font storage (default: RobotoRegular.ttf)
- **`/tests/test-data/`** - Test datasets for integration testing
- **`/tests/fixtures/extensions/`** - Test extension fixtures (must be committed to git)

### Design Patterns
- **Domain-Driven Design**: Clear separation between Actions, Domain services, and Data layers
- **Domain layout**: a domain keeps its classes in `Data/`, `Repository/` and `Service/` (and `Listener/`, `Exception/`, `Contract/` where it has them). Enums and value objects are `Data`. A domain too big for that (Commerce, 143 classes), or one whose classes fall into clear groups (Package), is split into features, each laid out the same way one level down: `Commerce/Order/{Data,Repository,Service}`, `Commerce/Payment/…`, `Commerce/Store/…`. Beside the features sit `Commerce/Contract` (only the interfaces an extension implements) and `Commerce/Exception`. No loose `Service/` or `Data/` at the top of such a domain: a class that fits no feature means a feature is missing. `tests/Unit/Domain/FeatureLayoutTest.php` holds each such domain to this (Commerce, Package, Auth, ImageWorks, Mcp; Mcp also has `Handler/` for what the SDK calls, and files its tools by who they are for: `Tool/Admin`, `Tool/Content`, `Tool/Discovery`); `tests/Unit/CodeReferencesTest.php` fails when a class named in a test import, the docs, the skill, a template or `composer.json` does not exist, which is what a move leaves behind
- **Repository Pattern**: Data access abstraction with JSON storage
- **Dependency Injection**: PHP-DI container with interface-based design
- **Middleware Pipeline**: Authentication, CORS, license validation, request transformation
- **HTMX Integration**: Server-rendered partial HTML responses for interactive UI without heavy JS

## Key Features

- **Collection System**: 59 reserved schemas (`SchemaData::RESERVED_SCHEMAS` — blog, image, gallery, builder-page, automations, reviews, comments, mcp-*, etc.) plus user-defined custom schemas, all stored as JSON files
- **Collection Reports**: Reporting API and admin utility for collection data
- **Data Views**: Saved, filtered, dependency-resolved views across collections, rebuilt on a schedule. Pro+ edition feature with its own access middleware; exposed to MCP via `list_views` / `get_view` / `query_view` / `describe_view`
- **Search**: Pluggable `SearchProvider` abstraction (built-in `text` by default, Algolia optional), with index jobs and event listeners; `tcms search:reindex` rebuilds
- **XML-RPC Publishing**: WordPress-compatible endpoint so MarsEdit/Byword/Ulysses can publish into T3. **Off by default** — gated behind `$settings['xmlrpc']`
- **Data Visualizers**: Admin relationship diagrams — collection ERD and object flowchart, both Mermaid, sharing one `RelationshipAnalyzer`
- **Site Builder**: Dynamic page router serving `builder-pages` collection objects at configurable URL patterns, with starter scaffolding, template designer, and optional Vite frontend pipeline
- **Setup Wizard**: First-run web wizard (welcome → environment → data-path → account → license → server-config → complete) for operator onboarding, with auto-login on account creation
- **Public Registration**: `/admin/register/{collection}` endpoint with opt-in allow-list for self-signup forms; auto-logs the new user in via `SessionLogin`
- **Load More System**: Frontend pagination with `loadMoreButton` for progressive content loading
- **Template Designer**: `{% templatedesigner %}` Twig tag for inline template definition synced to local + production servers (complements Load More)
- **Twig Playground**: Admin tool for testing and prototyping Twig templates with autosave
- **RSS & Sitemap Builders**: User-facing utilities for generating RSS feeds and sitemaps from collections
- **JumpStart System**: Data import/export with streaming support for large datasets; also powers starter-kit content seeding
- **Import Systems**: Migration from other platforms (Total CMS 1, Alloy CMS, Wordpress, CSV, JSON, RSS, URL) via job queue
- **ImageWorks System**: Image processing with text/image watermarking, custom font support, EXIF metadata
- **Twig Integration**: Custom filters/functions, `{% cmsgrid %}` tag, markdown processing, barcode extension
- **Admin Interface**: Form builder with 20+ field types, JavaScript components
- **Passkey Authentication**: WebAuthn passkey support for passwordless admin login
- **Cache System**: Multi-backend caching with APCu-first priority (APCu -> Redis -> Memcached -> Filesystem)
- **CLI Tool (`tcms`)**: Symfony Console CLI for collections, schemas, objects, JumpStart, sync, updates, builder scaffolding, search reindexing, and extension management
- **Extension System**: Two-phase lifecycle (register → boot) for third-party extensions with capability-based permissions
- **Event System**: Synchronous event dispatcher with 22 core events (object/collection/schema/template/user CRUD, import.*, bulk.deleted, extension lifecycle, devmode, cache.cleared, access.denied, file.downloaded); every payload carries `actor`
- **Automations**: Schedule, webhook, and event-triggered automations with a job queue, run history, and guard rails; handlers are externalized code fields
- **Built-in MCP Server**: OAuth 2.1, schema/collection/data-view tools, read-only Site Builder template tools, resources, prompts, and search providers so AI agents can query the site directly
- **Composer Distribution**: Public Packagist distribution via `composer create-project totalcms/totalcms`
- **Build System**: ESBuild with code splitting

## Important Notes

- **Storage**: Flat-file JSON storage (no traditional database)
- **Caching**: Multi-backend Twig caching with APCu-first priority (APCu, Redis, Memcached, filesystem, OPcache)
- **Modern PHP**: Strict typing, PSR standards, PHP 8.4+ features
- **Distribution**: Public Packagist via `totalcms/cms` (the library). Installed with `composer create-project totalcms/totalcms` (the project skeleton)
- **Extensions**: Third-party extensions in `tcms-data/extensions/{vendor}/{name}/` with auto-detected capability permissions
- **Enhanced Libraries**: Custom couleur fork with OKLCH improvements ([joeworkman-forks/couleur](https://github.com/joeworkman-forks/couleur))
- **Memory Management**: Streaming patterns for large datasets (see `JumpStartData::streamJsonToFile()` for examples)
- **Emergency Cache**: `/api/emergency/cache/clear` and `/api/emergency/cache/clear-license` endpoints for customer self-service cache clearing (note the `/api` prefix — both are registered inside the `/api` group)
- **Logging**: Zip installs log to `tcms-data/.system/logs` (survives updates); Composer installs log to `projectRoot/logs`. Nine-file LogFile/LogChannel taxonomy.
- **Releases**: `bin/prepare-release.sh` builds the dist zip, registers the version with the license API, and uploads to S3 (`totalcms-archive/releases/`). Licensed downloads via `license.totalcms.co/version/download/{version|latest}`; public latest-zip via `license.totalcms.co/download/latest`.

## Security Architecture

- **Session Management**: Use `Odan\Session\PhpSession` instead of direct `$_SESSION` access
- **CSRF Protection**: `CSRFTokenManager` + `CSRFProtectionMiddleware` with token validation from POST/headers/query
- **HTML Sanitization**: `HTMLSanitizer` in `src/Utils/` handles XSS prevention, cast `preg_replace()` to `(string)` for PHPStan
- **SVG Sanitization**: `SvgData` automatically sanitizes SVG content using `enshrined/svg-sanitize`
- **CSP Middleware**: Content Security Policy headers
- **CORS**: Limited to specific routes
- **File Upload Validation**: Security validation on all file uploads
- **File Path Protection**: Prevention of path traversal attacks

## Code Style & Conventions

### Naming Conventions
- Use tabs for indentation (not spaces)
- Private/protected class properties and methods use camelCase
- Constructor property promotion with `private`/`protected` visibility
- Array type hints: `@param array<string,mixed> $data`
- Method return types always specified

### Handler Patterns
- Handlers contain minimal HTTP logic, delegate to Services
- Services contain business logic and orchestrate Repositories
- Repositories handle database/storage operations
- Proper HTTP status codes (400 for validation, 404 for not found, 500 for server errors)

### Service Patterns
- Constructor dependency injection for repositories and other services
- Business logic validation in services (not handlers)
- Comprehensive error handling with meaningful exception messages
- Return arrays or data objects, not HTTP responses

### PHPStan Level 8 Compliance
- **Type Safety**: All methods must have explicit return types
- **Null Handling**: Use proper null checks and casting, especially for `preg_replace()` which can return null
- **Array Types**: Use specific array type hints like `@param array<string,mixed> $data`
- **Property Annotations**: Use `@phpstan-ignore-next-line` sparingly for edge cases
- **Testing**: Always run `composer run stan` after making changes to maintain Level 8 compliance

### Development Session Guidelines
- **Code Style**: Only run `composer run cs:fix` when explicitly requested - avoid during development as it makes tracking changes difficult
- **Quality Checks**: Use `composer run stan` for type checking, avoid mass formatting changes
- **Code Reports**: Only run `bin/code-report.sh` when creating new builds, not during development sessions
- **Change Tracking**: Keep git diffs clean by focusing on specific files being worked on

### Testing Best Practices
- **Which tests to run, and when.** Waiting on test runs is most of an agent session's idle time, so:
  - While you work, run what your change touches: the test file you are writing (`bin/runtests.sh tests/Feature/FooTest.php`), or `bin/runtests.sh --affected` for everything the changed files reach. After a failure, re-run that one file, not the battery.
  - Run the full battery (`bin/runtests.sh`) **once**, when the work is done and before you report it. Start it in the background and write the changelog entry or the report while it runs.
  - Re-running the battery after a commit, a CHANGELOG line or any other Markdown edit costs nothing: it remembers the working copy it last passed on and stops at once. Do not pass `--force` to get around that unless something outside git changed (a `composer update`, a new PHP).
- **`--affected` reads `build/test-map.json`**: for each file in `src/`, the test files whose coverage ran any line of it. `bin/runtests.sh --map` builds it with one coverage run of the whole suite, with the kept sites switched off (`TCMS_TEST_KEEP_SITES=0`) so their setup is charged to every test that needs it. The first `--affected` run builds it for you. The comparison is against the tree the last green battery passed on (in `.git/tcms-tests-green`), else HEAD. It runs the whole suite when the map cannot answer: config/, schemas, templates, test helpers, Composer, or a `src/` file the map has never seen. When only JS changed it runs the JS tests; when only docs changed, it runs the docs tests and docs:validate. It cannot see code that tests run in a separate process (a `proc_open` of `tcms`), or code reached only through a cache another test filled, so the full battery at the end stays the gate. Rebuild the map when it warns that it is old.
- **Run tests via `bin/runtests.sh`** (or a Composer script) — never invoke `vendor/bin/pest` directly. Both set `apc.enable_cli`, which avoids MCP rate-limit flakiness. `bin/runtests.sh X` filters to matching PHP tests; with no argument it runs the full battery.
- **`bin/runtests.sh` runs on the PHP version CI pins** (`php-version` in `.github/workflows/build.yml`). If your default `php` is a different minor and Homebrew has `php@<that version>`, the script puts it first on PATH for the run and says so; without it, a filtered run warns and the full battery refuses. Two failures that only ever showed on CI were ordering differences between APFS and ext4 directory reads — both listers now sort, but a version gap hides the same class of thing.
- **Do not run two test batteries at once.** Parallel runs share one set of worker sandboxes, and a second run (or a `composer run test:clean`) mid-flight deletes the first run's sandboxes: symptoms are `SiteKey::get()` returning null, "Invalid password" on the first-login workflow, and phantom users in the auth index.
- **Parallel is the default and the suite is parallel-safe.** `--parallel` needs no flag from you — `test:parallel` is ~85s, ~77s with the RAM disk (it was ~40s before Commerce's ~1,200 feature tests). Each worker gets its own sandbox, `{base}/{TEST_TOKEN}/{tcms-data,cache,tmp}`, via `tests/worker-paths.php`, which `tests/bootstrap.php`, `tests/Pest.php` and `config/local.test.php` all read. `{base}` is in the system temp folder, one per checkout, not in the project: inside the project the editor's file watcher and macOS's file-event daemon reacted to every file a test wrote and took about two cores (114s inside against 101s outside, 2026-11-25). On macOS `{base}` is on a RAM disk at `/Volumes/tcms-tests`: about a third of the suite's CPU time was the kernel writing files (95-97s on disk against 81s, 2026-11-29). `bin/runtests.sh` mounts it when it is missing (~2s, once per restart; `bin/test-ramdisk.sh` does the work), and `TCMS_RAMDISK=0` keeps the sandboxes on disk. A single-file run (`test:solo`) uses `{base}/solo`. `TCMS_TEST_WORKERS_DIR` names another place, and wins over both. If you add a path that tests write to, route it through there too or workers will race. Delete every sandbox with `composer run test:clean`.
- **A feature test's setup is usually its cost, not its assertions.** `bootCommerceStore()` builds its store once per worker and copies the data folder back for later tests, and a file whose every test starts from the same stocked store (staff, customers, plans, a subscription already bought) uses `bootCommerceScene()` / `keepCommerceScene()` in `tests/Pest.php` the same way. Only the site's data is kept: config, providers, listeners and the session are set on every test. A test that depends on the session its setup left (a second checkout by the same buyer) cannot start from a copy. Any other file whose tests all start from the same data uses `bootKeptSite()` / `keepSite()` the same way (the query parity files, OwnedCollectionTest, CartServiceTest; 2026-11-29 they took the parallel run from 134s to 85s). Before converting a file, time it alone with `--log-junit`: when its fastest test costs about what its median does, setup is the cost; an empty test's setup is ~20ms. Saving a user with a plain password costs ~55 ms of hashing; pass `quickPasswordHash()`.
- **A global function declared in one `*Test.php` is invisible to another under `--parallel`** (the two files can land in different workers). Shared test helpers belong in `tests/Pest.php`.
- **Paratest gives each file to one worker, so a slow file sets the end of the run.** `AuthorizationMatrixTest` (20s) ran alone for the last 13s until it was split into three files sharing `tests/Security/AuthorizationMatrix.php`. After adding a heavy file, check per-file times with `composer run test:parallel -- --log-junit=…`.
- **`phpunit.xml` sets `resolveDependencies="false"`.** PHPUnit's `@depends` sorting grows with the square of the suite size and cost every worker ~5s before its first test. No test uses `depends`; if one ever needs it, expect startup to grow again.
- **Never let a test reach the network.** `tests/bootstrap.php` calls `ContainerFactory::override()` before any container is built, binding `HttpClientInterface` to `Tests\Fakes\OfflineHttpClient` (every request fails as if the network were down) and `LicenseValidator` to `Tests\Fakes\FakeLicenseValidator` (a valid Pro license). Binding them after the build, as `bootstrap()` in `tests/Pest.php` also does, is too late for services resolved while the app boots: until 2026-11-02 that let ~100 live requests per run through, to the license server among others. Anything going through that interface is covered; code that builds its own Guzzle client takes `Tests\Fakes\OfflineGuzzle::client()` — saving a Vimeo video URL used to make a live oEmbed call per test. Code that bypasses the interface still needs its own stub: `tests/Feature/SyncMediaFieldTest.php` used to download from picsum.photos through the `image` factory rule, and broke whenever that service did — e.g. `FakerPicsum::setHttpClient()`
- **Test memory limit**: `tests/bootstrap.php` sets it from `TCMS_TEST_MEMORY_LIMIT` (default `1G`). It runs after PHPUnit applies `phpunit.xml`'s `<ini>` block, so a plain `-d memory_limit=` on the command line is silently clobbered — use the env var. The coverage scripts set `4G`, without which the parallel run dies in paratest's `CoverageMerger` while merging per-worker data. A test that runs code calling `ini_set('memory_limit', …)` in-process must put the old value back in `afterEach` — `jobs:process` sets its `--memory` default of 512M that way, and before `JobsProcessCommandTest` restored it, CI's serial run (which, unlike the local parallel battery, keeps one process for all 12k tests) ran out of memory 500 files later (2026-10-17). The same goes for any process-global state: `session_save_path()`, `$_SERVER`, `ini_set()`.
- **Coverage: use `test:coverage:parallel`.** It passes and takes ~40s. Serial `test:coverage` has ~37 pre-existing failures (mostly 403s in `IndexQueryTest` and `Mcp/McpAuthPersonaGroupAccessTest`) that look like rate limiting during the much longer single-process run — unrelated to the memory limit, and not present in parallel.
- **CI runs the PHP suite in four shards**, one job each beside a `Checks` job (stan, md, docs, bundle, JS, arch), all from one matrix in `.github/workflows/build.yml`. `--shard=N/4` splits by the per-class times in `tests/.pest/shards.json`, which is committed. A file it has no time for still runs, in whichever shard it lands. Refresh the times with `composer run test:shards` after adding a heavy file, or when one shard runs much longer than the others. It must run serially: `--update-shards` under `--parallel` passes paratest's `--passthru-php` to a plain Pest process, which rejects it (Pest 5.3.7).
- **Architecture rules live in `tests/Arch/`, in their own `Arch` suite**, outside the default one: every rule parses all of `src/` and keeps it, about 1.2 GB for the four, so `composer run test:arch` runs them in their own process with a 2 GB limit (`bin/runtests.sh` includes it). `StrictTypesBaseline.php` lists the classes that predate `declare(strict_types=1)`: delete a line when you add strict types to that file, never add one.
- **Mutation testing (`composer run test:mutate`)** mutates Money, CidrMatcher, ClientIpResolver, CSRFTokenManager, AccessGuard and the table tax and shipping calculators against their own tests, and fails when a score drops below its `--min`. Run it after changing one of them; raise the floor when you kill more mutants. `--covered-only` is there because pcov never marks a class constant's line as run, so a constant's mutants show as uncovered even when a test would kill them. Most survivors left are equivalent (a second trim of input already trimmed, a guard repeated in a helper). Not on CI, which has no coverage driver.
- **Pest's test impact analysis (`--tia`) cannot run here**: it refuses any PHPUnit-class test, and ~590 of the files are (mostly `tests/Unit`). Even converted, `bootCommerceStore()` builds its store once per worker, so the installer's coverage would be charged to one test. `bin/runtests.sh --affected` is this repo's own version of it, built from a plain coverage run, and works with both kinds of test.
- **API Endpoint Testing**: Use `postJson()` instead of `post()` for JSON endpoints
- **Flexible Status Codes**: Use `toBeIn([200, 400, 404, 405])` instead of exact matches for better test framework compatibility
- **Framework Compatibility**: Follow existing working test patterns (e.g., `AuthTest.php`) for reliable results
- **Test Data**: Maintain comprehensive test datasets in `/tests/test-data/` for integration testing
- **Error Handling**: Test both success and failure scenarios with graceful error handling
- **Golden snapshots**: `tests/Feature/FormGoldenTest.php` pins the HTML of every form the factory builds against Pest snapshots in `tests/.pest/snapshots/`, which are **committed**. Pest never fails on a missing snapshot — it recreates it silently and marks the test incomplete, `--ci` included — so `bin/check-snapshots.php` fails when a snapshot is untracked or deleted-unstaged; it runs after the PHP tests in `bin/runtests.sh`, in `composer test:build`, after each PHP test shard on CI, and in the pre-commit hook. A snapshot diff is a behaviour change: intended → delete the file and re-run, then commit the new one; not intended → that is the regression
- **Stale Twig cache**: Twig render tests can serve stale compiled templates after a `.twig` edit (test env has `auto_reload` off) — `rm -rf cache/*` before re-running locally. Under `--parallel` the cache is per-worker, so run `composer run test:clean` instead
- **Bundle integrity**: `resources/bundle` hashes `config/`, `resources/templates/` **and select `src/` files** — not just config. After editing anything it covers, rebuild with `composer run bundle` and commit the manifest alongside the change. `bin/watch.sh` does the rebuild automatically while it runs. Never hand-edit it. A stale manifest makes every write fail at runtime with 400 "installation has been corrupted"
  - **Tests do not catch this.** `tests/bootstrap.php` sets `APP_ENV=test`, which switches `BundleMiddleware`'s check off so the suite doesn't have to regenerate the manifest after every edit, and no test covers the manifest. `composer test` is plain pest with no bundle step. The gate is `composer run bundle:check` (~0.3s), which CI runs — but only after a push, so an install tracking `dev-develop` can pull the broken commit first. `bin/runtests.sh` runs it as its first step, so use that and you cannot miss it
  - Install the pre-commit hook with `bin/install-hooks.sh` to run that check automatically. Note the manifest hashes the **working tree, not the index**: rebuild with unstaged edits to a covered file present and it records content that isn't in the commit

### CSS Styling Guidelines
- **Use Design System Variables**: Always use CSS variables from `/css/variables.scss` instead of hardcoding colors or values
- **Variable Format**: Use `oklch(var(--totalform-*))` for colors to ensure consistency with the design system
- **Common Variables**:
  - Border color: `oklch(var(--totalform-border-color))`
  - Background colors: `oklch(var(--totalform-nearwhite))`, `oklch(var(--totalform-icon-bg))`
  - Text colors: `oklch(var(--totalform-darkgray))`, `oklch(var(--totalform-text-color))`
  - Accent colors: `oklch(var(--totalform-accent))`, `oklch(var(--totalform-success))`
  - Border radius: `var(--totalform-radius)`
- **Avoid**: Custom colors, hardcoded values, non-existent variables

### Memory Management Best Practices
When working with large datasets (JumpStart exports, imports, bulk operations):
- **Streaming Pattern**: Process data incrementally instead of loading everything into memory
- **Immediate Cleanup**: Use `unset()` to free memory after processing each item in loops
- **Real-World Example**: See `JumpStartData::streamJsonToFile()` for complete streaming implementation
- **Key Principle**: Default to streaming patterns for any dataset that could potentially grow large

## Key System Notes

These are non-obvious details that are important when working in these areas:

### Twig Template System
- **Global Variable**: Use `cms` for accessing configuration, collections, and services
- **Configuration**: `cms.config('key')` not `config` (which doesn't exist)
- **Common Usage**: `cms.env`, `cms.config('debug')`, `cms.gallery()`, `cms.image()`
- **Grid System**: `{% cmsgrid %}` tag for content grids with helper methods in `cms.grid.*`

### ImageWorks System
- **Font Support**: TTF/OTF fonts from depot storage (default: RobotoRegular.ttf)
- **Configuration**: `watermarkFontsDepot` setting (default: 'watermark-fonts')
- **Color System**: Enhanced OKLCH color manipulation via custom couleur fork

### Template Designer
- **Architecture**: Custom Twig Loader preprocessor extracts raw block content before Twig compilation
- **API**: `PUT/HEAD /designer/templates/{path}` with `DesignerAccessMiddleware` (public, token-gated)
- **Schema**: `designerEnabled` (toggle) + `designerToken` (UUID, readonly)
- **Metadata**: Companion `.designer.json` files alongside `.twig` files

### Site Builder
- **Concept**: Dynamic page system where `builder-pages` collection objects are routed at request time by `PageRouterMiddleware`. No build/generate step — add a page in the admin, it's live.
- **Page records**: Objects in the `builder-pages` collection (schema: `builder-page`). Fields: `id`, `title`, `route` (template URL with `{id}` style placeholders), `template`, `draft`, `nav`, `data` (free-form JSON exposed as `page.data.*`), `status` (HTTP), `redirectTo`, `sitemap`, `middleware`, `accessGroups`
- **Templates**: Live at `tcms-data/builder/{layouts,pages,partials,macros}/*.twig`. `BuilderTwigAdapter` provides `cms.builder.nav()`, `cms.builder.url(pageId, params)`, `cms.builder.css/js/asset()` with mtime cache-busting
- **Page router**: `src/Middleware/PageRouterMiddleware.php` matches request paths against page routes, dispatches templated routes through `ObjectUrlBuilder`. Templated URLs (containing `{...}` placeholders) are implicitly pretty — the `prettyUrl` flag only applies to non-templated URL prefixes.
- **Starters**: `tcms builder:init <starter>` scaffolds from `resources/builder/starters/{name}/` — copies templates, ensures the `builder-pages` collection, runs the starter's `jumpstart.json` to seed pages + demo content. Bundled: `minimal`, `blog`, `business`, `portfolio`, and `shop` (its manifest has `"requires": ["commerce"]`: `CommerceStarterSetup` installs the store first and refuses on a site without Commerce)
- **JumpStart-driven**: Starter pages live in `jumpstart.json` as `builder-pages` objects (NOT in `manifest.json` — manifest is metadata only). Reserved-collection entries support overrides (e.g. `{"id": "blog", "url": "/blog/{id}"}`) to set the URL/sortBy alongside the schema-bound default.
- **Frontend pipeline**: Optional Vite scaffold via `tcms builder:frontend` (or `--frontend` flag on `builder:init`) — drops a customer-editable `frontend/` directory with `vite.config.js`, compiles to `public/assets/`
- **Key files**: `PageRouterMiddleware`, `BuilderTwigAdapter`, `BuilderInstaller`, `StarterService`, `BuilderOrderService` (sidebar ordering via `.order.json`)

### Setup Wizard
- **Flow**: First-run web wizard — `welcome` → `environment` → `data-path` → `account` → `license` → `server-config` → `complete`. State persisted in `<datadir>/.system/setup-state.json` (HMAC-signed elsewhere; here it's just step tracking)
- **Middleware**: `SetupCheckMiddleware` runs BEFORE Slim's RoutingMiddleware so it can intercept unrouted requests (like `/`). When setup is incomplete it redirects page navigation to the current wizard step; asset/API requests fall through to normal 404 handling.
- **Account step**: `AccountSetupSubmitAction` creates the first admin user via `FirstLoginChecker`, stashes the email in session (`setup_admin_email`) so it pre-fills the form on validation-failure redirects AND displays on the complete page. After successful save it auto-logs the operator in via `SessionLogin::establish()` so they don't have to retype credentials at the end of the wizard.
- **Server-config step**: Renders rewrite-rule snippets for Apache + Nginx. Detects whether `public/.htaccess` already ships (Composer install) and switches the Apache panel between "rules already in place" and "paste this in" messaging.
- **Subpath layout**: `bin/post-install.php` in the project skeleton supports a `subpath` layout option that moves `public/index.php` and `public/.htaccess` into `public/tcms/` and bumps the `TCMS_PROJECT_ROOT` dirname depth.
- **Key files**: `src/Domain/Setup/`, `src/Action/Setup/`, `SetupCheckMiddleware`, `DataPathInstaller`

### Auth: SessionLogin + Public Registration
- **`SessionLogin`** (`src/Domain/Auth/Login/Service/SessionLogin.php`): Single source of truth for "log this user in." Writes the four session keys (`AUTH_USER`, `AUTH_COLLECTION`, `AUTH_PERSISTENT_LOGIN`, `LICENSE_CHECK_DUE`) in the same order across every entry point. Used by `AuthLoginSubmitAction`, `AccountSetupSubmitAction`, and `AuthRegisterSubmitAction`. Does NOT authenticate — caller verifies the user first.
- **Public registration endpoint**: `POST /admin/register/{collection}` (`AuthRegisterSubmitAction`). Creates a user via `ObjectSaver`, calls `LoginService::authenticate()` for verification, then `SessionLogin::establish()`. Returns JSON in the same shape as `ObjectSaveAction` so the form builder can chain deferred uploads + actions.
- **Allow-list**: `$config->auth['publicRegistration']` is an opt-in list of collection IDs. Empty by default — the default `auth` collection (operator-only) is never exposed. Endpoint throws `HttpForbiddenException` for collections not in the list.
- **Form builder integration**: `cms.form.builder('members', {register: true})` retargets the form at `/admin/register/{collection}`, forces `addOnly: true` (the endpoint has no PUT route), and rewrites `data-api` to drop the `/api` prefix
- **`auth.loginWith` config**: `'email'`, `'id'`, or `'both'`. `UserValidationService::validateUser($idOrEmail, $collection)` dispatches transparently; for `'both'` it picks based on `@` in the input. The login form's identifier field is always POSTed as `email` for backwards-compat — the variable name is misleading.
- **Security caveats the operator owns** (documented in `auth.publicRegistration` config block + `wizard.account` flow): registrants are auto-logged in, so any unprotected form on a site with gated content exposes that content to bots. Gate with CAPTCHA / rate limit / email verification when the access group new users land in reaches sensitive content.

### Extension System
- **Lifecycle**: Two-phase — `register()` during container build, `boot()` after routes are loaded
- **API Surface**: `ExtensionContext` provides curated methods; extensions never touch the raw container directly
- **Extension Points**: Twig functions/filters, CLI commands, routes (API/public/admin), admin nav items, dashboard widgets, custom field types, event listeners, admin assets, container definitions, schemas
- **Capability Detection**: After `register()`, the system detects what the extension actually registered (not self-declared). Capabilities become toggleable permissions in the admin UI.
- **Permissions**: Stored in `tcms-data/.system/extensions.json` per-extension. Admins can disable individual capabilities without uninstalling. All `getAll*()` accessors filter by permission state.
- **Settings**: Per-extension custom settings in `tcms-data/.system/extension-settings/{vendor}/{name}.json`. Settings schemas use the same `type` + `field` format as collection/settings schemas.
- **Routes**: Extensions register routes via `RouteCollector` (not Slim directly). Three static route handlers dispatch at runtime: `ExtensionRouteAction` (API), `ExtensionAdminRouteAction` (admin), `ExtensionAssetAction` (static assets).
- **Admin UI**: Extension management page with enable/disable, auto-generated permission toggles, and custom settings forms via `TotalFormFactory::extensionSettings()`.
- **Twig Collision Protection**: `TwigExtensionRegistrar` blocks extensions from overriding core Twig functions/filters and warns on extension-to-extension collisions.
- **Fault Isolation**: Every `register()` and `boot()` call is wrapped in try/catch. Failures are logged, recorded in state, and the extension is skipped.
- **Key Files**: `ExtensionManager` (orchestrator), `ExtensionContext` (public API), `ExtensionDiscovery` (filesystem scanner), `ExtensionState` (runtime state with permissions)

### CLI System (`tcms`)
- **Framework**: Symfony Console via `CliApplication`
- **Entry Point**: `resources/bin/tcms` (shipped; exposed as `vendor/bin/tcms` via Composer `bin`). In this repo run it as `php resources/bin/tcms` — there is no `bin/tcms` symlink.
- **Commands**: `collection:list|get|create|update|delete|export|import|query|convert`, `access-group:list|get|set|patch`, `object:list|get|create|patch|export|delete`, `schema:list|get|export|import|lint|delete`, `jumpstart:export|import`, `builder:init|frontend|routes|history`, `extension:list|enable|disable|remove`, `update:check|apply|rollback`, `automations:process`, `jobs:process`, `jobs:retry`, `mcp:status`, `mcp:test`, `oauth:setup`, `oauth:gc`, `repair:files`, `repair:index`, `rss:import`, `search:reindex`, `engagement:rebuild`, `deck:import`, `cache:clear`, `skill:install`, `deploy`, `info`, `check`, `pull`, `push`
- **Extension Commands**: Loaded after core commands with collision protection (extensions cannot shadow built-in command names)
- **Output Formats**: Human-readable tables by default, `--json` flag for machine-readable output

### Event System
- **Dispatcher**: `src/Domain/Event/Service/EventDispatcher.php` — synchronous, priority-ordered
- **Event names**: Always use the `CoreEvent` consts (`src/Domain/Event/Data/CoreEvent.php`) at `dispatch()`/`listen()` call sites, never raw strings
- **Core Events** (22): `object.created`, `object.updated`, `object.deleted`, `collection.created`, `collection.updated`, `collection.deleted`, `schema.saved`, `schema.deleted`, `template.saved`, `user.login`, `user.logout`, `import.created`, `import.updated`, `import.completed`, `bulk.deleted`, `extension.enabled`, `extension.disabled`, `devmode.enabled`, `devmode.disabled`, `cache.cleared`, `access.denied`, `file.downloaded`
- **Integration**: EventDispatcher is injected into ObjectSaver, ObjectUpdater, ObjectRemover, CollectionSaver, CollectionRemover, LoginService, LogoutService, SchemaSaver, SchemaRemover, TemplateSaver, ExtensionManager, ObjectImporter, JumpStartImporter, DeckJsonImporter, DeckCsvImporter
- **Extension Listeners**: Registered via `$context->addEventListener()`, wired into the dispatcher during boot. Listeners execute in try/catch so a broken listener cannot affect core operations.
- **Import-Time Behavior**: While a collection is mid-import (`EventDispatcher::suspendForImport($collection)`), `object.created` and `object.updated` events are **suppressed** for that collection — importers fire `import.created` / `import.updated` per object instead, with the same `ObjectEventPayload` shape. Listeners that want to react to import-time writes specifically subscribe to the `import.*` events. `import.completed` auto-resumes the suspension (safety net for forgetful importers). `ObjectImporter` self-suspends when called outside an explicit lifecycle (e.g. `JobRunner` processing a single queued job).

### Automations
- **Triggers**: `schedule` (cron-style via `ScheduleTicker`), `webhook` (`AutomationWebhookAction`), and `event` (`AutomationEventSubscriber` bridging the core event dispatcher)
- **Storage**: Automations are objects in the reserved `automations` collection (`automations` + `automation-trigger` schemas); handlers are externalized code fields (`code.json` `$ref` → `CodeData`)
- **Execution**: `AutomationRunner` executes handlers with an `AutomationContext` (schedule runs have `request`/`event` null; event runs carry the event payload). `AutomationQueue` + `tcms automations:process` handle queued runs; `AutomationGuard` provides guard rails; run history via `RunRecord`/`AutomationRunReader`
- **Key files**: `src/Domain/Automation/`, `src/Action/Automation/` (webhook, run-now, re-enable), `src/Middleware/Automation/`

### Search
- **Providers**: `$settings['search']['activeProvider']` is `'text'` (built-in) or a registered provider id such as `'algolia'`. Providers register through the `SearchProvider` interface, so extensions can add their own.
- **`indexOnSave` gotcha**: when true, `object.created` / `object.updated` events push straight to the active provider's `index()`. **Disable it during bulk imports** to avoid hammering an external embedding/index API, then re-enable and run `tcms search:reindex`.
- **Structure**: `src/Domain/Search/` splits Data / Job / Listener / Service

### Ratings, Reviews and Comments
- **Three field names, one property type**: `like`, `rating` and `reviews` are `field` values over the same `rating` type (`properties/rating.json`, `RatingData`), as `price` is a number field with settings made for it. `RatingFieldType` says what each takes: a like is scale 1 with no `max` setting, and only `reviews` takes a title and text (`ReviewWriter` refuses words on the other two with a 422, and the widget leaves the inputs out). `EngagementKind::keptBy()` / `fieldTypes()` is how code asks "is this a reviews-engine field".
- **Concept**: a `rating` or `comments` property on any schema points at a collection on the reserved `reviews` or `comments` schema (`settings.reviews` / `settings.collection`). The reviews and comments are ordinary objects there; the rated object stores only the aggregate (`{max, total, sum, average, counts}` / `{total, latest}`), counted from the approved ones.
- **Both properties are `serverOnly`**: nothing a client writes to them is kept. A reserved schema's JSON must say `"serverOnly": true` itself; `SchemaSaver` only adds it when a custom schema is saved.
- **Writes go through their own routes** (`config/routes/api/engagement.php`: `/ratings/{engagement}/{target}/{targetId}`, `/comments/...`), which decide who the author is and then write as the system. `ObjectWriteGate` refuses a create, clone or import in a reviews or comments collection from anyone but a trusted actor; update and delete keep the ordinary rules, which is how an admin moderates.
- **Route arguments are never called `collection`**: `DualAuthMiddleware`'s public-operations path and the collection edition gate read that name.
- **Aggregation**: `EngagementAggregateListener` (priority -40) hears every `object.created` / `object.updated` / `object.deleted` in a reviews or comments collection, whatever wrote it (the routes, an admin approving in the table, an import, a bulk delete), and `EngagementAggregator` recounts from the collection. The target is saved only when the numbers change, as the system, which fires `object.updated` on the target. In a batch each object is counted once at the end. `tcms engagement:rebuild` recounts everything.
- **Guard events**: `ratings.before_write` and `comments.before_write` (`CoreEvent::GUARD`, not in `CoreEvent::ALL`) carry a `EngagementVerdict` a listener can refuse through. A listener that throws does not block the write.
- **Edition**: `EditionFeature::RATINGS` (Standard) via `RatingsEditionMiddleware` on the routes; the Twig helpers give their empty value and one notice per request in the Twig log when the edition lacks it.
- **Twig**: `cms.rating.*` / `cms.comments.*` never throw into a page. Widget templates are core's own, in `resources/templates/{rating,comments}/` beside Commerce's, so a site file cannot replace one (no stale form copies, and they are not listed or exported as the site's templates); a site restyles with CSS or builds its own markup from the helpers and the routes.
- **Key files**: `src/Domain/Engagement/`, `src/Action/Engagement/`, `RatingTwigAdapter`, `CommentsTwigAdapter`, `EngagementField` (admin cards), tests in `tests/Feature/Engagement/` (helpers `bootEngagementSite()`, `seedReview()`, `seedComment()` in `tests/Pest.php`)

### Data Views
- **Concept**: A saved, filtered, dependency-resolved query across one or more collections, materialized on a schedule rather than computed per request. Stored via the reserved `dataviews` schema.
- **Double gate**: `DataViewsEditionMiddleware` (Pro+ edition, `EditionFeature::DATA_VIEWS`) **and** `DataViewsAccessMiddleware` (per-user access groups). Both must pass — an edition check alone is not authorization.
- **Services**: `src/Domain/DataView/Service/` — `DataViewBuilder` (materialize), `DataViewFetcher`, `DataViewQueryService`, `DataViewFilter`, `DataViewDependencyResolver` (which collections a view depends on), `DataViewUpdateScheduler` (rebuild cadence), `DataViewLister`, `DataViewRemover`
- **Surfaces**: admin page (`AdminDataViewsAction`), REST actions (`src/Action/DataView/` — query, fetch, rebuild, test), and MCP tools (`list_views`, `get_view`, `query_view`, `describe_view`)
- **Access groups**: `dataviews` is a grantable resource in `AccessGroupData` — check `AccessControlService` when changing view visibility

### XML-RPC Publishing
- **Purpose**: WordPress-compatible XML-RPC so desktop editors (MarsEdit, Byword, Ulysses) publish into T3
- **Off by default**: `$settings['xmlrpc']` is `['enable' => false, 'ratePerIp' => 60]` (`config/defaults.php`); route in `config/routes/public/xmlrpc.php`
- **Structure**: `src/Domain/XmlRpc/` splits Transport (parser/writer/fault), Handler (blog, post read/write, taxonomy, system, unsupported), and Service (`MethodRouter`, `PostMapper`, `BlogRegistry`, `XmlRpcAuth`)
- **Auth**: API keys as the credential, not session cookies — see `XmlRpcAuth`
- **`editPost` must patch, not replace** — clients send partial post structs; a full replace silently drops fields the editor did not send

### Configuration System
- **Deep Merge**: Override specific nested settings without replacing entire arrays
- **Usage**: Return array from tcms.php for deep merging
- **Type Safety**: All array properties protected with `is_array()` validation

### License System
- **Validation Flow**: Middleware -> Service -> API call -> JWT validation -> Cache
- **Data Structure**: 8 essential fields (valid, trial, domain, edition, message, validationToken, updatesValid, trialDaysRemaining)
- **Cache Integration**: Multi-backend with 24-hour TTL
- **Version Authorization**: License API validates the running T3 version is authorized for the license. Unauthorized versions show a dashboard warning.

### Edition Gating
- **Pattern**: Paid features are gated per-edition at the route level, not inline in services. `EditionFeature` (`src/Domain/License/Data/EditionFeature.php`) enumerates the gated features; each gets a thin middleware extending `BaseEditionMiddleware` that returns its `EditionFeature`, attached to the relevant route group.
- **Current features** (9): `custom_schemas`, `external_rest_api`, `qr_codes`, `barcodes`, `data_views`, `rss_import`, `bulk_mailer`, `passkeys`, `access_groups`
- **Middlewares** live in `src/Middleware/License/` — 14 of them, since some features gate more than one route group (collections, schemas, templates, API keys, OAuth, automations, mailer)
- **When adding a feature**: decide early whether it is edition-gated. Adding the gate later means retrofitting routes, and the middleware is the only enforcement point — services do not check editions themselves.

### Documentation (`resources/docs/`)
- **Source of truth**: `resources/docs/*.md` is mirrored to docs.totalcms.co. Template changes to `resources/templates/admin/docs.twig` only affect the in-admin viewer — the public site has its own template that needs parallel changes.
- **Sidebar menu** lives in `resources/docs/menu.php` (shared by `AdminDocsAction` and `bin/build-docs-index.php`). 15 top-level groups: Get Started, Collections, Schemas, Fields, Site Builder, Twig, Forms, Automations, Admin, Notifications, Auth, APIs, MCP, Extensions & CLI, Operations. Adding a new doc page = add a `{title, path}` entry to the appropriate group. Fields, Twig, and Extensions & CLI use nested subgroups (the last via mixed `sub` + `groups`); everything else is flat. Groups carrying `'sort' => 'alpha'` (Operations, Field Types, Bundled Extensions) sort themselves by title inside `menu.php`, with `'pinned' => true` entries held at the top — append new pages anywhere in those; learning-path groups are hand-ordered.
- **Folder convention**: each doc lives in `resources/docs/<kebab-cased-group-name>/<page>.md` matching its menu group (e.g. `get-started/`, `site-builder/`, `apis/`, `operations/`). Subgroups (Field Types, Field Options, Twig Basics, etc.) exist only in the menu — the files themselves are flat within the group folder. URL = path = file path under `resources/docs/`.
- **Images & screenshots**: co-locate with the section that uses them, in `resources/docs/<section>/images/<name>.png`. Reference in markdown as `docs/<section>/images/<name>.png` (the `docs/` prefix is required because of the admin's `<base href>`). `AdminDocsAction` serves png/jpg/gif/svg/webp at the same route as markdown pages — see the image-mime branch in that file. Use kebab-case filenames.
- **Navigation primitives**: breadcrumbs, prev/next, and the related-pages footer are all derived from the menu — no extra config needed. Breadcrumb group label = whichever menu group the page lives in.
- **No synthetic landing pages**: each group's first sub-entry is its natural overview (e.g. `builder/overview` for Site Builder, `extensions/overview` for Extensions). Avoid adding "Overview" entries that point to fabricated section landings — keep the natural intro page first instead.
- **Frontmatter conventions** (all optional):
  - `title:` — H1 fallback, displayed in breadcrumbs and search results
  - `description:` — used by search
  - `related:` — list of paths (e.g. `twig/data`) to render a "Related pages" block at the bottom of the page. Resolved against the menu for titles.
  - `audience:` — `beginner | intermediate | advanced`. Stored but not displayed yet.
  - `updated:` — date string, displayed in the page footer when present.
- **Doc indexes**: `bin/build-docs-index.php` regenerates BOTH `resources/docs/search-index.json` (page search) and `resources/docs/reference-index.json` (structured reference: Twig functions/filters via reflection, field types, API endpoints, schema config, CLI commands, extension/builder API — consumed by the docs MCP extension's `docs_lookup`). **Both are checked into git** because they ship with the Composer package. Rebuild and commit after adding, renaming, or substantially editing doc pages; `tests/Unit/Docs/ReferenceIndexTest.php` fails on staleness or under-populated kinds.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
