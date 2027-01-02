---
title: "CLI Commands"
description: "Complete reference for the Total CMS CLI tool (tcms). Manage schemas, collections, objects, cache, jobs, sync, and JumpStart from the command line."
since: "3.5.0"
---

# CLI Commands

The `tcms` CLI tool is the command-line interface to Total CMS. It exposes core CMS services as composable terminal commands, designed for both AI coding agents and human developers.

## Running the CLI

```bash
php resources/bin/tcms <command> [options] [arguments]
```

All commands support a `--json` flag that outputs valid JSON to stdout. This is the contract AI agents rely on — no decorative output, no progress bars, no color codes.

## Global Options

| Option | Description |
|--------|-------------|
| `--json` | Output as JSON (for AI agent compatibility) |
| `-v` | Verbose output |
| `-q` | Quiet mode (errors only) |
| `-h, --help` | Display help for a command |
| `-V, --version` | Display version |

---

## Site Information

### `info`

Show site status, version, edition, license, collection count, and cache backends.

```bash
tcms info
tcms info --json
```

**JSON output:**
```json
{
    "version": "3.6.2",
    "build": "7f080a63",
    "edition": "pro",
    "license": { "valid": true, "trial": false, "trialDaysRemaining": null },
    "domain": "example.com",
    "collections": { "total": 12 },
    "schemas": { "reserved": 38, "custom": 4 },
    "cache": {
        "backend": "apcu",
        "backends": { "opcache": "available", "apcu": "available", "redis": "active", "filesystem": "active" }
    }
}
```

`cache.backend` is the backend a web request stores data in; `cache.backends` lists every installed one with its status in the CLI process — `available` means installed but not usable from the command line, which is normal for APCu and OPcache when `apc.enable_cli` and `opcache.enable_cli` are off. The admin's Cache Manager shows the same status for web requests.

The domain, and with it the edition and license, come from the Host header, which the CLI does not have. Web requests record the site's origin in `cache/.siteurl` and the CLI reads it back, so the first `tcms info` on a fresh install (or right after a cache clear) reports the domain and edition as `unknown` until the site has been loaded once in a browser. Setting `domain` in `config/tcms.php` overrides both. A [development domain](docs/operations/licenses#development-domains) (`localhost`, a `.localhost` name, `127.0.0.1`) is recorded only while no real domain is, and any other IP address is never recorded: a site that is only reached by one has to set `domain`.

While the domain is unknown the license server is not asked. A command that needs a license, such as `commerce:install` or `rss:import`, then stops and tells you to set `domain` or load a page first. That message does not mean the site lacks the edition or the add-on.

### `check`

The admin's **Server Checker** (Admin → Utilities) from the command line: bundle integrity, license, server information, directory permissions, required and optional PHP extensions.

```bash
tcms check
tcms check --config    # also print the merged configuration, secrets redacted
tcms check --json
```

The command exits **1** when the install cannot run — the bundle is corrupted, `tcms-data`, `cache`, `logs` or `tmp` is not writable, or a required extension is missing — **or** when the Security section has a critical finding that is not ignored. It exits **0** otherwise, so a deploy script can gate on it:

```bash
composer update && vendor/bin/tcms check || exit 1
```

