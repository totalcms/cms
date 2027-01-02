---
title: "JumpStart"
description: "Bootstrap new Total CMS projects with JumpStart data import and export for collections, schemas, objects, and Faker-based factory test data."
related:
  - collections/import
  - collections/export
  - twig/factory
---

# JumpStart

JumpStart is Total CMS's data import/export system that allows you to quickly set up new projects with
predefined content structures, collections, schemas, and sample data. Think of it as a blueprint for your
CMS that can be shared, modified, and reused across different projects.

**IMPORTANT**: JumpStart is not a full backup of your data. An export leaves out passwords and secret fields,
and it carries images and files only for the collections where you ask for them. For a backup, see
[Backups](operations/backups).

> **A JumpStart somebody else made?** Install it with the **Package Installer**, under Utilities. You see what it would add first, nothing you have is replaced, and it cannot create users. See [Packages](operations/packages).

## What JumpStart Can Be Used For

### 🚀 **Quick Project Setup**
- Bootstrap new projects with predefined collections and schemas
- Import sample content for development and testing
- Create consistent project structures across multiple sites

### 📋 **Content Templates**
- Share content structures between projects
- Create starter templates for specific industries or use cases
- Distribute pre-configured CMS setups to clients or team members

### 🔄 **Data Migration**
- Export data from one Total CMS instance and import to another
- Backup and restore content structures
- Transfer configurations between development, staging, and production

### 🎯 **Demo and Training**
- Provide sample data for demonstrations
- Create training environments with realistic content
- Showcase CMS capabilities with pre-populated data

## JumpStart Structure

A JumpStart definition is a JSON file containing:

```json
{
  "version": "1.0.0",
  "name": "My Project Template",
  "description": "A template for...",
  "collections": {
    "reserved": ["blog", "gallery", "text"],
    "custom": [...]
  },
  "schemas": [...],
  "objects": [...],
  "factory": [...],
  "accessGroups": [...]
}
```

### Reserved Collection Overrides

`reserved` entries can be either a plain string id (creates the collection with defaults) or an object with overrides. The object form keeps the built-in schema binding but lets you customise the URL, sorting, name, and other collection settings:

```json
{
  "collections": {
    "reserved": [
      "gallery",
      { "id": "blog", "url": "/blog/{id}", "sortBy": "date:desc" }
    ]
  }
}
```

Common overrides:

| Field | Purpose |
|-------|---------|
| `url` | Public URL pattern. Supports template placeholders (e.g. `/blog/{id}`); templated URLs are automatically pretty. |
| `prettyUrl` | Toggle pretty URLs for non-templated URL prefixes (ignored when `url` contains placeholders). |
| `sortBy` | Default sort (e.g. `date:desc`, `title:asc`). |
| `name` | Display name shown in the admin sidebar. |
| `properties` | Settings for single properties of this collection, keyed by property name. |

`properties` sets what the collection's **Schema Overrides** hold: the label, help text or settings of one property, for this collection only. Write only what the kit changes:

```json
{
  "collections": {
    "reserved": [
      {
        "id": "blog",
        "properties": {
          "image": {
            "help": "The cover photo of the post.",
            "settings": { "watermark": { "marktext": "© Example Studio" } }
          }
        }
      }
    ]
  }
}
```

On a site that already has the collection, the entry is merged into the properties the collection has. Other properties keep their settings, and so do the other settings of the same property. A list (an array of values) is replaced as a whole. You do not need to write the property's `field`: it comes from the schema. A property the schema does not have is reported as an error and skipped; the rest of the entry still applies.

This is how a starter kit installs on top of an existing site without undoing its setup. A sync (`tcms push` / `tcms pull`) is different: it makes the collection's settings equal to the source's.

### Access Groups

`accessGroups` holds the [access groups](docs/auth/access-groups) the JumpStart's collections and pages use, in the same shape as `tcms access-group:get`:

```json
{
  "accessGroups": [
    {
      "id": "dealers",
      "description": "Dealer portal",
      "operations": ["read"],
      "permissions": { "collections": { "allowed": ["price-sheets"], "operations": ["read"] } }
    }
  ]
}
```

Import is **additive**. A group the site does not have is created. A group the site already has is never changed, and the import report lists it as `Access group dealers: exists, kept`. Check those lines: the same id can grant something different on this site. The `admin` group is never written.

