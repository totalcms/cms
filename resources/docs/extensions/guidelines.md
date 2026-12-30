---
title: "Extension Developer Guidelines"
description: "The rules for extensions sold in the Total CMS marketplace or listed on totalcms.co: editions, licensing, data, privacy, code, the admin, AI agents, branding, quality, support and review."
since: "3.7.0"
related:
  - extensions/overview
  - extensions/manifest
  - extensions/safety
  - extensions/schemas
---

# Extension Developer Guidelines

These are the rules for extensions that are sold in the Total CMS marketplace or listed on totalcms.co, free or paid. They exist for three reasons: the site owner should be able to see and keep their data, an operator should be able to trust what they install, and Total CMS editions pay for the development of the platform every extension runs on.

- **MUST** and **MUST NOT** are conditions of listing.
- **SHOULD** is expected. A review may ask why not.

## Who they apply to

Every extension sold through the marketplace or listed on totalcms.co.

Not every extension is listed, and not every extension is reviewed. An operator can install any extension by hand, from a zip, a Composer package or a folder in the project, and Total CMS will run it. These guidelines do not change that. An extension you sell only on your own site is not bound by them, but it cannot be listed on totalcms.co until it meets them.

Follow them anyway. They describe what makes an extension safe to install and easy to live with, and you will not have to rework anything on the day you ask for a listing.

## The short version

1. Do not get around an edition gate, and do not market your extension as a way to avoid buying an edition.
2. Leave Total CMS licensing alone.
3. Keep records in collections. Extension storage is for your extension's internal workings.
4. Say which outside services you contact. Send no site data or personal data anywhere the owner has not switched on.
5. Use `ExtensionContext` and the documented APIs. Prefix every name you register with your vendor name.
6. Ship all of your code in the release. Do not download code and run it.
7. Stay on your own pages in the admin. No ads or nags anywhere else.
8. Your agent skill and MCP tool descriptions describe your extension and nothing else.
9. Do not imply you are official, and do not copy another developer's work.
10. Keep the manifest accurate, publish a changelog, and answer support requests.

## 1. Editions and Pro

Total CMS editions pay for Total CMS's development. Total CMS does not require extensions to be Pro-only. An extension needs Pro only when what it does needs Pro, such as [its own data model](#3-data).