The **Security** section looks for common problems: a public data folder, exposed logs and project files, risky registration groups, debug mode, missing headers and more. Each finding links to its fix in the [security guide](docs/operations/security#checking-your-install). Pass `--no-security` to skip the section and get the old exit behavior. With `--json`, a `security` key holds `checked`, `findings` and `url`; `url` is `null` when the command line does not know the site's address. That address is the one the site last recorded (see the `cache/.siteurl` rule below), so checks that make web requests are listed as not checked until someone visits the admin or `domain` is set. Ignore a finding on purpose with `$settings['security']['ignore'] = ['check-id']` in `config/tcms.php`. The data folder and sensitive file checks write a small, world-readable test file and fetch it; a redirected request is listed as not checked, never as blocked. In the human output each finding prints its detail and then its fix, indented under the title. The report is saved to `tcms-data/.system/security-report.json`, which the dashboard alert reads for 24 hours.

The checks run in the command line's PHP, which is not the one serving pages: the extensions, limits, cache state and session settings it reports can differ from the web server's, and rows only a web request knows (the web server software) are left out. For the values a page request sees, use the Server Checker in the admin. The domain and license follow the same `cache/.siteurl` rule as `info`.

---

### `setup:admin`

Create the first admin account and mark setup finished, so the site opens ready to sign in instead of in the setup wizard. Use it when a script or a tool creates sites, such as Total CMS Studio.

```bash
printf '%s\n' "$PASSWORD" | tcms setup:admin --email=you@example.com --name="Your Name" --password-stdin
```

The password is read from the first line of stdin and is never an option, so it stays out of the process list and your shell history. It needs at least 8 characters. `--name` defaults to `Admin`.

The command only makes the *first* admin. When the site already has one, it changes nothing and exits **1** with "This site already has an admin account." It also exits 1 for an invalid email or a short password. With `--json` it prints `{"created": true, "email": "…", "name": "…"}` on success and `{"error": "…"}` otherwise.

### `mcp:local-key`

Create an admin API key for AI tools working on a site in Total CMS Studio, such as Claude Code, Cursor or VS Code. Studio runs it when you choose **Connect AI tools**.

```bash
tcms mcp:local-key
tcms mcp:local-key --name="Claude Code" --json
```

The key can do everything an admin can, but only where all of these hold:

- The web server accepts local-only keys by setting the `TCMS_LOCAL_KEYS=1` server variable. Studio's server does; a live server doesn't, so the key doesn't work there if your `tcms-data` folder is uploaded.
- The request comes from the same computer, with no proxy in between.
- The request names the site as `localhost`, `*.localhost` or `127.0.0.1`, so it fails through a Studio share link.

Still treat the key as a secret: anyone on your computer can use it. Studio keeps it out of git by listing the config files in your `.gitignore`.

Running it again replaces the local-only key with the same name, so tools that reconnect don't pile up keys. Keys you make in **Admin → API Keys** are never touched. `--name` defaults to `Local AI tools`. With `--json` it prints `{"key": "…", "id": "…", "name": "…"}`. Without it, the command prints the key and one line about where to use it. In the admin, the key shows as **This computer only**.

## Schema Commands

### `schema:list`

List all schemas.

```bash
tcms schema:list
tcms schema:list --custom
tcms schema:list --reserved
tcms schema:list --category=Commerce
tcms schema:list --json
```

| Option | Description |
|--------|-------------|
| `--custom` | Only show custom schemas |
| `--reserved` | Only show reserved (built-in) schemas |
| `--category` | Filter by category |

### `schema:get`

Show full schema definition including properties, types, and field configurations.

```bash
tcms schema:get blog
tcms schema:get blog --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Schema ID |

### `schema:export`

Export a schema to a JSON file.

```bash
tcms schema:export blog --output=blog-schema.json
tcms schema:export blog
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Schema ID |

| Option | Description |
|--------|-------------|
| `--output, -o` | Output file path (omit for stdout) |

### `schema:import`

Import a schema from a JSON file. Creates or updates the schema.

```bash
tcms schema:import my-schema.json
tcms schema:import my-schema.json --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `file` | Yes | Path to schema JSON file |

### `schema:lint`

Lint stored schemas without saving anything. `schema:import` validates on the way in, but schemas edited in place (by hand or by an AI agent) are never re-validated — the linter closes that gap. Errors are structural problems that break at runtime: no `id` property defined, `required`/`index` entries naming undefined properties, `inheritFrom` pointing at a missing schema, deck/card `schemaref` targets that don't exist or contain deck-incompatible types, `formgrid` rows with a different number of names than the widest row (the browser drops the whole form layout when one row is short), and meta-schema violations. Warnings flag agent-legibility gaps — properties without help text (help feeds the MCP tool catalog) and schemas without a description.

```bash
tcms schema:lint                 # all custom schemas
tcms schema:lint blog            # one schema (reserved schemas allowed by ID)
tcms schema:lint --strict        # warnings also fail the run
tcms schema:lint --json          # machine-readable report
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | No | Schema ID (default: lint all custom schemas) |

| Option | Description |
|--------|-------------|
| `--strict` | Treat warnings as failures |

Exit code is `0` when no errors were found (warnings allowed), `1` when errors were found — or warnings under `--strict` — so it slots into CI.

### `schema:delete`

Delete a custom schema. It goes through the same checks as deleting from the admin: reserved schemas, schemas another schema inherits from (`inheritFrom`), and schemas a collection still uses are refused, and the error names what is in the way. A copy of the schema file is saved to `.system/backups/schemas/{id}/` first.

```bash
tcms schema:delete retired
tcms schema:delete retired --force
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Schema ID |

| Option | Description |
|--------|-------------|
| `--force, -f` | Skip the confirmation prompt |

Only custom schemas can be deleted. An extension's schemas go when the extension is removed.

---

## Collection Commands

### `collection:list`

List all collections with their schema and object count.

```bash
tcms collection:list
tcms collection:list --schema=blog
tcms collection:list --category=Content
tcms collection:list --json
```

| Option | Description |
|--------|-------------|
| `--schema` | Filter by schema type |
| `--category` | Filter by category |

### `collection:get`

Show collection metadata including schema, sort order, and object count.

```bash
tcms collection:get blog
tcms collection:get blog --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |

### `collection:create`

Create one collection. When the ID is a reserved collection (`seo-site`, `automations`, `mailer`, …) leave `--schema` off — the collection is provisioned with its shipped name and singleton flag, exactly as **Project Setup → Setup Default Collections** would, but for that one collection only. That is the point of this command on an existing site: `tcms collection:create seo-site` provisions just that collection, where Setup Default Collections would create every default. Any other ID is a custom collection and needs `--schema`.

```bash
tcms collection:create seo-site
tcms collection:create recipes --schema=blog --name="Recipes"
tcms collection:create about --schema=text --singleton --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--schema` | Schema ID — required unless the collection ID is a reserved collection |
| `--name` | Display name (defaults to the collection ID). Ignored for a reserved collection — it keeps its shipped name |
| `--singleton` | Create as a single-object collection. Ignored for a reserved collection — its shipped singleton setting wins |

Exits `1` when the collection already exists, when a non-reserved ID is given without `--schema`, or when the schema is unknown or is a reference schema (`totalcms`, `totalcms-item`).

### `collection:update`

Change some of an existing collection's settings, keeping the rest. The save validates the result as the collection form does and fires `collection.updated`, which editing `.meta.json` by hand skips.

```bash
tcms collection:update recipes --set ownerProperty=author
tcms collection:update blog --set url=/blog/{id} --set sortBy=-date
tcms collection:update blog --set mcp.access=authenticated
tcms collection:update products --set properties.price.label=Cost
echo '{"seo":{"titleTemplate":"{title} | Recipes"}}' | tcms collection:update recipes -
```

`--set key=value` sets one setting and can be repeated. A dot reaches into a map: `mcp.access`, or `properties.price.label` for one field override. The value is read as JSON when it parses (`true`, `5`, `null`, `["a","b"]`) and as a string otherwise; to keep a string that looks like something else, quote it as JSON: `--set 'labelSingular="2024"'`.

For bigger changes, pass JSON from a file or `-` for stdin; any `--set` is applied on top of it. These settings are maps that merge one key at a time, so send only the keys you change: `properties`, `customProperties`, `formSettings`, `mcp`, `seo`, `sitemap` and `feed`. A key set to `null` removes it. Field overrides live under `properties`, keyed by property name, and a field's overrides merge too, so changing its label keeps its help text. Every other setting is replaced by the value sent.

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |
| `file` | No | JSON file holding the settings to change, or `-` for stdin |

| Option | Description |
|--------|-------------|
| `--set key=value` | Set one setting; a dot reaches into a map. Repeatable |
| `--json` | Print the saved settings |

Exits `1` when the collection does not exist, when nothing is given to change, or when the save refuses the result. A collection cannot be renamed, and its storage format changes only with [`collection:convert`](#collectionconvert). Custom MCP tools (`mcp.tools`) are checked as the REST endpoints check them.

### `collection:delete`

Delete a collection. As in the admin, only its settings are deleted: its objects and files stay on disk, hidden, and creating a collection with the same id brings them back. The settings are saved to `.system/backups/collections/{id}/` first, and the output says how many objects were kept.

```bash
tcms collection:delete old-news
tcms collection:delete old-news --force
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--force, -f` | Skip the confirmation prompt, and delete even when something still refers to the collection |
| `--json` | Print the result as JSON |

The collections the site signs people in with (`auth.collection` and the OAuth login collection) are refused, with or without `--force`.

Before deleting, the command looks for things that still refer to the collection: Data Views built from it, another collection's owner or access collection setting, and `auth.publicRegistration`. If it finds any, it lists them and stops, even under `--json`; `--force` deletes anyway and prints the list. These would not break the delete, but they break later and quietly. Templates and relational fields that query the collection are not checked.

### `collection:query`

Query a collection's index with filtering, searching, sorting, and pagination.

```bash
tcms collection:query posts --search="photography" --limit=5
tcms collection:query posts --include="featured:true" --sort="-date"
tcms collection:query posts --exclude="draft:true" --limit=10 --offset=20
tcms collection:query posts --filter="title:drone" --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--search, -s` | Full-text search query |
| `--filter` | Contains filter (`field:value`) |
| `--include` | Include filter (`field:value,field:value`) |
| `--exclude` | Exclude filter (`field:value,field:value`) |
| `--sort` | Sort by property (prefix with `-` for descending) |
| `--limit, -l` | Maximum results (default: 20) |
| `--offset, -o` | Number of results to skip (default: 0) |

**JSON output:**
```json
{
    "total": 37,
    "offset": 0,
    "limit": 5,
    "results": [...]
}
```

### `collection:export`

Export a collection to JSON, CSV, or ZIP.

```bash
tcms collection:export blog --output=blog.json
tcms collection:export blog --format=csv --output=blog.csv
tcms collection:export blog --format=zip --output=blog-backup.zip
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--format, -f` | Export format: `json`, `csv`, or `zip` (default: json) |
| `--output, -o` | Output file path (omit for stdout; zip generates a default filename) |

The `zip` format includes all object JSON files and their associated media/assets. It leaves out the collection's table (`.collection.db`) and lock files. A [SQLite collection](docs/collections/storage-format#the-sqlite-format) has no object files, so its objects go into the zip as the JSON files they would be. JSON export uses streaming for large collections when `--output` is specified.

### `collection:import`

Import objects into a collection from a JSON or CSV file.

```bash
tcms collection:import blog posts.json
tcms collection:import blog data.csv
tcms collection:import blog posts.json --update
tcms collection:import blog posts.json --format=json --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Collection ID |
| `file` | Yes | Path to JSON or CSV file |

| Option | Description |
|--------|-------------|
| `--format, -f` | Import format: `json` or `csv` (auto-detected from extension) |
| `--update` | Update existing objects instead of skipping |

### `collection:convert`

Convert a collection between `json`, `markdown` and `sqlite` object storage; see [Storage Format](docs/collections/storage-format) for how the conversion works and how to read its output.

```bash
tcms collection:convert docs --to=markdown
tcms collection:convert docs --to=markdown --dry-run
tcms collection:convert docs --to=json --json
tcms collection:convert orders --to=sqlite
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--to` | Target format: `json`, `markdown` or `sqlite` |
| `--dry-run` | Report what would change without writing anything |

Converting to `sqlite` removes no object file until every object is known to be in the collection's table:

- It first checks that the data folder can hold a database, and stops if it cannot.
- It refuses a schema with two properties that differ only by case.
- It rebuilds the table from the files and compares every row with its file, writing a row again from its file when it differs.
- If one file cannot be read (`"read"`) or one row cannot hold what its file says (`"verify"`), the collection is left as it was and the command exits `1`. `--json` lists these under `failed`.
- If objects were added or removed while it ran, it converts nothing and says so.

Converting from `sqlite` writes each row as an object file while the collection is still `sqlite`, and changes the format last. If one cannot be written (`"write"`), the files written so far are removed and the collection stays `sqlite`. If the collection is written to during the conversion, the files are written again, up to three times, and then the command stops without converting.

Run either while nothing is writing to the collection. A conversion stopped halfway leaves the collection as it was; run it again.

---

## Access Group Commands

[Access groups](docs/auth/access-groups) live in `.system/access-groups.json`, not in a collection, so these commands are how a script or agent reads and changes them. Changing a group needs the Access Groups edition, as the admin page does; reading works on every edition.

### `access-group:list`

List every group with what it grants on collection content.

```bash
tcms access-group:list
tcms access-group:list --json
```

### `access-group:get`

Show one group. With `--json` it prints the full definition, the shape `access-group:set` takes.

```bash
tcms access-group:get editor
tcms access-group:get editor --json
```

### `access-group:set`

Create a group, or replace one, from a full JSON definition (a file, or `-` for stdin). Any permission section left out grants nothing.

```bash
tcms access-group:set authors authors.json
tcms access-group:get editor --json | tcms access-group:set editor-copy -
```

```json
{
  "description": "Writes blog posts",
  "permissions": {
    "collections":     {"operations": ["create", "read", "update"], "all": false, "allowed": ["blog"]},
    "collectionsMeta": {"operations": ["read"], "all": true},
    "schemas":         {"operations": ["read"], "all": true},
    "utils":           {"all": false, "allowed": ["cache"]},
    "settings":        {"all": false, "allowed": []},
    "extensions":      {"all": true},
    "dataviews": false, "builder": false, "mailer": false,
    "playground": false, "docs": true, "inlineEdit": true
  }
}
```

`collections` is content, `collectionsMeta` collection settings, and `schemas` schemas; each takes `operations` (from `create`, `read`, `update`, `delete`), `all`, and `allowed`, a list of ids used when `all` is false. `utils`, `settings` and `extensions` take `all` and `allowed`. The rest are true or false. An unknown section, key or operation is refused rather than saved, since a misspelled one would quietly grant nothing. The `admin` group cannot be changed.

### `access-group:patch`

Change part of an existing group. Each permission section merges key by key, so send only what changes; a list (`operations`, `allowed`) is replaced by the list sent.

```bash
echo '{"permissions":{"collections":{"allowed":["blog","news"]}}}' | tcms access-group:patch editor -
echo '{"permissions":{"dataviews":true}}' | tcms access-group:patch analysts -
```

## Object Commands

### `object:list`

List object IDs in a collection.

```bash
tcms object:list blog
tcms object:list blog --limit=10 --offset=20
tcms object:list blog --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |

| Option | Description |
|--------|-------------|
| `--limit, -l` | Maximum results |
| `--offset, -o` | Number of results to skip |

### `object:get`

Fetch a single object with all its properties.

```bash
tcms object:get blog my-post
tcms object:get blog my-post --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |

### `object:create`

Create one object from a JSON file (or stdin with `-`). The object goes through the full save pipeline — schema defaults fill in, validation runs, the index updates, and the `object.created` event fires — exactly as if it were saved from the admin. Refuses to overwrite an existing object, and refuses a JSON array (use `collection:import` for bulk data).

```bash
tcms object:create blog my-post.json
echo '{"id":"hello","title":"Hello"}' | tcms object:create blog -
tcms object:create blog my-post.json --json    # echoes the saved object
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `file` | Yes | Path to a JSON file holding one object, or `-` for stdin |

### `object:patch`

Merge changes into an existing object, leaving every field you don't mention untouched. Like `object:create`, it goes through the full save pipeline — validation runs, the collection index updates, and `object.updated` fires — so it stays consistent with the admin in a way that editing the JSON file by hand does not.

Use this for a targeted change to one object. `object:create` only makes new objects, and `collection:import` works in bulk.

```bash
tcms object:patch blog my-post patch.json
echo '{"title":"New Title"}' | tcms object:patch blog my-post -
tcms object:patch blog my-post patch.json --json    # echoes the saved object
```

**The merge is shallow.** Patching a structured field from the top level replaces it wholesale, which will quietly discard the parts you didn't mention. Target the property instead to merge *into* it:

```bash
# Replaces the whole image field — name, size and dimensions are lost
echo '{"image":{"alt":"A description"}}' | tcms object:patch image social -

# Changes only alt, preserving everything else on the field
echo '{"alt":"A description"}' | tcms object:patch image social - --property=image
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |
| `file` | Yes | Path to a JSON file holding the fields to merge, or `-` for stdin |

| Option | Description |
|--------|-------------|
| `--property` | Merge into this property instead of the top level, preserving its other keys |

### `object:export`

Export a single object as JSON or ZIP (with assets).

```bash
tcms object:export blog my-post --output=my-post.json
tcms object:export blog my-post --format=zip --output=my-post.zip
tcms object:export blog my-post
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |

| Option | Description |
|--------|-------------|
| `--format, -f` | Export format: `json` or `zip` (default: json) |
| `--output, -o` | Output file path (omit for stdout; zip generates a default filename) |

### `object:delete`

Delete a single object. The deletion goes through the same index-aware path as the admin UI, so the collection's table (its index) and object count stay consistent — unlike removing the flat file by hand, which leaves them stale.

```bash
tcms object:delete blog my-post
tcms object:delete blog my-post --force
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |

| Option | Description |
|--------|-------------|
| `--force, -f` | Skip the confirmation prompt (required for non-interactive/CI use) |

The prompt defaults to no. A run that cannot answer it — no terminal on stdin, or `-n` — fails with exit code 1 and deletes nothing, so a script that forgets `--force` finds out rather than carrying on. The same holds for every command that confirms before acting: `backup:restore`, `update:apply`, `update:rollback` and `extension:remove`. `--json` also skips the prompt.

---

## Deck Commands

### `deck:import`

Import items into a deck property from a JSON or CSV file.

```bash
tcms deck:import invoices inv-001 items line-items.json
tcms deck:import invoices inv-001 items line-items.csv --update
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `object` | Yes | Object ID |
| `property` | Yes | Deck property name |
| `file` | Yes | Path to JSON or CSV file |

| Option | Description |
|--------|-------------|
| `--format, -f` | Import format: `json` or `csv` (auto-detected from extension) |
| `--update` | Update existing deck items instead of skipping |

---

## Feed Commands

### `rss:import`

Queue every entry from an RSS, Atom, or JSON feed into a target collection. The CLI counterpart to the **Utilities → Import RSS** admin page. Designed for cron — the admin form has a "Schedule with cron" panel that builds the exact command line for the configured import so operators can paste it directly into crontab.

```bash
# Basic import — auto field mapping, items queued as drafts
tcms rss:import https://example.com/feed.xml blog

# Publish immediately
tcms rss:import https://example.com/feed.xml blog --no-draft

# Drain the queue in the same cron run
tcms rss:import https://example.com/feed.xml blog && tcms jobs:process
```

| Argument | Required | Description |
|----------|----------|-------------|
| `url` | Yes | RSS / Atom / JSON Feed URL |
| `collection` | Yes | Target collection ID |

| Option | Description |
|--------|-------------|
| `--draft` / `--no-draft` | Queue items as drafts (default) or publish immediately |
| `--map, -m` | Field mapping in the form `feedField=collectionField`. Repeat the option or comma-separate within one value. See below. |
| `--user-agent` | User-Agent for the feed request. See below. |
| `--json` | Output JSON (success status + count) |

#### When a feed returns 403

Feed requests identify themselves as `TotalCMS/{version} (+https://totalcms.co)`. Some hosts — Cloudflare-fronted sites in particular — block requests from unrecognized or generic clients outright, and a feed that opens fine in a browser can still return `403` to a server.

If a host rejects the default, `--user-agent` sets your own:

```bash
tcms rss:import https://example.com/feed.xml blog \
  --user-agent "AcmeNews/1.0 (+https://acme.example)"
```

Identify yourself honestly — a contactable URL is what gets a well-run site to allowlist you. Impersonating a browser tends to be treated as evasion and blocked harder.

#### Field mapping

The importer maps these eight feed-side fields to your collection's properties:

| Feed field | Default collection property |
|---|---|
| `title` | `title` |
| `content` | `content` |
| `summary` | `summary` |
| `date` | `date` |
| `author` | `author` |
| `categories` | `categories` |
| `link` | `media` |
| `image` | `image` |

To override a default mapping, pass `--map feedField=collectionProperty`. To **drop** a field entirely (don't write it to the object), map it to an empty string with `--map feedField=`.

```bash
# Map the feed's `title` into your schema's `heading` property,
# and the feed's `content` into your schema's `body` property.
tcms rss:import https://example.com/feed.xml blog \
  --map title=heading \
  --map content=body

# Same thing, comma-separated single argument (handy in crontab one-liners).
tcms rss:import https://example.com/feed.xml blog --map "title=heading,content=body"

# Drop the link/categories fields entirely; remap the rest.
tcms rss:import https://example.com/feed.xml news \
  --map title=headline \
  --map content=body \
  --map image=hero \
  --map link= \
  --map categories=

# Realistic news-import recipe targeting a schema with
# `heading`, `body`, `excerpt`, `published`, `byline`, `tags`, `hero`.
tcms rss:import https://example.com/feed.xml news --no-draft \
  --map title=heading \
  --map content=body \
  --map summary=excerpt \
  --map date=published \
  --map author=byline \
  --map categories=tags \
  --map image=hero
```

#### Cron example

```cron
# Hourly RSS pull — drain the queue right after queuing
0 * * * * /usr/local/bin/php /var/www/site/resources/bin/tcms rss:import "https://example.com/feed.xml" blog --no-draft --map "title=heading,content=body" && /usr/local/bin/php /var/www/site/resources/bin/tcms jobs:process
```

The admin UI's "Schedule with cron" panel under **Utilities → Import RSS** prints this command for you with your site's PHP and install paths already filled in — open the panel, copy, paste into crontab.

---

## JumpStart Commands

### `jumpstart:export`

Export site data (schemas, collections, objects, templates) as a JumpStart file. Name collections to export only those. With `--share` the export is a package that is safe to hand to anyone.

```bash
tcms jumpstart:export --output=my-site.json
tcms jumpstart:export --name="My Site" --description="Full site export"
tcms jumpstart:export --files --output=my-site.zip
tcms jumpstart:export menu locations --output=menu.json     # two collections, their schemas and objects
tcms jumpstart:export --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collections` | No | Export only these collections, with the schemas behind them and their objects, and no templates. Default: everything |

| Option | Description |
|--------|-------------|
| `--name` | Name for the export. Required with `--share` |
| `--description` | Description for the export |
| `--files` | Also export the images and files of the objects. Writes a zip with `jumpstart.json` and a `files` folder. No limit on count or size |
| `--output, -o` | Output file path (generates default filename if omitted). With `--share`: a file, or a folder (default: the current folder) |
| `--share` | Make a package anyone can import. See below |
| `--list` | List the collections and say which can be shared |

Password and secret fields are never exported, and neither is a file with a password on it.

#### `jumpstart:export --share`

Pack collections into a JumpStart package that anyone can import. Their schemas go with them; their content goes only with `--content`. Users, Commerce data, passwords, secret fields, access settings and templates never go into a share. See [Share What You Built](docs/operations/packages#share-what-you-built).

```bash
tcms jumpstart:export --list
tcms jumpstart:export --share menu locations --name="Coffee Shop"
tcms jumpstart:export --share menu --name="Coffee Shop" --description="A menu and opening hours." --content
tcms jumpstart:export --share menu --name="Coffee Shop" --content --no-files --output=~/Desktop
tcms jumpstart:export --share menu --name="Coffee Shop" --id=acme/coffee-shop --package-version=1.2.0
```

| Option | Description |
|--------|-------------|
| `--content` | Also share the objects in the collections, with their images and files |
| `--no-files` | With `--content`, leave the images and files out |
| `--id` | `vendor/name`, for a package that will be listed in a store |
| `--package-version` | The version of the package (default `1.0.0`) |
| `--force, -f` | Replace a file that is already there |

The command prints the SHA-256 of the file it wrote. Factory sample content and single objects are chosen on the admin's JumpStart page.

### `jumpstart:import`

Import a JumpStart file to set up schemas, collections, objects, and templates.

```bash
tcms jumpstart:import my-site.json
tcms jumpstart:import my-site.zip
tcms jumpstart:import my-site.json --dry-run            # show what it would do, change nothing
tcms jumpstart:import my-site.json --json
tcms jumpstart:import https://backups.example.com/my-site.zip --sha256=3f2a…
```

This is the import for your own export. It runs with a shell's trust: schemas and templates the site has are replaced by the file's, a built-in collection takes the file's settings, users are created, and automations and templates are imported. Objects, custom collections and access groups the site already has are kept. A user account with no password in the file (an export never carries one) gets a random password, and its owner sets their own with Forgot Password.

For a file somebody else made, use [`package:install`](#packageinstall): it only adds, it creates no users, and it asks first.

| Argument | Required | Description |
|----------|----------|-------------|
| `file` | Yes | Path to a JumpStart JSON file or zip, or its https address |

| Option | Description |
|--------|-------------|
| `--dry-run` | Show what the import would do and change nothing. It prints the plan the import runs, so what it shows is what happens |
| `--sha256` | The SHA-256 of the file at the address. Required for an address |

A zip's files are put on the objects the import creates. The import, and its dry run, hold a zip to no file count or size.

An address needs `--sha256`. The file is downloaded, checked against it, imported and deleted. Unlike the admin's Package Installer, the command takes any public address.

---

## Package Commands

### `package:install`

Install a [package](docs/operations/packages) somebody else made: a theme or a JumpStart, from a file or an https address. One step: the command shows what the package would add, asks, and writes it to the site. Nothing of the file is kept.

```bash
tcms package:install coffee-shop.zip                    # a JumpStart: schemas, collections, sample content
tcms package:install aurora.zip                         # a theme: templates, assets, pages, sample content
tcms package:install aurora.zip --dry-run               # show the plan, change nothing
tcms package:install https://packages.example.com/aurora.zip --sha256=3f2a…
tcms package:install aurora.zip --trust                 # where there is no terminal to ask
tcms package:install aurora.zip --replace               # take the theme's templates and assets in place of the site's
```

A package is held to these rules:

- **It only adds.** A schema, collection, template, asset, access group or object the site already has is kept as it is.
- **It creates no users.**
- **Code needs a separate yes.** A theme's templates and scripts, automations, Twig templates, access groups and a collection people sign in to are installed only after you say you trust the author: answer the prompt, or pass `--trust`. `--force` alone does not say yes to those.

A theme builds the site: its templates go into Site Builder, its assets into the assets folder of the document root, and its pages and sample content are added. `--replace` lets the theme's templates and assets take the place of the ones the site has; sample content still only adds.

| Argument | Required | Description |
|----------|----------|-------------|
| `source` | Yes | Path to the package (a zip, or a JumpStart `.json` file), or its https address |

| Option | Description |
|--------|-------------|
| `--dry-run` | Show what the package would add and change nothing. It prints the plan the install runs |
| `--sha256` | The SHA-256 of the file at the address. Required for an address |
| `--trust` | Say yes to what runs code or decides who gets in, without the prompt |
| `--replace` | For a theme: replace the templates and assets the site already has with the theme's |
| `--force, -f` | Skip the confirmation prompt |

A package may bring 2,000 files and 500 MB. An extension is not installed here: use [`extension:install`](#extensioninstall).

## Sync Commands

Push and pull schemas, templates, site-machinery objects, and collection settings between a local development instance and a production server. Configure the production server URL and API key in **Settings > Sync** in the admin dashboard. Full details, including the object-seeding workflow: [Sync guide](docs/operations/sync).

> **3.5.1 note:** `--collections` now means collection *settings* (it used to mean objects from five allowlisted collections). The flag formerly named `collection-meta` is gone — `--collections` does its job now. Objects for those five collections move via their own feature flags instead (`--pages`, `--dataviews`, `--mailer`, `--mcp-prompts`, `--automations`, and since 3.6.10 `--seo`), and any other collection's object data can be seeded with `--objects`. Full breaking-changes writeup: [Sync guide](docs/operations/sync).

### `push`

Push schemas, templates, site-machinery objects, collection settings, and (optionally) seed object data to the production server.

```bash
tcms push
tcms push --dry-run
tcms push --schemas=blog,products
tcms push --templates=blog-post,sidebar
tcms push --pages
tcms push --pages=home,about
tcms push --collections=comparisons,builder-pages
tcms push --objects=blog
tcms push --objects=blog:launch-day --overwrite --dry-run
tcms push --schemas=blog --templates=blog-post --dry-run
```

| Option | Description |
|--------|-------------|
| `--schemas` | Comma-separated schema IDs to push |
| `--templates` | Comma-separated template IDs to push |
| `--pages[=id,id]` | Site Builder pages — all of them, or just the ones listed |
| `--dataviews[=id,id]` | Data Views — all of them, or just the ones listed |
| `--mailer[=id,id]` | Mailer templates — all of them, or just the ones listed |
| `--mcp-prompts[=id,id]` | MCP prompts — all of them, or just the ones listed |
| `--automations[=id,id]` | Automations — all of them, or just the ones listed |
| `--seo` | The Site SEO record (its IndexNow key and images stay on each site) |
| `--collections` | Comma-separated collection IDs whose SETTINGS to push (any collection; counters never travel) |
| `--objects` | Seed object data: `collection` or `collection:id,id`, repeatable. Existing objects on the target are skipped unless `--overwrite` is given. Push-only |
| `--overwrite` | Let `--objects` overwrite objects that already exist on the target |
| `--force` | Allow `--overwrite` without a prior `--dry-run` when not attached to a terminal |
| `--dry-run` | Compare both sides: per-item unchanged/differs/new status with newer-side hints |

### `pull`

Pull schemas, templates, site-machinery objects, and collection settings from the production server. `--objects`/`--overwrite` have no pull equivalent — seeding is push-only.

```bash
tcms pull
tcms pull --dry-run
tcms pull --schemas=blog
tcms pull --templates=blog-post,sidebar
tcms pull --pages=home,about
tcms pull --collections=comparisons
```

| Option | Description |
|--------|-------------|
| `--schemas` | Comma-separated schema IDs to pull |
| `--templates` | Comma-separated template IDs to pull |
| `--pages[=id,id]` | Site Builder pages — all of them, or just the ones listed |
| `--dataviews[=id,id]` | Data Views — all of them, or just the ones listed |
| `--mailer[=id,id]` | Mailer templates — all of them, or just the ones listed |
| `--mcp-prompts[=id,id]` | MCP prompts — all of them, or just the ones listed |
| `--automations[=id,id]` | Automations — all of them, or just the ones listed |
| `--seo` | The Site SEO record (its IndexNow key and images stay on each site) |
| `--collections` | Comma-separated collection IDs whose SETTINGS to pull (any collection; counters never travel) |
| `--dry-run` | Compare both sides: per-item unchanged/differs/new status with newer-side hints |

**What gets synced:** Custom schemas, custom templates, collection settings for any collection (never its counters), objects for the feature-flagged collections — `builder-pages` (`--pages`), `mailer`, `mcp-prompt` (`--mcp-prompts`), `dataviews`, `automations`, `seo-site` (`--seo`) — and, push-only, seeded object data for any other seedable collection via `--objects`.

**What never gets synced:** Objects in custom collections you haven't named with `--objects`; the `image`, `gallery`, `file`, `depot`, and `playground` collections, which can never be seeded; image/file/gallery/depot **fields** on any object, which are always stripped from every payload; media/images; system settings; API keys; reserved schemas. A custom collection's *schema* syncs; its objects only travel if you explicitly seed them.

**Filter semantics:** a bare `tcms push` or `tcms pull` is a full mirror of schemas, templates, the feature-flagged collections, and collection settings — it never seeds `--objects`, which only runs when named explicitly. The moment any filter flag is given, the categories you did not mention are excluded entirely, so `tcms push --schemas=blog` moves the blog schema and nothing else.

**Backups:** before an overwrite lands, the receiving instance snapshots the current version to `tcms-data/.system/backups/{schemas,objects}/...` (ten most recent per item). See the [Sync guide](docs/operations/sync) for details.

---

## Cache & Jobs

### `cache:clear`

Clear all caches.

```bash
tcms cache:clear
tcms cache:clear --json
```

**How this reaches the web server.** APCu is per-process, so a CLI run cannot clear the cache the web server is holding — the two never share memory. Instead, `cache:clear` clears what it can reach directly (filesystem, Redis, Memcached) and writes a signal file to `tcms-data/.system/.cache_invalidate`. The next request to hit the site replays that signal and clears APCu in the web process.

That means **the clear does not take effect until someone loads a page.** If you clear from a deploy script and immediately check the site, the very request you make is the one that applies it — so a single reload can still look stale. Load the page twice.

If a clear appears not to have worked, check whether the signal file is still sitting there:

```bash
ls tcms-data/.system/.cache_invalidate
```

Present means no request has replayed it yet. Gone means it was applied.

**Alternatives when you are iterating.** Two options avoid the round trip entirely:

- **Turn on Developer Mode** in the admin. Cache reads are bypassed outright while it is active, so you see fresh output on every request without clearing anything. This is the right choice while you are actively editing templates or content.
- **Hit the HTTP endpoint** at `/api/emergency/cache/clear`, which clears in the web process directly rather than by signal. It needs no login, and it is rate-limited to one call per IP every 15 minutes.

> Note the `/api` prefix — `/emergency/cache/clear` without it returns a 404.

### `imageworks:warm`

Pre-build the ImageWorks cache for a collection, so the first visitor to a page does not wait for images to be made. It writes only to the ImageWorks cache and skips files that already exist.

```bash
tcms imageworks:warm blog image --widths=480,768,1024 --formats=avif,webp,native
tcms imageworks:warm blog --picture --dry-run
tcms imageworks:warm blog --params="w=800&h=600&fit=crop" --preset=medium
tcms imageworks:warm blog --url="https://example.com/imageworks/blog/a/image.webp?w=800"
tcms imageworks:warm blog --picture --id=a,b,c
tcms imageworks:warm products mydeck/photo --picture
```

| Argument / Option | Description |
|-------------------|-------------|
| `collection` | Collection ID (required) |
| `property` | One image, gallery or video property, or `parent/child` for an image in a card or deck: `mycard/photo`, or `mydeck/photo` for every deck item. A video gives its poster. Default: every image and gallery property; videos, cards and decks must be named |
| `--widths` | Comma list of widths. Makes every width in every format |
| `--formats` | Comma list of formats for the grid: `avif`, `webp`, `native`, and so on. Defaults to `native` with `--widths`. Needs `--widths` or `--picture` |
| `--picture` | The grid `cms.render.picture()` uses by default (the `imageworks.picture` setting) plus `native` |
| `--params` | ImageWorks params as a query string. One exact variant, or extra params for the grid. Repeatable |
| `--preset` | A preset name. Repeatable |
| `--url` | Copy a variant from a real ImageWorks URL. A gallery URL ending in `/first`, `/last` or `/featured` gives its params only. Repeatable |
| `--id` | Comma list of object IDs (default: the whole collection) |
| `--dry-run` | Count what would be made and make nothing |
| `--memory, -m` | Memory limit (default: 512M) |

You must give at least one of `--widths`, `--picture`, `--params`, `--preset` or `--url`. The summary lists objects, images, variants made (or would make), already cached, original and failed, then the first five failures. With `--json` it prints the same counts and the full failure list. The command exits **1** when anything failed. Run the command as the web server user; it warns when you are not the owner of the data folder. See [Warming the cache](docs/twig/imageworks#warming-the-cache) for choosing variants.

### `imageworks:prune`

Clear the ImageWorks cache files that nobody has requested in a number of days, and keep the rest. A cleared image is made again when it is next requested. It does the same work as **Clear Unused Images** on Utilities → Image Cache.

```bash
tcms imageworks:prune --dry-run
tcms imageworks:prune --days=60
tcms imageworks:prune blog --days=90
```

| Argument / Option | Description |
|-------------------|-------------|
| `collection` | Collection ID (default: every collection) |
| `--days` | Clear images unused for this many days. Default: the `imageworks.cacheUnusedDays` setting, or 30 when that is 0 |
| `--dry-run` | Count what would be cleared and clear nothing |

The summary lists the files and megabytes for each collection, then the total. With `--json` it prints the same numbers in bytes. Total CMS has recorded which images are requested since the update to 3.7, so the command finds nothing until that many days have passed; it prints the date. To clear every day without a command of your own, set `cacheUnusedDays`. See [Clearing images nobody requests](docs/twig/imageworks#clearing-images-nobody-requests).

### `jobs:process`

Process the pending job queue. This is typically run via cron.

```bash
tcms jobs:process
tcms jobs:process -v
tcms jobs:process --memory=1G
tcms jobs:process --json
```

| Option | Description |
|--------|-------------|
| `--memory, -m` | Memory limit (default: 512M) |
| `-v` | Verbose output with per-job details |

A run that finds nothing ready to run does the daily cleanup and stops, without starting the extensions or the job runner, so running it every minute costs little. It says "No jobs in queue.", or "No jobs ready to run." when the only jobs left are scheduled for later or have used up their retries.

**Cron setup:**
```bash
* * * * * php /path/to/resources/bin/tcms jobs:process
```

---

### `jobs:retry`

Put failed jobs back in the queue. `jobs:process` and the [cron URL](docs/operations/cron-urls) retry a failed job by themselves until it has had three attempts, then leave it failed. Run this once the cause is fixed (the mail server is back, the SMTP password is right): each job it puts back gets three attempts more, starting with the next `jobs:process`.

```bash
tcms jobs:retry --dry-run       # list the failed jobs and their errors
tcms jobs:retry                 # every failed job
tcms jobs:retry --type=email    # only the emails
tcms jobs:retry 4812            # one job, by its id
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | No | Id of one failed job. Omit it for every failed job |

| Option | Description |
|--------|-------------|
| `--type, -t` | Only jobs of this type: `import`, `export`, `rebuild`, `update`, `factory`, `view_update`, `email`, `search.reindex`, `indexnow.submit`, `webhook.deliver` |
| `--dry-run` | List the failed jobs it would put back, and change nothing |
| `--json` | Output JSON |

A failed job is deleted 15 days after it failed, so there is nothing to put back after that.

---

### `automations:process`

Fire due **scheduled** automations. Runs on its **own** cron line, parallel to `jobs:process`, so a large import backlog in the job queue never delays a time-sensitive scheduled automation. Single-flight locked, so overlapping cron ticks can't double-fire the same run.

```bash
tcms automations:process
tcms automations:process --json
```

Webhook and event triggers do not depend on this command — webhooks fire on HTTP request and events fire when the originating write happens; their async runs are drained on the next tick.

**Cron setup** (add this as a second line, alongside `jobs:process`):
```bash
* * * * * php /path/to/resources/bin/tcms automations:process
```

---

## MCP Commands

See the [MCP Server guide](docs/mcp/server) for the full server documentation.

### `mcp:status`

Show the MCP server's operator-facing health: enabled state, public-access switch, edition gate, tool prefix, and the tool list each persona sees. Saved-query tools defined in collection MCP cards are included and annotated `(saved query)`.

```bash
tcms mcp:status
tcms mcp:status --json    # persona tool lists plus a schema_tools array
```

### `mcp:test`

Invoke a tool locally without going through the HTTP endpoint — useful for verifying a tool's output and persona visibility before an agent connects.

```bash
tcms mcp:test query_collection --params='{"collection":"blog","limit":3}'
tcms mcp:test query_collection --params='{"collection":"blog"}' --persona=public
```

---

## Backup Commands

Every object save keeps the version it replaced and every delete keeps the final state, under `tcms-data/.system/backups/objects/`. These two commands read that history back. See [Backups](docs/operations/backups) for what is kept and for how long.

### `backup:list`

List the snapshots kept for one object, newest first. The `Snapshot` column is the filename `backup:restore` takes. A deleted object still lists — its history survives the delete. The files kept for the object (earlier images and files, and the trash of its galleries and depots) are listed under the snapshots, and under `files` with `--json`.

```bash
tcms backup:list blog my-post
tcms backup:list blog my-post --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |

### `backup:restore`

Put a snapshot back as the live record. This is an ordinary save: the object's row in the collection's table is rewritten, listeners fire, and the state being replaced is snapshotted first — so a restore can itself be undone by restoring one entry back. Restoring a deleted object recreates it. Every file the snapshot names comes back when it was [kept](docs/operations/backups#keeping-images-and-files): image and file fields, those inside a card or a deck item, gallery pictures and depot files. The command lists each file it put back and warns about any it could not find.

```bash
tcms backup:restore blog my-post my-post-20260919-091500.json
tcms backup:restore blog my-post --latest
tcms backup:restore blog my-post --latest --force
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | Yes | Collection ID |
| `id` | Yes | Object ID |
| `snapshot` | No | Snapshot filename from `backup:list` (omit with `--latest`) |

| Option | Description |
|--------|-------------|
| `--latest` | Restore the newest snapshot |
| `--force, -f` | Skip the confirmation prompt (required for non-interactive/CI use) |

---

## Maintenance Commands

### `repair:index`

Rebuild a collection's table (`.collection.db`, its index) and `totalObjects` count from the objects on disk. Use this when the index has drifted from the actual files — for example after an object's flat file was added, edited or removed out-of-band. It also replaces a table that is damaged. A save through Total CMS writes its own row and never needs it. A [SQLite collection](docs/collections/storage-format#the-sqlite-format) has no object files: there the command leaves a sound table alone, rebuilds one that needs it from its own rows, and never deletes the database. (`search:reindex` only touches the search provider; `repair:files` only rebuilds file/image metadata.)

```bash
tcms repair:index blog
tcms repair:index --all
tcms repair:index blog --check
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | No | Collection ID (omit and use `--all` to rebuild every collection) |

| Option | Description |
|--------|-------------|
| `--all` | Rebuild the index for every collection |
| `--check` | Only report how the index and the object files disagree; change nothing |

#### Checking before you rebuild

A rebuild makes the index match the files, so it also hides what was wrong. `--check` reports instead, and changes nothing:

- object files that cannot be read (invalid JSON, broken front matter)
- ids in the index with no object file
- object files the index does not list
- an index that was never built (`The index has not been built`), or a database that cannot be read (`The index database is unreadable`)
- a collection object count that does not match the files

It reads every object, so it takes about as long as a rebuild. It exits with `1` when it finds a problem and `0` when the collection is consistent, so a script can gate on it. Combine with `--all` to check every collection and with `--json` for machine-readable output:

```bash
tcms repair:index blog --check
```

```
'blog': 2 problem(s) — 41 object file(s), 42 in the index:
  In the index but no file: old-post
  The collection's object count says 42; there are 41 on disk
Nothing was changed. Run without --check to rebuild the index from the files.
```

**JSON output** (`--check --json`):
```json
{
    "status": "problems",
    "collections": {
        "blog": {
            "objects": 41,
            "indexed": 42,
            "indexReadable": true,
            "recordedCount": 42,
            "unreadable": [],
            "missingFiles": ["old-post"],
            "notIndexed": [],
            "problems": [
                "In the index but no file: old-post",
                "The collection's object count says 42; there are 41 on disk"
            ]
        }
    }
}
```

`indexed` is `null` when there is no readable index file; `recordedCount` is `null` when the count was never calculated.

---

### `engagement:rebuild`

Recount the reviews or comments of a collection and store the totals on the objects they belong to. A [like](docs/fields/like), [rating](docs/fields/rating) or [reviews](docs/fields/reviews) field and a [comments field](docs/fields/comments) keep those totals up to date on every save, approval and delete, so this is for what happens behind the site's back: a restored backup, review or comment files edited or removed by hand, a lowered `max`, or a field pointed at another collection.

```bash
tcms engagement:rebuild product-reviews
tcms engagement:rebuild --all
tcms engagement:rebuild product-reviews --prune
tcms engagement:rebuild --all --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `collection` | No | ID of a reviews or comments collection: one whose schema is `reviews` or `comments`, or inherits one of them. Not the collection of the rated objects. Omit and use `--all` for every one |

| Option | Description |
|--------|-------------|
| `--all` | Rebuild every reviews and comments collection on the site |
| `--prune` | Delete the orphans. It does not ask first |

`ratings:rebuild` and `comments:rebuild` are aliases. All three names run the same command and take either kind of collection.

The command visits every object whose field names the collection, counts its approved reviews or comments, and saves the object only when the stored numbers differ. An object whose reviews are all gone is reset to none. Running it twice in a row changes nothing the second time.

```
  product-reviews: 3 updated, 118 unchanged, 2 orphans

An orphan is a review or comment whose object no longer exists. Run again with --prune to delete them.
```

- **updated**: objects whose stored numbers were wrong and were saved
- **unchanged**: objects whose numbers were already right
- **orphans**: reviews or comments whose object no longer exists. Deleting a rated object leaves its reviews behind, so this is where they show up. They count toward nothing; `--prune` deletes them, and the line then ends with `2 orphans, 2 removed`

With `--json`:

```json
{
    "collections": {
        "product-reviews": {
            "updated": 3,
            "unchanged": 118,
            "orphans": 2,
            "pruned": 0
        }
    }
}
```

Exits `1` when neither a collection nor `--all` is given (`Specify a collection or --all.`), and when the ID is not a reviews or comments collection, including one that does not exist (`Not a reviews or comments collection: products`). With `--all` on a site that has none, it prints `This site has no reviews or comments collections.` and exits `0`.

---

### `twig:check`

Check every template for Twig features that stop working in Total CMS 3.8, which moves to Twig 4. It compiles each template the site owns (the builder folders and extension templates) and lists what it finds, with the problems pages recorded as they rendered, such as a macro called with an extra argument. The same report is in **Utilities → Twig Debugger**. See [Preparing for Twig 4](docs/twig/twig-4) for how to fix each problem.

```bash
tcms twig:check          # list problems by template
tcms twig:check --json   # machine-readable report
```

Exit code is `0` when nothing was found, `1` otherwise, so it can stop a deploy.

## Update Commands

### `update:check`

Check for available updates from the license server.

```bash
tcms update:check
tcms update:check --json
```

**JSON output:**
```json
{
    "current": "3.2.2",
    "available": true,
    "version": "3.5.0",
    "releaseDate": "2026-04-10",
    "severity": "minor",
    "changelog": "New features and improvements",
    "downloadUrl": "/version/download/3.5.0"
}
```

### `update:apply`

Download and apply an available update. The site enters maintenance mode during the swap.

```bash
tcms update:apply
tcms update:apply --force
tcms update:apply --json
```

| Option | Description |
|--------|-------------|
| `--force` | Skip confirmation prompt |

The previous version is backed up automatically for rollback.

### `update:rollback`

Roll back to the previous version after a failed or unwanted update.

```bash
tcms update:rollback
tcms update:rollback --force
```

| Option | Description |
|--------|-------------|
| `--force` | Skip confirmation prompt |

Restores the backup directory created during the most recent update.

---

## Extension Commands

### `extension:list`

List all discovered extensions with their status.

```bash
tcms extension:list
tcms extension:list --json
```

**JSON output:**
```json
[
    {
        "id": "acme/seo-pro",
        "name": "SEO Pro",
        "version": "1.2.0",
        "source": "composer",
        "enabled": true,
        "error": null
    }
]
```

`source` is where the extension was found: `bundled` (ships with Total CMS), `composer` (a `totalcms-extension` package in `vendor/`), `project` (the site's `extensions/` directory) or `user` (`tcms-data/extensions/`).

### `extension:install`

Install an extension from a zip into `tcms-data/extensions/{vendor}/{name}/`, or replace one that is already there.

```bash
tcms extension:install ~/Downloads/seo-pro-1.2.0.zip
tcms extension:install seo-pro-1.2.0.zip --force     # replace without asking
tcms extension:install seo-pro-1.2.0.zip --json
tcms extension:install https://packages.example.com/seo-pro-1.2.0.zip --sha256=3f2a…
```

The zip is the extension folder zipped (a single top-level folder holding `extension.json`), or `extension.json` at the zip root. The install path comes from the manifest id. The archive is checked for unsafe paths and symlinks, the manifest is validated and checked against this site's Total CMS, PHP and edition requirements, and the code is scanned before it lands. A fresh install is **not** enabled; run `extension:enable` when you have reviewed it. Replacing an installed extension keeps its state, permissions and settings and asks for confirmation unless `--force` is given; an enabled extension whose replacement adds risky code is disabled pending review.

An id owned by a bundled, Composer or project extension is refused with the owner named.

The zip may be an https address, given with `--sha256`. The file is downloaded, checked against the SHA-256, installed and deleted. `package:install` does the same for a theme and a JumpStart.

| Argument | Required | Description |
|----------|----------|-------------|
| `zip` | Yes | Path to the extension zip, or its https address |

| Option | Description |
|--------|-------------|
| `--sha256` | The SHA-256 of the zip at the address. Required for an address. |
| `--force, -f` | Replace an existing copy without the confirmation prompt |

### `extension:package`

Build the distributable zip for an extension directory: `{name}-{version}.zip` with everything inside a single `{name}/` folder — the shape `extension:install` and the admin upload accept.

```bash
cd my-extension && tcms extension:package
tcms extension:package path/to/my-extension --output ~/releases
tcms extension:package . --force                       # overwrite an existing zip
```

`.git`, `.github`, `.DS_Store`, `node_modules` and `tests` are left out at any depth; everything else, including `vendor/`, goes in as found. Run `composer install --no-dev` first if the extension has Composer dependencies — the command warns when `composer.json` has requirements but there is no `vendor/autoload.php`.

| Argument | Required | Description |
|----------|----------|-------------|
| `dir` | No | Extension directory containing `extension.json` (default: current directory) |

| Option | Description |
|--------|-------------|
| `--output, -o` | Directory to write the zip into (default: next to the extension directory) |
| `--force, -f` | Overwrite an existing zip |

### `extension:enable`

Enable a discovered extension.

```bash
tcms extension:enable acme/seo-pro
tcms extension:enable acme/seo-pro --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Extension ID (e.g. `vendor/extension-name`) |

Running it again on an extension that is already enabled keeps the operator's permission choices and turns **on** any capability the extension has gained since. That is the quick way to pick up a new registration while developing an extension: a capability Total CMS first sees at boot is added turned **off** (see [Stability & Safety](docs/extensions/safety#updates)), and the log says so with a warning naming the capability.

### `extension:disable`

Disable an extension without removing it.

```bash
tcms extension:disable acme/seo-pro
tcms extension:disable acme/seo-pro --json
```

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Extension ID (e.g. `vendor/extension-name`) |

### `extension:remove`

Remove an extension's files. Extension data in `tcms-data` is preserved.

```bash
tcms extension:remove acme/seo-pro
tcms extension:remove acme/seo-pro --force
```

Only an extension in `tcms-data/extensions/` can be removed this way. A bundled extension ships with Total CMS, a project extension belongs to source control, and a Composer extension is removed with `composer remove <package>`; the command refuses each and names the alternative. `extension:disable` works for all of them.

| Argument | Required | Description |
|----------|----------|-------------|
| `id` | Yes | Extension ID (e.g. `vendor/extension-name`) |

| Option | Description |
|--------|-------------|
| `--force, -f` | Skip confirmation prompt |

---

## Agent Skill

### `skill:install`

Install or refresh the bundled Total CMS agent skill into `.claude/skills/totalcms/`, so Claude Code, Cursor and other coding agents pick up the conventions that ship with your version of the CMS.

```bash
tcms skill:install
tcms skill:install --json
```

Composer installs run this for you on every `composer install` and `composer update`, so the skill always matches the installed `totalcms/cms`.

Zip installs run it by hand — once from the app folder after unpacking, and again after each update, since an update replaces `resources/`:

```bash
php resources/bin/tcms skill:install
```

The skill's paths are rewritten to match the layout it is installed into. Composer installs get `vendor/bin/tcms` and `vendor/totalcms/cms/resources/docs/`; zip installs get `php resources/bin/tcms` and `resources/docs/`.

Installing overwrites the existing copy — the skill is core-owned, so keep local notes outside `.claude/skills/totalcms/`.

The same run installs the skill of every enabled extension that ships one (a `skill/` directory next to its manifest — see [Agent Skill](docs/extensions/extension-points#agent-skill)) into `.claude/skills/{vendor}-{name}/`, and removes the folder of any extension that has since been disabled or removed. Only folders the command wrote are ever touched. `--check` covers them too, and exits `1` when any is stale.

#### Checking whether the installed skill is stale

An agent loads the skill text once, at the start of a session, so a copy that has fallen behind keeps steering the agent with old conventions. `--check` compares the installed copy against the shipped source and writes nothing:

```bash
tcms skill:install --check
tcms skill:install --check --json
```

Freshness is a **content hash**, not a version number: the install stamps a sha256 of the shipped skill files into `.claude/skills/totalcms/.skill-manifest.json` and into `SKILL.md`'s frontmatter. A CMS release that does not touch the skill leaves the check passing, and editing one reference file flags exactly that file.

Exit codes make it scriptable:

| Exit | Meaning |
|---|---|
| `0` | The installed skill matches the shipped source |
| `1` | Stale, or not installed at all |

After re-installing, start a new agent session — the skill text already loaded cannot replace itself.

Optionally, have Claude Code run the check for you at the start of every session with a `SessionStart` hook in `.claude/settings.json`:

```json
{
  "hooks": {
    "SessionStart": [
      {
        "hooks": [
          { "type": "command", "command": "vendor/bin/tcms skill:install --check" }
        ]
      }
    ]
  }
}
```
