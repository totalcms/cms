---
title: "Packages"
description: "Install an extension, a theme or a JumpStart package from a link or a file, see what it would add first, share collections you built as a package, and choose which hosts the admin may download from."
related:
  - operations/jumpstart
  - site-builder/starters
  - extensions/overview
  - extensions/safety
  - extensions/cli
updated: "2026-12-23"
---

# Packages

A package is something made elsewhere that you add to your site. There are three kinds:

| Kind | What it is | The file |
|------|------------|----------|
| **Extension** | PHP code that adds features | A zip with an `extension.json` |
| **Theme** | Templates, assets and sample content to build a [Site Builder](site-builder/overview) site from | A zip with a `manifest.json` and Twig templates in `layouts/` or `pages/` |
| **JumpStart** | Schemas, collections and sample content | A zip with a `jumpstart.json`, or the `.json` file on its own |

All three install the same way, from a link or from a file, and both show you what they would add before anything is written.

## Install a Package in the Admin

Open **Utilities**, then **Packages**. The page is at `/admin/utils/packages` and is for super admins; **Extensions → Install Extension** links to it too. Under the two forms it lists the packages this site has installed.

1. **Give the package.** Paste its link and its SHA-256, or choose a file from your computer.
2. **Review it.** Total CMS downloads the file, checks it, and lists what it would add. Nothing is installed yet.
3. **Install.** The file you reviewed is the file that is installed. It is not downloaded a second time.

An extension arrives switched off. You enable it from the Extensions page, after the usual [review](extensions/safety).