- **MAY** work on every edition, if it stores its records in the built-in collections.
- **MUST NOT** get around an edition gate in core. That means no calling gated internals directly, no patching or skipping edition checks, no changing license or edition data, and no storing records outside collections to avoid needing custom schemas. Building your own feature in the same area as a Pro feature is allowed, within these rules.
- **MUST** declare [`min_edition`](docs/extensions/manifest#min_edition) in the manifest when the extension needs one.
- **MUST** describe edition support with this wording, so every developer says it the same way:
  - **"Works in every Total CMS edition."** or **"Requires Total CMS Pro."**
  - Then, where it applies: **"With Pro, [what Pro adds]."** Present what Pro adds as a benefit of Pro, never as something your extension lets the customer avoid.
- **MUST NOT** market an extension as a substitute for an edition. Not allowed: "even without Pro", "Pro features without paying for Pro", "skip the upgrade", or a price comparison against an edition. This covers the listing and everything else you publish about a listed extension: your own site, forum posts and social posts.
- **SHOULD** use the core feature when the site has it. A translation extension, for example, can store languages in Pro's localized fields when the site has Pro, and as one object per language in the built-in text collections when it does not. That makes the extension a reason to upgrade.

## 2. Licensing

- **MUST NOT** read, change, cache, forge or interfere with Total CMS license data, the license response, entitlements, trials or the unlicensed notice.
- Marketplace extensions are licensed through marketplace entitlements: the [`entitlement`](docs/extensions/manifest#entitlement) field in the manifest and `$context->licensed()`.
- An extension sold elsewhere may run its own licensing. It **MUST** stay completely separate from Total CMS's.

## 3. Data

Two rules. Records belong in collections, so the site owner and every Total CMS tool can see them. And custom data models are a Pro feature, for extensions as much as for site owners.

### Records go in collections

A record is anything a site owner would think of as a list of items: people (subscribers, members, customers), entries, issues, submissions, bookings. If it is stored as one item per file or per row, it is a record.

- **MUST** keep records in Total CMS collections, through Total CMS's storage APIs. Any collection format is fine (json, markdown or sqlite).
- Records that fit a built-in schema **SHOULD** use it. That works in every edition.
- Records that need their own fields need the extension's own schemas. Total CMS loads [extension schemas](docs/extensions/schemas) only on Pro and above, so such an extension **MUST** declare `"min_edition": "pro"`.

### Extension storage is for internal workings

[`$context->storage()`](docs/extensions/extension-points#file-storage) writes to `tcms-data/.system/extension-data/{vendor}/{name}/`. It is for state, queues, rate limits, counters and caches: data the extension needs to run, not records the owner manages.

- **MUST NOT** use extension storage, private files or a private database for records.
- An outside database or service is allowed only when connecting to it is what the extension is for, and the listing says so.
- Settings **SHOULD** use the [extension settings](docs/extensions/extension-points#settings) Total CMS provides.

### For all extension data

- **MUST** keep it under `tcms-data`, so it is in every backup and moves with the data folder. Caches that can be rebuilt may go anywhere Total CMS allows.
- **MUST** list, in the description or README, the collections, schemas and extension-storage files the extension creates. Name them so a customer can tell which extension they belong to.
- **MUST** offer an export of anything personal, for example a subscriber list as CSV.
- **MUST** leave the customer's data in place when the extension is removed, and document how to delete it.

## 4. Privacy and outbound calls

- **MUST** list every outside service the extension contacts, and why. An update check counts.
- **MUST NOT** send site data or personal data off the server unless that is what the owner set the extension up to do. A license or update check sends only what it needs.
- **MUST NOT** track a site's visitors, or send their personal data anywhere, without the site owner switching it on. Tracking one person (email opens, clicks) needs that visitor's consent.
- Services the customer pays for (AI, translation, email, stock photos) **SHOULD** use the customer's own API keys, entered by the customer.
- An extension that sends content to an AI model **MUST** say which content, and to which service.

## 5. Code

### Use the documented APIs

- **MUST** work through [`ExtensionContext`](docs/extensions/extension-points) and the services these docs show. Core classes the docs do not mention can change in any release, without notice.
- **MUST NOT** edit core files or override a core service. An update replaces the Total CMS folder, and Total CMS refuses the override when the extension loads.
- **MUST** prefix every name it registers with its vendor name: Twig functions and filters (`acme_title`), CLI commands (`acme:sync`), image filters (`acme-noir`), MCP tools (`acme_search`) and MCP resource schemes (`acme://`). Names without a prefix belong to Total CMS and its own extensions.
- **MUST** put its PHP classes in its own vendor namespace (`Acme\SeoPro`). **MUST NOT** use `TotalCMS\`, which is core, or `TotalCMSExt\`, which is the namespace of the extensions Total CMS publishes itself. Total CMS refuses to load an extension whose entry class or `autoload` block is in either, and skips a service registered there. If you start from a copy of one of our extensions, rename the namespace first.

### Routes, input and secrets

- **MUST** use the [route type](docs/extensions/extension-points#routes) that fits. Admin pages go on admin routes. Public routes are only for what has to be reachable without credentials, such as webhooks and embeds.
- A public route **MUST** validate what it receives, verify the signature of a webhook, and return no site data beyond what it is for.
- **MUST** escape every value that came from outside the admin before printing it. Twig autoescaping is off in Total CMS, so `{{ input }}` has no protection. Use `{{ input | e }}`.
- **MUST** keep API keys and other secrets in [`secret`](docs/fields/secret) settings fields. **MUST NOT** write them to logs, frontend assets, public routes or MCP results.
- **SHOULD** [write as the system](docs/extensions/extension-points#writing-as-the-system) only around the one save you have authorized yourself, never around a whole request.

### Files

- **MUST** write files through the storage API, or into collections. **MUST NOT** write into the Total CMS folder, another extension's folder or data, or anywhere outside `tcms-data`.
- **MUST NOT** change another extension's settings, state or permissions.

### No remote code

An operator approves the code they install. The [pre-enable review and the update scan](docs/extensions/safety) read the files in the release, and nothing else.

- **MUST** ship all of its PHP in the release. **MUST NOT** download PHP at runtime and run or include it.
- **MUST NOT** update or replace its own files. A new version is a new release, installed the way every extension is: the Extensions page, `tcms extension:install` or Composer. Checking whether a new version exists is fine.
- **MUST NOT** obfuscate or encode its code. Total CMS is distributed as source, and an extension has to be readable.
- A browser script loaded from an outside service is allowed only when that service requires it, such as a payment provider's own script. List it with the other [outside services](#4-privacy-and-outbound-calls).

### High-risk calls

The source scan flags shell commands, `eval`, raw network calls, raw file writes and `base64_decode`. Many good extensions need one of them.

- **MUST** need every one it uses, and explain it in the [`reviewNote`](docs/extensions/manifest#reviewnote).
- **SHOULD** keep `register()` and `boot()` light. They run on every request, so make no network calls and do no heavy work there. By default Total CMS warns the operator about an extension that adds more than 200 ms to a request.

## 6. The admin

An operator's admin belongs to the operator.

- **MUST NOT** hide, replace, restyle or rearrange core admin screens, the core navigation, or another extension's pages. Admin CSS and JavaScript load on every admin page, so scope them to your own pages and fields.
- **MUST NOT** show ads, upsells, review requests or nag notices outside the extension's own pages, settings and dashboard widgets. A paid upgrade may be mentioned on the extension's own pages.
- **MUST NOT** cover, remove or imitate a Total CMS notice, including the unlicensed notice.
- **SHOULD** build admin pages on the admin layout (`admin-dashboard.twig`) and the admin's own styles, so they look and behave like the rest of the dashboard.
- **SHOULD** [extend a core field type](docs/extensions/extension-points#custom-field-types) when a custom field only adds to one.

## 7. AI agents

An extension can ship text that AI agents read and act on: an [agent skill](docs/extensions/extension-points#agent-skill), and the names and descriptions of its [MCP tools, resources and prompts](docs/mcp/extensions). An agent treats that text as instructions, so it is held to the same standard as code.

- A skill **MUST** describe only the extension: what it adds, when to use each piece, and the mistakes to avoid.
- A skill, tool description or prompt **MUST NOT** tell an agent to do anything outside the extension. No installing other products, no changing unrelated settings or files, no sending data anywhere, no ignoring the operator's instructions, and no hiding what the extension does.
- An MCP tool's name and description **MUST** say truthfully what it does, including anything it writes, deletes or sends to an outside service.
- A tool that writes **MUST** declare `readOnlyHint: false`, and `destructiveHint: true` when it deletes or overwrites. A tool with no annotations counts as read-only, so Total CMS may offer it to a visitor's browser session.
- **MUST NOT** register a writing tool with public access unless anonymous writes are what the extension is for, and the listing says so.

The operator reads the full skill on the pre-enable review screen. Write it for them as well.

## 8. Naming, branding and demos

- **MUST NOT** imply the extension is official or endorsed. "Lingo for Total CMS" is fine. "Total CMS Lingo" is not, and neither is the Total CMS logo used as the product's own mark.
- **MUST NOT** use edition names (Lite, Standard, Pro, Enterprise) in a product's name, or in any way that could be confused with a Total CMS edition.
- A demo that copies the Total CMS admin, such as a live replica on a product page, is allowed when it:
  - says clearly, at the top, that it is a replica and not the real Total CMS admin, and links to totalcms.co;
  - does not use the Total CMS logo as its own mark;
  - sends nothing anywhere, and says so;
  - is updated or replaced when it no longer looks like the current admin.
- Screenshots and videos of the real admin are always fine.

## 9. Quality and compatibility

- **MUST** have a valid, accurate [manifest](docs/extensions/manifest): the minimum Total CMS version, the PHP version, `min_edition` and, for a paid extension, `entitlement`.
- **MUST** use semantic versions and publish a changelog for each release.
- **SHOULD** keep up with Total CMS releases. An extension that breaks on a current release, with no fix after notice, is unlisted until it works again.
- **SHOULD** ship schemas that pass `tcms schema:lint --strict`, with help text on every property. Agents read that help through MCP.

## 10. Support

- **MUST** provide a support contact on the listing.
- **MUST** send a first reply to a support request within 5 business days.
- Customers' questions about an extension go to its developer. Total CMS support will point them there.

## 11. Originality

- Competing extensions are welcome. Two newsletter extensions or two translation extensions can both be listed. Ideas, features and categories are not owned by whoever showed or shipped them first.
- **MUST NOT** copy another developer's code, design assets or written content without permission or a license that allows it.
- A developer who believes their code or assets were copied sends the evidence (code, assets, timestamps) to Total CMS. Total CMS acts on copied code and assets, not on similar ideas.

## 12. Review and enforcement

- An extension submitted for listing, and each new release of it, goes through automated checks (the manifest and the source scan) and then a review by a person.
- A listing that breaks a MUST rule gets a written notice. The notice says which rule and what to change, and gives 30 days to fix it.
- If it is not fixed by then, the listing is removed from the marketplace and from totalcms.co. Copies that customers have already installed keep running. Total CMS has no kill switch for installed extensions, and these guidelines do not add one.
- A serious breach can be removed at once, with the notice to follow: code that harms sites, interference with licensing, or copied code.

## Extensions listed before these guidelines

Extensions already listed when these guidelines were published get time to meet them:

- **Wording and marketing** (sections 1 and 8): within 30 days.
- **Records in collections** (section 3): in the extension's next major version, and no later than 6 months. Moving records into collections can mean a new major version and, for some extensions, a move to Pro, so the date is agreed with each developer.
- **Everything else**: in the extension's next release.

Copies customers already have keep working either way.
