---
title: "Storage Format"
description: "Store a collection's objects as JSON files, markdown files with YAML frontmatter, or rows of a SQLite database"
related:
  - collections/settings
  - operations/deployment
  - fields/styled-text
---

# Storage Format

A collection stores its objects in one of three formats:

| Format | Where an object lives | Use it for |
|---|---|---|
| `json` (the default) | `{collection}/{id}.json` | Most content |
| `markdown` | `{collection}/{id}.md`: YAML frontmatter for every property, plus a body written in plain text | Content people would rather edit in a text editor or a git repository: documentation sites, markdown-first blogs |
| `sqlite` | A row of `{collection}/.collection.sqlite`. There is no file per object | Records that code writes and nobody edits by hand: orders, logs |

Most of this page is about markdown. [The SQLite format](#the-sqlite-format) has its own section.

## Choosing a format

**Storage Format** is a setting on the collection, chosen when you create it: `json` (the default), `markdown` or `sqlite`. It appears next to `singleton` in the collection form.

The format is **fixed after creation**. Once a collection exists, the setting shows in the form as disabled, with a hint pointing at the convert command — and posting a changed `format` through the collection API is rejected with a 400. This is deliberate: the setting on disk and the files on disk must always agree, and the only thing allowed to change both together is `tcms collection:convert`. The same schema can back a JSON collection, a markdown collection and a SQLite collection — format is a property of the collection, not the schema.

## The file

In markdown mode, an object is a single `.md` file. Frontmatter is YAML holding every property except the body; the body is the raw value of the schema's `content` property, when `content` is string-typed. Here's `load-more.md` from a documentation collection:

```markdown
---
id: load-more
title: "Load More"
description: "Add HTMX-powered infinite scroll…"
related:
  - twig/render
  - twig/cmsgrid-tag
audience: intermediate
updated: 2026-08-27
---

# Load More

Total CMS provides "load more" helpers…
```

`content` becomes the body only when the schema declares it as `type: string`, or gives it one of the field types `text`, `textarea`, `markdown`, or `styledtext`. If the schema has no `content` property, or `content` isn't one of those, the file is frontmatter only — everything (including a non-string `content`, if the schema happens to have one) stays in the YAML block, and the file just has no body section. A schema whose `content` is a `styledtext` (Tiptap) field still works: the body section holds that field's HTML, written verbatim. It reads oddly if you're expecting markdown syntax, but it round-trips losslessly, and Total CMS never asks you to open the file — the admin form still edits it as rich text.

The file name — not any `id:` line in the frontmatter — is always the object's id. An `id:` property is optional in hand-written frontmatter, and if it's present but disagrees with the file name, it's ignored; renaming the file is the only way to change an object's id.

Multi-line frontmatter strings (a long `description`, for example) are written as YAML literal blocks (`key: |`) rather than escaped one-liners, so they stay readable on disk. A schema with no string-typed `content` still gets a full frontmatter block holding every one of the object's properties — there's simply no body section after it, not an empty frontmatter block. The body itself, when there is one, is written verbatim with exactly one trailing newline; extra blank lines at the end of a textarea or markdown field's value are not preserved on disk the way they would be in a JSON string.

## Editing files by hand

This is the point of the feature, and the one real caveat: a `.md` file edited outside Total CMS bypasses schema validation entirely. There's no field-type checking, no required-property enforcement — whatever YAML and body text you write is what gets parsed back.

A hand-edited file also **does not show in listings until the collection's table is rebuilt**. This is the same for JSON files edited by hand:

```
edit → commit → deploy → tcms repair:index {collection}
```

Whichever format a collection uses, it has a table, `.collection.sqlite`, with a row for every object. Listings, filters and sorts read the table. In a JSON or markdown collection the files are the content and the table is a copy of them, so it can always be rebuilt. In a SQLite collection the table is the content. See [The Collection Table](docs/operations/filesystem#the-collection-table).

An edit made through the admin, the API or the CLI writes its own row, so it needs no rebuild. [`tcms deploy`](docs/operations/deployment#the-tcms-deploy-command) queues a rebuild of every JSON and markdown collection, for the files a deploy brings. Saving a schema queues one too, for each JSON or markdown collection that uses the schema, so old values are read again through the new definition. `tcms repair:index` also refreshes any objects that were already cached from before the edit, right after it rebuilds the index, so a request in flight can't keep serving the old contents. The admin's Rebuild Index button (`PUT /collections/{collection}/index`) does the same for **markdown** collections only: those are the ones you edit by hand, and clearing a large JSON collection's object cache on every click would cost far more than it helps. A save clears the cached copy of the object it saves, and no other.

If a hand-edited file can't be parsed — broken YAML, a malformed frontmatter fence — it is **skipped** when the index is rebuilt rather than failing the whole build. The skip is logged with a warning naming the file ("Skipping unreadable object file"), so a typo in one page doesn't take down the rest of the collection; it just won't show up in the index (or the admin, API, or Twig) until it's fixed and the index is rebuilt again. `tcms repair:index` also prints which ids were skipped (and includes them under `skipped` in `--json` output), so you don't have to go looking in the log to find the typo.

Concurrency note: converting a collection (below) is safe against interruption, but it isn't safe against a simultaneous edit — an object saved through Total CMS while the converter happens to be rewriting that same object can lose whichever write loses the race. Run `collection:convert` in a quiet window (no admin/API traffic against the collection) rather than during normal editing.

## Converting an existing collection

To change an existing collection's format, use the CLI:

```bash
tcms collection:convert docs --to=markdown
tcms collection:convert docs --to=markdown --dry-run
tcms collection:convert docs --to=json
```

This section is about converting between JSON and markdown. Converting to or from SQLite works differently: see [Converting to and from SQLite](#converting-to-and-from-sqlite).

The collection's `format` setting flips **first**, before any object is rewritten — so every new write, from this command or anything else, immediately lands in the target format. Then each object still in the old format is rewritten: its new file is written before its old file is deleted, so every object stays readable throughout the run regardless of which format it's currently in. Once all objects are converted, the index is rebuilt.

Because which objects still need converting is decided by each file's actual extension rather than by the (already-flipped) setting, the command is **safe to interrupt and re-run**: an object already in the target format is recognized and **skipped**, so re-running after an interruption (or just running it again) finishes only what's left. Human-readable output reports how many objects were converted, how many were already in the target format and skipped, and lists any that failed; `--json` includes `converted`, `skipped`, and `failed` counts/lists.

An object that can't be read (unparseable file) or can't be written (fails schema validation on save) is reported as failed and left as-is, rather than aborting the whole run — the command exits non-zero when anything failed, and each failure line says which it was ("Could not read '…'" vs "Could not write '…'"); `--json`'s `failed` is a map of id → `"read"`/`"write"` for the same reason. `--dry-run` reports what would happen without writing anything (and without flipping the setting). Assets folders (`{id}/`, holding uploaded images and files for an object) and external code-field sidecars are untouched by conversion — only the object's own JSON or markdown file moves.

## The SQLite format

A SQLite collection keeps every object as a row of one database file, `{collection}/.collection.sqlite`. There is no `{id}.json` and no `{id}.md`.

It is an ordinary collection in every other way. It has a schema like any other, and the admin, the REST API, Twig, listings, queries, MCP, object history and restore, JumpStart and `tcms push`/`pull` all work the same.

### When to pick it

Pick it for records that code writes and nobody edits by hand: orders, payments, logs, form submissions that arrive by the thousand. A save writes one row. A busy collection does not fill a folder with small files it has no use for as files.

Keep JSON or markdown for content: pages, posts, products, anything a person edits or a team keeps in git.

### What it gives up

- **Editing an object as a file.** There is no file to open.
- **Git.** The database is a binary file that changes on every save. It must not be committed.
- **Copying one object as a file.** Use the object's zip download or an export; both give you the object as JSON.

### What stays the same

- **Uploaded files.** Images, files, galleries and depots stay on disk in `{collection}/{id}/`, exactly as in any collection.
- **External code fields.** Their code stays in its sidecar file.
- **Exports.** The object zip, the collection zip, JumpStart and `tcms collection:export` hold each object as JSON, whatever the format.

### The check before one is created

A JSON collection can always be rebuilt from its files. A SQLite collection has only its database. So before a collection can be created as SQLite, or converted to it, Total CMS checks that the data folder can hold one: it creates a small database there, writes to it, opens it again, reads the row back and runs SQLite's integrity check. If any step fails, the collection is not created and the message gives the reason.

### What to know when you run one

- **A save is on disk before it returns.** Each row is synced to disk as it is written.
- **A damaged database is reported, never repaired by itself.** In a JSON or markdown collection a damaged table is deleted and rebuilt from the files. A SQLite collection has no files to rebuild from, so Total CMS reports the damage and leaves the file alone. Restore it from a backup.
- **Do not delete `.collection.sqlite`.** In a SQLite collection that file is the objects.
- **Run `tcms` as the web server's user.** A database created or last written by another user (`root`, a deploy user) may not be writable by the web server. In a JSON or markdown collection Total CMS replaces a table it cannot write. In a SQLite collection it cannot, so a save fails with an error until the file's owner is fixed.
- **`tcms repair:index` leaves a sound one alone.** There are no files to rebuild it from. Its table is only rebuilt, from its own rows, when a property changed kind, and Total CMS does that itself.
- **The database knows it is the objects.** It carries a mark of its own, so deleting the collection and creating it again does not turn its objects into a copy to be thrown away. Created again as SQLite, the collection has its objects back. Total CMS refuses to create a JSON or markdown collection over such a database.
- **The schema cannot have two properties that differ only by case** (`name` and `Name`). An older version allowed that. Rename one before you create or convert the collection.

### Backing it up

The database is one file, `.collection.sqlite`, with `.collection.sqlite-wal` and `.collection.sqlite-shm` beside it while the site is using it. Two safe ways to back it up:

- Copy the collection's folder **while the site is not writing to it** (maintenance mode, or a stopped web server). A copy taken mid-write can be incomplete.
- Export it: `tcms collection:export {collection} --output={collection}.json`, or a JumpStart export. Both write the objects as JSON and are safe at any time. `--format=zip` adds the uploaded files.

Object history still works: each change to an object is kept in the backups folder as JSON, and can be restored from **Utilities → Backups**. See [Backups](docs/operations/backups).

### Converting to and from SQLite

```bash
tcms collection:convert orders --to=sqlite
tcms collection:convert orders --to=sqlite --dry-run
tcms collection:convert orders --to=json
```

**Into SQLite**, nothing is removed until every object is known to be in the table:

1. The data folder check runs. If it fails, the command stops.
2. The table is rebuilt from the object files.
3. Every row is compared with its file. A row that differs is written again from the file and read back.
4. Only when every row holds what its file says, and the collection has the same objects it had at step 2, does the collection become SQLite. Only then are the object files removed.

One file that cannot be read, or one row that cannot hold what its file says, and the collection is left exactly as it was: still JSON or markdown, with every file in place. The command exits non-zero and names the object. In `--json` output `failed` maps the id to `"read"` (the file could not be read) or `"verify"` (the row did not match the file).

**Out of SQLite**, every row is written as an object file while the collection is still SQLite. The rows are only read, never saved again. The collection takes its new format last, and only if nothing else wrote to it meanwhile; otherwise the files are written again, up to three times. If an object cannot be written (`"write"`), the files written so far are removed and the collection stays SQLite. On success the rows stay, as the table every JSON and markdown collection has.

Only what the schema describes is converted: a key in a hand-edited object file that is not one of the schema's properties has no column to go to, and is not carried into SQLite.

A conversion that is stopped halfway, in either direction, leaves the collection as it was. Run the same command again.

**Run it while nothing is writing to the collection** (maintenance mode, or a quiet hour). If objects are added or removed during a conversion into SQLite, or the collection is written to during every attempt out of it, the command stops with "changed while it was being converted" and converts nothing.

Uploaded files and external code fields are not touched in either direction.

## A documentation site

The immediate use case: `resources/docs/**/*.md` already looks exactly like a markdown collection. A `docs` schema with five frontmatter properties plus a `content` body reproduces the existing file layout with no file changes:

| Property | Field |
|---|---|
| `title` | text |
| `description` | text |
| `related` | list |
| `audience` | select |
| `updated` | date |
| `content` | markdown |

Since `content` is a `markdown` field (string-typed), it becomes the body of each `.md` file — the same body Total CMS's own docs already carry. Render it in a template with the `|markdown` filter (see [Twig Markdown Integration](docs/twig/markdown)):

```twig
{{ page.content|markdown }}
```

## What does not change

Everything above the object repository works exactly the same regardless of format: the REST API, MCP tools, Twig (`cms.collection.objects()`, filters, etc.), `tcms push`/`pull` sync, JumpStart import/export, zip exports, uploads, and the admin interface. All of it reads and writes through the same repository, and none of it needs to know or care which format a collection uses.

Two things do depend on the format. A [starter kit export](docs/site-builder/starters) always leaves a SQLite collection empty, because a starter lives in git and these collections hold records. And [`tcms deploy`](docs/operations/deployment#the-tcms-deploy-command) queues no rebuild for a SQLite collection, because a deploy brings no object files for it.