A theme is only stored. Your pages, templates and content stay as they are until you [build a site from it](#themes).

### What the Review Shows

Each line is one thing in the package:

| Label | Meaning |
|-------|---------|
| **Add** | Your site does not have it. It will be created. |
| **Update** | An installed extension or theme is replaced by this version. An extension's settings are kept. |
| **Keep yours** | Your site already has one with that name. Yours stays as it is. |
| **Left out** | A package may not bring this. It is skipped. |

A JumpStart package only adds:

- **Nothing is replaced.** A schema, collection, template, access group or object you already have is kept, with its settings and its images. This is stricter than a [JumpStart import](operations/jumpstart), which replaces a schema of the same name.
- **No users.** Objects for a collection people sign in to are left out, so a package cannot arrive with an account somebody else knows the password of.
- **Code and access need a separate yes.** If the package holds automations, Twig templates, access groups or a collection people sign in to, the review names each one, and you tick a box to say you trust the author. Without the tick, nothing in the package is installed.

### Links from a Store

A store page can open the install page with the link already filled in:

```
https://example.com/admin/utils/packages?url=https://totalcms.co/…/coffee-shop.zip&sha256=…
```

Opening that link only fills in the form. Nothing is downloaded until you press **Review Package**, and nothing is installed until you press **Install**.

## Which Hosts the Admin Downloads From

The install page downloads from `totalcms.co` and its subdomains, over https, and from nowhere else. This is what stops a link on some other website from walking a signed-in admin into installing a package its author chose.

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

Every package installed from a link is checked against a SHA-256, a fingerprint of the file. If the file that arrives is not the one the link describes, it is deleted and nothing is installed.

To get the SHA-256 of a file you host yourself:

```bash
shasum -a 256 coffee-shop.zip
```

## Install a Package from the Command Line

```bash
tcms package:install coffee-shop.zip
tcms package:install coffee-shop.zip --dry-run      # show what it would add, install nothing
tcms package:install https://packages.example.com/coffee-shop.zip --sha256=3f2a…
tcms package:list                                   # what this site has installed
```

The command prints the same review, then asks. See the [CLI reference](extensions/cli) for every option.

## Share What You Built

Sharing packs collections you built into a JumpStart package: one zip that anyone can install on their own Total CMS site. A menu and opening hours for a coffee shop, a staff directory, a recipe collection with its photos.

In the admin, open **Utilities → Packages** and choose **Share What You Built**, or use **Share as a Package** on a collection's Export page, which opens the same page with that collection ticked.

1. Give the package a name and a description. Whoever installs it reads both before they say yes.
2. Tick the collections to share. The schema of each one goes with it, along with the schemas that one is built from: a parent schema, and the schemas behind its cards and decks.
3. Choose whether the content goes too. It is off to start with, so a share is the structure only: empty collections, ready to fill.
4. Choose **Download Package**, and send the file to anyone.

From the command line:

```bash
tcms package:share --list                                  # what can be shared, and why the rest cannot
tcms package:share menu locations --name="Coffee Shop"     # structure only
tcms package:share menu --name="Coffee Shop" --content     # with its objects, images and files
tcms package:share menu --name="Coffee Shop" --content --no-files -o ~/Desktop
```

The command prints the SHA-256 of the file, which is what a store shows beside a package.

### What a Share Holds

| | In a share |
|---|---|
| **Collections** | Name, labels, description, URL, sort order and form settings. |
| **Schemas** | Your own schemas, whole. A schema that ships with Total CMS is not copied: the other site already has it. |
| **Content** | Only when you ask. Each object as it is, without its password and secret fields, at every depth of its cards and decks. |
| **Images and files** | Only with content, and only when you leave **with their images and files** on. Alt text, captions, tags and focal points go with them. |
| **Public reading** | A collection anyone can read on your site is readable on theirs, so its content shows on a page. |

### What Never Goes into a Share

- **Users.** A collection people sign in to cannot be shared, and a package cannot create a user.
- **Commerce.** Orders, customers, products, carts and everything else Commerce owns stay on your site.
- **Passwords and secrets.** Password and secret fields are removed, and so is any file or depot with a password on it. The command and the page say how many were left out.
- **Who may reach a collection.** Access groups, public writing, registration and ownership settings stay home. The collection arrives closed to the public, apart from reading.
- **Templates and pages.** Templates are code, and pages are no use without them. Those travel in a [theme](#themes).
- **How the site runs.** Automations, mail templates, data views, MCP prompts and the like.
- **Collections on an extension's schema.** The other site would need the extension first.

Because of that, a share installs without the question about trusting its author: there is nothing in it that runs or opens a door.

> **Check the content before you share it.** Content is copied as it is. Look for names, email addresses and notes you would not publish. A photo also keeps what is stored inside it, such as the place it was taken.

### Limits

A share holds up to 5,000 objects, 2,000 files and 500 MB. Past that, share the structure and send the content another way, such as a [JumpStart export](operations/jumpstart).

A gallery or depot inside a card or a deck item is left behind: a package can only put an image or a file back there. Galleries and depots on the object itself travel whole, folders included.

To put a share in a store, give it a package id (`vendor/name`) and a version under **For a package you will list in the store**, or with `--id` and `--package-version`.

## Make a JumpStart Package

The Share page writes this for you. To build one by hand:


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

The manifest is optional. A zip with only a `jumpstart.json`, or the `.json` file by itself, installs too.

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
- **A package may bring 2,000 files and 500 MB.** A larger one is refused before anything is installed.

The review counts the images and files for each collection, with their size.

> The `.json` file by itself has no `files` folder. Installed that way, the objects arrive without their images, and the review says so.

## Themes

A theme is a [starter](site-builder/starters) that comes from outside Total CMS. It is a starter folder, zipped:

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

The manifest has the fields of a [JumpStart package's](#make-a-jumpstart-package), with one difference: a theme's `id` is required. It is the name you build a site from.

| In the zip | What it is |
|------------|------------|
| `layouts/`, `pages/`, `partials/`, `macros/` | Twig templates. A theme has at least one in `layouts/` or `pages/`. |
| `assets/` | CSS, JavaScript, images, fonts and media. |
| `jumpstart.json` | Optional. The pages, and any schemas, collections and sample content. See [Starter Data](site-builder/starters#starter-data-jumpstartjson). |
| `files/` | Optional. The images the sample content uses, with a [`files` list](#images-and-files) in the JumpStart. |
| `README.md`, `screenshot.png` | Optional. Kept with the theme. |

Anything else in the zip is left out, and the review says how many files that is. A template folder gives only its `.twig` files, and `assets/` only web file types. The reason is where assets end up: in your site's document root, where a script would run on the server.

### Install a Theme

Install it like any package. The review shows the number of templates and assets, and what building a site from it will add.

A theme always asks for your trust. Its templates and its JavaScript are code: they run on your site, and in your visitors' browsers, once you build from it. Install a theme only from an author you trust.

Installing stores the theme in `tcms-data/themes/{vendor}/{name}`. Installing a newer version replaces the stored copy. A site you already built from the older one is not changed.

### Build a Site from a Theme

```bash
tcms builder:init --list          # the starters, then the themes you installed
tcms builder:init acme/aurora
```

`builder:init` does what it does for a [starter](site-builder/starters): it copies the templates and assets, then adds the pages and sample content. For a theme the sample content follows the rules of a package. It only adds, and it creates no users.

It is for a new site. If the site already has page templates, `builder:init` stops and says so. `--force` overwrites templates of the same name.

## What Is Installed

Total CMS keeps a list of installed packages in `tcms-data/.system/packages.json`: the kind, id, name and version of each, when it was installed, and the link and SHA-256 it came from. `tcms package:list` prints it.