Creating a group grants permissions, so only a super admin, their admin API key (every endpoint and every method), or `tcms jumpstart:import` on the command line can import access groups. Any other import reports `Access groups: refused` and imports the rest.

Access groups are imported first, so collections, pages and users that name a group find it. Auth collections are created before the other custom collections, so a collection whose [`ownerCollection`](docs/collections/settings#ownercollection) or [`accessCollection`](docs/collections/settings#accesscollection) names one finds it too.

## Export Behavior

When you export your current CMS data to JumpStart format:

### ✅ **What Gets Exported**
- **Objects**: the objects of each collection you asked for are added to the `objects` array. The command line and the API export every object
- **Collection Definitions**: Both reserved and custom collection configurations
- **Custom Schemas**: Any custom schemas you've created
- **Collection Settings**: Labels, sorting, and other collection configurations
- **Access Groups**: the groups that exported collections (`groups`, `registrationGroups`), pages (`accessGroups`) and users (`groups`) name. The built-in groups (`admin`, `default`, `editor`, `viewer`) are left out; every site has its own
- **How collections are written**: a reserved collection (one whose id is a built-in schema, such as `blog`) exports in the object form under `reserved`, with its settings. A collection that only *uses* a built-in schema under its own id, such as a `dealers` collection on the `auth` schema or `builder-pages` on `builder-page`, exports under `custom` with its `schema` set, so it is recreated under the same id. Object counts and the storage format are left out; the importing site keeps its own.

### ❌ **What Gets Removed**
- **Passwords and secrets**: `password` and `secret` fields are left out at every depth, inside cards and decks too. The importing site sets its own.
- **Images and files, unless you ask for them**: a JumpStart JSON file holds no binaries, so image, file, gallery and depot fields are left out of it. Tick **Images and files** beside a collection on the export form, or pass `--files` on the command line, and the export is a zip that carries them. See [Exporting with Images and Files](#exporting-with-images-and-files).

### 🔧 **What Supports Factory Generation**
- **Images**: Can use factory rules such as `"image": "imageBlur"`, or `"image": "imageShapes(1280,720,f3e7dc|e07a5f|3d405b)"` for shapes in your own colors (see [Factory](docs/twig/factory))
- **Galleries**: Can use factory rules to generate sample gallery items

> **Note**: Schema-level `factory` definitions apply only to entries in the
> `factory` array. Objects imported through the `objects` array are treated
> as real data — only image/gallery faker rules written directly into the
> object data are generated, and any property you omit falls back to its
> schema default (it is never faker-filled).

> **💡 Tip**: You may want to review and clean up the exported objects before creating your final JumpStart
> definition. Consider moving repetitive objects to the factory array for easier maintenance.

## Working with the Factory Array

The factory array allows you to generate multiple objects with fake data instead of storing each individual
object. This is more efficient and flexible than having dozens of similar objects in the objects array.

### Basic Factory Configuration

```json
{
  "factory": [
    {
      "collection": "blog",
      "count": 10,
      "data": {
        "title": "sentence",
        "content": "paragraphs",
        "date": "date",
        "featured": "boolean"
      }
    }
  ]
}
```

### Factory with Specific ID

```json
{
  "factory": [
    {
      "collection": "text",
      "id": "welcome-message",
      "data": {
        "text": "Welcome to my site!"
      }
    }
  ]
}
```

### Moving Objects to Factory

Instead of having many similar objects, you can:

1. **Export your data** to see the objects array
2. **Identify repetitive objects** (like multiple blog posts or products)
3. **Move them to factory** configuration
4. **Update the data rules** to use Faker generators

**Before (objects array):**
```json
{
  "objects": [
    {
      "collection": "blog",
      "id": "post-1",
      "data": {"title": "My First Post", "content": "Lorem ipsum..."}
    },
    {
      "collection": "blog",
      "id": "post-2",
      "data": {"title": "Another Post", "content": "More content..."}
    }
    // ...more similar posts
  ]
}
```

**After (factory array):**
```json
{
  "factory": [
    {
      "collection": "blog",
      "count": 5,
      "data": {
        "title": "sentence",
        "content": "paragraphs",
        "featured": "boolean"
      }
    }
  ]
}
```

### Available Faker Rules

Common Faker rules you can use in factory data:

- **Text**: `"word"`, `"sentence"`, `"paragraph"`, `"paragraphs"`
- **Numbers**: `"randomFloat(2, 10, 100)"`, `"numberBetween(1, 100)"`
- **Dates**: `"date"`, `"dateTimeBetween('-1 year', 'now')"`
- **Names**: `"name"`, `"firstName"`, `"lastName"`
- **Contact**: `"email"`, `"phoneNumber"`, `"address"`
- **Web**: `"url"`, `"domainName"`
- **Images**: `"imageBlur"` (for filtered image generation)
- **Lists**: `"tags(1, 5)"` (generates 1-5 tag items)

### Factory Filtering

During import, certain field types are automatically filtered:

- **Image fields** are skipped during factory generation to avoid file dependencies
- **File fields** are skipped for the same reason
- **Gallery fields** support factory generation but files are filtered

## Using JumpStart

### Importing JumpStart Data

#### In the admin

1. Go to **[Admin Utils → JumpStart](/admin/utils/jumpstart)**. The page is for super admins.
2. Choose a JumpStart `.json` file, or a JumpStart zip (see below). A theme or an extension is not taken here: it goes to the [Package Installer](operations/packages#install-a-package-in-the-admin).
3. Select **Review Import**

Nothing is imported yet. The next page lists what the file would do, one row for each schema, collection, access group and template, and one row for the objects of each collection:

| Row | Meaning |
|---|---|
| **Add** | The site does not have it. The import creates it. |
| **Keep yours** | The site already has it. The import does not change it. |
| **Replace** | The site already has it, and the file's version takes its place. Shown only when you ask for it. |
| **Left out** | The import does not bring it, and the note says why. |

As it arrives, an import only adds. Two choices above the list change that, and the list updates when you tick one:

- **Replace schemas and templates this site already has.** The file's schema or template takes the place of yours, and a built-in collection such as `blog` takes the file's settings (its URL, its sort order). Objects, custom collections and access groups that are already on the site are kept either way.
- **Create the users in this file.** Objects for a collection people sign in to are user accounts, and they are left out unless you tick this. The page then says how many accounts the import creates and how many of them are in the `admin` group. An export never carries passwords, so an account from an export gets a random password, and its owner sets their own with **Forgot Password**. An account with a password written in the file can sign in with it at once.

Untick a row to leave it out. Rows that need it are left out with it: a collection cannot be added without its schema, and objects cannot be added without their collection.

When the import brings something that runs code or decides who gets in (templates, automations, access groups, a collection people sign in to), the page lists it under **Read before you import** and asks you to tick a box first.

Select **Import**. The last page shows what was created and anything that could not be imported.

This page is for your own exports. A theme, an extension, a JumpStart somebody else made, or a link from the store goes to the [Package Installer](operations/packages#install-a-package-in-the-admin), which is not offered the two choices: a package only adds.

#### From the API or the command line

`POST /import/jumpstart` and `tcms jumpstart:import` apply the whole file at once, with no review step:

```bash
POST /import/jumpstart
Content-Type: application/json

{
  "version": "1.0.0",
  "name": "My Template",
  // ... your jumpstart definition
}
```

They replace schemas and templates the site already has, give a built-in collection the file's settings, and create every new object in the file, user accounts included. Objects, access groups and custom collections that are already on the site are kept. Use them for your own files.

What the API brings depends on who is asking:

| Who sends the file | Automations, access groups and admin accounts |
|---|---|
| A super admin's session | Imported |
| An API key with every endpoint and every method (your admin key) | Imported |
| An API key limited to some endpoints or some methods | Refused |

A refused part is reported as an error, such as `Object auth/sam: refused`, and the rest of the file is imported. An admin account is an account in the `admin` group of the collection admins sign in to. A limited key does not create one, does not change one that is there, and does not generate accounts in that collection from factory rules. Accounts in any other group, and in any other collection, are imported as before.

The two differ in small ways. The API reports a custom collection the site already has as an error, and cannot save a user account that has no password in the file. The command line keeps the collection without an error, and gives such an account a random password, so its owner sets their own with Forgot Password.

A JumpStart zip (see below) is imported the same way: choose it on the JumpStart page, post it to the same endpoint as a file upload, or run `tcms jumpstart:import site.zip`.

The command line can also show what a file would do:

```bash
tcms jumpstart:import site.json --dry-run       # what the import would add, replace and keep; changes nothing
```

`--dry-run` prints the plan the import then runs, so the two cannot differ: the same rows, and the same file with no limit on its size.

`tcms jumpstart:import` is for your own export. A file somebody else made is a [package](operations/packages), and has its own command:

```bash
tcms package:install kit.zip
tcms package:install https://packages.example.com/kit.zip --sha256=3f2a…
```

`package:install` only adds: what the site has is kept, no users are created, the command shows the file and asks first, and what runs code needs `--trust` or a yes at the prompt. A file at an https address needs its SHA-256, and is deleted once it has been installed.

### Exporting Your Data

Go to **[Admin Utils → JumpStart](/admin/utils/jumpstart)** and find **Export JumpStart Data**. One form decides what goes into the file:

1. **Collections.** Tick the collections to export. Each brings its settings and its schema, with the schemas that one is built from: a parent schema, and the schemas behind its cards and decks.
2. **Content**, for each ticked collection:

   | Choice | What goes into the file |
   |---|---|
   | **No content** | The collection only. It arrives empty. |
   | **All objects** | Every object in the collection. |
   | **Specific objects** | The objects you tick. Offered for a collection of up to 200 objects. |
   | **Factory sample content** | None of your objects. The file asks the importing site to make a number of sample objects (1 to 500) from the schema. This writes an entry in the [factory array](#working-with-the-factory-array). |

   **Set all ticked** at the top of the column sets every ticked collection at once.
3. **Images and files**, for each collection that exports objects. See below.
4. **More schemas.** Tick a schema that no ticked collection uses, to send it too.
5. **Templates.** None, all the Site Builder templates, or the ones you tick.
6. **Name and description.** Whoever imports the file sees both on the review step.

Select **Export JumpStart Data**. The next page lists what went into the file and anything that was left out, and the download starts. The file is kept for one hour.

Access groups that the exported collections, pages and users name go with them. Passwords and secret fields never do.

**Safe to share** turns the export into a package for somebody else: it leaves out users, access settings and templates, and the form switches off what a share may not hold. See [Share What You Built](operations/packages#share-what-you-built).

From the command line:

```bash
tcms jumpstart:export --output=my-site.json                 # everything
tcms jumpstart:export menu locations --output=menu.json     # two collections, their schemas and their objects
tcms jumpstart:export --share menu --name="Coffee Shop"     # a package anyone can import
```

Named collections export without the templates. The API endpoint `GET /export/jumpstart` is unchanged.

### Exporting with Images and Files

Tick **Images and files** beside a collection that exports its objects, and the export is a zip instead of a JSON file:

```
my-site-jumpstart-20261223-101500.zip
├── jumpstart.json
└── files/
    └── menu/latte/image/latte.jpg
```

`jumpstart.json` is the same definition, with a `files` list that says which object and field each file belongs on. Alt text, captions, credits, tags and focal points go with the files. The zip is the same format a [package](operations/packages#images-and-files) uses, without the manifest.

From the command line, `--files` takes the images and files of every exported object:

```bash
tcms jumpstart:export --files --output=my-site.zip
tcms jumpstart:import my-site.zip
```

What to know:

- **Files go on objects the import creates.** An object the site already has is left alone, and so are its files.
- **A file or a depot with a password on it is left out.** The password cannot travel, and without it the file would arrive unlocked. The page after the export, and the command line, say how many were left out.
- **The admin packs and takes up to 2,000 files and 500 MB.** A zip larger than your server's upload limit cannot be uploaded at all. The command line has neither limit, so move a large site with `tcms jumpstart:export --files` and `tcms jumpstart:import`.
- **Files stored in a bucket by the S3 Uploads extension stay in the bucket.** Only their records travel.

### Demo JumpStart

Total CMS includes a demo JumpStart file at `resources/jumpstart/demo.json` that showcases various collection types and demonstrates best practices for structuring JumpStart data.

## Best Practices

### 📝 **Planning Your JumpStart**
- Start with essential collections and schemas
- Use factory for repetitive content
- Keep unique objects in the objects array
- Document your JumpStart purpose in the description field

### 🧹 **Cleaning Up Exports**
- Remove test or temporary objects before finalizing
- Convert similar objects to factory rules
- Update factory data to use appropriate Faker rules
- Test your JumpStart definition on a fresh install

### 🔄 **Maintenance**
- Version your JumpStart definitions
- Update factory rules as your content structure evolves
- Test imports regularly to ensure compatibility
- Document any custom requirements or setup steps

---

**Related Documentation:**
- [Factory Documentation](docs/twig/factory) - Learn more about factory data generation
- [Import/Export](docs/collections/import) - General import/export functionality
- [Schema Reference](docs/schemas/reference) - Understanding Total CMS data structures