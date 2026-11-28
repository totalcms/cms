---
title: "Filesystem"
description: "Explore the Total CMS filesystem structure including tcms-data directory, collection JSON files, object assets, indexes, and custom schema storage."
---

# Filesystem

By default all data for Total CMS is stored in
a folder called `tcms-data` in DOCUMENT_ROOT.
The location of this folder can be customized via the Total CMS configuration.

At the top level of this folder contains folders,
one for each collection.
The collection folder will contain a json file and
folder containing assets for each object.

JSON files are used to store all Total CMS data.
JSON supports complex data structures and can be
manually edited if there was a need.

## Collection Data

The following are the files and folder structures
used to store the data for a collection

### .meta.json

This file is used to store some meta data about the collection.

* **id**: The id of the collection
* **name**: The name of the collection
* **description**: The description of the collection
* **schema**: The schema that this collection conforms
* **url**: An optional URL that is the root URL for the object on the web.
  * This can be used to generate RSS feeds for blogs/podcasts or Sitemap files.
* **properties**: These are the default form labels, help text and field type
* **customProperties**: This allows you to override the default form values for a specific object ID.

For built-in schemas the defaults are imported from the schema file

```json
{
    "id"          : "text",
    "name"        : "Text",
    "description" : "Collection to contain bits of text used throughout the site.",
    "schema"      : "text",
    "url"         : "",
    "properties"  : {
        "id" : {
            "label"   : "Text ID",
            "help"    : "A unique ID for this text. No spaces or special characters.",
            "field"   : "slug",
            "factory" : "slug"
        },
        "text" : {
            "label"   : "Text",
            "help"    : "Edit the text here.",
            "field"   : "textarea",
            "factory" : "paragraph"
        }
    },
    "customProperties" : {
        "myoptions" : {
            "text" : {
                "label"   : "Selectable Text Options",
                "help"    : "Select one of the options.",
                "field"    : "select",
                "settings" : {
                    "options" : [
                        "Option 1",
                        "Option 2",
                        "Option 3",
                    ]
                }
            }
        },
        "aboutme" : {
            "text" : {
                "label" : "About Me",
                "help"  : "Write a little bit about yourself.",
                "field"  : "styledtext"
            }
        }
    }
}
```

### The Collection Table

Each collection folder holds a SQLite database, `.collection.db`.
It has one table with a row for every object in the collection
and a column for every property in the schema.
Listings, filters, sorts and lookups read this table,
so Total CMS does not have to open every object file to list a collection.

What the table is depends on the collection's [storage format](docs/collections/storage-format).

**In a JSON or markdown collection** the object files are the content, and the table is a copy of them:

- A save writes the object file first, then its one row.
- If the row cannot be written, the save still succeeds: the file is the content. Total CMS logs the failure, removes the table, and builds it again from the files the next time the collection is read.
- Deleting `.collection.db` is safe. The table is built again from the object files the next time the collection is read.
- A database that is damaged is deleted and rebuilt in the same way, and `tcms repair:index {collection}` does it on demand.
- A database the web server cannot write (one created by `root` from the command line, say) is replaced by one it can.
- Saving a schema queues a rebuild of every collection that uses it, directly or through a schema that inherits from it, so each row is read again through the new definition. The rebuild runs with the next `tcms jobs:process`.
- `tcms repair:index {collection}` rebuilds it on demand, and so does **Rebuild Index** in the admin.

