---
title: "Packages"
description: "A package is an extension, a theme or a JumpStart made elsewhere. Install one from a file or a store link with the Package Installer, see what it would add first, share what you built as a package, and choose which hosts the admin may download from."
related:
  - operations/jumpstart
  - site-builder/starters
  - extensions/overview
  - extensions/safety
  - extensions/cli
updated: "2027-01-02"
---

# Packages

A package is something made elsewhere that you add to your site. There are three kinds:

| Kind | What it is | The file |
|------|------------|----------|
| **Extension** | PHP code that adds features | A zip with an `extension.json` |
| **Theme** | Templates, assets and sample content to build a [Site Builder](site-builder/overview) site from | A zip with a `manifest.json` and Twig templates in `layouts/` or `pages/` |
| **JumpStart** | Schemas, collections and sample content | A zip with a `jumpstart.json`, or the `.json` file on its own |

All three are installed with the admin's **Package Installer**, from a file or from a link the store gives you. Each shows what it would add before anything is written. An extension can also be installed from **Extensions → Install Extension**.

The Package Installer is for what somebody else made. Your own export goes back in on the **JumpStart** page, which can replace what the site has and create users. See [Importing JumpStart Data](operations/jumpstart#importing-jumpstart-data).

## Install a Package in the Admin

Open **Utilities**, then **Package Installer**. The page is at `/admin/utils/package-install` and is for super admins. It lists the packages this site has installed.

1. **Choose the file**, under **Install a Package**, and select **Review Package**. A link from a store skips this step.
2. **Review it.** Total CMS checks the file and lists what it would add, one row at a time. Nothing is installed yet.
3. **Install.** The file you reviewed is the file that is installed. A file from a link is not downloaded a second time.

An extension arrives switched off. You enable it from the Extensions page, after the usual [review](extensions/safety).

A theme builds your site from its templates, assets and sample content. See [Install a Theme](#install-a-theme).

### What the Review Shows

Each line is one thing in the package:

| Label | Meaning |
|-------|---------|
| **Add** | Your site does not have it. It will be created. |
| **Update** | An installed extension or theme is replaced by this version. An extension's settings are kept. |
| **Keep yours** | Your site already has one with that name. Yours stays as it is. |
| **Left out** | A package may not bring this. It is skipped. |

Untick a row to leave it out. A package only adds:

- **Nothing is replaced.** A schema, collection, template, access group or object you already have is kept, with its settings and its images.
- **No users.** Objects for a collection people sign in to are left out, so a package cannot arrive with an account somebody else knows the password of.
- **Code and access need a separate yes.** If the package holds automations, Twig templates, access groups or a collection people sign in to, the review names each one, and you tick a box to say you trust the author. Without the tick, nothing in the package is installed.

The Package Installer never offers to replace a schema or to create users, whether the file came from a link or from your computer. Those two choices are on the JumpStart page, for your own exports: see [Importing JumpStart Data](operations/jumpstart#importing-jumpstart-data). The one thing a package can replace is a theme's own files, and only when you ask: see [When Your Site Already Has a Site](#when-your-site-already-has-a-site).

### Links from a Store

A store page can open the Package Installer with a package's link:

```
https://example.com/admin/utils/package-install?url=https://totalcms.co/…/coffee-shop.zip&sha256=…
```

Opening that link downloads nothing. The page shows the link and its SHA-256 and waits for **Review Before Installing**. The review is the same one a file gets, and nothing is installed until you press **Install**.

A link to `/admin/utils/jumpstart?url=…` is sent on to the Package Installer.

## Which Hosts the Admin Downloads From

The Package Installer downloads from `totalcms.co` and its subdomains, over https, and from nowhere else. This is what stops a link on some other website from walking a signed-in admin into installing a package its author chose.

To allow another host, such as your agency's own package server, name it in `tcms.php`:

```php
return [
    'packages' => [
        'allowHosts' => ['packages.example.com'],
    ],
];
```

A file you choose from your computer is not held to this list, and neither is the command line.

## The SHA-256

Every package that comes from a link is checked against a SHA-256, a fingerprint of the file. If the file that arrives is not the one the link describes, it is deleted and nothing is imported.

To get the SHA-256 of a file you host yourself:

```bash
shasum -a 256 coffee-shop.zip
```

## Packages on the Command Line

`tcms package:install` installs a theme or a JumpStart somebody else made. An extension has its own command. Both take a file or an https address with `--sha256`, show what the file would add, and ask before they change anything.

```bash
tcms package:install coffee-shop.zip                          # a JumpStart somebody else made
tcms package:install aurora.zip                               # a theme
tcms package:install coffee-shop.zip --dry-run                # show what it would add, install nothing
tcms package:install https://packages.example.com/coffee-shop.zip --sha256=3f2a…
tcms extension:install acme-reviews.zip                       # an extension
```

`package:install` holds the file to the rules above: it only adds, it creates no users, and what runs code needs `--trust` or a yes at the prompt. `--dry-run` prints the plan the install then runs, so what it shows is what happens.

Your own export is not a package. `tcms jumpstart:import` is the plain import for it: it replaces schemas and templates and creates users. See the [CLI reference](extensions/cli) for every option.

## Share What You Built

Sharing packs collections you built into a JumpStart package: one zip that anyone can import on their own Total CMS site. A menu and opening hours for a coffee shop, a staff directory, a recipe collection with its photos.

In the admin, open **Utilities → JumpStart** and go to **Export JumpStart Data**. **Share as a Package** on a collection's Export page opens the same form with that collection ticked.

1. Tick **Safe to share**. Collections that can never go into a share are switched off, each with the reason.
2. Tick the collections to share. The schema of each one goes with it, along with the schemas that one is built from: a parent schema, and the schemas behind its cards and decks. A schema can also be shared by itself, under **More schemas**.
3. Choose the content of each collection. It starts as **No content**, so a share is the structure only: empty collections, ready to fill. **All objects** or **Specific objects** send your own content, with or without its images and files. **Factory sample content** sends none of yours: the importing site fills the collection with made-up objects, built from the schema.
4. Give the package a name and a description. Whoever imports it reads both before they say yes.
5. Select **Export JumpStart Data**. The next page says what went into the file and what was left out, and the download starts.

From the command line:

```bash
tcms jumpstart:export --list                                        # what can be shared, and why the rest cannot
tcms jumpstart:export --share menu locations --name="Coffee Shop"   # structure only
tcms jumpstart:export --share menu --name="Coffee Shop" --content   # with its objects, images and files
tcms jumpstart:export --share menu --name="Coffee Shop" --content --no-files -o ~/Desktop
```

The command prints the SHA-256 of the file, which is what a store shows beside a package.

### What a Share Holds

| | In a share |
|---|---|
| **Collections** | Name, labels, description, URL, sort order and form settings. |
| **Schemas** | Your own schemas, whole. A schema that ships with Total CMS is not copied: the other site already has it. |
| **Content** | Only when you ask. Each object as it is, without its password and secret fields, at every depth of its cards and decks. |
| **Sample content** | A request for a number of made-up objects, up to 500 for a collection. The importing site generates them from the schema. |
| **Images and files** | Only with content, and only for the collections where **Images and files** is ticked. Alt text, captions, tags and focal points go with them. |
| **Public reading** | A collection anyone can read on your site is readable on theirs, so its content shows on a page. |

### What Never Goes into a Share

- **Users.** A collection people sign in to cannot be shared, and a package cannot create a user.
- **Commerce.** Orders, customers, products, carts and everything else Commerce owns stay on your site.
- **Passwords and secrets.** Password and secret fields are removed, and so is any file or depot with a password on it. The command and the page say how many were left out.
- **Who may reach a collection.** Access groups, public writing, registration and ownership settings stay home. The collection arrives closed to the public, apart from reading.
- **Templates and pages.** Templates are code, and pages are no use without them. Those travel in a [theme](#themes).
- **How the site runs.** Automations, mail templates, data views, MCP prompts and the like.
- **Collections on an extension's schema.** The other site would need the extension first.

Because of that, a share is imported without the question about trusting its author: there is nothing in it that runs or opens a door.

> **Check the content before you share it.** Content is copied as it is. Look for names, email addresses and notes you would not publish. A photo also keeps what is stored inside it, such as the place it was taken.

### Limits

A share holds up to 5,000 objects, 2,000 files and 500 MB. Past that, share the structure and send the content another way, such as an export [for yourself](operations/jumpstart#exporting-your-data) from the command line.

A gallery or depot inside a card or a deck item is left behind: a package can only put an image or a file back there. Galleries and depots on the object itself travel whole, folders included.

To put a share in a store, give it a package id (`vendor/name`) and a version under **Marketplace details**, or with `--id` and `--package-version`.

## Make a JumpStart Package

**Safe to share** writes this for you. To build one by hand:

A JumpStart package is a zip with two files, and a `files` folder when it brings images or files:

```
coffee-shop.zip
├── manifest.json
├── jumpstart.json
└── files/
    ├── latte.jpg
    └── guides/allergens.pdf
```

`jumpstart.json` is the file `tcms jumpstart:export` writes. `manifest.json` says what the package is:

```json
{
    "format": 1,
    "id": "acme/coffee-shop",
    "name": "Coffee Shop",
    "version": "1.2.0",
    "description": "A menu, your locations and opening hours.",
    "requires": ["commerce"]
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `format` | No | The package layout this file follows. `1` today. A site refuses a number it does not know, and says to update Total CMS. |
| `id` | No | `vendor/name`, lower case. The package's name in a store. A package with an id has one entry in the installed list, replaced by each newer version. |
| `name` | No | Shown in the review. Falls back to the JumpStart's own name. |
| `version` | No | Falls back to the JumpStart's own version. |
| `description` | No | One or two sentences, shown above the review. |
| `requires` | No | What the site must have. `commerce` is the only value today. |

The manifest is optional. A zip with only a `jumpstart.json`, or the `.json` file by itself, is imported too. That is what an export for yourself writes.

Everything may sit inside one top-level folder, which is what you get when you compress a folder in Finder.

### Images and Files

A JumpStart file is JSON, so it holds no images. A package carries them in its `files` folder, and `jumpstart.json` says where each one goes in a `files` list:

```json
{
    "objects": [
        { "collection": "drinks", "id": "latte", "data": { "id": "latte", "title": "Latte" } }
    ],
    "files": [
        {
            "collection": "drinks",
            "id": "latte",
            "property": "image",
            "file": "files/latte.jpg",
            "meta": { "alt": "A latte on a wooden table" }
        },
        { "collection": "drinks", "id": "latte", "property": "gallery", "file": "files/latte-2.jpg" },
        { "collection": "drinks", "id": "latte", "property": "downloads", "file": "files/guides/allergens.pdf", "folder": "guides" }
    ]
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `collection`, `id` | Yes | The object the file belongs to. It must be one of the package's own `objects`. |
| `property` | Yes | An image, file, gallery or depot field of that object. |
| `file` | Yes | Where the file is in the package. It starts with `files/`. |
| `meta` | No | What you could type in the admin's edit dialog: `alt`, `link`, `tags`, `featured`, `focalpoint` and `credit` for an image; `download`, `comments` and `tags` for a file. |
| `folder` | No | For a depot: the folder the file goes in. |
| `child` | No | For an image or file inside a card or a deck: the field inside it. `image` for a card, `item-id/image` for a deck item. `property` is then the card or the deck. |

A file is stored the way an upload in the admin is: the site reads the image's size and colors itself, and gives the file a clean name.

- **An image field or a file field holds one file.** A second line for the same field replaces the first.
- **A gallery or a depot gains one file per line**, in the order of the list.
- **Only the package's new objects get files.** An object your site already has keeps its own images.
- **Some files are left out.** A script or a program (`.php`, `.exe` and the like) is never stored. The review says how many were left out.
- **A package may bring 2,000 files and 500 MB.** A larger one is refused before anything is imported.

The review counts the images and files for each collection, with their size.

> The `.json` file by itself has no `files` folder. Imported that way, the objects arrive without their images, and the review says so.

## Themes

A theme is a package that builds a site: templates, assets, pages and sample content. It has the layout of a [starter](site-builder/starters) folder, zipped:

```
aurora.zip
├── manifest.json
├── layouts/default.twig
├── pages/home.twig
├── partials/nav.twig
├── macros/
├── assets/css/style.css
├── jumpstart.json
└── files/hero.jpg
```

```json
{
    "format": 1,
    "id": "acme/aurora",
    "name": "Aurora",
    "version": "1.0.0",
    "description": "A calm theme for a studio or a small shop."
}
```

The manifest has the fields of a [JumpStart package's](#make-a-jumpstart-package), with one difference: a theme's `id` is required. It is the name your site records the theme under.

| In the zip | What it is |
|------------|------------|
| `layouts/`, `pages/`, `partials/`, `macros/`, `email/` | Twig templates. A theme has at least one in `layouts/` or `pages/`. `email/` holds [email layouts](notifications/mailer#your-own-email-layout). |
| `assets/` | CSS, JavaScript, images, fonts and media. |
| `jumpstart.json` | Optional. The pages, and any schemas, collections and sample content. See [Starter Data](site-builder/starters#starter-data-jumpstartjson). |
| `files/` | Optional. The images the sample content uses, with a [`files` list](#images-and-files) in the JumpStart. |
| `README.md`, `screenshot.png` | Optional. For the person who opens the zip, and for a store listing. They are not copied to the site. |

Anything else in the zip is left out, and the review says how many files that is. A template folder gives only its `.twig` files, and `assets/` only web file types. The reason is where assets end up: in your site's document root, where a script would run on the server.

### Install a Theme

Choose the zip in the Package Installer, follow a link from the store, or run:

```bash
tcms package:install aurora.zip
tcms package:install aurora.zip --dry-run
tcms package:install https://packages.example.com/aurora.zip --sha256=3f2a…
```

Installing a theme builds your site from it, in one step:

1. Its templates are copied into Site Builder.
2. Its assets are copied into the assets folder of your document root.
3. Its pages, schemas, collections and sample content are added.

The review shows all of it before anything is written: how many templates and assets are new, which ones your site already has, and what the sample content adds.

A theme only adds. A template or an asset your site already has under the same name is kept as it is, and so is a page, a schema, a collection or an object. A theme creates no users.

### When Your Site Already Has a Site

A theme is made for an empty site. On a site that already has pages and templates, the theme's home page, layout and anything else with a name you already use are left out, and the rest is added beside what you have. The result can be a mix of the two.

The review tells you before anything is written:

- A notice at the top says how many of the theme's templates and assets your site already has.
- **Files this site already has** lists each one by name.
- Every page, object, schema and collection that is kept has its own row, marked **Keep yours**.

To take the theme's templates and assets in place of your own, tick **Replace the templates and assets this site already has**. The rows change from **Keep yours** to **Replace**, and a second box asks you to confirm the files in the list. Your versions are not kept, so back them up first if you may want them again.

On the command line, the same choice is `--replace`:

```bash
tcms package:install aurora.zip --replace
```

Replacing covers templates and assets only. A page, an object, a schema or a collection your site already has is kept either way.

A theme always asks for your trust. Its templates and its JavaScript are code: they run on your site, and in your visitors' browsers. Install a theme only from an author you trust. On the command line that is a yes at the prompt, or `--trust` where there is no terminal.

### A Theme Is a One-Time Import

Total CMS keeps no copy of the theme. Once it is installed, the templates, assets and content are your site's own: edit them as you would anything else. There is nothing to remove later, and a newer version of the theme does not change what you have edited.

Installing a newer version works like the first install. It adds the templates and assets that are new, and keeps the ones your site already has unless you choose to replace them.

`tcms builder:init` is for the starters that ship with Total CMS. It does not list or install themes.

## What Is Installed

A package is a one-time import: nothing of the file is kept. What Total CMS keeps is a list of installed packages in `tcms-data/.system/packages.json`: the kind, id, name and version of each, when it was installed, and the link and SHA-256 it came from. The Package Installer shows it under **Installed Packages**.

A plain JumpStart file you chose yourself, with no package id, is an import like any other and is not listed.
