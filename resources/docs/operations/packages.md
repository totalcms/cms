---
title: "Packages"
description: "Install an extension or a JumpStart package from a link or a file, see what it would add first, and choose which hosts the admin may download from."
related:
  - operations/jumpstart
  - extensions/overview
  - extensions/safety
  - extensions/cli
updated: "2026-12-23"
---

# Packages

A package is something made elsewhere that you add to your site. There are two kinds:

| Kind | What it is | The file |
|------|------------|----------|
| **Extension** | PHP code that adds features | A zip with an `extension.json` |
| **JumpStart** | Schemas, collections and sample content | A zip with a `jumpstart.json`, or the `.json` file on its own |

Both install the same way, from a link or from a file, and both show you what they would add before anything is written.

## Install a Package in the Admin

Open **Extensions**, choose **Install Extension**, then **Install a package**. The page is at `/admin/packages/install` and is for super admins.

1. **Give the package.** Paste its link and its SHA-256, or choose a file from your computer.
2. **Review it.** Total CMS downloads the file, checks it, and lists what it would add. Nothing is installed yet.
3. **Install.** The file you reviewed is the file that is installed. It is not downloaded a second time.

An extension arrives switched off. You enable it from the Extensions page, after the usual [review](extensions/safety).

### What the Review Shows

Each line is one thing in the package:

| Label | Meaning |
|-------|---------|
| **Add** | Your site does not have it. It will be created. |
| **Update** | An installed extension is replaced by this version. Its settings are kept. |
| **Keep yours** | Your site already has one with that name. Yours stays as it is. |
| **Left out** | A package may not bring this. It is skipped. |

A JumpStart package only adds:

- **Nothing is replaced.** A schema, collection, template, access group or object you already have is kept. This is stricter than a [JumpStart import](operations/jumpstart), which replaces a schema of the same name.
- **No users.** Objects for a collection people sign in to are left out, so a package cannot arrive with an account somebody else knows the password of.
- **Code and access need a separate yes.** If the package holds automations, Twig templates, access groups or a collection people sign in to, the review names each one, and you tick a box to say you trust the author. Without the tick, nothing in the package is installed.

### Links from a Store

A store page can open the install page with the link already filled in:

```
https://example.com/admin/packages/install?url=https://totalcms.co/…/coffee-shop.zip&sha256=…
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

## Make a JumpStart Package

A JumpStart package is a zip with two files:

```
coffee-shop.zip
├── manifest.json
└── jumpstart.json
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

Both files may sit inside one top-level folder, which is what you get when you compress a folder in Finder.

> A JumpStart carries no images or files yet. Image, gallery, file and depot fields arrive empty.

## What Is Installed

Total CMS keeps a list of installed packages in `tcms-data/.system/packages.json`: the kind, id, name and version of each, when it was installed, and the link and SHA-256 it came from. `tcms package:list` prints it.