**In a [SQLite collection](docs/collections/storage-format#the-sqlite-format)** there are no object files. The table is the content, so none of the above holds:

- **Never delete `.collection.db`.** That deletes the collection's objects.
- A damaged database is reported and left alone. Total CMS never deletes or rebuilds it. Restore it from a backup.
- If a row cannot be written, the save fails with an error and nothing is changed.
- A database the web server cannot write is an error, not something Total CMS replaces. Run `tcms` as the web server's user.
- Each row is synced to disk before a save returns.

A listing returns the properties named in the schema's
[Listing Properties](docs/schemas/reference#index).
When that list is empty, a listing returns every property.
Passwords are never returned.

SQLite keeps two working files beside the database while it is in use,
`.collection.db-wal` and `.collection.db-shm`.
Leave them alone. Do not copy the database while the site is writing to it,
and do not commit any of these files to git: see [Deployment](docs/operations/deployment#versioning-content-optional).
A collection's zip export leaves all of them out.

A file changed outside Total CMS (edited by hand, pulled from git, uploaded by FTP)
is not in the table until it is rebuilt.
Run `tcms repair:index {collection}` afterwards.

#### Updating from 3.6

Before 3.7 the index was a JSON file, `.index.json`.
The update queues a build of every collection's table, which runs with the next `tcms jobs:process`.
A collection that is read before its build has run builds its table then, so nothing waits on the queue.

The build removes `.index.json` when it finishes.
While that file is still there, Total CMS does not trust the collection's table, and builds it again.
This is what keeps a site right after it is rolled back to 3.6 and updated a second time:
3.6 writes `.index.json` and no rows, so the table it left behind is missing them.

### Object json

All of an object's data is store in a JSON file
that is named with the object's ID: `{id}.json`

This JSON file will contain all of the data for an object.

### Object Assets

All assets related to an object will be stored in
sub-folders within the collection.
There will be a folder named with the ID of the object.
Within that folder, there will be a folder for the property
of that object that stored the asset.

For example, if there was a blog post with a gallery property,
the image would be stored at `my-blog-post/gallery/image.jpg`.

## Schemas

Schemas allow us to verify the integrity of the data
before it's saved into the CMS. There are default schemas
that ship with Total CMS. However, you can also define your own custom schemas.

Schemas are stored as JSON files using the standard JSON Schema format.

### Default Schemas

All schemas that ship with Total CMS are stored
along with the source code in a schemas folder.
These schemas cannot be changed via the API.
You cannot create a custom collection with the
same name as any of the default schemas.

### Custom Schemas

You can create a custom schema when you want
to define a custom business object.
These custom schemas can have as many of the
supported properties as you want.
You get to define your own indexed and which
fields get added to the collection digest.

Custom schemas will be stored inside of a
`.schemas` folder inside the `tcms-data` directory.

## The .system Directory

`tcms-data/.system/` holds the installation's operational state — settings (`settings.json`), setup-wizard progress, extension state and permissions, OAuth signing keys, and (on zip installs) logs.

Lock files are kept in `tcms-data/.system/locks/`, in folders named after what each one guards. They are empty files that stop two requests from changing the same thing at once. No collection folder holds one. The job runner removes the ones nobody holds once a day, so their number does not grow with your orders and uploads. The folder can be left out of backups and git. A site updated from an earlier version has its old lock files (`.meta.json.lock` and others beside the data) removed by the update.

One file deserves a special call-out: **`site.key`** is your deployment's encryption secret, generated automatically the first time the `encrypt` Twig filter or an encrypted download URL is used. Values encrypted on this site can only be decrypted with this key. It is part of your deployment's identity: **always include `tcms-data/.system/` in backups**, and know that `tcms pull`/`push` sync it between environments automatically.

## Logs

Total CMS writes its log files to a layout-aware location:

- **Standard (zip) installs** — `tcms-data/.system/logs/`. Keeping logs inside the data directory means they **survive application updates**: the updater swaps the entire application directory, so logs stored there would be orphaned into the backup folder on every update.
- **Composer installs** — `logs/` at the project root. The project root is never touched by `composer update`, and a top-level `logs/` directory is the ecosystem convention.

Each log file covers one operational domain (`totalcms.log`, `access.log`, `importer.log`, `jobs.log`, `email.log`, `mcp.log`, `extensions.log`, `twig.log`, `license.log`). Warnings and errors from every domain are **also mirrored into `totalcms.log`** — when something is wrong, that is the one file to check; the channel prefix on each line (e.g. `license.WARNING:`) tells you which subsystem to dig into.

To override the location entirely, set `logger.path` in your `tcms.php`:

```php
$settings['logger']['path'] = '/var/log/totalcms';
```

The Log Analyzer in the admin dashboard (**Utilities → Log Analyzer**) reads from the configured location automatically.
