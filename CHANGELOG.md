# Total CMS Changelog

All notable changes to Total CMS will be documented in this file.

## [3.7.0] - Unreleased

### Security

- **Two security fixes in how passwords are handled.** Update as soon as you can. **Behavior change:** a password shorter than the `minLength` of its property is refused on every save, and the password reset form asks for that length where it asked for 4 characters
- **A security fix in importing with an API key.** Update as soon as you can. **Behavior change:** a JumpStart import by a key limited to some endpoints or methods refuses an account in the `admin` group, and reports it as refused. A key with every endpoint and every method now imports automations and access groups too, as a super admin's session does. See [From the API or the command line](https://docs.totalcms.co/operations/jumpstart#from-the-api-or-the-command-line)
- **A security fix in what an API key may do to user accounts.** Update as soon as you can. **Behavior change:** on an API key, All Collections now means the site's content. A key reaches a collection of users (`auth`, or any collection on the `auth` schema) only when that collection is selected by name, or when the key has every endpoint and every method; other keys get a `403` there, for reads as well as writes. If an integration reads or manages users with a limited key, create a new key for it with its user collections ticked. See [User Collections](https://docs.totalcms.co/apis/api-keys#user-collections)
- **A security fix in the API's template rendering.** Update as soon as you can. **Behavior change:** a `template` parameter that is a path, not a template id, is refused with a 400

### Added

- **Extensions: four things an extension no longer does for itself.** `"autoload": {"psr-4": {...}}` in `extension.json` loads the extension's own classes, as the same block in `composer.json` does, so a copy installed from a zip needs no `require_once` list; a namespace takes one folder or a list of them. `$context->installCollection()` creates the collection an extension keeps its records in, once, and leaves one that is there as its owner has it. It answers with `Created`, `Existing` or `Skipped`, so an installer can tell a collection that was already there from one the site cannot have, and it refuses a collection stored in another `format` than the one the extension names. `$context->queueAutomation()` queues a run of the extension's own automation for the next tick. And `$context->setting()` reads a setting nobody has saved yet as the default its settings schema declares, where it used to read as empty until the form was saved once. See [Manifest](docs/extensions/manifest#autoload), [Schemas](docs/extensions/schemas#installing-a-collection) and [Extension Points](docs/extensions/extension-points#settings).
- **Extensions can look up objects without reading a whole index.** `IndexReader::find()` with a `RowQuery` (conditions, an order, a page) is now part of the documented PHP API, with `RowResult` as its answer: "the orders of this customer", "the newest twenty", "is this email taken" are answered from the collection's index and stay quick as it grows. `MoneyFormatter`, which writes a `Money` as "$19.99", is documented for extensions too. See [Finding Objects in an Index](docs/apis/php-api#finding-objects-in-an-index).
- **Event webhooks (Pro).** Register a URL with `POST /api/webhooks` and Total CMS sends it a signed JSON `POST` when an object is created, updated or deleted, for the collections you pick or for all of them. It also sends `import.completed`, the store's `order.*` and `subscription.*` events, and `stock.low` and `stock.out`. A webhook that an API key registers is sent during the save, with a 2 second limit, so a workflow tool hears of a change at once; one that fails goes to the job queue and is tried again. Register it with `"instant": false`, or add it in the admin without **Send instantly**, and it goes through the job queue only, so a save never waits on the receiver. A URL whose host has a private address, or none, is refused when the webhook is registered, not only when an event is sent; the new `webhooks.allowHosts` setting names the hosts on your own network that a webhook may call anyway, such as a self-hosted n8n. A webhook is switched off after 10 failures in a row. An API key needs the new **Webhooks** endpoint, and can only register a webhook for collections it can read. Site owners see, name, add and remove webhooks, and show a signing secret again, under Utilities → Webhooks. It is what lets a tool such as Activepieces start a workflow the moment content changes. See [Event Webhooks](https://docs.totalcms.co/apis/event-webhooks)
- **A schema can keep its collections for the site's own code.** `"systemOnly": true` at the top of a schema means only the site itself writes objects in a collection on that schema: an admin, an API key and an MCP client are refused. It is for records an extension keeps and changes through its own actions. Writes to such a collection are bookkeeping, not content changes: they stay out of the activity log and the search index, and start no event automation or event webhook. See [systemOnly](docs/schemas/validation#systemonly).
- **ImageWorks uses libvips where the server has it.** A resize, crop or change of format is made several times faster and with far less memory: a 6000×4000 photo at 1200 px takes 53 ms and 102 MB, where Imagick takes 315 ms and 343 MB. It needs the libvips library, PHP's `ffi` extension and `ffi.enable=true`; without them nothing changes. Images with a filter or a watermark are made by Imagick or GD as before. See [Faster images with libvips](docs/twig/imageworks#faster-images-with-libvips).
- **JPEG XL images.** `fm=jxl` in ImageWorks, and `jxl` in the `formats` of `cms.render.picture()`. It needs libvips or Imagick with JPEG XL support. On a server without it the format is refused and `picture()` leaves it out, so you can list it first everywhere. See [ImageWorks](docs/twig/imageworks).
- **S3 Uploads extension (Pro).** Store large files in your own Amazon S3, Cloudflare R2, Backblaze B2, Wasabi or MinIO bucket. Editors upload straight from the browser to the bucket, so upload size limits and script timeouts no longer apply. It adds the `s3file` and `s3depot` fields, download links on your own domain that count downloads, private buckets with signed links, and cleanup of replaced and deleted files. Its links are named as core's are: `/stream` shows the file and `/download` saves it and fires `file.downloaded`. See [S3 Uploads](https://docs.totalcms.co/extensions/s3-uploads)
- **`tcms s3:prune` and `tcms s3:stats`.** Find and remove files in the bucket that no object uses, and list download counts. A nightly automation runs the cleanup on live sites
- **Podcast feeds use counted S3 links** for episodes whose audio is an `s3file`, and fill an empty Duration with the length measured at upload. See [Hosting audio in a bucket](https://docs.totalcms.co/extensions/podcast#hosting-audio-in-a-bucket)
- **Get ready for Twig 4.** Total CMS 3.8 moves to Twig 4, which removes features Twig 3 still accepts: the `spaceless` filter, macros called with extra or missing arguments or in the wrong case, `extends` or `macro` inside another tag, and some operator orders without parentheses. Total CMS now finds these in your templates. The dashboard tells admins when a template needs a fix, the new **Twig 4 readiness** report in **Utilities → Twig Debugger** lists each problem with how to fix it, and the builder editor and the Twig Playground warn as you edit. Templates are checked after each update and when you save them, and pages report what they run into as they render. `tcms twig:check` does the same from the command line. See [Preparing for Twig 4](docs/twig/twig-4).
- **AI clients can connect without registering.** Claude, ChatGPT and VS Code can now identify themselves with the address of a document they host (a Client ID Metadata Document), the method the MCP specification prefers. Each app is listed once under Utilities → OAuth Applications instead of once per connection, and the consent screen names the site that vouches for it. Clients without such a document register as before. Turn it off under Settings → OAuth Server if your server blocks outgoing requests. See [Client ID Metadata Documents](docs/apis/oauth#client-id-metadata-documents)
- **Localized fields work with many languages (Pro).** When the language tabs do not fit on one line, the field shows a dropdown instead, so a site with 19 languages keeps one compact row above each field, and a phone gets its own picker. The dropdown marks the languages that have no text yet and counts the ones that do. Settings → Internationalization → **Language Switcher** can force tabs or the dropdown. See [Tabs or a dropdown](docs/fields/localized-text#tabs-or-a-dropdown).
- **Forms open in the language you last worked in.** Switch a localized field to Polish and the next object opens in Polish too. The choice is kept in your browser.
- **The Cache Sizing Advisor covers OPcache.** It shows how full PHP's code cache is (memory, cached files, shared strings), how often it has emptied itself since PHP started, how much of it this site uses next to the other sites on the same PHP service, and the `php.ini` lines to change. Made for servers that run many sites, where the PHP defaults run out. See [OPcache Settings](https://docs.totalcms.co/operations/server-sizing#opcache-settings)
- **Your own pages for the whole login journey.** An auth collection can name the pages of your site that replace the built-in login, forgot password and reset password pages (Collection settings → Login Pages). Every link, email and protected page then leads members to your design. Two new form tags, `cms.form.forgotPasswordForm()` and `cms.form.resetPasswordForm()`, build the pages. This works for the default auth collection too, where opening `/admin/login` still shows the built-in page, so a broken page of your own never locks you out. See [Using Your Own Login Pages](docs/auth/auth#using-your-own-login-pages).
- **Install the rewrite rules with one click.** The new **Utilities → Rewrite Rules** page shows whether your site's `.htaccess` file has the rules Total CMS needs, and installs them: it creates the file, or adds to the end of the one you have. It tests the rules on your server first, keeps a copy of the file, changes only its own block between `# BEGIN Total CMS` and `# END Total CMS`, and puts the file back if the site stops answering. The last step of the Setup Wizard has the same button, and the Server Checker shows the status. Made for Stacks sites, where no `.htaccess` is published. Only a super admin can change the file; Nginx sites get the rules to copy. See [Install the Rules from the Admin](docs/operations/apache#install-the-rules-from-the-admin)
- **Add pretty URL rules to `.htaccess` from the admin.** The rules the Pretty URL Builder made can now be added with a button, and each collection's rules are listed with a Remove button.
- **Deck items have up and down arrows.** Each item has a small pair of arrows on its left that move it one place. Dragging an item by its label still works, but nothing showed that it could be dragged, and it could not be done from the keyboard. The first item's up arrow and the last item's down arrow are switched off.
- **A new object's form keeps what you typed.** Reload the page, swipe back, or follow a link by accident, and the form for a new object comes back as you left it: text, lists, dates, cards, deck items and the rest. A notice says the work was restored and offers **Start over**. The draft is kept in the browser tab until you save or close the tab, and opening the form fresh always starts clean. Files and images waiting to upload are not kept, and neither are password and secret fields. Admin only; add the `no-draft` class to a form that should not keep one.
- **Impersonate a user from the list.** The **⋯** menu on a row of a users collection has **Impersonate User**, so a super admin no longer opens the user first. It shows only on rows it works for: not your own, not another super admin's, and on none while you are impersonating someone. See [User Impersonation](docs/operations/impersonation).
- **Impersonate a user with sign-in switched off.** On a site with `auth.enable` set to `false`, where the admin is open and nobody is signed in, **Impersonate User** is now offered to whoever uses the admin, so you can test a members area on a development site without switching sign-in on. Closing the badge returns you to nobody signed in. A demo site never offers it. See [User Impersonation](docs/operations/impersonation#when-sign-in-is-switched-off).
- **Themes from outside Total CMS.** A theme is a package that builds a site: templates, assets, and the pages and sample content that go with them, packed as a zip. Install one from Utilities → Package Installer or with `tcms package:install`, in one step: the review shows what it adds, then the templates go into Site Builder, the assets into your document root, and the pages and sample content are added. A theme only adds: a template, an asset or a page your site already has is kept. On a site that is not empty, the review says so, names each file it would keep, and offers to replace the templates and assets with the theme's after a second confirmation (`--replace` on the command line). It creates no users, and only templates and web assets are unpacked from the zip. A theme is a one-time import: no copy of it is kept, and what it added is yours to edit. See [Packages](docs/operations/packages#themes).
- **Share what you built.** Tick **Safe to share** on the export form under Utilities → JumpStart, or use **Share as a Package** on a collection's Export page, and download one file that anyone can import on their own Total CMS site. The schemas go with the collections; the content, with its images and files, goes only when you ask, and a collection can ask the importing site for Factory sample content in place of yours. Users, Commerce data, password and secret fields, files with a password, access settings, templates, pages and automations never go into a share, so it is imported without the question about trusting its author. `tcms jumpstart:export --share` does the same from the command line. See [Packages](docs/operations/packages#share-what-you-built).
- **A paid extension says so when a site has not bought it.** An extension can name the product a site must own (`entitlement` in its manifest). When the site's license says it does not have it, the extension keeps working, its row on the Extensions page and its settings page show a notice with a link to buy and a **Dismiss for 30 days** button, the dashboard counts the extensions waiting, and installing a different version is refused until a license is bought. Only a clear answer from the license server counts: a site with an offline license or no connection is never told an extension is unlicensed. See [Extensions](docs/extensions/overview#paid-extensions).
- **A package that opens a collection to public writing asks first.** A JumpStart package whose new collection lets anyone create, update or delete objects without signing in is now imported only after you say you trust the author, like one that brings automations or access groups.
- **The JumpStart export chooses content a collection at a time.** The export form under Utilities → JumpStart lists every collection with its size. For each one you tick, choose no content, all of its objects, specific objects (in a collection of up to 200), or Factory sample content: a number of made-up objects the importing site builds from the schema, which until now meant writing the `factory` section by hand. The schemas behind the ticked collections go with them, templates can be picked one by one, and a page after the export says what went into the file and what was left out. `tcms jumpstart:export` takes collection names to export only those. See [Exporting Your Data](docs/operations/jumpstart#exporting-your-data).
- **A JumpStart export can bring its images and files.** Tick **Images and files** beside a collection on Utilities → JumpStart, or run `tcms jumpstart:export --files`, and the export is a zip: the JumpStart, and the images and files of its objects with their alt text, captions and credits. Import the zip on the same page or with `tcms jumpstart:import`. The admin packs and takes up to 2,000 files and 500 MB; the command line has no limit, so it can move a whole site. A file with a password on it is left out. See [Exporting with Images and Files](docs/operations/jumpstart#exporting-with-images-and-files).
- **Import a package from a link or a file.** A package is an extension, a theme, or a JumpStart: schemas, collections and sample content made elsewhere. The new **Package Installer** under Utilities takes the file, or a link from the store with its SHA-256, and shows what the package would add before anything is installed. A JumpStart package brings its images and files with it: a `files` folder in the zip, and a list in the JumpStart that says which object each one goes on. A package only adds: what your site already has is kept, a package cannot create users, and automations, templates, access groups and sign-in collections are imported only after you say you trust the author. The admin downloads from totalcms.co only; the new `packages.allowHosts` setting names other hosts. On the command line, `tcms package:install` installs a theme or a JumpStart under the same rules, and it and `tcms extension:install` take an https address with `--sha256`. `tcms jumpstart:import` and Utilities → JumpStart stay the import for your own exports. The Package Installer lists the packages a site has installed. See [Packages](docs/operations/packages).
- **The store's built-in pages are redrawn, as one set.** The pay page, the order page, the subscription page and the page for a download that cannot be given now share one look. Each has your logo or business name at the top (the Logo of the Site SEO settings, else the site's Icon), and none follows the browser's dark mode: they take the color the payment provider draws its form on, so a store with a dark **Checkout Background** is dark from the payment to the receipt page. The order page shows the order's date, where it ships to and its tracking number, and a buyer whose payment failed is given a link back to their cart. See [The built-in pages](https://docs.totalcms.co/commerce/cart-and-checkout#the-built-in-pages)
- **Stripe's payment form on your own page is part of the page, light or dark.** With **Checkout** set to **On this site**, the buyer now pays in Stripe's ready-made form: its fields are Stripe's, and its labels, its total and its Pay button sit on your page, not in a white box of Stripe's. The Stripe extension has three new settings for its look. **Checkout Theme** is Automatic, Light, Dark or Flat; **Checkout Background** is the color the form sits on, and a dark one gives the dark theme by itself; **Checkout Button Color** is the Pay button. The two colors also color Stripe's own page, for a store that sends buyers there. A Payment Page of your own is given the color as `embed.background`, and the form's element says it too (`data-background`, and the `--commerce-checkout-bg` custom property), so one CSS rule covers a form that is swapped into a page already drawn. See [Matching the form to your site](https://docs.totalcms.co/extensions/stripe#matching-the-form-to-your-site)
- **Commerce can make an account for a guest buyer.** Turn on **Create an Account for Guest Buyers** in Settings → Commerce, and a paid order from somebody who was not signed in is put in the account that has its email address, in your Customer Accounts Collection. When there is no such account, one is made, and the buyer gets an email with a link to set a password; the link works for 30 days, and Forgot password works at any time. The order, its receipt and what it delivers are then in one account, and the `order.paid` event carries that account as `customer`, so an extension that delivers to an account needs no change. The account is made when the payment is confirmed, so a checkout nobody finishes makes nothing. Buying never signs anybody in, and an account that is not active never receives a guest's order: turn on Require Email Verification for the collection. The email is the new `commerce-account` mailer template (run `tcms commerce:install` again on an existing store to add it), with the link from `cms.commerce.accountUrl(data)`. The checkout form tells a guest that an account will be made; `accountNote` gives it your own words. Off by default. A guest still signs in first to buy a membership.
- **One look for every email the site sends, and the look is yours.** An email layout is the page around an email: a receipt, a password reset, a form notification and a bulk send can share one. Total CMS ships a layout called **Default** (the logo and the site's name, a white sheet with the email in it, a small footer), and a layout of your own is a Twig template in Site Builder, in a new **email** group beside layouts, pages, partials and macros. **New email layout** on the New Template page opens a copy of Default to change, and the editor's preview shows a layout around a sample email. **Settings → Mailer → Layout** chooses the site's layout, and each mailer template has a **Layout** field: **None**, **Site Settings Default**, or one of your layouts. The accent color, the footer and **Show the Site Name** are handed to every layout as variables. A template's body is a short fragment that starts with its `<h1>`; four classes give it a button (`a.button`), detail rows (`table.details`, with `tr.total`), a code or license key (`p.code`) and fine print (`p.note`), and they are the same in every layout. The styles are written onto each tag when the email is sent, since Gmail and Outlook ignore style sheets. The logo is the Organization Logo of the SEO settings, or the site Icon when there is none. A bulk send's unsubscribe link goes in the footer, and the Bulk Send preview shows the email as it will arrive. The built-in password reset, verification and email change emails, and the four Commerce emails, are written for it. Themes and starters can carry an `email/` folder. Both Default layouts mark the page with the language of the send (`<html lang>`): the site's locale, or the language of the order for a Commerce email. A mailer template has a new **Preheader** field, the line an inbox shows after the subject: the layout is handed it as `preheader` and both Default layouts add it, hidden, at the start of the email. The emails Total CMS ships each have one. A template also has a **Footer Note** field, a line of that one email's own for under the sheet, such as why the reader gets it and where to turn it off: it takes Twig and HTML, the layout is handed it as `footerNote`, and both Default layouts print it above the site's footer lines. **What changes on update:** your own mailer templates are sent as they were: a template saved before 3.7 has no layout, which is None, until you set its Layout. The built-in emails and anything an extension sends through `EmailSender::send()` follow the site's layout; `'layout' => false` opts one email out, and a body that is a full page is never touched. A Commerce email nobody has edited gets its new body, and the layout with it, when you run `tcms commerce:install`; an edited one is left alone. See [Mailer](docs/notifications/mailer#the-email-layout).
- **A postal address schema to use on any schema.** `postal-address` ships with two street lines, city, state or region, postal code and a country select. Add it as a card (`"schemaref": "https://www.totalcms.co/schemas/postal-address.json"`), as many times as an object has addresses, or name it in `inheritFrom` to put the six fields on the object itself. The new `addressLines` filter prints one as the lines of a letter, with the country by name: `{% for line in venue.location|addressLines %}{{ line|e }}<br>{% endfor %}`. A site that already has its own schema with the id `postal-address` should rename it before updating: a schema Total CMS ships takes the place of one with the same id. See [Card](docs/fields/card#the-postal-address-schema).
- **The SEO settings take a postal address.** An **Address** under **Organization** in Settings → SEO, kept in a `postal-address` card. When filled, it is added to the Organization structured data as a `PostalAddress`. Commerce's receipt, its invoice values (`cms.commerce.businessName()` and `businessAddress()`) and the email footer use the Business Name and Business Address of Settings → Commerce, and fall back to the Organization Name and this address when those are empty. The tax ID stays in Settings → Commerce and is never printed in an email.
- **Clear the cached images nobody requests any more.** ImageWorks keeps every size it has ever made, so a change of template sizes or presets leaves the old ones on disk for good; on one site more than half of a 15 GB cache had not been requested in three weeks. Total CMS now records the day each cached image was last requested, and can clear the ones left alone for a number of days and keep the rest. A cleared image is made again when it is next requested. Do it by hand under Utilities → Image Cache → **Clear Unused Images** (30, 60 or 90 days; the statistics table shows what each choice frees per collection), from a shell with `tcms imageworks:prune --days=60` (`--dry-run` counts first), or every day by setting **Clear Unused Images After (days)** in Settings → ImageWorks (`imageworks.cacheUnusedDays`, 0 by default, which clears nothing), which runs with the job queue cron. The record starts with this update, so nothing can be found unused for 30 days until 30 days after it; the page and the command show the date. API: `DELETE /api/cache/images/unused` with `days` and an optional `collection`.
- **An account is told by email when its password changes.** Whoever takes over an account changes its password first, and until now the owner found out at their next failed sign-in. The mail is sent for every way a password changes (the reset link, a profile form, an admin's edit, the API, the CLI), to the address the account had before the save, with a button to the forgot password form. It is not sent for an import or for the first password of an account that had none. **Email When a Password Changes** in Settings → Authentication turns it off (`auth.passwordChangeNotice`), and **Password Changed Email Template** (`auth.passwordChangeMailerId`) replaces the built-in `email/password-changed.twig` with a mailer of your own. See [Password Reset](docs/auth/password-reset#password-change-notice).
- **Commerce emails the buyer when their order is refunded.** Each refund the payment provider confirms, made from the order's page or in the provider's dashboard, sends the new `commerce-refund` template: the order's total, what has gone back so far, and whether that is all of it. An order refunded in two parts sends two. **Refund Email** in Settings → Commerce chooses another template. A store installed on an earlier 3.7 beta gets the template the next time `tcms commerce:install` runs, and sends no refund email until then.
- **`tcms jobs:retry` puts failed jobs back in the queue.** A job that failed three times stays failed. Once the cause is fixed (a mail server that was down, a wrong SMTP password), `tcms jobs:retry` gives each failed job three attempts more; `--type=email` limits it to one type, an id to one job, and `--dry-run` lists them with their errors. See [CLI](docs/extensions/cli#jobsretry).
- **Commerce keeps the seller's business details.** Settings → Commerce has a new **Business Details** group: **Business Name** (the legal name; left empty, the site's name is printed as before), **Business Address** (typed as lines and printed line for line) and an optional **Tax ID** (free text, not checked). Templates read them as `cms.commerce.businessName()`, `cms.commerce.businessAddress()` (a list of lines) and `cms.commerce.businessTaxId()`. The footer under the receipt email prints the business name and address (the plain-text version ends with them); it does not print the tax ID, and the docs give the one line that adds it. The store still goes by the site's name in the subject and as the sender. See [Business details](docs/commerce/setup#business-details)
- **Commerce speaks seven languages.** The cart, the checkout form, the built-in pay, order and subscription pages, what a buyer is told when the store refuses something, and the admin's orders and subscriptions pages are now in English (US and UK), German, Spanish, Italian, Dutch and Polish. A buyer reads the language of Settings → General → Locale, or the language a page sets with `cms.locale.set()`; staff read their own. Labels you pass as options are printed as you wrote them. The built-in pages and the admin's orders and subscriptions write dates in that language too ("30. Dezember 2026"). See [Languages](docs/commerce/cart-and-checkout#languages).
- **An order keeps the language it was bought in.** An order records the language of the page its buyer checked out on, as a locale in its new `locale` field (`de_DE`), and a subscription keeps the language of its first order. The built-in pay, order and subscription pages for it are written in that language, whatever the site's own is, and so are the store's words on an order or pay page of your own. The receipt, the refund notice, the new-account email and the failed-payment notice are rendered in it too: `t()` and `cms.locale.date()` in a mailer follow the order, and `data.locale` lets a mailer switch its own text. The checkout form sends the language by itself; a checkout posted from your own script sends `locale` in the body or an `X-Locale` header. Orders from before this have no language and are written in the site's, as before. See [The language of an order](docs/commerce/cart-and-checkout#the-language-of-an-order).
- **The store's emails and the account emails are written in seven languages.** The receipt, the refund notice, the new-account email and the failed-payment notice now take their words from Total CMS's own text, so a buyer who checked out in German gets a German receipt with no work from you: subject, preheader, HTML and plain text. The five account emails (password reset, email verification, password changed, and the two of an email change) do the same, in the **Preferred Language** of the account they are for, or without one in the language of the page its owner asked from, or the site's. Each is in English (US and UK), German, Spanish, Italian, Dutch and Polish. In a Commerce email each sentence is a `t('commerce.mail.…')` call: write your own words in its place to change one. After updating, run `tcms commerce:install`: an email nobody edited gets the new body, and its subject, preheader and plain text follow where they are still as shipped. An email you have edited is left as it is. See [Languages](docs/commerce/cart-and-checkout#languages).
- **A store is set up from the admin, with no command line.** Switching **Enable Commerce** on and saving now installs the store: its collections and its four emails. A new **Store Setup** box at the top of Settings → Commerce says whether the store is installed and what is missing, with one button: **Install the Store**, or **Update the Store** once everything is there, which does what `tcms commerce:install` does after an update (it makes anything new and brings the emails nobody edited up to date; an update never does this by itself). **Check Tax Setup**, in the same box, asks Stripe whether Stripe Tax is ready, as `tcms stripe:tax` does. And a store no longer needs a cron line for `tcms commerce:reconcile`: a built-in automation asks the payment provider about waiting orders every 15 minutes. It is listed on the Automations page with its last run and a **Run now** button, and runs on the automations cron job (`tcms automations:process`, or its cron URL). A payment provider of your own can take part in Check Tax Setup by implementing `TaxSetupCheck`.
- **The dashboard says when automations have no cron job.** A site can have automations nobody set the cron job up for: an extension's, or a store's. When automations are waiting and `tcms automations:process` (or its cron URL) has never run, or has not run for over two hours, the Needs Attention card on the dashboard home says so and links to how to set it up.
- **Total CMS can run automations of its own.** The Automations page has a **Built-in Automations** section for them, beside the extensions': each with its schedule, its last run and a **Run now** button. A store's check on waiting orders is the first.
- **`cms.locale.date()` writes a date in the page's language.** `{{ cms.locale.date(post.date) }}` gives "December 30, 2026" on an English page and "30. Dezember 2026" on a German one, in the site's timezone, with `full`, `long`, `medium` and `short` styles. Without the `intl` extension the month names are English. See [cms.locale](docs/twig/locale#date).
- **The mailer lays out email with Inky 2, and no longer with an Inky of its own.** A site that installs `foundation/inky` (beta releases for now, `2.0.0-beta.16` or later) gets the current Inky for the layout tags in an email, when PHP's FFI lets it run. A body is put in its layout first and Inky is given the whole page: the page, the text and the components (a callout, an alert, a button, a divider, the grid) get their look from Inky, every style is written onto the tags by Inky, and a layout can use Inky's tags and restyle a component with a rule for its class. That look is the email theme, and it is the look of the whole email: the color of the page and of the sheet, the width, the size and color of headings, text and links, a button's radius, the gutters. It is Sass that Twig runs over first. Total CMS has one of its own, which holds the look of the Default layout, and a site changes it with an email template named `theme` in Site Builder (**New Template → New email theme**). It opens with every variable Inky has, each switched off with the value your email has now: switch on the lines you want to change, and every email follows, with no layout of your own. On a site with Inky 2 the Default layout is written with Inky's tags and takes its look from the theme, a mail body for it is written with Inky's components, and a reader in dark mode gets it dark; on a site without, it is the HTML layout, which stays light. An email with Layout set to None gets the theme on Inky's components only. A value in it can come from the CMS: a stored number or color, the Theme Color of the SEO settings, and Twig's color filters to make a shade. Site Builder shows the theme on a sample email as Inky builds it. One layout or one email can still set a value of its own with a `<style type="text/scss">` block. A mistake in the Sass does not stop an email: it is built again with the default theme alone, and Site Builder's preview and the Preview of Bulk Send show the error above the email. **Total CMS 3.2 to 3.6 turned Inky's tags into tables itself; 3.7 does not.** On a site without Inky 2 an email is HTML and is sent as written, so a template that uses `<row>`, `<columns>` or `<button href>` arrives with those tags unread. The email log says so once, and Utilities → Server Check and `tcms check` name the mailer templates that use Inky tags, under **Email Layout Engine**: install Inky 2, or rewrite them in HTML for the email layout. Mail is never lost to it: when Inky 2 cannot run, or fails on one email, the email still goes out. A mail body gets a new variable, `inky`, true when Inky 2 builds the email: `{% if inky %}` lets one body use Inky's `<button>` or `<data-table>` there, where they follow the email theme, and plain HTML everywhere else. The account emails and the Commerce emails are written this way. See [Responsive layouts with Inky](docs/notifications/mailer#responsive-layouts-with-inky)
- **A collection URL can find its object by a unique field, with no ID in it.** A URL template with no `{id}` and a field the schema marks `unique` is keyed on that field: `/@{handle}` gives a member the address `/@joe`, and Site Builder finds the member by the handle. The value goes into the URL as it is saved and is compared exactly and by case, as the unique check compares it, so one URL is never two objects. An object with no value has no page: its `url` is empty, the sitemap and feeds leave it out, and the admin shows no link to it. The key must be a unique text field; with a unique number, or no unique field, the ID is added to the end as before, and the collection's edit page says so. **If a template of yours already holds a unique text field and no `{id}`, its URLs get shorter** (`/@joe/m-4821` becomes `/@joe`); the old URL answers with a permanent redirect to the new one. See [URLs keyed on a unique field](docs/twig/object-linking#urls-keyed-on-a-unique-field)
- **A form says a unique value is taken while it is typed.** A field for a `unique` property asks the server as its visitor types and marks the value "Already in use", the way the ID field marks a taken ID, in the admin and in forms on your own pages. The answer tells the person asking that a value exists, so it is given to anyone who may read the whole collection, and to everybody else only for a property with `"publicUniqueCheck": true` in its settings: switch that on for a username, and leave it off a unique email unless anyone may learn which addresses are registered. Those public answers are limited to 30 a minute per IP address (`unique-check` in `rateLimits`). A `unique-check` event carries each answer for a page that wants its own text, and the new endpoint is `GET /api/collections/{collection}/unique/{property}`. The save checks as before. It works on the ID field type used for a slug on another property too, where the slug of what was typed is what is compared. See [The check while typing](docs/schemas/validation#the-check-while-typing)
- **Likes, ratings and reviews (Standard and above).** Three new fields let signed-in members rate any object. Pick the one that fits: `like` is a like button, `rating` is a row of 2 to 10 stars or a number on a longer scale, and `reviews` is a rating the member can write a title and a review with. A member has one like, rating or review per object, which they can change or remove. Reviews are objects in a collection made from the new `reviews` schema, so you moderate, list and export them like anything else. The average, the count and the count per star are stored on the rated object, so `cms.collection.query()` can sort and filter by `rating.average`. Set `moderate` on a `reviews` field to hold written reviews until you approve them. Adding one of the fields to a schema of your own needs the Pro edition, as any custom schema does. See [Like](docs/fields/like), [Rating](docs/fields/rating), [Reviews](docs/fields/reviews)
- **Comments (Standard and above).** A new `comments` field and `comments` schema give any object a comment thread. Visitors comment with a name, or only signed-in members do. New comments wait for approval unless you switch that off, the form carries the hidden bot check and a limit per address, and you can close the comments of one object or of all. The `blog` schema has the field, and it does nothing until the blog collection names the collection its comments are kept in. The widget lists the newest comment first with the form above the list, and `sort: 'created:asc'` turns it into a thread read from the top with the form below. The blog starter ships with comments on its posts. See [Comments](docs/fields/comments)
- **`cms.rating` and `cms.comments` in Twig.** `{{ cms.rating.widget('products', product) }}` and `{{ cms.comments.widget('blog', post) }}` put a working widget on a page, updated in place with HTMX. The colors come from your page and every rule is easy to override in your own CSS, and there are helpers for the numbers, a member's own review and a review wall with Load More. See [Ratings in Twig](docs/twig/ratings) and [Comments in Twig](docs/twig/comments)
- **The rating and comments widgets speak the site's language, and take your own words.** The labels, the buttons and what a form tells a visitor follow the site's locale (English, German, Spanish, Italian, Dutch and Polish ship). Any label can be set from the page: `{{ cms.rating.widget('products', product, {submitLabel: 'Post review'}) }}`, and `buttonLabel` and `buttonClass` for the comments widget's **More** button
- **Stars, hearts and thumbs up from the icon set.** `icons.css` gains a star, a heart and a thumbs up, each filled and as an outline (`--icon-heart-filled`, `--icon-heart`), and the rating widget draws its stars, the heart of a like and the **Like** button from them. Change the shape with one line of CSS, `--cms-rating-icon: var(--icon-thumbs-up-filled)`, or point it at an SVG of your own. A like is one control: a heart and the count, an outline until the member likes the object and filled after.
- **A rating breakdown that filters the reviews.** `{{ cms.rating.breakdown('products', product) }}` shows how many reviews gave each rating, a bar and a count per star. Name the element your reviews are listed in (`{target: '#review-list'}`) and each row becomes a filter: choosing 4 shows the four-star reviews, **All reviews** brings the rest back. It is a line of its own, so a page that does not want it leaves it out. `cms.rating.reviews()`, `reviewsUrl()` and the list route take `value` to list one rating
- **Hold low ratings for approval.** A `reviews` field takes `moderateBelow`: with `"moderateBelow": 3` on a scale of 5, one and two star reviews wait as Pending and the rest are published at once. A low review is often a customer who needs help, so you can read it and answer before it shows. It works with `moderate` or without it. A member whose review waits now sees "Your review is waiting for approval." in an outlined note beside the rating they gave, where it is not read past
- **A member's review folds away once it is written.** After a review is saved, the widget shows the rating the member gave and **Edit your review**, which opens the form again (`editLabel` changes the words). A form of stars alone stays as it was
- **The review and comment boxes grow as you write.** The textarea of both widgets starts at four rows, grows with its text and scrolls once it is 24rem tall. A browser without CSS `field-sizing` keeps the four rows
- **A comment count for cards.** `{{ cms.comments.summary('blog', post) }}` prints a comment icon and the number of comments, for a list or a `cmsgrid` item. The icon is `--icon-comment`, new in `icons.css`, and `--cms-comments-icon` swaps it **Remove my review** and **More** now look like links, so they do not compete with the form's own button
- **The admin shows ratings and comments where you work.** An object's form shows its average, count and a bar per star, or its comment count and the date of the newest, with a link to the reviews or comments of that object. A reviews or comments collection has a **Pending** button that lists what is waiting for approval, and collection tables draw stars
- **`tcms engagement:rebuild`** counts the reviews and comments of a collection again and stores the totals on their objects, for after a restored backup or files changed by hand. `--all` does every collection, and `--prune` deletes reviews and comments whose object no longer exists
- **Choose how many files a field uploads at once.** Gallery, depot and depot drop fields take a new `parallelUploads` setting. The default is 3, as before; set it to `1` to upload one file at a time, which is easier on a small server. See [Parallel Uploads](docs/fields/image-gallery#parallel-uploads).
- **Extensions can refuse a review or a comment** by listening to `ratings.before_write` or `comments.before_write`, for example to let only buyers review a product
- **A starter kit can set the settings of one field on a built-in collection.** A reserved collection's entry in `jumpstart.json` takes `properties`, merged into what the collection already has, so installing a kit on an existing site does not undo its other field settings. See [Reserved Collection Overrides](docs/operations/jumpstart#reserved-collection-overrides)

### Changed

- **Email addresses are stored in lowercase.** `Ann@Example.com` and `ann@example.com` were two values, so a unique email let the same person sign up twice, and signing in took whichever account came first. An email property now stores its address in lowercase, whatever the schema. Addresses already saved are rewritten once on update, for every email property in its schema's index; where two objects hold one address in different cases and the property is unique, the second is left alone and named in the migrations log. **Behavior change:** an email reads back in lowercase. A property that must keep the case it was given sets `"settings": {"lowercase": false}`. See [Schema Validation](https://docs.totalcms.co/schemas/validation/#unique-email-address)
- **An extension's services are built when they are first used.** In production every service an enabled extension registered with `addContainerDefinition()` was built on every request, whether the request used it or not; on a development site they were already built on first use. Production now does the same. A request builds only what it uses, and a factory that fails does so where its service is used, where it used to switch the whole extension off at start. An extension whose factory was relied on to run at start (a constructor that registers something) has to do that work in `register()` or `boot()`: it never ran at start on a development site either. See [Container Definitions](docs/extensions/extension-points#container-definitions).
- **Two namespaces are reserved from extensions.** `TotalCMS\` is core, and `TotalCMSExt\` is the namespace of the extensions Total CMS publishes itself, kept for the `totalcms` vendor. An extension whose entry class or `autoload` block is in either does not load, and the Extensions page says why; a service registered in either is skipped. Until now only service ids under `TotalCMS\` were checked. An extension that began as a copy of one of ours has to be renamed into its own vendor namespace. `TotalCMS\Bundled\` stays open, so a site's own copy of a bundled extension still loads.
- **A member's change of their own email waits for confirmation where email is verified.** On a collection with **Require Email Verification** on, a member who changes their own email address keeps the current one until the new address confirms the change: a confirm link goes to the new address, and a notice with a cancel link goes to the current one. The save answers `200` with the old address and `meta.emailChangePending`; a profile form reveals an element marked `data-email-change-message`. `cms.auth.pendingEmail()` shows the waiting address and `cms.auth.cancelEmailChange()` cancels it. Admins, API keys and the CLI still set an address directly, and collections without the setting behave as before. Both emails can be replaced in Settings → Auth. See [Email Changes](https://docs.totalcms.co/auth/email-changes)
- **A `/stream` link counts one play once.** A media player asks for a file in pieces: a two-byte check, the file from its start, then a request for every seek, and each of them added one to the file's download count. A stream is now counted when the file is requested from its first byte, as the S3 Uploads links already did, so the counts of audio and video files grow more slowly from this version on. Counts already stored are not changed.
- **Importing a JumpStart in the admin shows what it will do first.** Utilities → JumpStart no longer imports a file the moment you choose it. It lists every schema, collection, access group and template in the file and the objects of each collection, and says which it adds and which the site already has and keeps. Untick a row to leave it out. An import now only adds unless you tick **Replace schemas and templates this site already has**, and the users in a file are created only when you tick **Create the users in this file**. Before, the admin import replaced schemas and templates without saying so. The import API works as before. `tcms jumpstart:import` gains `--dry-run`, which prints the plan the import then runs, so what it shows is what happens. The command still replaces schemas and templates and creates the users in the file; it now gives a user with no password in the file a random one (before, that user was not created), and keeps a custom collection the site already has without reporting an error. The JumpStart page is now for super admins only. See [Importing JumpStart Data](docs/operations/jumpstart#importing-jumpstart-data).
- **A JumpStart export leaves password and secret fields out at every depth.** They were already left out of an object; they are now left out of its cards and deck items too.
- **A multiselect is a list of rows you click.** Each row has a tick box: click a row to pick it, click again to take it off, with no key to hold down. Hold Shift and click to pick every row from the last one you clicked to this one. The arrow keys, Space and Enter work too. See [Choosing several in a multiselect](https://docs.totalcms.co/fields/select#choosing-several-in-a-multiselect)
- **An API key that does not grant a call answers `403`, not `401`.** `401` now means only that no key was sent or the site does not know the key; a key that exists but lacks the method or the endpoint gets `403` and a message that says so ("This API key does not allow POST on this endpoint"). Both used to answer `401 Invalid API key or insufficient permissions`, so a client could not tell a wrong key from a missing grant, and a tool that reads `401` as "connect again" asked for a new key when the grant was the problem. The same goes for a webhook automation called with a key that is not scoped for Automations. If your code treats `401` from the REST API as "the key lacks permission", check for `403` as well. See [API Keys](https://docs.totalcms.co/apis/api-keys#troubleshooting)
- **Extensions: a version requirement can name a prerelease.** `"requires": {"totalcms": ">=3.7.0-beta.1"}` is now read as written. It used to count as no requirement at all, so the extension was enabled on any version. A requirement with an operator Total CMS does not know is ignored instead of ending in an error.
- **A site published by Stacks keeps its sessions in PHP's own folder on PHP 8.6.** PHP 8.6 refuses a session ID it has no file for (`session.use_strict_mode` is now on by default). A Stacks page opens its session in PHP's own folder and Total CMS kept its own in `tcms-data/.system/sessions`, so on PHP 8.6 each side refused the other's ID and nobody stayed signed in. Where that setting is on, a Stacks install now uses PHP's own folder, with nothing to set up. Every other install keeps the private folder. A page of your own that opens a session before it loads Total CMS still needs one folder for both: see [PHP 8.6 and strict session IDs](docs/operations/sharing-sessions#php-86-and-strict-session-ids). `'save_path' => null` is the new way to ask for PHP's own folder
- **Total CMS needs PHP 8.4.1 or newer.** 3.6 ran on PHP 8.2. Check your server before you update. See [System Requirements](docs/get-started/requirements).
- **Requests start faster.** Every request built the Twig engine and the MCP tools before it did anything, about 220 parts of the app, even an image or a REST API call that uses neither. They are now built only by a request that needs them, so the app starts in about two thirds of the time.
- **ImageWorks runs on Glide 4 and Intervention Image 4.** Your images render as they did: of 113 test renders across both image drivers, 102 are the same pixel for pixel. The one change you may see is `con` (contrast) on Imagick, which was far too strong and now matches GD. `filt=greyscale` on Imagick is also a shade closer to GD. On Imagick, a small image made from a large JPEG is ready about four times sooner and uses about a fifth of the memory, because the photo is read at a fraction of its size.
- **`/favicon.ico` holds the icon at 16, 32 and 48 pixels.** It held 32 only, which a browser tab on a plain screen had to scale down.
- **A gradient fill (`markgradient`) fades evenly on a server with only GD.** It was three quarters solid half way along, where Imagick is half. Such overlays are lighter on GD after this update; images already cached keep the old look until the cache is cleared.
- **Extensions: a class image filter receives an Intervention Image 4 object.** A filter that calls a method version 4 renamed (`greyscale()`, `place()`, `pickColor()`, `toPng()`) stops working: the image is served without the filter and the error is logged. Recipe filters are not affected. See [Moving a filter to Intervention Image 4](docs/extensions/extension-points#moving-a-filter-to-intervention-image-4).
- **A signed license result is checked against a public key built into Total CMS.** When the license server signs its result this way, Total CMS verifies the signature and reads the license details from the signed part. A result that fails the check is not used, and the last good result stays in use. A trial ends at its signed end date, and a version newer than the license covers is not authorized. See [How License Validation Works](docs/operations/licenses#how-license-validation-works).
- **After a license check fails, Total CMS waits five minutes before it asks the license server again.** It used to ask on every request that needed the license, which slowed a site down while the server could not be reached. The last good result is used meanwhile, and opening the License Manager asks at once.
- **The Extensions page is a list you can search.** Every extension is one row with its own icon, what it does, its links and its Enable or Disable button, so a site with many extensions fits on one screen. A search box finds an extension by its name or by what it does, and a filter shows only the enabled ones, the disabled ones, or those that need attention
- **Error reports leave out more.** A report no longer includes request headers or the arguments of the functions in the stack trace, and values such as tokens are masked in the request URL. [Error Monitoring](docs/operations/security#error-monitoring) lists what a report contains. Error reporting now uses version 5 of the Sentry library.
- **An app that registers itself gets a clean name.** Hidden characters are removed and a name is cut at 100 characters, as for an app that identifies itself with a document. The answer to a registration no longer includes a `registration_access_token`, which nothing accepted.
- **A reused refresh token signs out the one connection it belonged to.** It used to sign out every connection the same user had made with that client.
- **A schema that has lost a parent refuses saves.** When a schema named in `inheritFrom` was missing or unreadable, its fields dropped out of the schema, and the next save of an object removed their stored values, even a change to one unrelated field. The save is now refused with an error that names the missing parent, and nothing is changed; so is converting the collection's storage format. Reading is unchanged. Saves work again as soon as the parent is back, for example when its extension is switched on again. If a schema of yours names a parent that no longer exists, take it out of `inheritFrom`: `tcms schema:lint` lists them.
- **The Pretty URL Builder is now part of Utilities → Rewrite Rules.** Its address changed from `/admin/utils/pretty-url-builder` to `/admin/utils/rewrite-rules`. An access group that listed the `pretty-url` utility needs `rewrite-rules` instead; the old name no longer grants the page.
- **The Setup Wizard's Apache rules use a full path.** The rule that sends requests to Total CMS now names `index.php` from the top of the site (`/rw_common/plugins/stacks/tcms/public/index.php`) and sits inside `<IfModule mod_rewrite.c>`. Some hosts answered the relative form with a 404. Rules you already copied keep working.
- **Only admins change the users of the default auth collection.** The collection named in the auth settings (`auth` unless you changed it) is now written by super admins and API keys only. An access group that grants `create`, `update` or `delete` on it no longer lets its members add, change or delete users there: the request is refused with `403`, the access log says `reason: admin-only`, and the admin shows a notice instead of the form. A signed-in user can still save their own profile, except `groups` and the other account fields, as before. Reading the collection still follows the group, and sign-up, password reset, email verification and passkeys work as before. **Check your groups when you update:** if staff who are not admins look after users, move those users to a second auth collection (next entry), or make the staff admins. An extension that writes to this collection for a visitor must run that save as the system (see Writing as the System in the extension docs).
- **Staff who are not admins can manage the users of a second auth collection.** A user whose access group grants `update` on an auth collection other than the default one can now change `groups`, `active`, `expiration` and the other account fields of its users, and one whose group grants `create` can set them on new users. Before, only a super admin or an API key could, and the save quietly kept the old values. The default auth collection is not part of this (see the entry above). A member saving their own profile, an anonymous visitor and an OAuth or MCP client are still held to the stored values. Only a super admin or an API key adds or removes the `admin` group. To keep one of these fields admin-only in your own auth schema, mark it `"protected": true`. **Check your groups when you update:** a group with `update` on such a collection now decides what its users can reach
- **Blog post forms and tables show Comments.** The `blog` schema has a new `comments` field, so every blog's post form has a Comments row and its table a Comments column. Until the collection names where comments are kept, the row says comments are not set up and nothing is stored on a post
- **The `rating` property type has a new stored shape**, with `average` and `sum` where the placeholder had `rating`. No release wrote the old shape
- **A query's `filter` works within `include` and `exclude`.** A collection query that sent a `filter` used to ignore them; now the filter narrows what they keep

### Removed

- **The URL importer, `TotalCMS\Domain\Import\UrlImporter`.** It was planned and never used: no page, route or command reached it. Its `url-importer` log channel goes with it
- **The `selective/validation`, `cakephp/validation` and `embed/embed` packages.** Only the URL importer used them. `selective/validation` refused to install on PHP 8.6. An extension that uses one of them needs to require it in its own `composer.json`
- **The `odan/session` package.** Total CMS now has its own session classes, which behave as that package did, so nothing changes on a site. The package refused to install on PHP 8.6. An extension that names `Odan\Session\SessionInterface`, `PhpSession` or `MemorySession` needs the new names: `TotalCMS\Domain\Session\Contract\SessionInterface` (and `SessionManagerInterface`, `FlashInterface`) and `TotalCMS\Domain\Session\Service\PhpSession` (and `MemorySession`)
- **`TotalCMS\Support\CurlHttpClient`.** Total CMS itself sends every request through `GuzzleHttpClient` and did not use this class. An extension that constructs it should take `HttpClientInterface` from the container, or construct `GuzzleHttpClient`: the `request()` call and its options are the same.

### Fixed

- **A password reset link that has run out says so.** Opening a spent or expired link showed "Invalid or expired token." on the forgot password form, in English on every site. It now reads "This link has expired or was already used. Enter your email address and we will send you a new one.", translated like the rest of the page
- **A route can use a quantifier in braces.** `/archive/{year:\d{4}}` never matched, on an extension's route or a Site Builder page: the constraint was cut at its first closing brace. A constraint may now hold braces of its own
- **CLI: links are https on an https site when the host is named for one run.** `HTTP_HOST=example.com tcms …` names a host and no scheme, so every link the command built began `http://`. When the host is the one the site is known by, the command now uses the scheme the site was last loaded with
- **CLI: `tcms cache:clear` no longer forgets which site it is.** The clear deleted the site address that page loads leave for the command line. Until someone loaded a page again, every command ran as the site `unknown`: unlicensed, and with no address for links. The address is now kept
- **Extensions: a service that cannot be built names its extension.** A factory given to `addContainerDefinition()` runs when the service is first used, so its exception surfaced in a template or a route with no word of whose service it was. `extensions.log` now names the extension and the service; the exception is thrown as before
- **A slug that is not the object's ID can be left empty, and changed.** The ID field type on another property (a member's handle, a short code, with the slug type) refused an empty value, in the form and on save, even when the property was not required; and its input was read-only once it had a value, so it could not be changed in the admin or in a form on your own page. It is now an ordinary value that happens to be slugged: empty unless the schema requires it, and editable. Only the object's own `id` locks once the object exists. **If you relied on the lock, add `"readonly": true` to that property's settings.** See [A slug on another property](docs/fields/id#a-slug-on-another-property)
- **A save could leave the old content in APCu on a busy site.** Every request tested APCu with the same key, so two requests at the same moment could trip over each other and one of them ran as if APCu were off. If that request was a save, the old value stayed in APCu and a page could show the old text until the cache entry ran out, up to 4 hours. Rare: about one request in 1,500 with five visitors at once. Each request now tests with a key of its own.
- **A date's clear button in a table deck sits beside the date.** It was drawn on top of the year. Date columns in a table deck are a little wider to make room for it.
- **A file dropped beside an upload field no longer opens in place of the page.** Miss the dropzone by a few pixels and the browser used to leave the form to show the file, and everything typed was gone. A file dropped anywhere that does not take files is now ignored, in the admin and on public forms.
- **A sign-up form with email verification finishes.** With Require Email Verification on, a public registration form created the account and sent the email, but the page kept showing "processing" and never showed the `data-verification-message` element when it was placed after the form, as the docs show it. The form now ends in its success state and reveals the nearest message, inside the form or around it. A file or image field in such a form is not uploaded: nobody is signed in until the email is confirmed, so the upload was refused. Collect the photo on a profile form after sign-in.
- **Old `cms` names no longer fill the logs.** A template that calls a name from before 3.2, such as `cms.isAdmin()` or `cms.imagePath()`, wrote a warning to the Twig log and the main log on every call, and one site's logs grew to 12 GB. The old names stay for good and now log nothing. The new names are `cms.auth.isAdmin()` and `cms.media.imagePath()`.
- **The Nginx pretty URL rule had two slashes in its target.** The generated rule sent `/blog/my-post` to `//blog/post.php`; it now names `/blog/post.php`.
- **Refresh Analysis in the Cache Sizing Advisor reads the data again.** It showed the same figures for up to an hour.
- **The APCu example in the Cache Sizing Advisor no longer turns APCu off for the command line.** The job queue needs it on.
- **Security fixes for the OAuth screens and the admin utility pages.** Update as soon as you can.
- **An expired password reset link returns to the right form.** For users in a custom auth collection it led to the forgot password form of the default collection, which does not know them.
- **A mistake on the reset password form no longer loses the page the visitor came from,** and an expired link says so once instead of twice.
- **An image saved as `.jpeg` shows again.** Its ImageWorks URL (`…/photo.jpeg`) returned 404 "Invalid format provided: jpeg" whenever it needed a render, so the admin and the site showed no image even though the upload had saved. `fm=jpeg` in a URL or a preset was refused the same way
- **An app on the same computer can register the address `http://[::1]`.** Only `localhost` and `127.0.0.1` were accepted.
- **A form token sent as a list no longer writes a PHP warning to the error log.** It was refused before and still is.
- **`tcms starter:export` no longer writes a PHP warning on a site without a cron token.**
- **An offline license file that names no domain says so.** The dashboard read "license is for ''" and a PHP warning went to the error log. Such a file was refused before and still is.
- **`or=0` on a phone photo no longer ends the request on a server with only GD.** A JPEG taken with the camera turned, asked for with `or=0`, crashed PHP.
- **A text watermark's shadow is the same strength on both image drivers.** Imagick drew it a little stronger than GD.
- **The schema editor shows the JSON icon for a property stored as JSON.** A property whose data type is `json` but whose field comes from an extension showed a question mark as its type icon
- **A Livid video starts with sound on the first click in Safari.** `cms.render.video()` built the player after the click, and Safari kept it paused. The player now loads behind the poster when the pointer rests on it or the play button takes keyboard focus, and the click starts it. It also starts sooner in every browser. See [Video](https://docs.totalcms.co/fields/video)
- **The `humanize` filter capitalizes a first letter such as é or ü.** `"élan-vital"|humanize` gave "élan vital"; it now gives "Élan vital". The alt text Stock Photos takes from Pixabay's tags is capitalized the same way
- **Sentence case gets German ß right.** The `sentencecase` and `smart-sentencecase` text transforms turned "ß" at the start of a value into "SS"; it is now "Ss"
- **A request with an unusual header name gets an answer.** A header whose name held a space or a bracket, or had no name at all, ended the request with a blank error page before Total CMS could handle it. Such a header is now ignored and the request goes on
- **A list field refuses values it cannot hold.** A list given objects or nested lists, through the API, the CLI or an import, saved the word "Array" in their place. The save is now refused with a message that names the value
- **Hidden fields no longer leave a blank block in a form.** A row of a form grid whose fields were all hidden shrank to nothing but kept the space before it, so a form that hid eight rows showed eight rows' worth of empty space. The space between rows is now a bottom margin on each field, not a `row-gap` on the grid, so a hidden field takes its space with it. It applies to fields hidden by a visibility rule and to `hidden` fields, in the admin and on public forms. If your own CSS sets `gap` or `row-gap` on `.formgrid`, set `--formgrid-row-gap` on it instead
- **A protected Stacks 6 page no longer loops back to the login page.** The released Stacks 6 opens each page's session under PHP's default cookie name, while the Total CMS admin of a Stacks 6 install still named its cookie `Stacks`, as the Stacks 6 betas did. Each page then replaced the signed-in cookie with the page's own session, so signing in led straight back to the login page, for every account. The admin now uses PHP's default name too. Everyone on a Stacks 6 site signs in once more after the update, and a site last published with a Stacks 6 beta needs publishing again with the released Stacks. If you ever set a session name yourself, in `tcms.php` or as a `session` block in `tcms-data/.system/settings.json`, remove it: it still wins over the default
- **The command line knows the domain of a site under development, and says so when it does not know a site's domain.** A site loaded at `localhost`, a `.localhost` name or `127.0.0.1` never had its address recorded for the command line, so `tcms` ran as the domain `unknown`: `tcms info` showed an invalid trial, and `tcms commerce:install` refused with "Commerce requires Total CMS Pro and the Commerce add-on" on a site that had both. These addresses are now recorded when someone loads a page, unless a real domain is already on record. When the command line still has no domain (a new install, or right after a cache clear), the license server is no longer asked about `unknown`, and a command that needs a license (`commerce:install`, `commerce:reconcile`, `rss:import`, `access-group:set`, `access-group:patch`, `oauth:setup`, `oauth:gc`) says to set `domain` in `config/tcms.php` or to load a page of the site in a browser first. `tcms info` prints the same line
- **The `/cron/jobs` URL retries a failed job, as `tcms jobs:process` does.** On a site that runs its queue from the cron URL, a job that failed once was never tried again: one refused SMTP connection and the email was not sent. A failed job now goes back in the queue on the next run until it has had three attempts, and the response counts them as `retried`.
- **Saving Settings → Commerce before `tcms commerce:install` no longer stores the wrong emails.** Receipt Email and Failed Payment Email default to the two Commerce templates, which do not exist until the install has run. The form then showed the first mailer template on the site for both, and a save stored it: a buyer would have been sent that template as a receipt. A select whose value is not one of its choices now shows its placeholder and saves as empty, which for these two means the Commerce template. This holds for every select with a placeholder, in the admin and on public forms, so a choice that was deleted later is no longer replaced by the first one in the list. Pages Collection in Settings → Builder had the same fault. `tcms commerce:install` now prints a note when either email setting names another template, so a site that already saved the wrong one can change it in Settings → Commerce
- **Saving an object in the admin no longer changes its dates.** Every save rewrote each date field from what its input showed. That dropped the seconds from every date and time, and moved any date stored with another UTC offset than the site's (an import, a write through the API or MCP, a site whose timezone was changed): a read-only Creation Date of `07:43:14+00:00` became `07:43:00-07:00` on a site seven hours behind UTC. A date you do not change is now saved exactly as it was stored, and a date and time field shows the time on the site's clock.
- **A cache file read while it is being written no longer breaks the page.** On the filesystem cache, a read that met a half-written entry raised a PHP warning. On a server that prints warnings it landed at the top of the response, which broke a script or a JSON answer. An entry is now written whole and put in place in one step, and a cut-short one counts as a miss.
- **Reset failures works on an extension's automation.** The button on the Automations page answered with an error, because it looked for an automation object to switch back on and an extension's has none.
- **A price that goes by a checkout attribute is the same everywhere the cart is shown.** An extension's price resolver can price a product from a checkout attribute the buyer gave, such as a license key for an upgrade. The cart on the page used that price, and so did the payment, but the totals the checkout form opens with did not, and neither did the cart an HTMX page gets back after a change, the cart a script reads as JSON, or the check of a discount code's minimum spend. They used the catalog price, so a buyer could see two totals on one page. All of them now price the cart with the attributes it holds

### Documentation

- **Extension Developer Guidelines.** A new page under Extensions & CLI gives the rules for extensions sold in the marketplace or listed on totalcms.co: editions and licensing, where an extension keeps its data, privacy and outside services, code, the admin, AI agents, naming, quality, support and review. The agent skill has the same rules, so a coding agent that helps write an extension follows them. See [Developer Guidelines](https://docs.totalcms.co/extensions/guidelines)

## [3.6.14] - 2026-12-15

This release includes 3.6.13, which was published through Composer only and reports its version as 3.6.12.

### Changed

- **The updater checks the PHP version before it installs a release.** A release that needs a newer PHP than the server runs is now refused with a message that names the version it needs, and nothing on the site changes. Before, the update was installed and the site stopped working until the previous version was restored. The check covers the dashboard's Update Manager and `tcms update:apply`; Composer installs were already protected by Composer. See [PHP version check](https://docs.totalcms.co/operations/updates#php-version-check)
- **`tcms jobs:process` finishes sooner when there is nothing to do.** It looks at the queue first, and starts the extensions and the job runner only when a job is ready to run. On a server where many sites run it every minute, the idle runs now cost about half of what Total CMS added to them. Daily cleanup still happens on these runs. When the only jobs left are failed ones that used up their retries, or ones scheduled for later, the command now says "No jobs ready to run."

### Fixed

- **Dev Mode no longer slows down the other sites on a server.** While it was on, every request reset PHP's OPcache, which all sites under the same PHP-FPM service share. With an admin page open for live reload, OPcache was off for all of them nearly the whole time. Dev Mode now checks the files of its own requests for changes instead, and your edits still show on the next request.
- **A server error no longer resets OPcache for every site.** Only the files the error came from are refreshed. After you fix a file, one more request may still show the error. The `X-OPcache-Cleared` response header is gone.
- **`tcms cache:clear` no longer reports a failure when OPcache runs from files only.** With `opcache.file_cache_only=1` there is no shared memory to clear, so OPcache is now listed as not needed and the command succeeds.
- **An offline license file is read again.** From 3.5.0 to 3.6.12 a site with an offline license file ignored it and asked the license server as if the file were not there, and the license log stayed empty. The file is checked first again, and license checks are logged. A file that is refused still falls back to the license server, and the dashboard says why.
- **An object with an empty `json` property saves.** Leaving an optional `json` field blank failed with "Schema Validation Failed" when the object was created through the API, the CLI or an import.
- **`cms.collection.property()` returns a list.** A value found on more than one object left a gap in the keys, so `json_encode` gave JavaScript an object instead of an array.

## [3.6.12] - 2026-11-25

### Added

- **Backups can keep images and files.** New settings under Settings → Backups, all off until you turn them on. `keepImages` and `keepFiles` say how many earlier files each `image` or `file` field keeps when its file is replaced or removed, including a field inside a card or a deck item. `trash` keeps the pictures removed from a gallery and the files and folders removed from a depot until they are older than Maximum Age. `maxFileSizeMB` (100) is the largest file that is ever kept. `tcms backup:restore` then puts back the files its snapshot names and says which came back and which it could not find; `tcms backup:list` shows what is kept. Files past their age are cleared once a day by the job runner. See [Keeping Images and Files](https://docs.totalcms.co/operations/backups#keeping-images-and-files)
- **Utilities → Backups: see an object's history and restore it in the admin.** The history is a timeline of the object's versions, newest first: when each was saved, by whom, and a Before and After table of what that save changed, with the removed and added words marked, so you can find the version you want without opening every one. **Restore this version** brings back exactly that version, or restore one field from **Compare in full**; a preview shows each field now and after the restore, and which files will come back, before anything changes, and a restore can be undone. A collection's page lists its recently changed objects, so you can open one without knowing its ID. A changed image shows as a picture on each side, so you can see which one a restore brings back, and so do the kept images listed under the history. A **Restore from Backup** action on every object's ⋯ menu opens it, and **Deleted Objects** on a collection's ⋯ menu lists deleted objects you can bring back. Access is granted per access group like any utility, and a user sees only the history of what they may edit. A restore from the admin keeps the user's current password. See [Restoring in the Admin](https://docs.totalcms.co/operations/backups#restoring-in-the-admin)

### Changed

- **The Backups and Authentication settings pages are grouped into sections.** Related settings sit together under a heading, two to a row, as on the MCP Server page. No setting changed

### Fixed

- **An extension's schema no longer makes an install report itself corrupted.** When a custom schema had the same id as an extension's schema, every save could fail with "Total CMS installation has been corrupted ... missing from Bundle", including logging in to the admin. Installs that share a data folder and a cache hit it when one keeps a copy of the schema for an install without the extension. The integrity check now covers only the schemas Total CMS ships, and the extension's schema always comes before a custom copy.
- **Editing a collection keeps an extension's schema.** The Schema field of the collection form did not list the schemas extensions ship, the bundled Podcast extension's among them, and saving the form gave the collection the first schema in the list instead. They are now listed in their own group, for new collections too, and the schema a collection already has is always kept. A collection this has changed needs `schema` set back in its `.meta.json`.
- **Deleting a gallery image never deletes the others.** The trash icon of an image whose upload had failed or not finished could remove every image in the gallery. It now removes that thumbnail only, and the API refuses (400) a delete under `/collections/` whose URL ends in a slash.
- **Gallery uploads keep the right name.** When several files uploaded at once and the server had to rename them, a thumbnail could end up with another image's name until the page was reloaded. The upload response now says which name each file got (`meta.name`).
- **A gallery no longer stores an image without a name.** Saving or reordering while an upload was running or had failed left a broken thumbnail behind.
- **Backup settings take effect.** Snapshots per Object and Maximum Age under Settings → Backups were ignored: every site kept ten snapshots for 30 days whatever was set. A site that lowered either will see older snapshots pruned on the next save of each object

## [3.6.11] - 2026-11-20

### Added

- **Logging out locks Protect pages again.** Logging out now clears every Protect cookie, so `cms.auth.logout()` works as a "Lock this page" link for visitors who only entered a passcode. An operator who logs out of the admin locks their own Protect pages as well. See [Locking pages again](https://docs.totalcms.co/extensions/protect#locking-pages-again)

### Changed

- **A collection's Sort By takes the sort syntax.** The admin table's default order is now a text field that takes the same sort as the query API: `-date` for newest first, `date:desc,title` to sort by several properties. It still suggests the schema's properties, and a single property set before keeps sorting as it did. A column click still sorts the table by that column alone. See [sortBy](https://docs.totalcms.co/collections/settings#sortby)
- **Hand-edited user files apply at the next login.** A plain-text password typed into a user file to recover an account, `active: false` or a groups change used to be ignored for up to four hours, until the cached copy of the user expired or the cache was cleared. Login, passkeys and access checks now read the user from disk
- **Front-end libraries updated:** Tiptap 3.34.0, marked 18.2.1, DOMPurify 3.4.18 and Swagger UI 5.35.1

### Removed

- **The collection Reverse Sort setting.** Put a `-` before a property in Sort By instead. Updating converts every collection that had Reverse Sort ticked, so its table keeps the same order: `date` becomes `-date`, and `-featured,title` becomes `featured,-title`. A `reverseSort` sent through the API, the CLI or a JumpStart file is ignored

### Fixed

- **On a collection with an Owner Property, a member's admin table lists only their own objects when Read is public.** With public Read on, the table loaded every object, so editors saw each other's posts. Public pages and Load More are unchanged
- **The admin table of an owned collection counts only the member's objects.** The filter placeholder, the large-collection warning and the empty state used the collection's total, which told a member how many objects everyone else had. The bulk-delete bar no longer shows for a member limited to their own objects, since the server refuses them bulk delete
- **Pages still render when the Twig cache folder can't be written.** A full disk or quota made every page fail with "Path must not be empty". Pages now render without saving the compiled template
- **The object visualizer no longer throws an error when the mouse leaves a node**
- **Help tooltips no longer hide behind neighboring fields**, such as toggles placed below them in a formgrid
- **The extensions log no longer records a load summary on every request.** It filled the log with one identical line per page view
- **A part-strength ImageWorks filter no longer makes images see-through on ImageMagick 6.** With `filtamt` below 100, an image that has transparency, such as a PNG, came back with its solid areas partly transparent. Servers on ImageMagick 7 or GD drew it correctly

## [3.6.10] - 2026-11-13

### Security

- **OAuth security fixes.** Update as soon as you can. **Behavior change:** deleting an OAuth client now stops its access tokens from the next request, instead of when they expire
- **HTML sanitizer security fixes.** Update as soon as you can. **Behavior change:** a link in a text or styled text field must now be a web, email or phone address, or a relative path; any other kind of link is saved as `#sanitized`. Add other kinds, such as `whatsapp`, to `htmlclean.allowed_url_schemes`. An unclosed tag at the end of a field is now saved as text. See [HTML Sanitization](https://docs.totalcms.co/operations/security#html-sanitization)

### Added

- **ImageWorks has photo filters and duotone.** `filt` now takes twenty-one built-in filters besides `greyscale` and `sepia`: `bloom`, `harbor`, `ember`, `meadow`, `dusk`, `attic`, `pop`, `matte`, `polar`, `noir` and `ash`, the duotones `lagoon`, `sunset`, `fern`, `blush` and `duotone`, and the extras `vignette`, `grain`, `warm`, `cool` and `leak` (a light leak). Chain up to 3 (`ember,vignette`), set a strength with `filtamt` (0-100), and give `duotone` two colors with `duo`, which can use the photo's own `palette0` to `palette4`. The ImageWorks admin tool shows a thumbnail of each filter on your image, and stacks the extras on top of a look (`ember,grain`). Filters are free in every edition and run before watermarks, so a logo keeps its colors. Existing `greyscale` URLs are unchanged. On servers using GD, a filter on an image over 25 million pixels (`imageworks.filterMaxPixels`) is refused; on Imagick only filters with a vignette, grain or light leak are. See [Photo Filters](https://docs.totalcms.co/twig/imageworks#photo-filters)
- **Define your own ImageWorks filters, and ship them in extensions.** A filter is a recipe of steps (`sepia`, `saturate`, `overlay`, `vignette`, `gradient-map`, `grain`, `leak` and more) added to `imageworks.filters` in `tcms.php`; editing a recipe re-renders its images on its own. Extensions register them with `addImageFilter()`, as a recipe or a PHP class, under a name that starts with their vendor (`acme-noir`). A new **Image Filters** capability lets an admin switch an extension's filters off. The ImageWorks admin tool shows each extension's filters in a row of their own, titled with the extension's name. See [Your own filters](https://docs.totalcms.co/twig/imageworks#your-own-filters)
- **Logo watermarks can be tiled, like text watermarks.** `markpos: tile` repeats the logo over the whole image in offset rows, so no corner is left clean to crop out. It is faint (30% opacity) unless you set `markalpha`, and `markrepeat` (1 to 12, default 4) sets how many logos run across the image. It works in a schema's `watermark` settings and alongside a text mark, and the ImageWorks image builder offers it as a Tile position with a count. See [ImageWorks](https://docs.totalcms.co/twig/imageworks#tiled-logo-watermarks)
- **ImageWorks draws a list of marks in one image.** `marks` takes up to 6 layers, each with the same options as a single logo or text mark, drawn in order: a large headline over a small caption, two logos, or a photo beside a name. The flat `mark` and `marktext` parameters still work and draw first. Layered marks, including the image, color fill and wrapped text marks below, are a Pro edition feature; below Pro they are left out and the image draws without them. See [Layered Marks](https://docs.totalcms.co/twig/imageworks#layered-marks)
- **A mark can be an image from another record.** `markimage: 'authors/jane/photo'` places the image from that record's image field, and `.../gallery/first` (or a file name) a gallery image, so a blog post's image can carry its author's photo. `markshape: 'circle'` cuts it round, around its focal point. A record or image that is missing leaves that layer out. See [Images From Other Records](https://docs.totalcms.co/twig/imageworks#images-from-other-records)
- **A mark can be a color fill, so text stays readable on any photo.** `markfill: '000000'` with `markalpha` darkens the whole image, or a band of it sized with `markh` and placed with `markpos`. `markgradient: 'bottom'` (or `top`, `left`, `right`) fades it from solid at that edge to clear, the usual dark fade behind a caption. The color can also be one of the image's own, `palette0` to `palette4`. Put it first in `marks` and the marks after it sit on top. See [Color Fills](https://docs.totalcms.co/twig/imageworks#color-fills)
- **Long titles wrap instead of shrinking.** Give a text mark both `marktextw` (the box) and `marktextsize` (the font size) and the text breaks between words to stay inside the box. If it still needs more than `marktextlines` lines (1-6, default 3), the size steps down until it fits. `marktextsize` can now be relative to the image, such as `6w`, so a wrapped title keeps its shape at any size. `marktextalign: 'center'` (or `right`) lines the lines up. A mark with only `marktextw` still sits on one line, as before. See [Text Size](https://docs.totalcms.co/twig/imageworks#text-size)
- **Sitemaps can list each object's images and videos.** Name the image, gallery and video properties in a collection's Sitemap card, and the sitemap lists them under each object, so search engines find the gallery images a lightbox loads and the objects behind Load More. Images are listed through ImageWorks at 1,600px, with the schema's watermark. Videos are listed with their poster or the provider's thumbnail, a title, and the page's description. See [Images and Videos](https://docs.totalcms.co/collections/sitemap-builder#images-and-videos)
- **Share images can carry the page's title.** Write an overlay once, in **Site SEO → Social Image Overlay**, and every page's `og:image` becomes a card: its own photo with the title over it, your logo and a dark fade behind the text. The overlay is a list of ImageWorks layers, and its text takes placeholders such as `${socialTitle}`, `${site}` and the record's own properties (`${author}`). **Design…** opens a designer with presets, a Layers editor (drag to reorder, add a fill, text, a photo from a record or a logo, and insert a field such as the title at the cursor), a JSON tab for anything by hand, and a preview drawn on a record you pick. The designer fills the window: the card is the main area at the shape it is shared in, and a column beside it holds the layer list with the selected layer's settings in groups. A collection can have an overlay of its own in its SEO settings, and **Use the Image as Is** on a record's SEO card shares its image without one. Only the site can produce a card, and editing the record gives the card a new address so the networks fetch the new one. Pages that hand `cms.seo.head()` a literal set of values, such as Stacks pages, keep the plain image. A Pro edition feature; below Pro every page shares the plain image. See [Share Image Overlays](https://docs.totalcms.co/site-builder/seo#share-image-overlays)
- **Sync Manager and `tcms push` can sync the Site SEO record.** Site SEO is created on every install, so before this its changes never reached production: seeding skips a record the target already has. It now syncs like Pages and Data Views, from the Sync Manager or with `--seo`. Each site keeps its own IndexNow key and setting, and the record's images stay on each site like every other image. See [Sync](https://docs.totalcms.co/operations/sync#what-each-site-keeps-for-itself)
- **Share Cards shows every page's share card before you launch.** **Utilities → Reporting → Share Cards** renders each Site Builder page and each object of a collection the Site Builder serves through its real template, and shows its card the way a link preview does: the image, the title and the description. A card that fell back to the plain image says why, such as a layer ImageWorks refused or a template that changed the title before `cms.seo.head()`, and a filter shows only the cards that need a look. Drafts are included, with a badge; feeds and other pages that aren't HTML are left out. An access group can give it like any other utility. A Pro edition feature. See [Share Cards](https://docs.totalcms.co/site-builder/share-cards)
- **Protect pages can carry your own HTML.** Two new settings in **Extensions → Protect** add HTML above the passcode form (a logo, a welcome line) and at the bottom of the page (a copyright line, links, a script). Both apply to every protected page, Stacks pages using `protect_page()` included

### Changed

- **ImageWorks `sepia` has a new look.** The old filter washed out to near-white on servers using Imagick and crushed the shadows on GD. It is now a warm brown that looks the same on both, so existing `sepia` images re-render once
- **Text watermarks are drawn with Intervention Image.** Every mark is now drawn in one pass, where a logo and a text mark together used to take two, with a temporary file between them. Text marks may look slightly different from before (letter spacing, line spacing and outline edges), so cached images re-render once. A server without a TrueType font no longer falls back to GD's bitmap font; Roboto ships with Total CMS
- **A schema watermark is drawn on top of the URL's marks.** Its settings used to be merged into the URL's, so a URL could set an option the schema left out, such as `marktextalpha=0`, and hide the mark. They are now drawn as their own layer that no URL parameter changes
- **Password reset keeps where the visitor started.** When the login page has a `redirect`, its Forgot Password link passes it on, and it stays through the forgot-password form, the link in the reset email and the reset form. A whitelabel template on each step can use it, for example to show a Spanish page to someone who came from `/es`, and a custom reset mailer gets it as `data.redirect`. Only an address on your own site is kept. See URL Parameters in [Password Reset](https://docs.totalcms.co/auth/password-reset)
- **A text mark's pixel `marktextsize` follows `dpr`**, like ImageWorks' other pixel sizes, so a `dpr: 2` render draws the text twice as large to match the doubled image.
- **The MCP server runs on mcp/sdk 0.10.** An MCP session now belongs to the caller that opened it: a request carrying another API key's, OAuth client's or user's session id is answered 404, as if the session did not exist. Sessions open before the update are refused once, and clients reconnect on their own. A client can now end its session with `DELETE /mcp`, as the MCP spec asks of a client that is done; it used to be answered 405, so sessions stayed until they expired. Browser-based MCP clients on another origin now work past `initialize`: they can read the session id the server returns (it was hidden from them) and send the protocol headers every later request carries. See [CORS](https://docs.totalcms.co/mcp/server#cors-and-browser-ai-clients) A tool call whose `arguments` is not an object (`[]` instead of `{}`) is refused with `-32602`, as the spec requires. See [Security considerations](https://docs.totalcms.co/mcp/server#security-considerations)
- **Extensions report MCP tool errors with `Mcp\Server\Exception\ToolCallException`.** The SDK moved the class from `Mcp\Exception\ToolCallException`. The old name keeps working as an alias for now, so existing extensions load as before; move to the new name before a later release removes it. See [Extending MCP](https://docs.totalcms.co/mcp/extensions#returning-data-and-reporting-errors)
- **An MCP client is never told to reconnect for listing what its token wasn't granted.** When a user unticks scopes at consent, or a token is issued without `cms:admin` for a user who cannot grant it, listing prompts or resources the token lacks now returns an empty list. It used to be refused with 403 `insufficient_scope`, which claude.ai reads as a broken connector. Reading a prompt or resource still needs the scope. See [OAuth tokens and MCP scopes](https://docs.totalcms.co/apis/oauth#oauth-tokens-and-mcp-scopes)
- **OAuth keeps its short-lived state in `tcms-data/.system/oauth-state/`.** The web server must be able to write there, as it already writes the rest of `.system/`. `tcms oauth:gc` and the daily OAuth sweep remove expired entries
- **Front-end libraries updated:** Tiptap 3.33.1 and marked 18.2.0

### Fixed

- **A YouTube or Vimeo embed in styled text stays where you put it.** Saving used to move every allowed iframe to the end of the field
- **Protected image files download for signed-in users again.** A protected file whose name ended in an image extension, such as `photo.jpg` in a depot, sent a signed-in user to the login page, and back to it after signing in, round and round. Since 3.6.3, those download links were served without the visitor's session, so they couldn't see the login
- **Connecting claude.ai and other OAuth clients no longer fails with "Authorization code has been revoked".** The code handed out at consent was kept in the cache, so the exchange a second later failed while dev mode was on, after a cache clear, and on hosts whose APCu isn't shared between PHP workers, which made the first connect fail on many shared hosts. See [Troubleshooting](https://docs.totalcms.co/apis/oauth#troubleshooting)
- **MCP clients on the 2026-07-28 protocol can connect with an OAuth token.** Their opening `server/discover` request was refused with 403 for every token, as were `resources/unsubscribe` and `subscriptions/listen` for a token with `mcp:resources`
- **The OAuth activity log names the user on `token.issued`, and the target on `group.rejected`.** `user_id` was always empty, so an issued token looked like it belonged to nobody, and a refused `create_object` didn't say which collection the client asked for. See [Event types](https://docs.totalcms.co/apis/oauth#event-types)
- **Automations sync again.** A push from the Sync Manager or `tcms push` was refused for every automation, because only a signed-in super-admin could write automation code and a push signs in with an API key. A key with the Sync Manager permission now counts: only a super-admin can create one. Since an automation runs PHP on the server, keep that key as safe as an admin password
- **Data Views no longer always show as newer on the live site in the Sync Manager.** Every scheduled rebuild records when it ran on the view, so a view rebuilt on production differed from your copy even when nobody had edited it. The build time and last error are now each site's own and are left out of a sync
- **Forms built with `cms.form.builder()` follow the page's language.** A page that calls `cms.locale.set('es')` got Spanish labels from Total CMS everywhere but in its forms' own text, such as a date field's clear button, which stayed English. The forms were built without a translator
- **"Must be unique" errors follow the page's language.** A visitor who registers with an email that's already taken now reads the refusal in the language of the page, such as Spanish, instead of English. Logs keep the English text
- **A select's clear button is labeled in the page's language.** Its tooltip and screen reader label said "Clear selection" in English on every page. The date field's clear button was already translated
- **The login page no longer breaks on a crafted link.** A `redirect` sent as a list, such as `?redirect[]=x`, crashed the page. It is now treated as no redirect, and an `email` sent as a list no longer fills the Forgot Password and Resend Verification forms with "Array"
- **The JSON field can be resized in Safari.** Its box had no resize grip in Safari, only in Chrome. It now has a grip of its own in the corner that works in every browser
- **`tcms starter:export` no longer asks for a credit on file uploads.** A file field's image, such as the Site SEO record's SVG favicon, was named as missing a credit, but a file has no Credit section to fill in
- **A file a depot refuses no longer blocks saving.** A file that broke a depot's upload rules, such as PDF only or a size limit, showed its error but stayed in the field with its trash button off, and the error kept every save failing until the page was reloaded. The refused file is now removed once the error shows, as image fields already do
- **An ImageWorks crop larger than its photo keeps its shape.** ImageWorks never enlarges an image, so it used to cap the width and height separately: a 1200×630 crop of a 640×480 photo came back 640×480, not cropped at all. Both sides now shrink by the same amount, giving 640×336
- **Stacks Preview no longer shows a blank page when its PHP can't write to the system temp folder.** With a custom PHP chosen for preview, or one with `sys_temp_dir` set, Preview kept its data in `/var/tmp`, which the sandbox refuses. It now tries each temp folder until one accepts a write, and falls back to the preview's own folder

## [3.6.9] - 2026-11-10

### Added

- **Demo mode puts a site online as a read-only showroom.** Set `'demo' => ['enable' => true]` in `config/tcms.php` and anyone can open the admin without signing in and look at everything, with a banner on every page. Save, Delete, uploads, imports and every other change answer "This site is in demo mode, so saving is disabled", and the site's own forms and the MCP server are refused the same way. The Log Analyzer is hidden, since the logs hold visitors' IP addresses. Use it to show a starter before people install it. See [Demo Mode](https://docs.totalcms.co/operations/demo-mode)
- **A public form can let the visitor's browser fill it in.** Fields still turn autofill off by default, which keeps the admin from filling a record with the editor's own details. Give a field an `autocomplete` attribute, such as `{settings: {attributes: {autocomplete: 'tel'}}}`, and it now replaces that default, so a booking or contact form fills the visitor's name, phone, email and address. See Autofill on a Public Form in the [Form Builder](https://docs.totalcms.co/forms/builder) docs
- **Total CMS's own messages follow the language a page was rendered in.** A form on a Spanish page now gets its refusals and errors in Spanish, such as demo mode's "saving is disabled", even for a visitor who isn't signed in. This covers the form's own messages ("Please fix validation errors before saving", upload errors) and the security refusals (a failed CSRF check, "Too many requests"). Total CMS ships German, Spanish, Italian, Dutch, Polish and British English as well as American English. A signed-in user's own language still wins in the admin. `cms.locale.set()` sets that language too: a page that calls `{{ cms.locale.set('es') }}` shows Spanish form messages and errors as well as Spanish dates and numbers, for that request only. An API client gets the same by sending an `X-Locale` header, such as `X-Locale: es`. See [Locale](https://docs.totalcms.co/twig/locale)
- **`tcms mcp:local-key` makes an admin key for AI tools on a Total CMS Studio site.** Claude Code, Cursor or VS Code working on the local copy get full access through the MCP server. The key works only on a server that accepts local-only keys, as Studio's does, and only from that computer, so it doesn't work on the live site after an upload or through a share link. Running it again replaces the earlier key. Studio's Connect AI tools uses it. See `mcp:local-key` in the CLI docs
- **An `id` field can make a new value when a toggle turns on.** Set `regenerateOn` to another field in the form, usually a toggle, and each time it's switched on the field gets a fresh value from its `autogen` pattern. A value someone typed over is kept. The IndexNow key uses it. See Regenerate When a Toggle Turns On in the [ID](https://docs.totalcms.co/fields/id) field docs

### Changed

- **The built-in starters have a look of their own.** Minimal is warm and soft, Blog reads like a magazine, Business is navy with bright accents, and Portfolio is a dark gallery. Each one installs with pictures: photos on the blog posts and the portfolio projects, and shapes in the starter's colors on Minimal and Business. Portfolio's projects now live in a `projects` collection, and Business's home page and Services page read from its `services` collection, so you edit them in the admin instead of the templates. The colors are CSS variables at the top of each starter's `style.css`. Sites already built from a starter don't change
- **`imageShapes` draws in your colors.** Give the background color as a palette, colors joined with `|`, such as `imageShapes(1280,720,f3e7dc|e07a5f|3d405b)`: the first color fills the background and the shapes use the rest. A single color still draws gray shapes. See [Factory](https://docs.totalcms.co/twig/factory)
- **IndexNow gets a new key each time it's turned on.** A site copied from another, such as one built from a starter, no longer submits under the other site's key. The new key shows as soon as you flip the switch, and every other save keeps the stored key
- **`tcms starter:export` turns IndexNow off and leaves out its key.** A site built from the starter makes its own key when its owner turns IndexNow on

### Fixed

- **A starter's pages appear in the nav in the order the starter lists them.** The Business starter's nav came out as Services, Contact, About, Home
- **The starters' Getting Started links open the right docs pages.** They pointed at paths the docs had since moved away from
- **A quick share link no longer becomes the site's address for the CLI.** One visit through a Total CMS Studio share link on `trycloudflare.com` made `tcms` run as that address, which stops working when sharing stops. Quick-link addresses are now ignored, and a custom share domain is remembered as before

## [3.6.8] - 2026-11-09

### Added

- **Protect works on Stacks pages.** Add the new Protect stack to a page, or call `{{ protect_page() }}`, to put it behind a passcode the way the `protect` feature does on a Site Builder page. It takes the same passcode, prompt title and scope options, and uses the extension's Default Passcode without them. A page from another website builder, or one written by hand, works the same way as long as it renders through the PHP API. **Upgrade note:** if Protect was already enabled, turn on its **Twig Functions** permission under Admin → Extensions → Protect. New permissions start off on an update, and until then a page with the stack shows a Twig error instead of its content. See [Protect](https://docs.totalcms.co/extensions/protect)
- **A `.starterignore` file leaves paths out of `tcms starter:export`.** List design notes, seed files or site backups in it, one path per line from the project root, and the starter won't carry them. See What Is Copied under `starter:export` in the Site Builder CLI docs
- **`tcms setup:admin` creates the first admin from the command line.** It also marks setup finished, so a site made by a script or by Total CMS Studio opens ready to sign in instead of in the setup wizard. The password comes in on stdin, never as an option. See `setup:admin` in the CLI docs
- **Visitors can send files to a depot without an account.** Add a `publicUpload` setting to a depot property and put `{{ cms.form.depotDrop('inbox', {collection: 'dropbox'}) }}` on a public page. You choose the file types, the size limits and the folder, and visitors can add files and nothing else. A visitor can also leave a comment and pick a tag from a list you set in the template, both saved on each file. Uploads are limited per address, and a hidden check keeps bots out without a CAPTCHA. Uploads are not virus scanned. See Public Uploads in the Forms docs
- **Client Help, a bundled extension for admin-only how-tos.** Write posts in a private `client-help` collection and your client reads them in the admin: a home page with a note and featured articles, a sidebar by category, and articles in the same layout as the built-in docs. Clients need the extension's permission, not access to the collection, and drafts never show. See [Client Help](https://docs.totalcms.co/extensions/client-help)
- **A `blogdown` schema for blogs written in Markdown.** It is the `blog` schema with `content`, `summary` and `extra` stored as Markdown, with the same RSS feed and SEO defaults. Pick it when you create a collection, and print those fields with the `|markdown` filter. Needs the Standard edition, like `blog`. See [Styled Markdown](https://docs.totalcms.co/fields/styled-markdown)
- **Extension menu items can use a stock admin icon.** An admin nav item's `icon` takes raw SVG or a built-in icon by its CSS variable, such as `var(--icon-help)`

### Changed

- **`cms.form.builder()` printed on its own is a working form.** `{{ cms.form.builder('contact', {addOnly: true}) }}` now builds the schema's fields and a save button, and `.build()` does the same. Before, it rendered an empty form. A `register: true` form leaves out protected fields such as `groups`. Forms that use `addField()` or pass their own markup don't change
- **Deck items get an ID on their own.** When the item schema has no autogen rule, a new item in the admin and a deck API post with no `id` get an ID like `item_a1b2c3d`. Existing autogen rules and saved IDs don't change
- **Lists in the docs and Client Help are indented.** Bullets and numbers used to hang out past the left edge of the text. They now sit inside it, like the rest of the page
- **The setup wizard now defaults to Above Document Root.** It tests whether it can write there, and preselects Document Root only when it can't. Above Document Root is also listed first, and Document Root is no longer labeled the default. **Behavior change:** sites that sit side by side, such as `/home/you/one.com` and `/home/you/two.com`, share one `tcms-data` folder unless each sets its own `datadir`, and the second site skips the wizard
- **The New Object shortcut is Control+N on a Mac and Alt+N elsewhere.** Cmd+N opened a new browser window instead, and browsers keep Ctrl+N on Windows and Linux for themselves
- **Git-managed templates can be edited from the dashboard on a dev install.** With `env` set to `dev`, a save writes to the same working tree your editor uses, and the editor shows where it landed. Every other environment stays read-only, so a deploy's `git pull` never conflicts, and the Template Designer API still refuses git-managed templates. See [Git-First Templates](https://docs.totalcms.co/operations/git-first-templates)
- **The impersonation badge shows the user's name.** It showed their ID, and falls back to it when there is no name. The return button is now a close icon, with its label kept as a tooltip and for screen readers
- **Copy buttons show a check mark when they copy.** They used to say "Copied!"

### Removed

- **The Cursor rules file.** Cursor now reads the agent skill that `tcms skill:install` adds to your project, so `resources/cursor/totalcms.mdc` is gone

### Fixed

- **A starter's `.gitignore` leaves out `node_modules/`.** It still named the old `frontend/` folder, so a site made from a starter with a frontend showed every installed package as a new file in git
- **Starter exports keep the data folder's `.htaccess`.** `tcms starter:export` left it out, so a starter's `tcms-data/` lost the rule that keeps it private on Apache
- **The passcode form keeps the query string.** After a correct passcode, Protect used to send the visitor back to the page without it.
- **Protect's settings no longer show a passcode that isn't in effect.** The Default Passcode field started at 1234, but nothing was stored until the settings were saved, so a page relying on it accepted no code at all. The field now starts empty: save a passcode to use one. Sites that already saved their settings are unchanged.
- **Renaming a depot folder works again.** The admin's folder rename answered 404 "Not found." and the folder only looked renamed until the page reloaded. A broader route registered earlier was catching the request first; the REST API's deck item update (`PUT …/deck/{itemId}`) was caught by the same route. Both reach their own handlers now, and a rename that fails shows the reason and puts the old name back. An empty folder renames too: it has no directory on disk until a file goes into it, and the rename used to fail trying to move one
- **A passcode with letters can be entered.** The settings and Page Data took any text, but the passcode form only accepted digits, so a code like `preview` could never be typed. The form now shows a number pad only when the passcode is all digits.
- **Every depot list in the admin shows the original or custom download name.** The list used to show the name on disk. Files sent through a public upload carry a random prefix there, and it no longer shows
- **Same-name uploads no longer mix.** Two uploads of a file with the same name at the same time could get each other's chunks
- **Parallel uploads to a depot keep every file.** A file could drop off the depot's list while it stayed on disk
- **A comment sent with an upload lands on the right file.** When a file was renamed on save, the comment could go to another file or nowhere
- **Long values stay inside their cards on the API Keys and Access Groups pages.** A long endpoint path or collection name used to run past the right edge of the card. It now ends in an ellipsis, and the full value shows when you hover over it
- **File download names are encoded properly.** Names with quotes, accents or other unusual characters now download under the right name
- **The disabled-extension warning no longer breaks admin pages.** It took a column of the page layout, which pushed the sidebar and content sideways. Warnings now sit in their own row across the top of the page
- **A saved template reaches the next request with Development Mode off.** Saved pages, layouts and partials used to stay stale until the cache was cleared. **Behavior change:** files changed on disk, including by a git deploy, now show up without clearing the cache. A `{% cache %}` block still keeps its output until its `ttl` runs out
- **New Collection links show only to users who can create collections.** Quick Nav and the dashboard's Quick Actions checked the wrong permission, so an editor saw a link the page then refused. The collections sidebar button was admin-only, hiding it from other users allowed to create collections, and the welcome panel's card had no check at all
- **The dashboard's "Email is not set up" alert checks the SMTP username.** It checked the From address, which isn't what makes email work
- **Extension menu items stay inside the admin.** An item whose URL started with a slash ignored the admin's base address and linked outside it

## [3.6.7] - 2026-11-03

### Added

- **`tcms builder:frontend` builds the site as well as installing the pipeline.** It runs `npm install` and the build, adds the stylesheet to your default layout, and updates `.gitignore` and `AGENTS.md`. `--no-build` skips npm and `--dry-run` shows what would change. `tcms builder:init --frontend` takes `--no-build` too
- **The install wizard sets up the Vite pipeline by default.** Answer no, or set `TCMS_FRONTEND=0`, to skip it. Without Node 20.19+ or 22.12+ the files are installed and you can build later

### Changed

- **The Vite pipeline installs at the project root.** `tcms builder:frontend` now puts `package.json`, `vite.config.js`, `css/`, `js/` and `FRONTEND.md` in the project root, with plain Vite 8 as the only package. **Behavior change:** sites with a `frontend/` folder keep working and keep deploying, and the command won't run on them. "Moving from frontend/" in the Site Builder docs covers the move
- **`tcms builder:frontend` only installs into a project with no `package.json`.** **Behavior change:** it stops and changes nothing if it finds one, including on a second run, and `--force` is gone. "Adding Vite to an Existing Project" in the Site Builder docs covers adding Vite by hand
- **Starter stylesheets moved to `css/style.css`.** With the pipeline the file is at the project root. Without it, the file is at `public/assets/css/style.css`. Layouts load it with `{{ cms.builder.css('css/style.css') }}` in both cases
- **`tcms builder:init --frontend` checks first.** If the project can't take the pipeline, it stops before writing the starter. It exits 1 if the frontend step fails
- **Update `bin/deploy.sh` before you add the pipeline to an existing site.** **Behavior change:** copies from older installs only build `frontend/`, and `public/assets/` is ignored by git, so a deploy would publish the site with no CSS. Replace its `if [ -d frontend ]` block with one that runs `npm ci` and `npm run build` from the project root

### Fixed

- **`cms.builder.css('style.css')` finds Vite builds.** The short name never matched the hashed file, so the page linked a file that didn't exist
- **The Composer package ships the whole frontend scaffold.** `.gitattributes` left out the scaffold's `package.json`, so a Composer install had an incomplete scaffold
- **The blog starter's demo post is up to date.** It told you to edit a `<style>` block that the layout no longer has
- **Invalid JSON in the schema editor no longer breaks change tracking.** Editing a property while its JSON was invalid threw an error, so the form didn't register the edit. It now counts as unsaved, and saving names the field to fix
- **Clearing the cache no longer warns when two processes clash.** If another process deleted a cache file first, PHP logged a warning

## [3.6.6] - 2026-11-03

### Security

- **A critical security issue is fixed.** Update as soon as you can
- **A number of smaller security fixes.** The behavior changes they bring are listed below
- **Uploaded HTML and SVG files open in a sandbox.** They still display, but scripts in them don't run. **Behavior change:** an uploaded HTML page that relies on scripts or forms no longer works when opened from its file URL. Images on the ImageWorks upload route are unaffected; other kinds of files there now get a 404, so use their download link
- **Protected files ask for their protection at every link.** A file with access groups or a download password now asks for them however it is linked. **Behavior change:** if a page links to such a file directly, visitors who aren't signed in to the right group, or don't have the password, no longer get the file
- **Logout only redirects back to your site.** A redirect to another site goes to `/` instead
- **Twig `map`, `filter`, `sort`, `reduce` and `find` take arrow functions only.** **Behavior change:** passing a PHP function name, such as `|map('strtoupper')`, is now an error; write `|map(v => v|upper)` instead
- **`diagnose.php` is switched on by a file.** To use it, create an empty file named `.tcms-support` next to it; the report is then available for 72 hours. **Behavior change:** the old token link no longer works

### Added

- **Unsubscribe links for Bulk Send.** Give the recipient collection's schema a toggle named `unsubscribed` (or the name in `mailer.unsubscribeProperty`). Every bulk email to it then carries one-click `List-Unsubscribe` headers (RFC 8058), which Gmail and Yahoo require from bulk senders, and templates get an `{{ unsubscribeUrl }}` variable for a link in the body. The link opens a confirm page, so mail scanners that open links change nothing. Unsubscribed objects are left out when a send is queued, and skipped if they unsubscribe after it. Test sends to an override address carry no headers, and their link changes nothing. Collections without the property send as before. See [Mailer](resources/docs/notifications/mailer.md#unsubscribe-links)
- **Cancel a bulk send.** A batch in Send History that is scheduled or still sending has a Cancel button. It removes the emails not sent yet from the queue; emails already sent stay sent, and the batch shows as *Cancelled*
- **Bulk sends from an extension.** `BulkMailerService::queueRenderedSend()` sends an extension's own Twig through Bulk Send, without a mailer template, with the same queue, schedule, send limits, retries and Send History. The message is rendered for each recipient as their email goes out. An optional recipient filter is checked at that moment, and an optional provider adds variables and headers for each recipient. Each object receives a given source once. `cancelBatch()` cancels a batch's unsent emails. Pro edition. See [Mailer](resources/docs/notifications/mailer.md#bulk-sends-from-an-extension)
- **Extra headers on an email.** `EmailSender::send()` takes a `headers` list, as does the last argument of `sendEmail()`. Headers the mailer writes itself, invalid names and values with line breaks are dropped and logged
- **Server-only schema fields.** A property marked `"serverOnly": true` can be written only by the site itself: your PHP, automations and extensions. A value sent by anyone else is dropped, admins and API keys included, and with authentication off. The admin form and the inline cell editor show the field read-only, and the counter routes cannot change it. Use it for values such as an order total or a payment status. See [Validation](resources/docs/schemas/validation.md#serveronly)
- **Rate limits for extension routes.** `PublicRateLimiter` gives an extension's public routes a named per-IP limit, through `hit()` in a handler or `middleware()` on the route. Site owners can change each limit in `$settings['rateLimits']`. See [Extension Points](resources/docs/extensions/extension-points.md#rate-limiting-public-routes)
- **The image builder has tiled text watermarks, outlines and shadows.** The ImageWorks image builder now offers the 3.6.5 text-watermark options: a Tile position with its count, and outline and shadow with their colors

### Changed

- **Objects with no value sort last, in both directions.** A descending sort listed objects missing the property first, so a newest-first or top-rated list began with the undated or unrated ones. **Behavior change:** they now come last whichever way you sort
- **Extension routes answer `HEAD`.** A `HEAD` request gets the matching `GET` route unless the extension registers its own, so link checkers and podcast validators see the same status and headers

### Fixed

- **The `tcms builder:frontend` scaffold builds again.** Since 3.6.4 its `vite.config.js` imported a package the scaffold does not install, so `npm run build` failed. The scaffold now uses Vite 7. To fix a project made from it in 3.6.4 or 3.6.5, change the first line of `frontend/vite.config.js` to `import { defineConfig } from 'vite';` and run `npm install -D vite@7` in `frontend/`
- **Rate limits no longer block clients that stay under them.** Each request restarted the limit's time window, so a steady client was blocked once its total reached the limit. This affected the mailer, counter, MCP, OAuth, XML-RPC, emergency, forgot-password, resend-verification and registration limits
- **Rate limits work in dev mode.** The mailer, counter, MCP, OAuth, XML-RPC and emergency limits were off whenever dev mode was on
- **`Retry-After` gives the real wait.** A 429 now says how many seconds are left in the window

## [3.6.5] - 2026-11-02

### Security

- **A critical security issue is fixed (3.5.0 through 3.6.4).** Update as soon as you can. **Then check your `auth` collection for admin accounts you did not create.**
- **A number of smaller security fixes**, found in a review of every route against every kind of caller. The behavior changes they bring are listed below
- **The data folder is protected on every install.** The `.htaccess` that blocks web access to `tcms-data` is now added on the next request wherever it is missing, and the setup wizard always checks for it. An `.htaccess` that you wrote yourself is left alone
- **Composer installs keep `tcms-data` outside the web root.** A new Composer install uses `<project>/tcms-data`. Zip installs and sites that are already set up do not change
- **Remote fetches use public addresses only.** Save from URL, the RSS and WordPress importers and MCP fetch only from public addresses, with certificate checks on. A refused or invalid URL is a 400. **Behavior change:** feeds with a broken certificate, and feeds on your own private network (`tcms rss:import` included), no longer import. A feed over 20 MB is refused
- **Importers need the `import` utility permission** on their API routes, as the admin import pages already did
- **Members of other auth collections no longer get the default group.** The default group now applies only to the operator collection. Page gates and file access groups do not change. If your members read collections through the API, give them a Registration Group
- **Clearing the job queue needs the Job Queue or Import permission**
- **The session cookie is `Secure` on HTTPS**, and `cookie_httponly` is honored
- **Directory listings are off, and public pages send security headers.** Every shipped `.htaccess` starts with `Options -MultiViews -Indexes`. Site Builder pages, forms and assets send `X-Frame-Options`, `X-Content-Type-Options: nosniff` and `Referrer-Policy`, as the admin already did. HSTS is there, commented out
- **Login limits per IP address.** Failed logins are counted on the server for each IP address. After `auth.maxAttempts` failures (default 10), that address is locked out for `auth.deniedTimeout` minutes (default 7). Each lockout within a day doubles the next one, up to a day. Accounts are never locked. When many addresses guess at one account, each attempt on it is slowed by a second instead. Each lockout is logged with the address in the login log
- **Download passwords have the same limit.** After `auth.downloadMaxAttempts` wrong passwords (default 25), that address is locked out of download passwords, with the same lockout times as login
- **Forgot password, resend verification and registration have rate limits.** Forgot password and resend verification allow `auth.mailRatePerIp` sends per address per 15 minutes (default 5). Past the limit the form shows its usual message and sends nothing. Public registration allows `auth.registerRatePerIp` accounts per address per hour (default 20), then answers 429. Set either limit to 0 to turn it off. See [Security](resources/docs/operations/security.md#account-security)
- **ImageWorks request limits.** A parameter with a bad value (such as a negative width, `q=101` or `fm=php`) gets a 400 before any image work. Numbers are made canonical, so `w=0300` and `w=300` share one cache file. Only two renders per CPU core run at the same time; other requests wait up to 30 seconds for a free slot, then get a 503 with `Retry-After`. Cached images never wait. Change the limits with `imageworks.renderSlots` and `imageworks.renderWait`. Images that a page renders on the server, such as `cms.media.imageDataUri()`, do not have these limits. See [ImageWorks](resources/docs/twig/imageworks.md#request-limits)

### Added

- **Security checks in `tcms check`, the Server Checker and the dashboard.** These checks test your live install. They test whether the data folder or sensitive files can be read from the web, directory listings, debug or dev mode on a public host, HTTPS, security headers and HSTS, XML-RPC and an available update. They also check registration groups that give editor or admin powers, admin accounts and passkeys, broad or unused API keys, anonymous MCP collections that expose email or password fields, and `|raw` over request data in builder templates. Each finding has a fix and a docs link. `tcms check` exits non-zero on a critical finding (use `--no-security` to skip the checks), and admins see a dashboard alert. Add a check's ID to `security.ignore` to stop counting it. See [Security](resources/docs/operations/security.md)
- **Stock Photos extension.** A bundled extension, free in every edition. It adds a button to each image and gallery field and a Stock Photos item to the object page's actions menu. Both open a panel that searches Pixabay. Add a photo with its + button or drag it onto any field. Each photo comes with alt text and a full credit. The panel can also show your own galleries as tabs before Pixabay, as a media library. Pixabay shows only when you enter an API key, so a site can use galleries only. The API key stays on the server. Styled text and markdown fields get a Stock Photos tab in their Insert Image dialog: pick a photo and it is uploaded to the field, with its alt text and the credit as the image title. See [Stock Photos](resources/docs/extensions/stock-photos.md)
- **Extensions can add tabs to the Insert Image dialog.** Styled text and markdown fields share the dialog. An extension pushes `{id, label, render}` onto `window.TotalCMS.imageDialogTabs` and picks a photo with `ctx.select()`. Core downloads the photo, checks the field's upload rules, uploads it and inserts it. See [Extension Points](resources/docs/extensions/extension-points.md#insert-image-dialog-tabs)
- **Quick Navigation lists extension settings pages.** Admins can jump to an extension's settings, for example "Stock Photos Settings", from Shift+Cmd+O
- **Image credits.** Images and gallery images can have an optional credit (author, author URL, source, source URL, license). Edit it in a new Credit section of the image dialog. The License field suggests common licenses and also accepts any text. Links are kept only when they are http(s)
- **Drop photos onto image fields from other parts of the page.** Image and gallery fields accept a photo drag (`application/x-totalcms-photo`) or `field.insertPhotos()`. The alt text, credit, tags, link and focal point upload with the photo. The photo goes through the normal upload, so upload rules, previews and chunking all apply. Any extension can be a photo source this way
- **`cms.collection.query()` and `cms.view.query()`.** These return one page of a collection or view. Filter with `filterCollection` rules and sort with `sortCollection` rules or a sort string. The result has what pagination needs (`objects`, `total`, `page`, `pages`, `hasMore`), and it stays cached until the collection is saved. `objects()` loads the whole index on every request, so use `query()` for listings. The blog starter, the docs and the agent skill now use it. A `search` option matches visitor text the way `cms.collection.search()` does and pages and caches the results, so search pages get the same speed; only the page is cached, so visitor text cannot fill the cache. See [Collections](resources/docs/twig/collections.md)
- **MCP `attach_file_from_url` and `remove_file`.** Agents can put a file from a public URL on an object's image, file, gallery or depot field. An image or file is replaced, a gallery adds to the end, and a depot adds at `path`. `meta` sets the alt text and credit in the same call. The limit is 60 attaches an hour per caller. `remove_file` deletes one file. Both need the same permissions as `patch_object`. See [MCP Server](resources/docs/mcp/server.md)
- **`tcms starter:export <dir>` saves a site as a Composer starter.** It copies the templates, schemas, collections and pages, and the content unless you pass `--structure-only`. Users are emptied, so the setup wizard runs for whoever installs the starter. Keys, sessions, secrets and password settings are never copied. The export fails if any secret is found in the output. It writes `composer.json`, a post-install script, a `.gitignore`, a README and a `CREDITS.md` made from the image credits. See [Starters](resources/docs/site-builder/starters.md)
- **`tcms imageworks:warm` builds a collection's image cache ahead of time.** Run it from cron or a deploy script, so the first visitor to a page gets cached images. Choose the sizes with `--widths` and `--formats`, `--picture` (sizes that match `cms.render.picture()`), `--params`, `--preset` or `--url`. `--dry-run` only counts. Name card, deck and video images as `parent/child`, for example `mycard/photo` or `myvideo/poster`. See [ImageWorks](resources/docs/twig/imageworks.md)
- **Tiled text watermarks.** `marktextpos: tile` repeats the text over the whole image in offset rows, so no corner is left clean to crop out. The text runs at 30° and 30% opacity unless you set `marktextangle` or `marktextalpha`. `marktextrepeat` (1 to 12, default 4) sets how many marks run across the image. See [ImageWorks](resources/docs/twig/imageworks.md#tiled-watermarks)
- **Outline and shadow for text watermarks.** `marktextstroke` draws an outline and `marktextshadow` a drop shadow, so the text stays readable on light and dark images. Both are a percentage of the font size (0 to 25), so they look the same at any image size. Set their colors with `marktextstrokecolor` and `marktextshadowcolor` (default black). They need a TTF or OTF font
- **`tcms repair:index --check`.** Reports index problems without rebuilding: object files that do not parse, index entries with no file, files missing from the index, a missing index, and a wrong object count. It exits 1 on a problem and works with `--all` and `--json`
- **`$ctx->http` for automations.** Use it for services whose URL you wrote yourself, such as Sendy, Stripe or Slack. `$ctx->publicHttp` is for URLs that come from content. See [Automation Handlers](resources/docs/automations/handlers.md)
- **Activity Log records email sends.** Each send writes a row with the sender, mailer template, subject and recipient, but not the body. Sends that fail or are refused are warnings with the reason. A bulk send writes one row with the count
- **Dashboard: Quick Actions setting, Needs Attention, Recent Activity, Newly Created.** Choose and order Quick Actions in Settings → Dashboard. You can include a "New {item}" button for each collection. Only critical alerts stay as banners. Other alerts move to a Needs Attention card, which is hidden when it is empty. New alerts tell you when no SMTP From address is set and when emails failed. Recent Activity shows the newest Activity Log rows, and Newly Created lists objects that visitors and members created in the last 30 days. Both are for admins only. Empty Collections is now a compact table
- **Quick Navigation lists every New action.** Type "New User" to open that collection's add form
- **Optional date fields have a clear button.** Safari and Chrome have no way to empty a date input after it is set, so a date such as a user's expiration could not be removed
- **Extension settings forms support a formgrid.** Headers, dividers and fieldsets in an extension's settings schema now appear in its settings form
- **A full-endpoint OpenAPI spec.** `resources/api/totalcms-api-full.json` lists every registered route with its security and middleware, for security scanners. The public spec in `totalcms-api.json` stays the reference for people, with two errors fixed
- **Round Image Sizes setting.** Settings → ImageWorks can round the width and height in ImageWorks URLs up to a multiple of a number of pixels, such as 50 (`imageworks.sizeStep`). This stops a bot from making a new render for every pixel size. The widths that `cms.render.picture()` uses and your preset sizes stay exact. The default is 0, which serves exact sizes. `tcms imageworks:warm` rounds the same way, so it warms the files that visitors get

### Changed

- **`/api` routes answer a missing session with 401, not the login page.** Scripts got a 302 to the HTML login page. They now get a JSON 401, or a 403 for an account outside the admin collection. An htmx request from an admin page whose session expired goes to the login and then returns to that page. Admin pages still redirect
- **Index rebuilds no longer block saves.** A rebuild reads the files without the lock, then rereads under the lock only the objects that changed while it ran. With Queue Rebuild on Save, cron rebuilds no longer make every save wait
- **Cached queries no longer decode the index.** A cached REST, MCP or load-more query decoded the whole index before it checked the cache, which costs about 120 MB at 50k objects. A save to one collection now clears only that collection's cached queries, not every collection's
- **The blog starter lists posts newest first, ten per page, with newer/older links**
- **Admin login and forgot-password pages have a meta description.** Site SEO audits flagged them as missing one
- **Job Queue Manager: "Clear Job Queue".** It clears every job, not only imports, and its description now says so
- **Watermarks work in every edition.** Image and text watermarks were a Standard feature. When a license check failed, a site fell back to Lite and served its images without watermarks, with a cache header that kept them for a year. Watermarks set in Settings or in a URL now always apply
- **Text watermarks size to the image by default.** With no `marktextw` and no `marktextsize`, the text now spans 40% of the image width, so it has the same weight on a thumbnail as on the original. Before, it was drawn at 500px and shrunk to 90% of any image narrower than that. **Behavior change:** set `marktextw` for a different width. A mark with only `marktextsize` keeps its fixed size
- **`SessionKeys` no longer has `LOGIN_ATTEMPTS`, `DOWNLOAD_ATTEMPTS` or the `get*Keys()` lists.** Login and download attempts are counted on the server now, and nothing used the lists. Extensions that referenced them need to drop those references

### Fixed

- **Overlapping saves no longer damage files or lose updates.** Collection files were written in place, so another request could read a half-written `.meta.json` ("Collection does not exist") or `.index.json` ("not valid JSON"). Two saves at once could also overwrite each other's index or count changes. Files are now written to a temp file and then renamed into place. The index and collection metadata are locked while they change
- **Two creates at once can no longer get the same `${oid}`.** The second create failed with "already exists", or sometimes overwrote the first. The number is now claimed under a lock. A failed create can leave a gap in the numbers, but a number is never used twice. A new collection also no longer numbers its objects 1, 3, 4
- **Objects without a localized value save again.** Every create, update and import that left a `localizedtext` or `localizedstyledtext` field empty failed with "The data (array) must match the type: object"
- **Stacks 6 admin logins no longer loop back to the login page.** Admin requests and Stacks pages used different session names, so Page Lock read a different cookie from the one the login wrote. Stacks 6 installs now use the name "Stacks" everywhere
- **A sitemap date that can't be parsed no longer breaks the sitemap.** That entry's `lastmod` is left out, and an object without a date no longer gets the date of the object before it
- **The setup wizard runs when the auth collection has no users.** It counted the collection's `.meta.json` and `.index.json` files as users. So a site copied with an empty auth collection skipped the wizard, and nobody could create the first admin
- **Clearing the cache clears it once.** A full clear deleted the version stamp, so the next request took it for an update and cleared every cache again. This happened on every settings save, dev mode toggle and Cache Manager clear
- **The Twig cache no longer fills the disk on Stacks pages.** A Stacks page renders as a string template, and a page with a value that changes on each visit (such as a form's hidden date or IP) made a new cache file on every visit. One site's cache grew to 18 GB. String templates now use their own folder, and copies unused for a day are deleted
- **Streamed index rebuilds work where `tmpfile()` is disabled.** On those hosts, every rebuild of a collection over 500 objects failed. With Queue Rebuild on Save off, new objects never reached the index. JumpStart and Sync exports have the same fallback
- **`repair:index` shows the real count for collections over 500 objects.** It printed "0 object(s)"
- **API keys sent as `Authorization: Bearer` work.** Since 3.5.0-beta.7, every Bearer header was treated as an OAuth token. So a key sent the way the docs show first always got a 401
- **Malformed requests get a 400, not a blank 500.** This covers a session cookie that PHP refuses (every page was a 500 until the cookie was cleared), malformed download, stream and object paths, and malformed headers. Also, a 400 no longer resets OPcache
- **A bad MCP prompt argument name no longer stops the MCP server.** A name such as `1st` stopped the whole server from building. That argument is now logged and skipped
- **Deleting a passkey that doesn't exist answers 404** and no longer saves the user record again
- **`builder:init` shows the right templates folder** in its next steps on git-managed projects
- **The server check hides everything under a sensitive key**, such as the URL or list ID in an `automations.secrets` block, not only keys whose names look sensitive
- **js-beautify's glob and minimatch pinned to patched versions** to fix two moderate advisories
- **Downloading many files no longer locks visitors out.** The download counter counted every download, not only wrong passwords, and never reset because it cleared the wrong session key. So a visitor who downloaded 25 files in one session got "too many attempts" on every download after that
- **Images with both an image and a text watermark are cached.** The second pass, which adds the text, used a cache name that changed on every request. So each view rendered that pass again and left a new `.cache/temp_*.png/` folder on disk. The finished image is now cached like any other image. A render deletes the old folders for that image, and clearing the ImageWorks cache removes all of them.
- **A watermark `limit` counts `dpr`.** `w=600&dpr=3` renders an 1800px image, but the limit compared only the 600. So with `limit: 800`, a high-density request got a large image with no watermark
- **Replacing a watermark logo updates the images.** Renders were cached by the logo's file name only, so a new `logo.png` under the same name was not used until the cache was cleared. Renders with a logo are now cached by the logo file's modified time, so every image re-renders with the new logo on its next request. Old renders stay on disk until the ImageWorks cache is cleared

### Documentation

- **Large collections.** Server Sizing has a new section on what slows down at 10k and 50k objects and what helps. The cache tag page explains why tags slow down a collection that is edited often. See [Server Sizing](resources/docs/operations/server-sizing.md)
- **Upgrading from a Total CMS 1 license.** Enter a T1 key in the License Manager to apply it to the domain and see the upgrade pricing
- **Doc examples read the query string with `getData`.** Four examples used `request.query` or `app.request`, which Total CMS does not have, so they always used their defaults
- **SEO fixes across the docs:** meta descriptions, heading levels and broken absolute links
- **Agent skill:** agents add a Total CMS credit line to a layout's footer, and listings use `cms.collection.query()`

## [3.6.4] - 2026-10-27

### Security

- **The ImageWorks and file-links tools check access to the object they open.** Both tools open in a dialog from an image or file field. Before, any operator could open them for any collection, whatever their access groups. They now check that the user may read the object in the query (access groups first, then ownership). They also accept a session from any auth collection, so a member editing on a front-end form no longer gets the denied page inside the dialog
- **The site's login collections can no longer be deleted.** The REST delete route had no guard, so an admin could delete the `auth` collection with a direct API call. The admin, REST, MCP and CLI deletes now use one guard that refuses login collections, and each delete backs up the collection's settings first. MCP still refuses all system collections

### Added

- **Portals send signed-out visitors to their own login page.** A new `accessCollection` setting is on Site Builder pages (next to Access Groups, shown when `auth` is on) and on collections (Access Controls, for protected files). A signed-out visitor who opens a protected page or file goes to `/admin/login/{accessCollection}`, so members of a portal's own auth collection (such as `dealers`) can sign in. The redirect keeps the requested URL, which the file-download redirect did not keep before. Leave the setting empty to keep `/admin/login`. A collection is refused if its `accessCollection` is not an auth collection
- **JumpStart includes the access groups that an export uses.** An export now has a top-level `accessGroups` list. It holds only the groups that the export's collections, pages and users refer to, without the four built-in groups. Import adds these groups first, so collections and users can find them. Import never changes an existing group and never writes `admin`. Only trusted imports (super-admin or CLI) can create groups, because a group grants permissions. Auth collections are now created before other custom collections, so `accessCollection` and `ownerCollection` settings that name them resolve
- **`tcms collection:delete` and `tcms schema:delete`.** `collection:delete` lists what still refers to the collection (Data Views, owner and access collection settings, `publicRegistration`) and stops unless you pass `--force`. Objects stay on disk, as they do when you delete from the admin. `schema:delete` uses the same checks as the admin, and it now backs up the schema file first
- **Markdown image captions and new-tab links.** An image on its own line that has a title renders as a `<figure>` with a `<figcaption>`. Use the title `"caption"` or `"alt"` to use the alt text as the caption. A link with the title `"external"` or `"_blank"` opens in a new tab. Untitled images and links render as before, so existing content does not change. This works in `|markdown`, `|markdownInline`, `markdown_to_html` and RSS
- **`|markdown(true)` lets HTML in the Markdown source through.** By default both Markdown filters escape HTML, so a `<mark>` or `<span class>` that an editor wrote showed as text. Pass `true` (or `html: true`) to `markdown()` or `markdownInline()` to keep it. Code blocks stay escaped. Safe mode off does not block `javascript:` links, so use it only for content from trusted editors. Use `htmlclean` for fields that visitors can write
- **"Built by" badges.** `cms.badge.builtBy(handle)` shows a pill with "Built by {studio}", and `cms.badge.builtByText(handle)` shows the same credit as a 16px footer line (it also takes `theme: 'mono'` with a hex color). They go on a client's site, so they never add `rel="me"`
- **MCP gallery edits can set the image order.** If `patch_object` or `update_object` sends a gallery list that names every stored image exactly once, that list sets the order. A partial list, or a list with a repeated name, keeps the stored order. Images still cannot be added or removed this way
- **Total CMS orange is the default admin accent.** `--totalform-accent` now defaults to `#F97318`, which is also available to sites as `--totalcms-orange`

### Changed

- **Member badges add `rel="me"` by default.** `cms.badge.profile()` and `cms.badge.earned()` go on the designer's own site, so the link now pairs it with their totalcms.co profile. Pass `me: false` to remove it
- **Every Site Builder starter footer ends with the "Powered by Total CMS" text badge.** This applies only to new `builder:init` sites. Existing sites keep their footer
- **`schema:lint --strict` flags formgrid rows of uneven width.** Every row of `grid-template-areas` must have the same number of cells. One short row made the whole value invalid, so the browser dropped the form layout. Each short row is now an error. Fieldset and accordion grids are checked on their own

### Fixed

- **A member's PUT keeps the owner and the protected fields it leaves out.** A front-end edit form that sent only the fields it shows cleared the owner stamp and every protected field it did not include. The stored values are now kept. Other missing fields are still cleared by a PUT, so partial forms should use `method: 'PATCH'`
- **JumpStart and sync keep a collection's ID and settings.** A collection on a reserved schema exported as the schema ID. For example, a `dealers` collection on `auth` imported as `auth`, and every `builder-pages` object failed with "Collection not found". Only a collection whose ID is the reserved schema ID is now exported as reserved. Reserved collections now export with their settings (URL, sort, name, feed, sitemap, groups), not with defaults
- **Members can open files in owned collections.** Opening a file updates its download counter, and that write ran as the visitor. In an owned collection, a member who was allowed to open the file got a 403. The counter is now written as the system
- **SVG uploads in Markdown and styled text fields stay SVG.** With an image preset on the field, the upload link went through ImageWorks, which converted the SVG to JPEG. SVGs are now served from the stream route with no ImageWorks parameters, in the upload link and in the dialog's Images tab
- **An object with the ID `imageworks` no longer breaks uploads.** The sessionless-path rules matched anywhere in the URL, so that object's upload route ran without a session and the remember-me restore failed with a 500. The rules now match from the start of the route
- **Image Batcher finds galleries that the index leaves out.** It read images from the collection index, so a gallery missing from the index stopped the batch with "No images found". It now reads full objects. Validation checks the first real image, not the example URL, and each image gets its own cache token
- **Admin scripts update after an upgrade.** The file-links, ImageWorks builder and Image Batcher scripts loaded without a version string, so browsers kept the old copy for up to 30 days
- **Errors from a site's own scripts are no longer sent to Sentry.** Exceptions from a script that loads Total CMS (such as a test harness or a `php -S` router), with no stack frame in Total CMS, are dropped. Fatal errors are still reported

### Documentation

- **Scripts and extensions write as the system actor.** Since 3.6.3, every write has an actor. A standalone script that sets no actor runs as anonymous, and extension code runs as the signed-in member, so account fields such as `groups` and `active` are dropped from the save. The PHP API example now sets `Actor::system()`, and the extension points page shows `ActorContext::runAs()`
- **Protecting collection pages.** A new recipe explains the new `accessCollection` setting. Collection object pages (such as `/blog/{id}`) have no access check of their own, but a builder page on the same route takes priority and can turn on `auth`

## [3.6.3] - 2026-10-22

### Security

- **Data views over MCP follow the Data Views edition and the `dataviews` permission, as on REST.** The view tools and `tcms://view/{id}` resources checked only the view's own MCP access, so every signed-in OAuth member could read a view opened to signed-in callers, whatever their groups, and views stayed reachable on an edition without Data Views. A member now needs a group with the `dataviews` permission (public views stay open to everyone), and without the edition the view tools and resources are not offered, public views included.
- **An API key limited to some collections is limited over MCP too.** A key that listed `/mcp` reached every collection through MCP whatever else it listed. A key's paths now decide what it reaches there as they do on REST: `/collections/{id}`, `/schemas` and `/templates` grant those (schemas, collection settings and templates read-only, as REST's structure routes take no API key), `/mcp` only opens the endpoint, and only a key with All endpoints (`*`) and every method is an admin over MCP. A key's methods decide its MCP tools as they decide its REST access: a GET-only key connects read-only, and a key without PUT or PATCH gets no update tools. A limited key reaches a collection or data view only when that one's MCP access is API keys, authenticated or public, never admin only. Check keys that list `/mcp`: one with nothing else now reaches no content. See [MCP Server](resources/docs/mcp/server.md#api-key-authorization)
- **Bot protection for public forms.** A `botProtection` form option, and a Require Bot Protection setting on the collection that turns it on for every public register or create form, add a honeypot field and a signed time-trap token. The register endpoint, anonymous public creates and public clones screen them: a filled honeypot, a submission under three seconds, or a missing or forged token gets a success-shaped reply with nothing saved, no email and no event. An expired but genuine token says "This form has expired. Reload the page and try again." instead, so a cached page or an old tab never loses a submission silently. Signed-in callers (session, API key, OAuth) skip the check. The token is an HMAC over time, collection and form type, keyed from the site key, so it cannot be forged or reused on another form. Forms without the option are unchanged. See [Form Options](resources/docs/forms/options.md)
- **Bot protection covers form mail.** A form's mailer action is a second request to the public `/api/action/mailer` endpoint, so the save's bot check never covered it. The endpoint now screens the form's bot fields, and a Mailer template with Require Bot Protection refuses anonymous sends without them. Create and register forms whose mailer action uses such a template render the fields without needing the `botProtection` option. See [Mailer](resources/docs/notifications/mailer.md)
- **Twig no longer hands templates stored password hashes.** Object reads, collection-URL object pages, page hydration, the admin page preview and `cms.auth.userData()` return records without password properties. Login, password reset and passkeys still read the full record internally
- **Redirects after login, verification and password reset stay on the site.** One same-origin check now guards all of them and rejects backslashes and control characters before anything else, which closes open redirects such as `/\evil.com` and `https://evil.com\@example.com` that the old login rule let through. The password-reset redirect previously had no check at all
- **Sync import needs an admin.** `POST /api/sync/import` now requires an admin session, as its export sibling does (API keys are unaffected); any signed-in user could previously push collections, schemas and templates
- **MCP `create_schema` seeds only the collection it creates.** If a collection with that id already exists the schema is saved and seeding is refused, so `seedObjects` can no longer write around `create_object`'s checks
- **Downloading log files needs the Log Analyzer permission.** The log download route checked only that a user could open some utility, so an access group granted, say, the Cache Manager could download every log file. It now checks the Log Analyzer grant, as the page does; admins are unaffected
- **Extension manifests are escaped in the admin.** An extension's name, description, version and author are escaped on the list, review, settings and health pages, and the version is limited to a safe character set

### Added

- **Activity Log: who changed, downloaded or called what, and when.** Utilities → Activity Log is a filterable table of site activity, newest first: object, collection, schema and template changes (updates list the changed field names, never values), logins, file downloads by signed-in users, refused requests, imports, bulk deletes, and MCP tool calls with the tool, its target and its duration. Each row names the user, API key or OAuth client behind it, so everything an AI client a member connected did is one filter away. Filter by event, actor, user/key/client, collection, level and date. Export CSV downloads every row the filters match. Rows live in SQLite at `tcms-data/.system/activity` and are kept 90 days by default; Settings → Activity has the switch, the retention and whether to record anonymous MCP calls (off, since a public MCP server listed in an AI directory takes thousands). Every edition. See [Activity Log](resources/docs/operations/activity.md)
- **A `file.downloaded` event.** Fired when a file is served from a `/download/...` link after its protection passed, with the collection, object, property, file name and whether the file is protected; `actor` says who downloaded it. Extensions and event-triggered automations can react to it, for example to email someone when a member downloads a contract. Inline `/stream/...` playback does not fire it. See [Extension Events](resources/docs/extensions/events.md#filedownloaded)
- **`tcms collection:update` changes an existing collection's settings.** `--set ownerProperty=author` sets one setting, a dot reaches into a map (`--set mcp.access=authenticated`, `--set properties.price.label=Cost`), and JSON from a file or stdin handles bigger changes. Maps merge key by key as the MCP `update_collection` tool does, through the same service, and the save is validated as the collection form validates it. Before, changing `ownerProperty`, a URL or the sort after `collection:create` meant the admin, the API, or editing `.meta.json` by hand.
- **`tcms access-group:list`, `access-group:get`, `access-group:set` and `access-group:patch`.** Access groups had no CLI at all. Definitions are checked against the stored shape, so an unknown section, key or operation is refused instead of saving a group that quietly grants nothing. Writes need the Access Groups edition, as the admin page does.
- **`update_collection` and `delete_collection` over MCP.** An agent can change a collection's settings after creating it, field overrides included: settings maps and overrides merge, so an agent sends only what changes, and an override's field type is filled in from the schema. Deleting a collection removes its settings only, as in the admin: objects stay, and the result carries the settings to recreate it. Login and system collections are refused, and a storage format change is refused with a pointer to `tcms collection:convert`. Both are for admins and for OAuth members whose access groups grant collection settings; a limited API key never gets them. `create_collection` now says it takes field overrides. See [MCP Server](resources/docs/mcp/server.md#admin)
- **`delete_object` over MCP.** An agent can delete one object, gated like the other write tools: an admin, an OAuth member whose groups grant delete on the collection (their own objects on an owned collection), or an API key whose endpoints name the collection and whose methods include DELETE. It is marked destructive, so clients ask first. The record stays in the backup history; uploaded files are deleted, and the result says which fields held them. The OAuth Grants page and the access group visualizer now count delete as MCP reach. See [MCP Server](resources/docs/mcp/server.md#admin)
- **An "API keys" MCP access level for collections and data views.** Between Admin only and Authenticated: admins, plus API keys whose endpoints name the collection or view. Give an integration a key for one collection without opening that collection to signed-in members over OAuth or the site's own pages. `/dataviews` and `/dataviews/{id}/data` in a key's endpoints now grant views over MCP too. See [MCP Server](resources/docs/mcp/server.md#collection-level-mcp-card-on-the-collection-editor)
- **`$ctx->publicHttp` for automations.** A handler that fetches a URL from content — a member's website, a feed — can GET it without the URL reaching this server's own network: the host must resolve only to public addresses, the connection is pinned to the checked address, and every redirect is checked again. A 10 second timeout and a 2 MB read cap by default. See [Automation Handlers](resources/docs/automations/handlers.md#fetching-a-url-from-content)
- **`cms.badge`: a "Built with Total CMS" badge in one line of Twig.** The badges at totalcms.co/badges were paste-only HTML, frozen the day it was pasted: a new theme or a changed link never reached the sites already showing one. `cms.badge.pill()`, `.stacked()` and `.text()` write the generic badges, and `.profile(handle)` and `.earned(handle)` a designer's, linked to their profile on totalcms.co. The images are served by totalcms.co, so a designer's photo and approved count stay current. Themes are `light`, `dark` and `auto`, which follows the visitor's color scheme through a `<picture>`; the text badge takes `color` or `mono`. An invalid handle gives the pill, never a broken image. On a designer's own site, `me: true` adds `rel="me"` to a profile badge's link, so the site and the profile verify each other. See [Badges](resources/docs/twig/badges.md)
- **`cms.render.picture()` can show a different image in dark mode.** Pass `dark: 'logo-dark'` (another object or ID, resolved with the same collection and property) or `darkProperty: 'imageDark'` (a second image property on the same object) and the `<picture>` leads with one `<source media="(prefers-color-scheme: dark)">` per format for that image, before the light sources and `<img>`. The browser picks the first source whose media query and type match and re-evaluates it live, so the swap follows the visitor's theme with no CSS or JavaScript. The dark image gets its own candidates capped at its own width, with its stored format appended as a last resort since it has no `<img>` to fall back to; alt text, dimensions and the link stay the light image's. A missing, empty or GIF dark image is ignored. See [Render → picture()](https://docs.totalcms.co/twig/render#light-and-dark-mode)
- **`cms.media.imageDataUri()`: an image embedded instead of linked.** An SVG served as an `<img>` — a badge other sites paste in — cannot load anything from outside itself, so it could not show an uploaded photo at all: `imagePath()` gives a URL, and there was no way to get the image's bytes into a template. `imageDataUri()` takes the same arguments, renders through ImageWorks and returns a `data:` URI, or an empty string when there is no image, the render fails or the result is over 64 KB, so a template can fall back. See [Media](resources/docs/twig/media.md)
- **`cms.redirect()`: a template answers its URL with a redirect.** A page record's Redirect To covers a fixed move, but a forwarding URL whose target depends on data — a badge link pasted on another site that should reach a member's profile while it is public and the home page once it is not — had nowhere to go: the template could only render, or call `cms.collection.redirectIfNotFound()`, which is tied to a missing object. `cms.redirect(url, status)` stops rendering and the page router answers with the status (302 by default; 301, 303, 307 and 308 also accepted) and a `Location` header. A URL holding a line break is refused, so a target built from the request cannot inject a header. See [Total CMS helpers](resources/docs/twig/totalcms.md)
- **`cms.notFound()`: a template answers its URL with the 404 page, in place.** A collection URL matches every object, drafts included, so a detail template that should not serve a record had only `cms.collection.redirectIfNotFound()`, which sends the visitor to the 404 page's own address — and answers 302, since PHP drops the 404 status it set once a `Location` header is sent. Crawlers and link checkers recorded a redirect rather than a missing page, and a guessed draft slug answered differently from a slug that never existed. `cms.notFound()` stops rendering and the page with status 404 renders at the visitor's URL with a real 404, exactly as an unmatched URL is answered. `redirectIfNotFound()` is unchanged for sites that want the redirect. See [Total CMS helpers](resources/docs/twig/totalcms.md)
- **The Article node's `author` can be a node, not just a name.** `author` on the record was read as a string and became `{"@type": "Person", "name": …}` — so a site that declared a full Person (with `url` and `sameAs`) as an extra JSON-LD node still handed search engines an anonymous author, since the two nodes were never linked and the author is the one they read. An array `author` is now emitted as the author node itself, `@type: Person` added when it has none, so a template can pass `{'@id': base ~ '/about#founder'}` and the article points at the Person it already declares. A string still works as before. See [SEO](resources/docs/site-builder/seo.md)
- **A template's JSON-LD node can extend a core node.** An extra node whose `@id` matched one core emitted was dropped, so there was no way to say anything about the Organization beyond what the Site SEO record holds. It now adds its properties to core's node — core's own values stand — so a page can pass `{'@id': base ~ '/#organization', 'founder': {'@id': base ~ '/about#founder'}}` and the Organization names its founder, matching the Person's `worksFor` in the other direction. See [SEO](resources/docs/site-builder/seo.md)
- **Owned collections: members see and edit only their own objects.** A collection may name an `ownerProperty`, picked in the collection form from the schema's properties that can hold a user id. Anyone but a super admin is then scoped to the objects they own: another member's object is denied, list and query routes return only theirs, and routes that cannot be scoped (bulk delete, reindex, clone, import, export, duplicate) are refused. A list-typed owner property holds several owners; a new object is stamped with its creator. `ownerCollection` names the auth collection whose members may own objects, so a user from another auth collection is treated as anonymous. Over MCP, the same rules hold: a member granted the collection reads their own objects, drafts included, plus everyone's published ones on a public collection, creates objects stamped as theirs and edits only their own, and `describe_collection` says so up front. One access guard now serves REST, MCP, forms and Twig, and every refusal fires an `access.denied` event. See [Collection Settings](resources/docs/collections/settings.md)
- **Protected fields.** A schema property may be `protected: true` (a non-admin's change is reverted and logged) or `protected: {"value": X}` (forced to X on every non-admin save), across every write path, uploads and deck items included, so a moderated object cannot be left approved. The `approved` toggle of the reserved `totalcms` schema is protected, and `schema:lint` rejects an invalid value
- **Public registration from the collection form.** A collection built on the `auth` schema (or one inheriting it) now has a Public Registration section in its settings: Allow Public Registration, Require Email Verification and Registration Groups. Registrants receive the global `publicRegistrationGroup` plus the collection's groups, never `admin`. Only super admins and API keys may change these settings. Collections listed in `auth.publicRegistration` keep working. See [Collection Settings](resources/docs/collections/settings.md)
- **`verifyRedirect` on register forms.** A register form can pass `verifyRedirect` (e.g. `/login`) so the email verification link lands there instead of the admin login; an expired link carries it through the resend form, which is now always the collection's own
- **Install an extension from a zip.** The Extensions page has an Install Extension drop zone, and the CLI gains `extension:install <zip> [--force]` and `extension:package [dir]`. A fresh install opens the review page only when there is something to review; an update keeps state, permissions and settings. User-installed extensions get a Remove button, and `extension:remove` names the owner when it refuses. Install and remove need an admin browser session. See [Extensions](resources/docs/extensions/overview.md)
- **`extendFieldType()`: an extension field type built on a core one.** An extension field that adds to a core field (an image field with a capture button, say) can subclass the core class instead of starting from `TotalField`. Exposed on `window.TotalCMS` in `admin.js` and `forms.js`. See [Extension Points](resources/docs/extensions/extension-points.md)
- **A `countries` option source and a `country_name` filter.** `"propertyOptions": "countries"` fills a select with ISO 3166-1 alpha-2 codes labeled in the site's locale, and `country_name` shows a stored code as its name. No PHP intl extension needed. See [Property Options](resources/docs/fields/property-options.md)
- **`cms.render`: `alt` and `protect` options.** `alt` sets an image's alt text, and an empty string marks a decorative image, instead of falling back to the image's alt field, EXIF or the filename. `protect: false` drops the `draggable="false"` and `oncontextmenu` attributes every rendered `<img>` carried, with `imageworks.protect` as the site-wide default. Both work on `image()` and `picture()`; `protect` covers galleries too
- **`fieldIcons` on the login form.** `cms.form.loginForm({fieldIcons: false})` drops the icon slots beside email and password, as the form builder already could
- **The form builder's `formgrid` option lays out schema forms.** `cms.form.builder('users', {formgrid: ...})` was ignored for schema-driven forms; it now wins when given, so a front-end form can arrange a subset of a schema's fields without changing the admin layout
- **Every event payload carries `actor`.** Listeners and automations see who caused an event (`kind` is `system`, `apikey`, `admin`, `member` or `anonymous`, with the user, OAuth client or API key behind it), captured when it fired, so a queued listener still records the person. Work the system does on someone's behalf (an automation an admin ran, a registration, a login stamp) names that person in the actor's `initiator`. The CLI, automation runs and queued jobs act as the system. See [Events](resources/docs/extensions/events.md)
- **Agent skill:** troubleshooting steps and a support report template for a suspected Total CMS bug; a recipe for content members submit and edit (ownership, protected review flags, account pages, member AI clients); ordering a list without a `sort` field; the new CLI commands; and a review pass against the current code
- **OAuth login collection.** Settings → OAuth Server → Login Collection names the auth collection whose members connect an AI client or authorize an integration, for a site whose members live in their own collection (such as `users`). A signed-out caller is sent to that collection's login page, where staff from the default user collection can also sign in during an OAuth flow. A session from any other auth collection cannot authorize and is logged as `login_collection.rejected`. Unset, OAuth behaves as before. See [OAuth Server](resources/docs/apis/oauth.md#login-collection)

### Changed

- **The MCP tool list follows a connection's OAuth scopes.** A member's token approved for `cms:read` only no longer lists `create_object`, `patch_object`, `delete_object` or the other write and structure tools; before, they were listed and refused when called. Content read tools stay listed without `cms:read`, since public collections need no scope, and admins still see every tool.
- **`list_schemas` and `get_schema` follow the schemas read grant over MCP.** They were admin only. Now, as with the REST schema reads, an OAuth member whose groups grant schema read, or an API key whose endpoints name `/schemas` or `/schemas/{id}`, reads the schemas it may, and `list_schemas` lists only those. Changing schemas stays admin only for keys.
- **The Article headline and breadcrumb leaf are the record's title, not the browser title.** Both used the resolved page title, so a record with an authored SEO title (`Making a PHP app legible to AI agents — Total CMS`) declared that whole string as its headline — the site suffix included — while its H1 said otherwise. They now use the record's own `title`, falling back to the page title only when there is none; `<title>` and `og:title` are unchanged
- **The WebPage node's `datePublished` is the record's `date`, else `created`** — the same choice the Article node has always made, instead of `created` alone. A post dated 1 October and created on the 5th reported both dates on one page, one per node
- **A card in the collection table shows its first text field.** An indexed card's cell joined every scalar sub-field, so an SEO card read as "About Us, Who we are, 1, 1". It now leads with the first text field in the card schema's order (skipping `id`, hidden fields, styled text, code, SVG, JSON and passwords); a card with none, or with it empty, shows its first two values. Decks still show their item count
- **ImageMagick's memory is capped per render.** ImageMagick allocates outside PHP's memory manager, so `memory_limit` never bounded it, and its own default on a 4 GB host is 1 GB per PHP worker. Resizing a 24 MP photo peaked at 268 MB per worker; a few at once can push a small host into swap. Total CMS now caps ImageMagick's in-memory pixel cache at 64 MB and its memory-mapped cache at 128 MB before any render, HEIC conversion or palette extraction, and ImageMagick stages anything larger on disk instead. The same resize now peaks at 86 MB. Output is byte-identical; a first (uncached) render of a large source takes roughly 10–20% longer, and typical 12 MP photos are unaffected. A host whose ImageMagick policy is already stricter keeps its own limits
- **`pdo_sqlite` is required software.** The job queue (imports, automations, bulk mail) and the bulk mailer's send log are SQLite files, but the Server Checker, `tcms check` and the setup wizard did not list the extension, so a host whose cron PHP lacks it only showed up as `jobs:process` failing every minute with "could not find driver". All three now check for it, and the requirements page says to check the cron PHP as well as the web server's
- **Stacks 6 admin uses the "Stacks" session name. Upgrade note.** Stacks 6 opens every page's session as `Stacks`, but admin requests fell through to `PHPSESSID`, so a login was stored in one session and Page Lock checked the other. Stacks 6 admins are logged out once on upgrade as the login moves cookie; Stacks 5 is unchanged
- **The update check gives up faster.** An unreachable license server cost every dashboard load the full timeout, twice. The timeout is now 5 seconds and a failed check is cached for an hour
- **Faster requests.** One shared Slugify and one shared Serializer instead of a new one per record (a listing page spent about 18% of its time building Slugify rules), and extension entry files are tokenized only up to their class line. From a customer's profile of 3.6.2
- **A new capability on an enabled extension logs a warning.** A capability first detected at boot is stored off by design; the log now names the extension, the capabilities and how to grant them
- **CLI commands that confirm before acting fail when nobody can answer.** `object:delete`, `backup:restore`, `update:apply`, `update:rollback` and `extension:remove` run from a script without `--force` now exit 1 and name `--force`, instead of exiting 0 having done nothing or waiting on an open pipe
- **`automations:process` reports the queued jobs it ran**, not only the scheduled automations it fired, so a run that drained the queue no longer says "Fired 0"
- **Verification and reset emails state their expiry in hours** when the lifetime is whole hours
- **The JumpStart utility sorts collections by name**, not id
- **Front-end libraries updated**, among them Tiptap 3.32, CodeMirror, marked 18, Mermaid 12 and Choices 11.2.4. The list field's drag-to-reorder now works on the official Choices release, using Sortable's pointer-based dragging in every browser. The data visualizer keeps its dagre layout and classic look under Mermaid 12
- **MCP server on mcp/sdk 0.9.** Parallel calls in one session keep their own answers and progress, a server-sent notification no longer rides inside a response as a JSON array (which current clients reject), and an unreachable session store answers 503 instead of "session not found". `/.well-known/mcp.json` now advertises `2026-07-28`. A tool's `structuredContent` is now checked against its `outputSchema`, and a mismatch reaches the client as a tool error instead of the bad value — an extension tool whose output drifted from its schema now fails visibly. Return `new \stdClass()`, not `[]`, for an empty object

### Removed

- **A page URL no longer answers with JSON for `?_format=json` or `Accept: application/json`.** The page router returned the matched builder page or collection record as JSON before the template ran: every field of the record, whether or not the template showed it, and past any `cms.notFound()` guard, on an `Accept` header some fetch clients send by default. Nobody asked for it and the REST API is the headless surface, with API keys and access groups in front of it. Those requests now render the page like any other, and the `auth` page middleware answers them with the login redirect rather than a JSON 401

### Fixed

- **An extension the system turns off is no longer turned off silently.** Disabling after an update added risky code, or quarantining after repeated crashes, happens on a request nobody is watching, and the only sign was a banner on the Extensions page. Every admin page now shows admins a warning naming the extension and why, linking to its settings, until someone re-enables it or disables it themselves
- **Updating an extension no longer disables it for code you already approved.** The update check disabled any enabled extension whose new version had a risky pattern at all, so one that makes HTTP calls or writes files was turned off on every version bump, and again when the update reached production. Enabling now records the findings you reviewed, and an update is disabled only for findings beyond them; the banner lists just those. Extensions enabled before this release take their current findings as approved on their next update
- **Saving a schema no longer replaces a field type the editor does not know.** A property using a disabled extension's field type had no option in the editor's field-type list, so the list fell back to `code` and the next schema save wrote `code` over it. The type now keeps its own option under "Unavailable", and `schema:lint` warns about a field type that neither core nor an enabled extension provides, and about a field that stores a different shape than its `$ref`
- **The OAuth Grants page shows what a member really reaches over MCP.** It listed a collection left at Admin only as readable whenever the member's groups granted read, though MCP refuses it, and it showed owned collections as closed to the member's group grant, though members read and write their own objects there. Reach now comes from the same exposure check and AccessGuard the MCP tools use, and owned collections are marked "own". The access group visualizer shows group grants on owned collections too.
- **MCP can edit image, gallery, file and depot metadata.** An agent could not fix alt text, tags, a focal point or a download label: any value in a media field was refused. `update_object` and `patch_object` now merge a metadata edit over the uploaded file — an object for an image or file, a list matched by `name` for a gallery and by `path` for a depot — while uploads, renames and file protection stay in the admin. `describe_collection` lists the editable keys. The REST meta route the admin's gallery and depot dialogs use now keeps a file's name, size, hash and other identifying keys whatever a request sends. See [MCP Server](resources/docs/mcp/server.md#binary-fields-on-the-object-write-tools)
- **An MCP call that changes the tool surface keeps its own session.** Creating a schema or collection over MCP drops every connected client's session so they reload the tool list; the calling client's session went too, so a `create_schema` reporting progress failed with an internal error
- **A content save no longer drops MCP sessions on a collection saved before a setting existed.** A record missing a later-added default (an `mcp` block without `tools`, say) read as a settings change the first time an object save rewrote it
- **Restricted MCP origins accept the site's own page over https behind a proxy.** With `mcp.allowedOrigins` set, a configured origin is matched in full (scheme, host, port), and the site's own origin is accepted whether the proxy hands T3 the request as http or https
- **The automation form's code editor stops growing at 600px.** A long handler made the PHP editor as tall as its code; it now scrolls inside a 600px box, as the template, data view and mailer editors do
- **A Site Builder page that serves an image no longer opens a session.** A page whose URL ends in an image extension (a badge at `/badges/pill.svg`, an OG card) started a PHP session on every request, so an image embedded on other sites opened a session file, held its lock and sent a `PHPSESSID` cookie on every view of every page it sat on — and the `Set-Cookie` kept any CDN from caching it. Front-end URLs ending in `.svg`, `.png`, `.jpg`, `.gif`, `.webp`, `.avif` or `.ico` now run without a session, like ImageWorks and asset URLs; admin and API URLs keep theirs
- **A 404 no longer resets OPcache.** The default error handler reset the pool-wide bytecode cache on every exception it answered, so each bot probing `/wp-login.php` and the like recompiled the whole site on the next request — and on a shared pool, every co-located site with it. The reset exists so a fixed file takes effect right after a fault; it now runs only for a real fault, never for an HTTP exception, and the `X-OPcache-Cleared` header is sent only when a reset actually happened
- **The table format works for API-key callers.** `GET /api/collections/{collection}/query?format=table` answered 500 "No User ID provided" when authenticated with an API key: the renderer asked the access control whether the session user may inline-edit, and an API-key request has no session user. An empty user is now a plain "no" — no pencil, same table
- **A property with `"type": "integer"` saves.** The docs and the agent skill recommend it for whole numbers, `schema:lint` accepts it and the reserved schemas use it, but every save of an object with one failed with "Unknown property type for object": the property factory builds its class from the type and there was no `IntegerData`. There is now; a whole number is stored as `3`, not `3.0`, a default applies, and `2.5` is still refused by schema validation. The error for a type that really is unknown now names the type and the property (`Unknown property type "foo" for property "position"`). Reported by Marcelo
- **An autogen `id` and a `calc` follow the field they name, whatever its type.** `"autogen": "${name}"` listened for a native `change` on the first input in the form called `name`. Two things went wrong with that. An image or file field renders a readonly Filename sub-input with that same name, so when the schema's form order put the image before the Name field, as the `auth` schema does, typing a name did nothing and only editing the Filename regenerated the id. And most field types (Styled Text, date, color, list, card, …) set their value in code and never fire a native event, so `${title}` from a Styled Text title never ran at all. Both now listen for the field's own change event, scoped to the form's or deck item's top-level fields, so any field type works as a reference and a composite's sub-inputs are never matched. The id now regenerates as you type, a moment after you pause, instead of when you leave the field
- **A field visibility rule follows a Styled Text, date, color, list or card field.** A `watch` rule re-evaluated only on a native `change` from the watched field, and those field types set their value in code without firing one, so a field shown or hidden by one of them did not react until something else on the form changed. The rule now also listens for the field's own change event; a plain text or select field still answers at once
- **`empty` and `not_empty` visibility operators work on any field.** They only ever worked when the watched field held an array (checkbox, multiselect, list); on a text, image or card field they fell through to a plain comparison, and the form's server-side render hid the field whatever the value because `value` is null for these operators. A field is now empty when it is blank text, an array with no items, or an image, file or card with nothing in it, in the browser and on first render alike. `0` and an unticked toggle are values, not empty. See [All Field Settings](resources/docs/fields/all-fields.md)
- **Total CMS no longer logs visitors out of other PHP apps on the same site.** When a Stacks page or another app had already opened the session, Total CMS destroyed that session file before reopening its own. An app with `session.use_strict_mode` on (VibraCart Pro, for one) then rejected the session, so visitors were logged out and carts emptied themselves. The host's session is now closed, not destroyed, and a host session in a different folder is logged at info. See [Sharing Sessions](resources/docs/operations/sharing-sessions.md). Reported by StacksWeaver
- **A cropped image is sized from its crop.** With a `crop` rect, `image()` and `picture()` used the whole upload's dimensions, so the `<img>` was sized wrong and `srcset` ran to descriptors far wider than the image delivered, giving large screens a small image. Reported by StacksWeaver
- **Clicking Save always sends, even after a failed save.** A failed request left the form refusing every later attempt with "Error in form, cannot save" until a field changed; the Save button is now the retry
- **A save right after correcting a field no longer fails** with "Error in form, cannot save". Validation now waits for the field's pending change before deciding
- **A form's "id taken?" check works on a root install.** Register forms and admin-routed forms asked the wrong URL, a 404 every time, so every handle looked free; the mailer action had the same flaw
- **A new form no longer steals focus on a public page.** It leaves focus alone when another field has it or carries `autofocus`, and never scrolls to a form below the first screen
- **Front-end forms with an image field no longer request an admin tool.** The embed loader treated the upload field's link dialog as a `cms.embed()` iframe, a 403 for members
- **Fields rendered without an icon keep their full corners**: the styled text, markdown, JSON, code, SVG and select fields squared their right corners anyway
- **The WordPress import no longer times out on images, and keeps categories.** Featured images download inside the import job instead of the upload request (a 273-image export took close to a minute), and a failed download imports the post without its image. Categories and tags go to `categories` and `tags`, the author is the display name, images keep their filename, and block editor markers are stripped
- **The `trim` filter takes Twig's three arguments.** Total CMS shadowed Twig's `trim(characterMask, side)` with PHP's two-argument function, so `trim('x', 'left')` threw
- **A JSON Schema list type such as `["string", "null"]` no longer crashes** `jumpstart:import` and `schema:lint`
- **Extension Twig globals reach templates.** An extension that registered only globals got none, while the admin showed Twig Globals granted
- **An air-gapped site with a rejected offline license file says so**, with the reason and the `domain` fix, instead of a misleading "DNS verification required"
- **Gallery reordering no longer throws** when part of the field failed to build, and admin API errors show the server's message instead of "Unknown error"
- **No more "mkdir(): File exists"** when a web request and `jobs:process` create the same directory at once
- **A form with a field named `style` loads.** Conditional visibility wrote to the form's inline style, and a browser resolves `form.style` to a field of that name, so the form threw "removeProperty is not a function" on load
- **A styled markdown field's toolbar leaves out buttons it cannot run.** A `toolbarConfig` naming a styled text button such as Indent, Underline or an alignment showed it, and clicking it threw, since the markdown editor has no such command

### Documentation

- **Sharing Sessions.** A new Operations page explains how to share `$_SESSION` with other PHP apps on the site since 3.6 moved sessions to `<datadir>/.system/sessions`, the split-session symptoms, and how to confirm them. See [Sharing Sessions](resources/docs/operations/sharing-sessions.md)
- **Reference groups sort themselves.** Operations, Field Types and Bundled Extensions list their pages alphabetically
- **The licensing page explains the domain-match requirement** for offline license files, and points a client handoff at the freelancer kit
- **Total CMS in the ChatGPT and Claude directories.** The AI integration page and the welcome page link the ChatGPT listing and say to search Claude's directory for Total CMS. See [Using Total CMS with AI](resources/docs/extensions/ai-integration.md)
- **The MCP CORS docs match the code.** An empty `mcp.allowedOrigins` allows any origin, as the settings help already said; the MCP page claimed it blocked browsers. A listed origin is matched in full, and the extension docs say `outputSchema` is now enforced. See [MCP Server](resources/docs/mcp/server.md)

## [3.6.2] - 2026-10-05

### Security

- **RSS feeds are off unless a collection turns one on. Upgrade note.** `/feed/rss/{collection}` served every collection that had a URL, and the feed URL's parameters chose which fields appeared, so any indexed field of those collections could be read by anyone. A collection now publishes a feed only when **Publish RSS Feed** is on in its settings. On upgrade, blog and feed collections are turned on automatically; **every other collection's feed returns 404 until you turn it on**. Field mapping (`title`, `content`, `date`, `author`, `media`) and `link`, `image` and `language` are now collection settings and are ignored in a feed URL, so a feed that mapped them in its URL needs the same values set on the collection's RSS Feed card. See [RSS Feeds](resources/docs/collections/rss-feed.md)
- **Drafts no longer leak into RSS feeds.** Only the `blog` schemas left drafts out, and adding any `include` or `exclude` to the feed URL switched that off, for blogs too. Drafts are now left out for every schema, whatever the URL says, unless the collection's own Hidden Field setting is changed
- **Signing in and password reset match the email address exactly.** The lookup matched part of an address, so `smith@gmail.com` resolved to `john.smith@gmail.com`. A password reset mailed the address that was typed and looked the account up the same way when the link was used, so the owner of the shorter address could set the password on the longer one
- **A failed sign-in no longer says whether the account exists.** The message named the account and told a wrong password apart from an unknown address. Both now show "Invalid login credentials", and an inactive, expired or login-limited account is only reported once the password is correct
- **The Bulk Mailer endpoints need a signed-in user with the Mailer permission.** `/api/action/mailer/bulk`, `/preview` and `/objects` only checked the edition, so on a Pro site anyone could queue a bulk send to a whole collection or list any collection's object ids and titles without signing in. They now require a session or API key whose access group grants `mailer`, the same check as the Mailer admin page. `POST /api/action/mailer`, which front-end form actions call, stays public
- **A new access group no longer starts with Mailer, Data Views, Builder and every utility ticked.** The admin form pre-selected them, and "All utilities" as well, while a group created any other way starts without them, so a group made in the admin could reach more than the built-in Editor group. The form now starts from the same defaults, so these stay off until an admin grants them. Existing groups are unchanged
- **Password hashes are never sent to clients. Upgrade note for API and MCP writers.** With public Read on an auth collection, anyone could GET a user record and receive its bcrypt hash. Read permissions decide who sees a record; no setting exposes the hash. API responses and HTML fragments now leave every password property out, index rebuilds never store one even when a schema lists it in `index` (saving the schema drops it, and `schema:lint` warns), and a REST `PUT` that omits the password key keeps the stored hash, so a GET-then-PUT round trip no longer locks the user out. **MCP `update_object` now merges like `patch_object`** instead of replacing the record: agents never see passwords or binary values, so a full replace could only wipe them
- **Public Read is removed from sensitive collections. Upgrade note.** 3.0.41 and 3.0.42 defaulted new collections to public Read and nothing cleared it since. Several affected collections are hidden from the admin, so the box could not be unticked; on an auth collection it let anyone fetch user records. A one-time migration removes `read` from the public operations of auth collections (and schemas inheriting from auth), playground, mailer, automations, Site Builder pages and data views, matched by schema so renamed collections are covered. Other public operations and content collections are left alone. A front end that read one of these collections anonymously needs an API key or an access group
- **Deck item labels and list option labels are sanitized when shown.** Both printed stored values into the admin as HTML, trusting that the value had been sanitized on save. A `code` field is not, and neither is any field with `htmlclean` off, so a deck label pattern or a relational option pointing at one could run stored markup. Deck labels now go through the sanitizer in the browser and on the server, so SVG icons and simple formatting still render; list fields default to `allowHTML: false`, so a list that relies on HTML in its option labels needs `allowHTML: true` in its settings

### Added

- **`tcms check`: the Server Checker from the command line.** Bundle integrity, license, server information, directory permissions, required and optional PHP extensions, in the admin utility's order, with `--json` and `--config` (the merged configuration, secrets redacted). It exits 1 when the install cannot run (corrupted bundle, unwritable directory, missing required extension), so a deploy script can gate on it. The checks run in the CLI's PHP, so extension and cache rows can differ from what a page request sees; the output says so
- **The `markdown` field: a Markdown source editor.** You write Markdown and it is stored as written. A toolbar inserts the syntax, Preview shows it rendered, and Fullscreen puts the source and a live preview side by side. Images and files upload through the same dialogs as Styled Text and are inserted as Markdown. The editor is the admin's CodeMirror, or a plain textarea on a page that does not load it. Render with `|markdown`. See [Markdown](resources/docs/fields/markdown.md)
- **The `styledmarkdown` field: the Styled Text editor, saving Markdown.** The Tiptap visual editor limited to what Markdown can express, with a source mode and preview, storing a Markdown string instead of HTML. A field nobody edits is never rewritten, and content the visual editor cannot keep (raw HTML, comments, footnotes, abbreviations, linked images) opens in source mode; switching to visual asks first. `markdown` and `styledmarkdown` store the same string, so a schema can switch between them, and `htmlclean: true` opts in to the sanitizer as on the `code` field. See [Styled Markdown](resources/docs/fields/styled-markdown.md)
- **The login form can leave out "Keep me signed in".** `cms.form.loginForm({showRememberMe: false})`, or `showRememberMe` in the whitelabel login options, renders the form without the persistent login checkbox
- **RSS Feed settings on each collection.** A new card on the collection form holds the feed's name, description, language, link, image, filters, item limit and field mapping, plus a **Hidden Field**: objects with that property on are left out of the feed. It defaults to `draft`. The feed URL is a clean `/feed/rss/{collection}`; `include`, `exclude`, `limit`, `name` and `description` can still be passed to build a filtered variant, which is what the Feeds utility now generates. A Markdown content field is rendered to HTML in the feed
- **Send History for bulk emails.** A template's edit page lists its recent bulk sends with sent, failed, skipped and pending counts, marks test sends to an override address, and refreshes after each queue. Until now nothing in the admin showed what a bulk send had actually done

### Changed

- **`cms.adminAssetsHead()` loads browser error reporting.** The Sentry snippet was included only by the two built-in admin layouts, so a custom admin page (the Stacks Admin Core, or any page calling the helper) ran the admin scripts with nothing listening, and the upload bug fixed below was never reported. The helper now emits the snippet when the `sentry` setting is on, limited with `allowUrls` to errors thrown by Total CMS's own assets or its dashboard pages, so a site's own scripts are not reported

### Fixed

- **`tcms info` reports the site's real domain, edition and license.** The domain comes from the request's Host header, which the CLI never has, so every command ran as the domain `unknown`: the license API had no record for it and `tcms info` showed a licensed Pro site as `Domain unknown`, `Edition Trial`, `License Invalid`. Web requests now record the site's origin in `cache/.siteurl` (the same way `.docroot` already is) and the CLI reads it back; `domain` in `config/tcms.php` still overrides it. Until the site has been loaded once in a browser, or right after a cache clear, the CLI still reports `unknown`
- **The Server Checker shows a directory that is not writable.** The permissions table dropped every failing row along with the disabled-cache row, so an unwritable `tcms-data`, `cache`, `logs` or `tmp` simply disappeared from the list instead of showing as failed. The Domain row now shows the domain Total CMS resolved (the one it licenses against), including behind a reverse proxy, rather than the raw `SERVER_NAME`
- **`tcms info` lists every installed cache backend.** It read the cache settings with a key shape that does not exist, so it said `filesystem` on every install, with APCu, Redis and OPcache all running. It now reports the same per-backend status as the admin's Cache Manager (`APCu (not active in CLI), Redis, Filesystem, OPcache`), and the JSON gains `cache.backends` alongside `cache.backend`, which names the backend a web request stores data in
- **A blank-named depot folder no longer wipes the whole depot.** The Add Folder dialog is prefilled with `parent/`; submitting it without a name created a folder named `""`, which the next save wrote into the record. Deleting that folder passed the name-confirm prompt (an empty answer matches an empty name) and built a request that the trailing-slash rewrite turned into the whole-property delete, which emptied the depot and removed its directory. Blank names are now dropped in the browser and refused by the server for create, delete and rename, and an existing record with a blank-named folder is healed on load by moving its contents into the parent, where they already lived on disk
- **A fresh upload keeps its data on a page that loads `forms.js` with `admin.js`.** A custom admin page loading both scripts lost every new upload: `forms.js` replaced the field classes `admin.js` had registered with its lazy loaders, the preview's tags sub-field had no field object yet, and the next save stored empty sub-fields over the file that had just been uploaded, leaving it on disk but broken in the object. `forms.js` now keeps any class already registered, and file and image fields wait for the preview's sub-fields before writing the upload's data
- **Deleting a file while it is still uploading no longer throws.** The upload's completion rebuilt a preview that was already gone and failed with "Cannot read properties of null (reading 'preview')"; file and image fields now return when there is no preview
- **Site Builder pages answer HEAD requests like GET.** Every builder page returned 404 to HEAD while GET returned 200, so uptime monitors, link checkers and `curl -I` reported working pages as missing. HEAD now gets the same rendering, redirects, fallback 404 page and page gates as GET; the server drops the body
- **The new object form keeps the cursor in the first field, in Safari too.** An image field's link dialog holds a hidden iframe of the ImageWorks builder page, whose own form counted as a new object form and focused its first input; Safari moves focus into a hidden frame on a scripted `focus()`, so the field lost focus about half a second after load. The auto-focus now runs in the top window only, and picks the top-most, then left-most, field on screen rather than the first in the markup, so a formgrid that places the Draft toggle above the ID field no longer gives the toggle the cursor
- **IndexNow submissions are accepted.** Every submission was sent without its JSON content type, so the IndexNow endpoint answered HTTP 415 and no changed URL ever reached Bing or the other engines. The job failed in the queue with "IndexNow returned HTTP 415". Submissions now go out as JSON; re-save a page to submit it
- **MCP content no longer returns `&amp;` for an ampersand.** Styled text read as Markdown through the MCP tools came back with every `&` HTML-escaped, so "Tom & Jerry" read as `Tom &amp; Jerry` and agents copied that into titles and summaries. A plain ampersand is now returned as written
- **Form dividers, section headers, fieldsets and accordions hide with their fields.** A `---` divider, a section header, a fieldset or an accordion panel in a formgrid stayed on screen when every field in it was hidden by a visibility rule. Each now hides with its fields, and the blank space left by hidden rows at the end of a form or card is closed up
- **A Sync push no longer removes the receiving site's files.** A file or depot field was sent empty and written over whatever the receiving site had, so a push dropped a file uploaded there from its record. File and depot fields are now left out of the payload and kept on the receiving site, the same as images and galleries, at the top level and inside cards and decks. Both sites need this version
- **A Sync push no longer breaks images inside cards and decks.** A page's SEO image lives in its `seo` card, and the push sent its file name and alt text to a site that did not have the file. Re-uploading the image there lasted until the next push, which replaced the card. Image and gallery fields inside cards and deck items are now left out of the payload and kept on the receiving site, as top-level ones already were. Both sites need this version
- **A test send with Override To no longer stops the real send.** Proofing a bulk email to your own address recorded every object as sent, so clearing the override and queuing the real send skipped everyone, while the admin reported the emails as queued. Test sends are no longer deduped and never count as a delivery, and an install that already has test rows can simply queue the real send again
- **A bulk send says how many objects it left out.** A template goes to each object once; objects that already received it are now left out when the send is queued, and the result says how many ("Queued 12 emails for sending (40 left out: already received this email)"). When every object has it already, nothing is queued and the error says why, instead of reporting emails that would all be skipped
- **A scheduled bulk send goes out at the time you picked.** The schedule was stored in the browser's `2026-10-01T09:00` form and compared as text against the queue's UTC clock, so a send scheduled for later today waited for the next UTC day and the site's timezone was ignored. It is now converted from the site's timezone to UTC when queued, and an unreadable date is refused
- **The hourly and daily email limits count the right hour.** The window was worked out in the site's timezone but compared against send times recorded in UTC, so the limits were off by the site's UTC offset: too strict west of UTC, too loose east of it
- **Waiting out an email limit no longer uses up a job's retries.** Each deferral counted as an attempt, so a bulk email that waited for the limit a few times had no retries left if the send then failed once
- **The Mailer whitelist matches domains exactly and ignores case.** `Jane@Example.COM` was refused by an `@example.com` entry, and an entry written without the `@`, such as `example.com`, also let `@badexample.com` through. The `@` is now added when missing
- **A bulk email to an object deleted after queuing is logged as failed.** It left no record, so its batch would have shown as in progress indefinitely
- **SMTP encryption applies on an install that never saved its SMTP settings.** The shipped default was `TLS` while the check only matched `tls` and `ssl`, so no encryption mode was set until the settings were saved from the admin

### Documentation

- **The MCP docs give the right default for `mcp.publicAccess`.** It has been on since 3.5.0; the docs still said off. Nothing is readable anonymously until a collection's MCP Access is set to Public, and setting `mcp.publicAccess` to `false` refuses anonymous callers outright
- **The Mailer has full documentation.** The placeholder page is replaced with SMTP and Mailer settings, template fields and variables, Inky layouts, sending from forms, auth flows, automations, PHP and the API, and Bulk Send, including the once-per-object rule, proofing with Override To and Send History
- **The OpenAPI spec describes `/action/mailer` correctly** (`mailerId` and `data`, not `to`/`subject`/`body`) and adds the bulk endpoints
- **Pushover is documented as the bundled extension it is.** Form Settings and the Pushover page pointed at a Settings → Push Notifications page that no longer exists; setup now goes through Admin → Extensions
- **The license page is rewritten.** Lite is no longer sold, so its section is gone and the schemas every edition gets move under "Included in every edition", with an editions summary linking to pricing. New sections cover what a license covers (www, ports, testing subdomains, rehoming, client transfer), free development domains, the trial, updates and how validation works. The installation guide's License step now says that `localhost`, `127.0.0.1` and any `.localhost` or `.test` domain run with every Pro feature and no license, that `.local` does not, and that DDEV does not serve on `.test` by default
- **Versioning content in git.** The deployment guide gains an optional section for sites that commit `tcms-data`: what must never be committed (`.system/` holds plain-text API keys, the sync key, `site.key`, OAuth signing keys, sessions, queues and migration state; `auth/` holds password hashes; `.index.json` churns on every save), an ignore list that keeps content and drops runtime state, `repair:index` after a pull, and what to expect from `.meta.json`, uploads and Markdown storage
- **`json_decode` is documented as the PHP function it is, not a filter.** The filters page showed `|json_decode`, which fails with "Unknown filter", and `docs_lookup` served the same entry. It now points to `parseJson()`, whose entry says what it returns: an array, or null for empty, invalid or non-array JSON
- **Internal doc links resolve on docs.totalcms.co and in the admin.** 58 links were bare relative paths that the docs site resolved against the current page and the admin viewer sent to `/admin/...`; Search Console was reporting the doubled paths as 404s. They are written as `docs/` paths, which both places resolve

## [3.6.1] - 2026-09-28

### Changed

- **Confirmation dialogs wait 2 seconds instead of 3.** The countdown that keeps a destructive dialog's confirm button disabled now defaults to 2 seconds. The settings form's placeholder and the script's own fallback said 5 and now agree too. A site that set its own **Confirmation Countdown** under Settings → Dashboard keeps it
- **Textareas size to their content in CSS.** A textarea now grows and shrinks with its text through `field-sizing: content`, and never gets shorter than its `rows`, so an empty field still shows its full height. The script that grew textareas is gone, which also means a public form's textarea sizes itself without any JavaScript, and the JSON field's textarea grows too. The fields that hand their textarea to an editor (code, styled text, SVG) are unchanged, `autoGrow: false` still keeps a fixed height, and the 60vh ceiling and the resize handle work as before. One difference: the old script only ever grew, so deleting text now shrinks the field back, down to its rows

### Fixed

- **Gallery images drag to reorder again.** A 3.6 change that stopped action-bar clicks from focusing the field also blocked the move handle's mousedown, so a drag never started. The move handle is now exempt
- **A freshly uploaded file in a deck no longer fails the next save.** A new upload's download count of `0` blanked its input, which then saved as `null` and failed schema validation, taking every other edit in that save with it. Reloading the page hid the problem. Zero and false values now survive in both the file and image previews
- **A date field with both onCreate and onUpdate re-stamps on every save.** With both flags set, onCreate always won, so once the first save had filled the date a "last modified" field froze at creation. onUpdate is now checked first. Either flag on its own behaves as before, and the [date field docs](https://docs.totalcms.co/fields/date) now spell out what each setting and the combination do
- **A duplicated object starts with its onCreate and onUpdate dates empty.** The duplicate form copied the original's timestamps even though the save re-stamps them, so it showed dates the new object would never keep. Those fields are now left blank, like the id and file fields already were
- **The ImageWorks builder shows "Error" when it cannot read an image's size.** A network failure while fetching the preview (Safari's "Load failed") surfaced as an unhandled error instead of the readout the builder already showed for a failed response

## [3.6.0] - 2026-09-24

Total CMS 3.6 is a publishing release. Every site gets search-engine and social metadata from one call in its layout, a video field, an undo history on every record, and public forms that no longer load the admin. Operators get podcasting, Markdown storage and inline editing in the collection table, and extension authors get Composer packages, agent skills and JavaScript field types.

### Highlights

- **Core SEO** — `{{ cms.seo.head(page) }}` emits the title, description, canonical, robots, Open Graph, Twitter and JSON-LD for any page, driven by an SEO card on each record and a Site SEO record for the defaults: templated titles and descriptions, favicons from one upload, free-form head tags for site verification, IndexNow submissions so Bing and other engines recrawl changes quickly, and a generator tag you can switch off
- **Video field** — paste a YouTube, Vimeo, Bunny, Cloudflare Stream, Loom, Wistia, Livid, Publitio or Jet-Stream URL, or a direct file, and render it responsively with `cms.render.video()`, inside cards and decks and in CSV too
- **Undo history** — every save and delete keeps the version it replaced; `tcms backup:list` and `tcms backup:restore` put any of them back as an ordinary save
- **Public forms without the admin bundle** — `cms.form.builder()` on a public page now loads a runtime under 50 KB compressed instead of about 300 KB, with heavier fields loading their own code only when a form uses them
- **Podcasting** — a bundled extension with show and episode schemas and a feed Apple and the directories accept, several shows per site
- **Markdown storage** — a collection can keep each object as a Markdown file with YAML frontmatter, and `tcms collection:convert` moves an existing one either way
- **Editing in place** — edit a single value from the collection table, gated by a site switch and an access-group permission, plus HTMX fragment helpers and recipes for building the same on your own pages
- **Typesetting** — the `|typography` filter sets quotes, dashes, ellipses and non-breaking spaces the way the site's locale expects, without touching markup or code
- **Extensions** — install one with `composer require`, ship an agent skill with it, and give a custom field type its own JavaScript
- **WebMCP (experimental)** — make forms callable by an AI agent in the visitor's browser and hand it the MCP server's read tools, in Chrome 149+ during the origin trial; off by default

### Upgrade notes

- **Site Builder page descriptions and images moved to the SEO card.** Existing pages are migrated automatically on the first request after updating, files included. Templates that read `page.description` or `page.image` must switch to `page.seo.description` and `page.seo.image`; a layout that only calls `cms.seo.head(page)` needs nothing. Update both ends before running `tcms push` or `tcms pull` between sites. See the Changed section for detail
- **Dynamic OAuth client registration is now on by default**, so AI clients such as Claude and ChatGPT can connect without a static client. The consent screen shows where each client sends the code. Turn it off under Settings → OAuth Server if you only use static clients
- **`tcms collection:export --format=csv` writes the admin's CSV shape**, with cards flattened into dot-notation columns. Scripts that parsed the old JSON-in-one-column shape need updating
- **RSS and WordPress imports slugify like the rest of Total CMS.** Entries with non-ASCII titles get a new id once, so a feed polled after updating may import those entries again
- **The `sortBy` filter now sorts strings case-insensitively**, matching `sortByKey`. Lists that relied on capitalized names sorting first will reorder
- **A fieldset nested inside another fieldset now renders nested.** Schemas that nested two fieldsets by accident will see a layout change
- **The SEO head prints `<meta name="generator" content="Total CMS">`.** White-labeled sites can turn it off with **Emit generator tag** on the Site SEO record
- **Object backups are on by default**, under `tcms-data/.system/backups/objects/`, keeping the ten newest versions for up to 30 days. They are JSON only, never uploaded files. Tune or disable them under Settings → Backups
- **`composer update` now runs `tcms deploy`** on Composer installs: it clears the compiled container and every cache and runs pending migrations. Deploy scripts that already run it can drop the step
- **Extension authors:** a custom field type that reached a service through its form now uses `$this->form->services()`, and the HTTP client is Guzzle 8, which wraps exceptions thrown from progress callbacks


### Security
- **One permission engine.** `AccessControlService` carried a second, session-flavoured copy of every rule in `UserAuthority` (fourteen near-identical methods) and the two had drifted. The session methods now resolve the caller's `UserAuthority` and ask it, so a rule exists once. Two rules that only the session side had now apply to OAuth and MCP callers as well: the super-admin-only utils (`jumpstart`, `permission-matrix`) cannot be granted by an access group on any path, and per-extension access follows the group's `extensions` permission
- **The OAuth client and grant files are written like the API-key file.** Both repositories hand-rolled their JSON store: no lock around a read-modify-write, an ignored write failure, and a file that no longer parsed was silently replaced on the next write. They now sit on `AtomicJsonStore` through a shared `JsonListRepository`: locked, atomic, private (0600), and a corrupt file is refused rather than overwritten. The access-groups file gets the same treatment
- **The session lifecycle policy lives in `SessionActivityTracker`.** Activity tracking, id rotation every quarter of the lifetime, and idle expiry (with the remember-me exemption) were a private method duplicated in the two auth middlewares, untested; the tracker is shared and covered

- **A revoked OAuth token stays revoked for its whole lifetime.** The revocation list and the replay detector sized their caches at a fixed one hour and 30 days, so a token issued with a longer lifetime became valid again once its id fell out of the cache. Both now derive their retention from the configured access, refresh and auth-code lifetimes
### Added
- **Image and file columns in a deck table.** An `image` or `file` property in a deck table's item schema now works: a saved row shows a small square thumbnail (or the file's type icon and name), an empty cell is a drop target, and hovering shows a 2×2 grid of edit, links, download and delete, with the field's usual edit dialog behind the pencil; replacing a file is a drop onto the cell. Uploads into a row that has not been saved yet wait for the save, as in a deck item; a row deleted from the table has its files cleaned up on save. Four things stood in the way: the upload path resolver only knew deck items with a dialog, a new row never deferred its uploads, a saved row's thumbnail rendered from the wrong path, and a cloned row's dialog kept the template's ids — which also broke validation on any cloned row whose dialog held a password field. Both decks now share one id-regeneration routine
- **An extension can ship an agent skill.** A `skill/` directory next to `extension.json` — `SKILL.md` plus optional references, the core skill's layout — is installed to `.claude/skills/{vendor}-{name}/` while the extension is enabled, by the same `tcms skill:install` that installs the core skill: same fingerprint stamp, same zip-layout path rewrite, same `--check`, refreshed by the Composer plugin on every `composer update`. Enabling or disabling the extension installs or removes the folder at once; folders the command did not write are never touched. A skill is instructions to an agent, so the pre-enable review now shows its full text next to the source-code findings before the operator consents
- **`composer require` installs an extension.** A Composer package of type `totalcms-extension` is discovered from its directory under `vendor/` and loaded like any other extension: Composer autoloads its classes, `composer update` moves it, `composer remove` takes it out, and nothing is copied into `tcms-data/`. It reports the version Composer installed, shows a **Composer** badge in the admin and a `composer` source in `tcms extension:list`, and can be disabled but not removed here — `extension:remove` names the `composer remove` command instead. On an id collision the project copy wins over Composer, which wins over `tcms-data/extensions/`, which wins over bundled. The extension-starter repo already carries the `composer.json` shape; publishing to Packagist is all an author adds
- **`composer update` runs `tcms deploy` for you.** `totalcms/cms` is a Composer plugin, and it now runs the deploy cleanup — wipe the compiled DI container, clear every cache, run pending migrations — after every `composer update`, printing what it cleared. Until now the operator had to remember, and a forgotten deploy after a version bump meant a stale compiled container and a `TypeError` on the first request. It does not run after a plain `composer install` of an unchanged lockfile, which needs neither; it never aborts the composer run; and the PHP-FPM reload remains the deploy script's job
- **The SEO head names Total CMS as the generator.** `cms.seo.head()` and `cms.seo.meta()` print `<meta name="generator" content="Total CMS">`, the tag Wappalyzer, BuiltWith and the CMS market-share surveys read to know what a site runs on. The name only, never a version number: the name is what a directory needs, a version is what a vulnerability scanner reads. A new **Emit generator tag** toggle on the Site SEO record, on by default, turns it off for white-labeled sites
- **A `|typography` Twig filter sets prose the way a typesetter would.** Straight quotes become curly in the site locale's style (English, German, Swiss/Italian/Spanish guillemets, French with its narrow no-break space, Polish, Scandinavian), apostrophes and inch marks are told apart from quotes, `--` and `---` become dashes, `...` an ellipsis, `1024x768` gets a real ×, `(c)` a ©, numbers stay glued to their units and titles, and the last two words of every paragraph and heading are joined so no lone word hangs on the last line. It is HTML-aware — attributes, `code`, `pre`, `script` and comments are never touched — so it runs on styledtext, `|markdown` output and plain strings alike, and it is idempotent, so hand-typed proper glyphs survive. Fractions, ordinals and Typogrify-style CSS hooks are there but off, since they change markup. Nothing is stored: the change is render-time only
- **The image meta dialog has Save and Discard Changes buttons.** Save keeps your edits — the image field autosaves when the dialog closes — and until now that was the only way out. Discard Changes puts every field in the dialog back to what it held when the dialog opened, as already-saved values, so the close-time autosave has nothing to send and a later Save of the form has nothing of the abandoned edit to sweep up. That last part is why a simple "don't autosave" would not have done: the edit would still have been sitting in the fields. Escape discards too; clicking outside the dialog saves, like Save. Same buttons on the gallery's shared dialog. A featured-star click is not a dialog edit (it saves itself), so discarding leaves it alone. Requested as #111
- **Every object now has an undo history.** Each save keeps the version it replaced and each delete keeps the final state, under `tcms-data/.system/backups/objects/` — records only, never uploaded files, so the footprint stays the size of the JSON. It is on by default and needs no setup. Two commands read it back: `tcms backup:list <collection> <id>` shows the snapshots newest first, and `tcms backup:restore <collection> <id> <snapshot>` (or `--latest`) puts one back as an ordinary save — the index rebuilds, listeners fire, and the state being replaced is itself snapshotted, so a restore is never a one-way door. A deleted object's history survives the delete, and restoring recreates it. Retention is count *and* age (defaults: the ten newest, nothing older than 30 days) — count alone let one busy afternoon evict last week's version; age alone let a never-edited record hold a snapshot forever. Tune or disable under **Settings → Backups**, or under `backups` in `config/tcms.php`. Sync's pre-overwrite snapshots (which already existed) now land in the same tree, and the class behind them, `SyncBackupService`, has become the shared `BackupStore`. Imports never write snapshots. Underneath it, `object.deleted` now carries the deleted record as `previous` — until now every listener on that event was blind to what had been deleted. See [Backups](https://docs.totalcms.co/operations/backups)
- **`cms.render.picture()` renders a responsive image.** The same three arguments as `cms.render.image()`, returning a `<picture>` with one `<source>` per modern format — AVIF and WebP by default — each carrying a `srcset` of ImageWorks candidates at 480, 768, 1024, 1440 and 1920 pixels, then an `<img>` fallback in the image's own format that carries the same `srcset` so a browser without `<picture>` support still picks a size. Every `w` descriptor is the width ImageWorks will actually deliver, not the one asked for: ImageWorks never upscales, so a candidate wider than the source would deliver the source's own width and lie to the browser about it — those are dropped, and the source width joins as the largest candidate. `widths`, `formats` and `sizes` ride in the options, or site-wide under `imageworks.picture`; a `w` in the transforms is a ceiling on the largest candidate. A GIF gets no `<source>` at all, since re-encoding would drop its animation. See [Render → picture()](https://docs.totalcms.co/twig/render#picture)
- **IndexNow tells search engines what just changed.** A toggle in the SEO Site Collection (Collections → Seo Site, beside *Emit JSON-LD* — not the admin Settings groups); with it on, every publish, edit and delete of a sitemap-listed URL is submitted to the IndexNow network, which one submission reaches in full — Bing, Yandex, Seznam, Naver. Google does not take part, so it complements the sitemap rather than replacing it. What goes out is decided by the sitemap's own rules, applied to the one record that changed — sitemap on, include/exclude filters, no **No Index** — so a crawler is never told two different things about one URL, and a post moved back to draft or deleted is submitted too, so it is recrawled and dropped quickly. Imports count too — a CSV that publishes a hundred posts submits them together when it completes. Submissions are queued for `tcms jobs:process`, never sent during a save, and coalesced: everything that changed between two runs goes out as one request (up to the protocol's 10,000 URLs), and a record saved five times in that window is submitted once; a rate limit puts the unsent URLs back for the next run, a rejection is logged once, and clearing the job queue discards the pending submissions with it. The verification key is generated on the first save with the toggle on and served at `/{key}.txt`. See [Core SEO → IndexNow](https://docs.totalcms.co/site-builder/seo#indexnow)
- **Accordions in the form grid.** A schema's `formgrid` can now collapse sections of its admin form: `>>` opens a panel, `<<` closes the group, and consecutive panels before a `<<` form one accordion. The `<<` is what defines the group, and its size decides the resting state - one panel renders closed, which is how you tuck advanced fields out of the way, while two or more render with the first open and only one open at a time. Two `<<`-terminated runs are therefore two independent accordions, so both shapes come out of one construct with no flags. A panel's interior is its own mini-grid: dividers, headers and `[[ ]]` fieldsets all work inside one. Panels cannot nest, not by rule but by grammar - `>>` always ends the panel it appears in - and an unterminated group simply runs to the end of the formgrid. Fields that build a widget reading the DOM at construction (a `list` field's chips, for one) rebuild themselves the first time their panel opens, once, so a collapsed panel does not leave them half-rendered; a custom field type opts into the same treatment by overriding `reinit()`. See [Form Grid Layout](https://docs.totalcms.co/schemas/formgrid#accordions)
- **A public form no longer needs the admin bundle.** `cms.form.builder()` on a public page used to need `cms.adminAssetsHead()` and `cms.adminAssetsBody()` in the layout, because the form script lived in the admin bundle with every field editor the dashboard can show — around 300 KB compressed for a four-field form. The form runtime is now the `forms` core frontend feature that `cms.assetsHead()` and `cms.assetsBody()` already emit: `forms.css` and a small `forms.js` carrying the light field classes, with a heavier field (styled text, uploads, code, lists, decks) loading its own module the first time a form renders it; the whole feature is under 50 KB compressed. Field classes reach the form runtime through a registry the entry point fills, so the dashboard keeps building every field up front, exactly as before. A site with no public forms drops the pair with `forms` in `frontendAssets.except`; `assetsBody()` emits the translation catalog and config the script reads whenever the feature is on the page; the admin helpers keep working where a layout still calls them. See [What a public form needs](docs/forms/overview#what-a-public-form-needs)
- **WebMCP extension (experimental).** Makes forms callable by browser-resident AI agents through the WebMCP origin trial in Chrome 149+: `webmcp_form('contact', {name: 'send_message', description: '…'})` renders a form annotated with the declarative WebMCP attributes and answers an agent's submit with the form's own save result; tool descriptions come only from schema metadata and the operator's words, autosubmit is opt-in per form, and registration forms are refused. Read tools are the MCP server's own, registered from a stateless `tools/list` call — see the Changed entry below for the shipped design. Bundled, off by default. Core gained three generic seams for it: an `attributes` form option, `settings.attributes` on any field control, and per-property options on auto-built forms; and `save()` in the form runtime now returns its promise. See [WebMCP](docs/extensions/webmcp)
- **Extension field types have a JavaScript half.** `addFieldType()` made a field type first class on the PHP side, but the admin bundle built every unknown `data-type` as a plain text field, so an extension's field could render but not behave. `window.TotalCMS.registerFieldType(type, class)` registers a class extending `TotalField` (also on `window.TotalCMS`) and the form factory builds it, so the field takes part in unsaved-state tracking, saving and the action chain like a core field. Core type names cannot be replaced
- **The agent skill can tell when it has gone stale.** An agent reads `.claude/skills/totalcms/` once, at the start of a session, so a copy left behind by an update keeps steering it with last version's conventions — silently. `tcms skill:install` now stamps the installed copy with a sha256 of the shipped skill files, in a `.skill-manifest.json` sidecar and in `SKILL.md`'s own frontmatter, and `tcms skill:install --check` compares the two: exit 0 and "Agent skill is current", or exit 1 naming the files that differ. Freshness is the skill's *content*, not the release number — the skill text changes far less often than the version does, so a release that leaves it alone leaves the check passing, and the fingerprint is taken before the zip path rewrite so both layouts agree. The skill itself now opens by telling the agent to run the check, re-install when it is stale, and ask for a fresh session, since text already loaded cannot replace itself. Wire it to a Claude Code `SessionStart` hook to have it run for you. See [CLI](https://docs.totalcms.co/extensions/cli#skillinstall)
- **SEO for pages the router did not render.** `cms.seo.head(page)` only knew the page when the page router rendered the template, so a Stacks page or a hand-written front end got the site defaults. Two ways in: `cms.builder.page()` returns whatever routes the current request (or a path you pass) — a Stacks site keeps a record per page as an SEO carrier and calls `cms.seo.head(cms.builder.page())`; on a collection URL such as `/blog/{id}` the call returns the object itself, tagged with its collection, so the same line gives a post page its article head with no record at all — and `cms.seo.head()` now accepts a literal array (`{title, description, image, url, seo: {…}}`) as an ad-hoc page, the shape a stack would render from per-page fields. A string `image` is emitted as given; an array with an `id` is still a collection object. Two things make the carrier record honest: a page's **Page Template** is no longer required — leave it empty on a URL Total CMS does not serve and the router never tries to render it, while `cms.builder.page()` still finds it — and the router treats `/blog/index.php` and `/blog/` as the same address, so a record routed at `/blog` answers under either spelling instead of `/blog/{id}` capturing `index.php` as a post id
- **Three more MCP prompts: `tcms_model_collection`, `tcms_write_content`, `tcms_audit_seo`.** The bundled docs extension already shipped five workflow prompts; these three carry the judgment the terminal agent skill carries, for the many people who only ever reach Total CMS through claude.ai, Claude Desktop or ChatGPT and will never run `tcms skill:install`. Modelling: match the field to the shape of the value, let the field decide the type, help text on every property because agents read it, timestamps are not automatic, the SEO card needs a full formgrid row *and* an index entry. Writing: the schema's help text is the brief, read a neighbour for house style, patch rather than replace, never invent an id, never touch a secret. Auditing: walk the three SEO layers bottom-up — Site SEO record, collection mapping and URL, the record's own card — and report the exact field to change. Each one grounds its claims in this install's own docs through `docs_lookup` / `docs_search` / `docs_get`, so the advice matches the version that is actually running. See [Documentation Tools](https://docs.totalcms.co/mcp/docs-tools)
- **`integer` is a recognised property type.** JSON Schema has always allowed it, and the object validator has always enforced it, but the schema editor did not know it: the type dropdown fell through and the schema page drew the question-mark icon beside the two `integer` properties on the MCP tool schema. It now sits in the type list, the dropdown offers it, and it shares the number icon
- **Site SEO: Contact Email and Contact URL.** Two fields in the Site SEO record's Organization section; set either and the Organization node gains `email` and a `customer support` `ContactPoint`, which search engines and AI answer engines read as a legitimacy signal. Both also appear in `cms.seo.data().site`. Nothing is emitted while they are empty
- **`frontendAssets.except`**: leave core frontend features a site never renders out of `cms.assetsHead()` / `cms.assetsBody()` by name — `['icons', 'cms-grid', 'gallery', 'pagination', 'htmx']` on a marketing site drops some 50 KB of stylesheets and script from every page. A stylesheet and a script for the same feature share one name, so `gallery` removes both files and the preload hint rather than half a pair; unknown names are ignored and extension assets are never affected. It is an exclude list on purpose: a newly enabled extension or a new core asset still arrives. The same names work per call — `cms.assetsHead({except: [...]})` for a Stacks page with no config file; pass the body helper the same list. See [Frontend Assets](https://docs.totalcms.co/site-builder/frontend)

- **Core SEO**: `{{ cms.seo.head(page) }}` in a layout emits the title, description, canonical, robots, Open Graph, Twitter, the site's own meta tags and one JSON-LD graph (Organization, WebSite, WebPage, BreadcrumbList, Article) for any Site Builder page or collection object, with zero template work: values come from a new SEO card on pages (opt-in for your own schemas), a per-collection field mapping, and a new **Site SEO** record, in that order. Blog collections get BlogPosting markup by default. The site-wide values live in a reserved single-object collection rather than a settings panel, which makes the default social image and the organization logo real uploads — the share image cropped to 1200×630 through ImageWorks, the logo never cropped or upscaled, only bounded to 600px wide so its aspect ratio survives — and its record readable in Twig like any other object; `seo-site` is a reserved schema, so you cannot save over it, but you can extend it — a custom schema with `"inheritFrom": ["seo-site"]` plus your own properties, bound to a singleton `seo-site` collection, puts extra site-wide fields on the same record while core keeps reading the ones it knows — and a collection's **Settings → Schema Overrides** (and **Object Specific Overrides**) can relabel and reconfigure the fields it does have; **Project Setup → Setup Default Collections** creates it, on an existing site as well as a new one. The SEO card's **Title** accepts `${property}` placeholders, so one card value can compose a title out of the record (`${name} — ${city}`, plus `${site}` for the site name, and dot paths into cards); a collection has a **Title Template** and a **Social Title Template** of its own, with the same placeholders, for content whose headline is not called `title` or that wants every object's title shaped the same way (`${title} | Reviews`). In the schema sidebar the schemas Total CMS manages for you — the embedded sub-schemas that only ever appear as cards inside another schema (`seo`, `seo-collection`, `sitemap-meta`, the MCP and automation pieces) together with the reserved schemas it provisions collections from (`seo-site`, `builder-page`, `automations`, `dataviews`, `mailer`, `playground`, the `totalcms` pair) — are now grouped under **Internal** instead of sitting among the built-in schemas. They are only grouped, not hidden: they remain listed, selectable and editable exactly as before. A detail page passes its object instead — `cms.seo.head(post, {collection: 'blog'})` — and the post gets its own title, canonical, share image and Article node. `title()`, `meta()`, `og()`, `canonical()` and `jsonld()` emit one slice each when a layout wants to place the pieces itself. The four bundled starters now carry `{% block seo %}` in place of their old `{% block title %}` / `{% block description %}` pair; a hand-written layout adopting `head()` should delete its own `<title>` and `<meta name="description">` lines, or the page ships two of each. Pages and objects marked noindex leave the sitemaps, so a crawler is never told `noindex` in the head and handed the same URL in `/sitemap.xml`. Nothing has to be rebuilt to adopt this: an existing builder page picks up its `seo` card in the index the next time the page is saved, no index rebuild is required, and a page without the card is treated as indexable exactly as before. See [SEO](https://docs.totalcms.co/site-builder/seo)
- **Sidebar More menu**: the admin sidebar can get crowded, more so now that extensions add icons of their own. Under **Settings → Dashboard → More Menu**, check the sidebar items you rarely use and they move into a three-dots menu at the bottom of the sidebar — still one click away, still in Quick Navigation, just out of the way. Any item can be moved, extension items included. The sidebar, the More menu and Quick Navigation now read from one registry, so a page added to one shows up in all three
- **Video field**: paste a YouTube, Vimeo, Livid, Bunny, Cloudflare Stream, Loom, Wistia, Publitio or Jet-Stream URL (or a direct MP4/WebM link), optionally upload a poster, and `{{ cms.render.video(post, {property: 'promo'}) }}` renders the right player — a click-to-play poster by default (the iframe loads on click; `facade: false` for an eager iframe), or `<video>` for direct files. The provider, video id, vendor thumbnail and title are recorded once on save; nothing is downloaded and no video bytes go through T3. `youtu.be` links now work in the existing `embed`/`youtube` Twig functions too. See [Video](https://docs.totalcms.co/fields/video) Setup Default Collections now also creates a `video` collection, one hosted video per object, alongside `image` and `file`.
- **Video inside cards and decks, and in CSV**: a `video` property works inside a card or a deck item exactly as at the top level — provider, thumbnail, title and ratio are derived on save, and the poster uploads to the nested path. In CSV export and import a video is one column holding its URL; the save pipeline fills in the rest. The collection table shows a video column as its thumbnail. In the admin, the poster saves itself like a top-level image field — upload, alt or focal-point edit, delete — with no separate Save of the object. Poster transforms are a trailing argument, `cms.render.video(post, {property: 'promo'}, {w: 800})`, mirroring `cms.render.image()`. The click-to-play facade preconnects to the player's hosts on the first hover or touch, so DNS and TLS are done before the click, and keeps the poster in place until the player's iframe has actually loaded
- **Markdown object storage**: a collection can store each object as `{id}.md` — YAML frontmatter for every property, the schema's `content` property as the body — instead of JSON, for content people would rather edit in a text editor or a git repo. Choose **Storage Format** when creating the collection; everything above the repository (API, MCP, Twig, sync, JumpStart, exports, the admin) works unchanged. `tcms collection:convert {collection} --to=markdown|json` rewrites an existing collection in place and is safe to interrupt. Hand-edited files show up after `tcms repair:index`. See [Storage Format](https://docs.totalcms.co/collections/storage-format)
- **Inline editing in the collection table**: hover a cell and click its pencil to edit that one value in place — Enter saves, Escape cancels, the cell shows the new value without a page load. The value is saved exactly as the object form would save it, because the swapped-in fragment is a real one-field form: a toggle stays a boolean, a list stays a list, styled text opens the editor. Text, number, date, choice, list and styled-text fields offer it; identity fields, secrets, readonly timestamps and composites such as images and decks still open the object. See [Admin Dashboard](https://docs.totalcms.co/admin/dashboard#editing-in-the-table)
- **An inline-editing gate.** Inline editing in the collection table now answers to a site-wide switch and an access-group permission, so it can be turned off for a site or narrowed to the people who should have it. **Settings → Dashboard → Inline Editing** is the master switch — off, the pencil disappears from every collection table and an inline save is refused for everyone, super admins included. With it on, the new **Inline Editing** permission on each access group decides who may use it, and the user must still be able to update that collection: the pencil never appears for an edit that would come back forbidden. Groups saved before the permission existed read as granted, so nothing changes until you turn something off. The check is one question with no notion of surface — `AccessControlService::canInlineEdit()` — so a future live-site editor is gated by exactly the same switch and permission
- **HTMX fragment helpers and recipes**: the query endpoint has always been able to return rendered HTML (`format=html&template=…`) — Load More is one consumer of it. Five `cms.render` helpers now build those URLs for your own elements — `queryUrl()`, `viewQueryUrl()`, `objectFragmentUrl()`, `saveUrl()` and `incrementUrl()` — and a new [HTMX Recipes](https://docs.totalcms.co/twig/htmx) page walks live search, faceted filtering, sort toggles, lazy sections, polling widgets, boosted navigation, member-only fragments, quick-view modals, a contact form with no JavaScript, newsletter signup through a webhook, and likes. The fragment templates are ordinary Twig files edited in the admin
- **HTMX-aware API responses**: when a request carries the `HX-Request` header, an API error comes back as an HTML fragment rather than JSON — same status, same message, and for a validation failure one `<li data-field>` per field — because htmx swaps error responses like any other and a JSON body would land in the page as text. `GET /api/collections/{c}/{id}` accepts `format=html&template=…` to render one object. Object create, update and patch answer an htmx request that names a `template` with that template rendered against the saved object. A synchronous automation webhook whose handler returns a string answers an htmx request with it as HTML
- **Public counters**: a number field with `publicIncrement: true` in its settings may be incremented or decremented by anonymous callers — likes, "was this helpful", download counts — without opening anything else on the object. The grant sits on the field, not in the collection's `publicOperations`, so a product can open `likes` and keep `stock` closed. Anonymous counter writes are limited to 60 per minute per IP
- **Podcasting, as a bundled extension.** Enable **Podcast** under Extensions (Standard edition and above) and it ships two schemas — `podcast` for the show, created as a Single Object Collection, and `podcast-episode` for the episodes — and serves a feed the directories accept at `/api/ext/totalcms/podcast/feed`, with no page or template involved, so it works the same on a Stacks site as on Site Builder. A show names its own episodes collection on the record, which is what lets a site host several shows: each is its own singleton collection with its own feed at `/feed/{show}`. `podcast_feed(show)` renders the same feed inside a page for sites that want it at an address of their own. The feed's address is wherever it is served — the route, or the page — so there is no Feed URL field to fill in: the `self` link and the Podcast Index GUID derive from it. Drafts and future-dated episodes are held back, newest first, artwork and categories come from the show; each episode's audio is either **uploaded**, served through the streaming route with every listen counted, or **linked** to your own host with an Audio URL and size, and transcripts and chapter files work the same way. The category field selects from Apple's list, and everything Apple requires is a required field, so the form will not save a show the directories would reject. Most sites do not have a podcast, which is why none of this lives in core any more: the schemas were reserved schemas and the call was `cms.feed.podcast()` in an unreleased build. See [Podcasts](https://docs.totalcms.co/collections/podcast). The extension ships an agent skill, the first bundled one: enable it and `.claude/skills/totalcms-podcast/` teaches coding agents the collections, the feed and the pitfalls
- **`propertyOptions: "schemaCollections:<id>"`**: a select that lists the collections whose schema is `<id>` or inherits from it — the picker the podcast show uses to name its episodes collection, generalised from the Site Builder pages picker (`pageCollections`, which still works)
- **Podcast feeds**: `cms.feed.rss()` takes an optional `podcast` block on the feed details and on each item and writes the iTunes and Podcast Index tags Apple Podcasts, Spotify and the open directories read — author, owner, artwork, categories, explicit, episode and season numbers, duration, transcripts, chapters, people, soundbites, funding and a stable `podcast:guid` derived from the feed URL. Without the block the feed is unchanged. Apple's required fields are required here too, and a category that is not on Apple's list fails with the closest matches named, so a feed that renders is a feed the directories accept. See [Feeds](https://docs.totalcms.co/twig/feeds#podcasts)
- **`tcms collection:create`**: create one collection from the command line. For a reserved id — `seo-site`, `automations`, `podcast` and the rest — leave `--schema` off and the collection is provisioned with its shipped name and singleton flag, which is the piece an existing site was missing when a new reserved collection ships: `tcms collection:create seo-site` gives you just that one, where **Project Setup → Setup Default Collections** creates every default. Any other id is a custom collection and takes `--schema`, with optional `--name` and `--singleton`, and `--json` for scripts.
- **A Social Title on the SEO card**: a shorter, punchier title for share cards. It replaces `og:title` and `twitter:title` only — `<title>` is left alone, and the site title template does not apply to it, because "Bistro — book a table" reads better on a link preview than "About | Bistro" does. Leave it empty and the share tags keep using the page title exactly as before. Page-level only: there is no collection mapping for it.
- **A Social Title Template on the Site SEO record.** A share card and a browser tab want different shapes, so the share title has a template of its own: `${title}` and `${site}`, applied to `og:title` and `twitter:title` and nothing else. The default is the bare `${title}`, which is what the share tags emitted before, and `${title} — ${site}` on a blog gives every post a share title of its own structure without touching `<title>`. A card's Social Title goes through it the same way the card's Title goes through the title template. The **Title Separator** setting is gone — the Title Template already takes any separator you type, so a second field that rewrote the `|` in it was one knob too many; a value stored on an existing record is ignored.
- **A Social Description, everywhere the description has one.** `og:description` and `twitter:description` are what a link preview sells the click with, and they rarely want the sentence a search result wants. All three SEO layers now carry a social description beside the description they already had: **Social Description** on the SEO card, a **Social Description Property** in a collection's mapping, and a **Default Social Description** on the Site SEO record. It resolves exactly the way the title does — card, then collection, then site — and falls back to whatever description resolved, so a site that never fills any of them emits precisely the tags it emitted before. The collection's is a `${property}` template like its title pair, rendered over the record, stripped of markup and markdown and capped at 160 characters; text written on the card or as the site default goes out as written. `<meta name="description">`, the JSON-LD `description` and the feeds are untouched by it, and `cms.seo.data()` carries the resolved value as `socialDescription`.
- **A collection's Image Property takes a gallery.** The mapping lists every property the schema has, so a gallery was always selectable there — it just emitted no share image, because a gallery is a list of images rather than an image and nothing in the chain looked inside it. Point the mapping at one now and its first image becomes `og:image` / `twitter:image`, with that image's own alt text, for a collection whose objects carry a gallery instead of a single hero. The first image on purpose: ImageWorks also serves `featured` and `random`, and both pick with `array_rand()`, so a share image built from either would change between two scrapes. The gallery has to be a property of the object itself — one nested inside a card falls through as before.
- **A collection's description mapping is a template, not a property picker.** **Description Property** is now a **Description Template**, joined by **Social Description Template**, so all four values a collection maps — title, social title, description, social description — speak the one `${property}` syntax the rest of Total CMS speaks. A description can now compose (`${cuisine} in ${city}`), carry `${site}`, and reach a dot path into a card, none of which a select could express. A bare property name still means that property, so `summary` and `${summary}` are the same mapping and nothing typed the old way stops working; a value with a space in it is literal text, one description for every object in the collection. The blog and feed defaults are now written `${summary}` and `${content}`.
- **Meta Tags on the Site SEO record replace the three verification fields.** Search Console, Bing and Pinterest each hand you a whole `<meta>` tag; the old fields wanted just its `content` value, in the right one of three boxes, and had no room for a fourth service. **Meta Tags** is one code field printed in the `<head>` exactly as written, after the SEO tags and before the JSON-LD, on every page that calls `cms.seo.head()` or `cms.seo.meta()`: paste the verification tag as given, or any `meta`, `link` or `script` the site needs everywhere. Nothing is filtered — editing the Site SEO record is the same trust as editing a template. `cms.seo.data().metaTags` carries the raw string; the `verification` key is gone.
- **One Structured Data Type, one placeholder syntax.** The Site SEO templates now use `${title}` and `${site}`, the same `${...}` every other title in Total CMS uses. The collection's **Title Property** select is now a **Title Template**, joined by a **Social Title Template**, so a collection can shape every object's title (`${title} | Reviews`) without touching each card. And the **Structured Data Type** is one list in both places — `Webpage`, `Article`, `Blog post`, or Automatic (the collection's setting for an object, Webpage for a Site Builder page) — that drives `og:type` and the JSON-LD node together instead of the JSON-LD alone: blog and feed collections default to `Blog post` (a `BlogPosting` node, which is what Google's guidance asks of a blog), a Site Builder page can opt into Article from its card, the old `None` is simply `Webpage`, and article types emit `article:published_time` and `article:modified_time` from the record's `date` (else `created`) and `updated`.
- **`og:image:alt` and `twitter:image:alt`**: when the share image carries alt text it is now emitted alongside the image, so a link preview is described for anyone reading it with a screen reader. The alt is read from whichever image actually won the fallback chain — the SEO card's, the collection's mapped image property, or the Site SEO default image — so it always describes the picture on the card rather than a runner-up. An image with no alt simply omits the tags.
- **A color field can be empty.** A native color picker always holds a color — black until someone picks one — so an optional color was stored as `#000000` whether or not anyone meant it. A color property with `"settings": {"clearable": true}` now gets a **No color** button beside the swatch; a cleared field stores `''`, `object.color.hex` is empty, and the swatch becomes a transparency checkerboard so the black the picker insists on painting is not mistaken for the value. Off by default: a field that never asked for it behaves exactly as before. The Site SEO record's Theme Color is the first to use it. See [Color Field](https://docs.totalcms.co/fields/color#settings)
- **Favicons from the Site SEO record.** Upload one square PNG as **Icon** and `cms.seo.head()` prints the whole set on every page — the 32px tab icon, the 192 and 512 sizes Android and Google's result pages read, and the 180px Apple touch icon — all cut from that one upload by ImageWorks, and `/favicon.ico`, which browsers and crawlers request whether or not the head names an icon, is served from the same 32px image wrapped as an ICO (a 22-byte header around the PNG, so it works on GD-only hosts). The Apple touch icon is the Icon inset on a tile filled with the **Theme Color** — iOS paints transparent pixels black, so the tile matches the site's chrome instead, and the mark does not run edge to edge; black when there is no Theme Color — or a **Touch Icon** upload of its own; either is served at `/apple-touch-icon.png`, the root path iOS requests on a page whose head has no touch-icon link. An optional SVG icon is a `file` upload served at `/favicon.svg` and listed ahead of the PNGs, and a **Theme Color** prints `meta theme-color`. Nothing is emitted without an Icon. A web app manifest is a page rather than a setting: give a Site Builder page the route `/manifest.webmanifest` and a template that renders the JSON — the router already serves that extension as `application/manifest+json` — and the head links it. `cms.seo.icons()` prints just these tags for a layout that places the pieces itself. See [Icons](https://docs.totalcms.co/site-builder/seo#icons)
- **`cms.seo.data(subject, options)`**: the same values `cms.seo.head()` prints, as a plain array instead of markup — `title`, `rawTitle`, `socialTitle`, `description`, `socialDescription`, `canonical`, `robots`, `noindex`, `ogType`, `ogImage`, `ogImageAlt`, `twitterCard`, `siteName`, `twitterHandle` and `metaTags`, plus a `site` block carrying the Site SEO record's own `name`, `baseUrl`, `defaultImage`, `defaultImageAlt`, `organizationName`, `organizationLogo` and `sameAs`. For the share button that needs the title, the preview card that needs the image, or a JSON-LD node of your own that should say the same thing as the head rather than a hand-maintained copy of it.
- **Your own JSON-LD in the same graph**: `cms.seo.head(page, {jsonld: [node, …]})` — and `cms.seo.jsonld()` with the same option — merges template-supplied nodes into the single `@graph` core already emits, instead of leaving a second `<script>` describing an unrelated island. The extra nodes land after the core ones and the first node for any `@id` wins, so a node of yours can *reference* `{base}/#organization`, `{base}/#website` or `{url}#webpage` and link to the real node rather than replacing it with a stub. Nodes are JSON-encoded with the same `</script>` protection as core's, never interpolated. Each entry must be a hash; anything else is dropped.
- **Extensions can put a meta tag in the head.** `addFrontendMeta()` and `addAdminMeta()` emit an escaped `<meta>` through `cms.assetsHead()` / `cms.adminAssetsHead()` before any stylesheet — an origin-trial token, a verification tag — under the existing asset capabilities

### Changed
- **WebMCP registers the MCP server's own read tools.** The bundled extension no longer carries two tools of its own over the REST API; the browser is a stateless MCP client of `/mcp`, calling as whoever is signed in, and registers only the tools the server marks read-only from whatever `tools/list` returns — `query_collection`, `get_object`, `search_collections`, saved-query tools, data views and the rest. Core recognizes a same-origin session on `/mcp` (an administrator's session is the admin persona; any other signed-in user is the authenticated persona, reaching only collections whose MCP Access is Authenticated or Public and that their access groups grant read on, never one marked Admin only) and makes every signed-in session read-only, so no write tool is ever listed or callable for it; a plain visitor stays the anonymous client it always was, so it's the script's own filter — tools marked `readOnlyHint: true` only — that keeps a public write tool an extension registered off the page. What an agent may read is therefore the MCP tab's rule — MCP Access per collection, the per-property expose flag, `mcp.enabled`, `mcp.publicAccess`, and the edition (Standard and above; Data Views tools stay Pro and come back empty below it) — in one place, and a field hidden from MCP is hidden from the browser agent too. The extension's "Collections exposed as read tools" and "Search results per call" settings are gone, the origin-trial token is rendered in the head rather than injected by script, and a browser without the WebMCP API no longer makes a request on every page. API-key, OAuth and anonymous MCP clients see no change
- **Dynamic client registration is on by default, and the consent screen names where the code goes.** With OAuth on and registration off, every AI client's connect flow failed out of the box, so `oauth.dynamicRegistration` now defaults to true. The risk it guarded against is consent phishing, since a self-registered client picks its own name: the consent screen now shows the redirect host for every client, sorted into a known AI client, an app on this computer or an unknown host, marks self-registered clients as such, and warns when one sends the code to an unknown host. `/oauth/register` allows 60 registrations per IP per hour instead of 10, because claude.ai registers from Anthropic's shared servers on every connect attempt and a few retries used to lock a site out for the hour. The access, refresh and auth-code lifetimes are select fields in Settings; a custom value set in `tcms.php` stays selectable
- **`tcms collection:export --format=csv` writes the same CSV as the admin export.** Cards and localized fields flatten into dot-notation columns (`mycard.label`) — the shape `tcms collection:import` and the admin importer read back. The command used to build its own CSV with nested values JSON-encoded into one column, so a CLI export could not round-trip. Scripts that parsed the old shape need updating
- **RSS and WordPress imports mint the same ids as the rest of Total CMS.** Both importers used a private slugifier that kept accents and handled symbols differently from the `id` field; they now use `SlugData::slugify()`. Ids for entries with non-ASCII titles change once, so a feed polled after upgrading may import those entries again
- **The `sortBy` filter sorts strings case-insensitively, matching the `sortByKey` function.** The two were separate implementations with different comparators, so `{{ items|sortBy('name') }}` and `{% for x in sortByKey(items, 'name') %}` ordered mixed-case names differently. Templates relying on capitalised names sorting first will see the new order
- **A fieldset nested inside another fieldset now renders as a real nested fieldset.** Its fields used to render flat in the outer grid while the inner `<fieldset>` was never emitted at all, because only top-level containers were resolved when fields were placed. Field placement now walks the whole container tree, which is also what lets a `[[ ]]` sit inside an accordion panel. Schemas that nested two fieldsets unintentionally will see a layout change; schemas that never nested them are unaffected
- **`TotalFormFactory` is the form runtime plus a `cms.form` facade, not everything at once.** The factory kept the builders the runtime is about — object, collection, schema, template and deck item forms, a form around pre-rendered markup, one field — and hands the rest to four helpers it delegates to: the admin's own page forms (login, reports, imports and exports, the job queue, dev mode), the settings and extension-settings forms, the preset layouts for blog, feed, mailer, playground and data views, and the one-field forms, which are now a table of default collection, property and field type instead of twenty near-identical methods. Every `cms.form.*` call and every rendered form is unchanged; the golden suite proves it
- **The form runtime is built from three objects instead of forty-one arguments.** `TotalForm` took 41 constructor parameters, five more through setters after construction, and `TotalFormFactory` took 31 of its own mostly to forward them; three subclasses called the parent positionally, so a parameter added in the wrong place silently shifted their arguments. A form is now `new ObjectForm(FormServices, FormOptions)`: the services object carries the fourteen collaborators every form shares, the options object carries the per-form settings (an undeclared option key is an error that names the key), and the option lists fields ask for — collections, pages, views, locales, Apple's podcast taxonomy — live in `FormOptionSources`, reached through `$form->optionSources()`. Rendered HTML is unchanged: 87 golden snapshots of every form the factory can build, taken before the change, pass after it. A custom field type that reaches a service through its form now uses `$this->form->services()`; the same-named list methods on the form still work
- **The MCP server's connect-time instructions now carry the skill's judgment.** Every client receives `instructions` in the initialize response and keeps them in context, so this is where people who only ever reach Total CMS through claude.ai, Claude Desktop or ChatGPT get what the terminal skill gives an agent: discover before acting, look things up with the docs tools instead of guessing, patch rather than replace, respect field shapes, never invent ids, and — for admin connections — how to model a schema well. Persona-aware: a read-only connection is told it can only read and what writing needs, not how to write
- **The Base URL fallback keeps the request's scheme.** With no Base URL saved on the Site SEO record, canonicals, Open Graph URLs and sitemap entries were built as `https://{domain}` regardless of how the site was reached, so a local site over plain http claimed https addresses. The fallback is now the scheme the request arrived on (https when there is no request, as on the CLI) on the site's configured domain; a saved Base URL still wins, which remains the answer for a proxy that hides TLS or a `www`/apex choice
- **`cms.adminAssetsHead()` now carries the dashboard accent.** The `--totalform-accent` rule that applies the Settings → Dashboard accent color was an inline `<style>` in two admin templates; it is now emitted by the head helper after its stylesheets (and by `cms.adminAccentStyle()` on its own for the login and setup layout), so a customer admin page built on the helper gets the configured accent rather than the default blue
- **`cms.adminAssetsBody()` now defines the admin globals.** `window.TCMS_TRANSLATIONS` (the JS translation catalog) and `window.TCMS_CONFIG` (the dashboard settings the admin scripts read, such as `confirmCountdown`) used to be two inline scripts in the dashboard template, so a customer admin page that followed the docs and called the helper got `admin.js` without its inputs: translations fell back to the raw English keys and the confirm countdown to a hard-coded value. The helper emits both ahead of its script tags, the dashboard template no longer does, and the public `cms.assetsBody()` is unchanged
- **Twitter card tags are explicit again.** `twitter:title`, `twitter:description` and `twitter:image` are emitted alongside the `og:` tags rather than relying on every scraper's Open Graph fallback
- **Authored meta descriptions are no longer truncated.** A description typed on the SEO card, or the site default, ships exactly as written; the 160-character cap now applies only to a description derived from a mapped property (which may be a whole summary or body). Search engines index the full tag even though they display part of it
- **Guzzle 8**: the HTTP client dependency moved from Guzzle 7 to 8 (with PSR-7 3 and Promises 3). No API changes for sites; the only internal adjustment is that a download stopped by the maximum-size guard reports its own reason again (Guzzle 8 wraps progress-callback failures in a generic message)
- **A Site Builder page's Meta Description and Page Image now live on its SEO card.** Both used to sit at the top of the page form, next to the title, duplicating fields the SEO card already had — two homes for one value, and a page could disagree with itself. `seo.description` and `seo.image` are now the only page-level source for the meta description and the share image; `title` is unchanged. **Existing pages are migrated for you**, once, on the first request to the site after updating — a Site Builder page request counts, so nobody has to open the admin to trigger it: an old page description moves into the card's Description and an old page image into its Social Image, the image files moving with it from `builder-pages/{id}/image/` to `builder-pages/{id}/seo/image/`. Each migrated page is re-saved silently, then the pages index is rebuilt once; if your search provider indexes `seo.description`, run `tcms search:reindex` afterwards. It is idempotent and never overwrites — a page whose card was already filled in keeps the card's value. **Update both ends before `tcms push`/`pull`**: an export or sync payload from an older version still carries page `description`/`image` at the top level, which the new schema discards; the automatic migration does not run twice. **Templates need one rename**: `page.description` and `page.image` no longer resolve, so read `page.seo.description` and `page.seo.image` instead (a hero image nested in the card needs `property: 'seo.image'` on `imagePath()`). A layout that only calls `cms.seo.head(page)` needs no change, and the bundled starters are already updated.
- **A `noindex` page no longer emits a canonical link.** Declaring a canonical URL tells a crawler which address to index, and asking not to be indexed in the same head is a mixed signal — one that search engines are documented as resolving by ignoring the directive. `cms.seo.head()` and `cms.seo.canonical()` now drop `<link rel="canonical">` whenever the record's SEO card has **No Index** on. `og:url` still prints: it is an identity for a share card, not an instruction to a search engine.
- **Markdown is stripped out of mapped descriptions.** A collection's mapped description property is as often markdown as it is HTML, and `strip_tags` leaves markdown alone — so a meta description could ship as `**Bold** and [a link](/somewhere)`. The markers are now removed after the tags: links and images keep their text and lose their brackets and URL; strong, emphasis and inline code lose their wrappers; a heading marker, list bullet or `>` at the start of a line goes. It is deliberately narrow — a lone `!`, a `$5 * 3` or a `my_var` is prose, not markdown, and comes back byte-identical — and it only touches mapped properties: a description typed into the SEO card is still taken as written.

### Fixed
- **The Page Inspector chip shows only to people who edit pages.** It appeared for every signed-in session, so members of a portal's own auth collection saw a chip naming the page's route and template on every Site Builder page, and a link into the admin. It now requires a super admin or a user whose access groups grant the Site Builder permission, as the docs always said
- **Stacks pages load again.** The PHP API could not build the session bootstrap, because its logger has no default container binding, so every Stacks page died on an uninitialized session property. It now has an explicit definition like the other services that log
- **The automations cron URL and `tcms automations:process` run the same tick.** Each carried its own copy of the drain-then-fire sequence and they had drifted in timezone handling; one `AutomationTicker` now serves both, and one `ProcessLock` holds the single-flight lock for all four cron entry points
- **The password reset and verification emails are built in one place.** Registration, resend-verification and forgot-password each assembled the link, the expiry and the custom-mailer-or-template choice on their own; one `AuthMailer` now does it, so the three cannot drift apart
- **The collection RSS endpoint and `cms.feed.rss()` render through one writer.** `/feed/rss/{collection}` mapped objects to feed entries with its own copy of the Laminas plumbing; it now maps fields and hands them to the same FeedWriter the Twig helper uses. One visible fix came with it: a relative enclosure URL in the collection feed is now absolute, as RSS requires. Feed templates can also set a channel `image` (a URL, or `{url, title, link}`)
- **Byte sizes are formatted one way.** The upload limits, cache advisor, post-size notice, depot browser and server info page each had their own formatter with its own rounding; they now share one, and the server info session rows read `2 hours (7200s)` like the license rows instead of `2h 0m (7200s)`
- **OAuth token revocation reads the refresh-token key from the server factory.** The RFC 7009 endpoint re-derived the encryption key from the factory's internals; a change to the derivation would have turned revocation into a silent no-op behind the mandatory 200. One `TokenRevoker` now asks the factory, and both paths have tests for the first time
- **Every migration importer's analyze endpoint validates like its import endpoint.** Each analyze action now extends its import action and parses the same request, so a rule added to one cannot miss the other
- **A palette failure during `repair:files` is logged.** The rebuild path that recovers an image property from an orphaned file swallowed palette errors the upload path had always logged; both now go through one extraction and report the failure, and neither is fatal
- **The file and image dialogs are translated.** The depot dialog had gone through the admin catalog since 3.5 while the file and image dialogs shipped hard-coded English: every action title, section heading, label, help text and EXIF placeholder now resolves for the operator's locale in all seven shipped catalogs. Also fixes the `No Autor Found` placeholder
- **Clearing the API response cache no longer reads every file in the cache directory.** The filesystem cache is now sharded by cache type, so the whole-type clear that runs on every collection write drops one directory instead of unserializing every entry to compare keys. Existing entries in the old layout are orphaned until the next full cache clear, which the version-change check runs on update
- **A rate-limited email job is deferred, not failed.** When the hourly send limit is reached, the job runner now puts the job back to pending without consuming a retry and stops the run, so the remaining email jobs wait for the next tick instead of each being marked failed against the same limit. The handling existed only in an older copy of the job loop that nothing called; the live path had lost it
- **A session restored from a remember-me cookie schedules the license re-check.** The restore path wrote the session keys by hand and skipped the flag every other login sets; it now goes through the same `SessionLogin::establish()` as the login form, setup wizard and public registration
- **A factory import no longer doubles the collection's counts.** Both `count` and `totalObjects` were bumped once by the index rebuild and again by an explicit increment, so five generated objects reported ten. The test that covered this was posting to a route that returns 405 and skipping its assertions; it now runs
- **`POST /api/import/collections/{collection}/factory` without a JSON body returns a proper error instead of a 500**
- **The RSS import endpoint validates the feed URL** the same way the analyze endpoint already did
- **The WordPress importer verifies certificates and caps image downloads.** Its private download routine had SSL verification switched off and no size limit; every URL download — the admin upload-from-URL, the RSS importer and the WordPress importer — now goes through one `RemoteFileDownloader` with verification on and the configured `maxDownloadSize` enforced
- **A malformed `mcp.access` value on a saved query no longer locks the admin out.** The persona-versus-access rule was copied into nine MCP classes and one copy treated an unknown value as "nobody"; all of them now share `McpAccessLevel`, which fails closed to admin-only
- **The Alloy and Total CMS 1 importers create collections through `CollectionSaver`.** They wrote the record straight to storage, skipping edition validation, count initialisation and the `collection.created` event extensions listen for. An edition that cannot use a schema now refuses the import instead of silently creating the collection
- **Access-denied responses honor the Slim base path.** The access, edition and dual-auth middlewares decided "admin page or API" from the raw request path, so on a sub-folder install an admin page denial came back as JSON. One `ForbiddenRenderer` now makes the decision with the base path stripped
- **Feed analysis shows a summary for every entry that has any text.** The preview row for an RSS entry with a body but no description was blank; both feed formats now summarise the description, or the body when there is none
- **Streaming a depot subfolder path answers 404, not 500.** The stream route's copy of the depot-or-nested dispatch let the missing-record exception escape where the download route's copy turned it into a not-found; both now share one `PropertyFileResolver`
- **Raw upload downloads release the session before streaming**, as file and depot downloads already did, so a long transfer no longer holds the session lock
- **A JSON import slugifies incoming ids the way a CSV import does**, so the same record lands on the same object regardless of file format
- **Collections and schemas list in the same order on every host.** Both were read in directory order, which is alphabetical on a Mac and hash order on Linux, so the admin sidebar, `cms.collection.list()`, the Inherit From picker and every select built from schemas could differ between a developer's machine and the server — and two CI-only test failures came from exactly that. Both listers now sort by id
- **An image whose EXIF says f/2.69 no longer refuses to save.** The Focal Length, Aperture and ISO inputs in the image info dialog carried a step of 0.1, so the browser rejected any value with more precision — "the two nearest valid values are 2.6 and 2.7" — on every save of a record holding such an image, deck tables and deck items included. The three inputs now accept any precision, which is what a camera writes
- **A nested delete or update whose child has no directory on disk no longer wipes the deck or card.** A request at `{deck}/{item}/{child}` or `{card}/{child}` was recognized as nested only when that directory existed. A child never uploaded, or one another tab had just deleted, has no directory, so the request fell through to the flat-file path — which treats the whole deck as one single-value property and writes it back as `[]`, and the deck file cleaner then swept every item's files. Reproduced by deleting the same image from two tabs. The stored property's type decides now: a card or deck is nested whatever the disk says, and the flat-file remover refuses a deck or card outright rather than empty it
- **Deleting a file, editing its info or starring it no longer leaves the form dirty.** Each of those persists by its own request and marks the field saved, but the row, deck item or card it sits in had been marked unsaved by the edits that led there, and nothing told it the work was done — so the form asked "Leave site?" over nothing and re-sent the field on the next Save. A field that is marked saved now announces it, and the composite above it drops its own flag once nothing below is still unsaved. The delete path also clears the file's sub-fields as already-saved values, so it never dirties anything to begin with
- **Deleting an image or file from a saved record no longer destroys the file when the record cannot be saved.** The trash icon on an image, file, gallery item, depot file, or a file nested in a card or deck deleted from disk first and re-saved the record second. That re-save runs whole-object validation, so any change that had since made the stored record invalid — a `maxLength` added below the length of existing text, a field made required, a narrowed enum — refused it, and the file was already gone while the record still named it: a 404 from ImageWorks, a broken image on the page, and no way back. The record is now saved first and the file removed only once that succeeds. A refused save leaves everything as it was and returns the real validation message. Reported against 3.5.2
- **A failed delete in the admin now says why.** The trash icon on an image, gallery item or file, the featured star, the clear-cache button, and the delete buttons in the Styled Text image, file and video dialogs all caught a failed API call and alerted the same "A network or timeout error occurred" text — whatever had happened. When the API had answered with the reason, a 400 "Schema Validation Failed. (/body) Maximum string length is 200, found 625" say, the alert was a lie and the reason sat unread in the console. The alert now carries the API's own message when the server answered, and keeps the network wording for the case it was written for: no answer at all. Reported against 3.5.2
- **The Twig Debugger's document-root check could be bypassed by an empty root.** It read `$_SERVER['DOCUMENT_ROOT']` raw and tested "is the resolved path inside the root" with a string-prefix check — and every string starts with an empty one, so an install with no `DOCUMENT_ROOT` (CLI-driven or misconfigured hosts) would lint any readable file on the server, including `../../etc/passwd`. The root now comes from Config, which always has one, an empty root denies everything, and the containment check includes the directory separator so `/var/www-old` no longer counts as inside `/var/www`. This was also the cause of the intermittent `AdminUtilsPagesTest` failure in the full parallel run: other tests legitimately repoint or unset `DOCUMENT_ROOT`, and whichever landed in the same worker first decided the outcome
- **Clicking an image's action-bar buttons no longer pops the field's help text.** A click focuses the button, and in help-on-focus mode the field then counts as focused, so the star, link, download and delete buttons all showed the help label as though you had tabbed into the field. Mouse clicks on the action bar no longer take focus; keyboard users still reach the buttons with Tab, and for them the help is right to appear
- **Marking an image as featured no longer leaves the form dirty.** The star in an image's action bar saves its change with its own request, then reflects it in the meta dialog's checkbox — through the same path a person's edit takes, which marked the checkbox unsaved and, because a change inside an image field marks the whole field unsaved, the form with it. Save would then re-send a value already on disk, and leaving the page warned about changes nobody had made. The star now reflects its value as saved. A field's saved state also moves its comparison baseline to the current value, so a stray change event after any save no longer re-marks a field dirty against the pre-save value. Same fix for the gallery star. Reported as #44
- **`indexOnSave` now reaches the search provider.** The listener that pushes saves and deletes to the active provider read the object id from a key the event payload has never carried, so the id was always empty and every dispatch returned before calling the provider — with `indexOnSave` on and Algolia active, nothing was ever indexed on save; only `tcms search:reindex` populated the index. Its unit test passed because it built the payload by hand with the key the listener wanted. The listener now reads the payload as dispatched, and the test drives it through a real event dispatcher so the two cannot drift apart again
- **The Twig Playground's HTML output is no longer stuck at 200px tall.** The CodeMirror 6 upgrade moved the output editor's sizing into CSS — `height: auto`, clamped to 200–500px with a scrolling body — but left the older script sizing in place beside it. That script measured the editor's line height synchronously, before CodeMirror had laid anything out, and CodeMirror 6 answers that question with a placeholder until its first measure cycle: 14px against a real 19.6. So the container was pinned to an inline height of roughly 70% of the content — the 200px floor for anything under a dozen lines — and the CSS could never grow it past that. The script sizing is gone; CSS owns the height. Underneath it, the CodeMirror shim's `defaultTextHeight()` now reads the content element's computed line-height first and falls back to the placeholder only for a detached view, so the code field's row-based minimum height is right on first render too
- **`cms.form.jobqueueByStatus()` and `jobqueueByType()` without a `header` option no longer throw.** The factory passed the missing header through as null to a parameter typed string. Either call without a header now renders the table under its default heading
- **Collapsed sidebar groups stay collapsed.** The memory for open/closed sidebar groups was keyed on the first three URL segments, so `/admin/schemas` and `/admin/schemas/blog` counted as different pages: collapse a group in the schema list, open a schema, and every group reopened. Docs sections behaved the same way, and the docs page also ran a second copy of the script that fought with the first. One script now keys on the admin section, always opens the group holding the current page, and records only the user's own clicks
- **Static assets no longer start a session.** Every core stylesheet and script behind `/api/assets/`, and every extension asset behind `/api/ext/…/assets/`, was served with a `PHPSESSID` cookie, and a CDN never caches a response that carries `Set-Cookie` — so despite their one-year immutable cache header the files reached the origin PHP on every first visit (Cloudflare reported `BYPASS` on all of them). The asset routes now skip the session, as the ImageWorks route already did, and cache at the edge

- **The Schema Editor opens a schema whose property defaults are not strings**: a property with an object or array `default` — the Site Builder page schema's free-form `data` field is one — ended the request with a type error, so `/admin/schema/builder-page` could not be opened at all. A non-string default is now shown as its JSON (and a boolean or number as itself) in the Default box instead of being passed through as-is.
- **Deleting a file from inside a deck item no longer empties the deck**: when the item id in the request did not match a stored key — a case difference on a case-insensitive filesystem was enough — the nested delete nulled the whole deck through a stray reference and saved it back as `[]`, with the file already gone from disk. The delete now leaves the record alone when its walk finds no such item, and removes the file child instead of nulling it. Two defects underneath it are fixed too: a deck item whose id contains uppercase (a `${timestamp}` id, say) was slugified to lowercase on save, failed the key-equals-id check, and pushed the whole deck onto unprocessed storage — its file child was never normalized and every nested delete on it was a 400; and a deck item with no file rendered empty Size and Download Count inputs, which the form sent as `null`, so the record could not be saved at all. Reported against 3.5.2; all three predate it
- **Styled text keeps hand-authored HTML.** Opening a record whose styled text body was written by hand, and saving it untouched, rewrote the HTML — and the save reported success. Three things the editor's document model did not describe were being normalized away: a list item had to begin with a paragraph, so a step that opened with a heading, a figure, an image or a classed `div` was emptied, its content pushed out after the list, and the following steps re-wrapped in a stray `<ul>`; inline `<svg>` had no place in the model and vanished; and `class` and `style` were replaced or dropped — a figure's authored classes gave way to the editor's own, and an inline style on a link was lost. A list item may now open with any block, inline SVG passes through verbatim, style survives on every block and on links, and figures and images keep authored classes ahead of their `ste-*` tokens. Two older defects surfaced by the new round-trip test are fixed with it: a span carrying both a class and a color grew one more nested span on every save, and wrappers such as `<section>` and `<aside>` came back as `<div>`. The editor is still not an HTML pass-through — `<b>` becomes `<strong>`, a lone paragraph in a list item is unwrapped, browsers reserialize style declarations — and the [Styled Text docs](https://docs.totalcms.co/fields/styled-text#not-a-generic-html-editor) now say what is kept, what changes and what is dropped, and point at the code field for content that must be stored byte for byte. Reported against 3.5.2; the behaviour is as old as the Tiptap editor
- **A deck whose child schema has no `id` property now says so.** The item form renders no id input in that case, so every populated deck failed to save with "Item ID cannot be empty" — a message that sent authors hunting through their data for a blank value that was never there. Both the dialog deck and the table deck now name the schema that is missing the property. The generic message still covers an id input that is actually blank. Deck item labels also rendered a toggle as the literal `true` in the browser and as `1` from PHP; both now print a check mark for on and nothing for off
- **`cms.collection.objects()` docs no longer advertise a filter argument** the Twig adapter has never accepted; the example narrows with `filterCollection` instead. Both the [PHP API](https://docs.totalcms.co/apis/php-api) and [Collections](https://docs.totalcms.co/twig/collections#objects) pages now also say what the signatures leave implicit: `objects()` returns the collection index, so a property that is not in the schema's `index` array is absent from every entry, while `object()` returns the full record
- **A list field with grouped options no longer loses them once a value is saved.** A `list` field fed by an option source that groups its entries into `<optgroup>`s — the podcast show's Categories, from Apple's taxonomy — rendered every group on a new record and nothing at all once categories had been chosen: the field's selected-first reorder only understood a flat list, found no `value` on a group, and dropped all of them. Grouped options now keep their groups and their order, with the selection rendered inside them
- **A color reads back as the hex that was saved.** A color property stores its hex alongside OKLCH coordinates rounded to three decimals, and every read rebuilt the hex from those coordinates — which cannot always land on the same 8-bit channel value, so `#F17724` came back as `#f17723` and `#1d9a6c` as `#1c9a6c`: a brand color typed into the admin was not quite the color that rendered. The stored hex is now the source of truth on read; the coordinates are kept as stored and still describe the color to display precision. A color given only as OKLCH still derives its hex once, at save time
- **A collection with no MCP settings no longer reads "differs" on every sync dry run.** `tcms push` sends an unconfigured card as an empty block so the receiving side can clear it, and the collection saver there turned that empty block into `{tools: []}`; the next comparison hashed the two shapes against each other and reported the collection as changed — including right after the push that had just made both sides identical, and again after every push that followed. The saver now leaves an empty block empty, and the settings comparison treats an absent block, an empty one and one holding only empty lists as the same thing, so a remote that already stores the old shape compares clean without being re-saved. Schemas and objects are still hashed as written
- **The dashboard's Recent Objects panel was always empty**: it looked for `onUpdate`/`onCreate` in the collection index, but the reserved schemas index those dates as `updated`/`created`. It now reads either, so recently edited objects show up again.
- **MCP sessions no longer dropped on every content save**: the tool-surface invalidator listened to `collection.updated`, which every object write and every index build fires while bumping `count` / `totalObjects` / `lastUpdated`, so any save on the site sent every connected agent a "session not found" and forced a reconnect. The event now says whether the collection's configuration actually changed, and only those updates (name, url, schema, MCP access) drop sessions.
- **A corrupt state file under `tcms-data/.system` can no longer be overwritten with an empty one.** The extension state, migrations ledger, per-automation state and live-reload pulse files each answered an unreadable or malformed read with "treat it as empty", and the next save wrote that emptiness back — the same shape of bug that wiped `apikeys.json` in 3.5.1, just in files that were not credentials. One `AtomicJsonStore` now owns the temp-file-and-rename commit, the optional sidecar lock, and a corrupt-file policy every caller has to name. Extension state, migrations and automation state read as empty for the request, log an error naming the file, and refuse to write until the file reads cleanly again, so a broken `extensions.json` shows every extension as off for one request instead of turning them all off for good. The reload pulse is disposable and starts fresh. API keys keep throwing, with their lock and 0600 mode now provided by the store
- **The agent skill now describes the layout it was installed into.** `tcms skill:install` copied the shipped skill verbatim, and the shipped skill is written for a Composer install — so on a zip install every command it offered an agent was `vendor/bin/tcms`, which does not exist there, and every docs path it pointed at was under `vendor/totalcms/cms/`, which does not either. The install now rewrites those two forms as it copies (`php resources/bin/tcms`, and the docs at `resources/docs/`) whenever the target is a zip install; Composer installs are unchanged. The skill also opens with the two layouts side by side, so an agent reading it in either one knows where the CLI, the docs, the config and the content live, and that a zip update replaces `config/ public/ resources/ src/ vendor/` wholesale. Zip installs should re-run `php resources/bin/tcms skill:install` after each update, the way Composer runs it on every install and update
- **A corrupt MCP session no longer locks a client out permanently.** A session file that failed to parse threw on every subsequent request carrying that session id, so one bad write ended the conversation until someone deleted the file by hand. Two things produced those files, both in the session store: every write staged through one fixed temp path, and the write that stages it truncates the file before it takes its lock — so two requests on the same session, which is the normal shape for a client that pipelines calls, could blank the staging file out from under each other and then rename the truncated result into place. Writes now stage under a name of their own, and a session that cannot be read is treated as absent, which the protocol already handles by re-initializing. Orphaned staging files are swept during session collection
- **`tcms object:patch` can create a property the record did not already have.** Patching a property the object had never carried warned on the missing key and then died inside `array_merge()`, so the command could only ever update a property that was already present. An absent value — or a scalar, where a plain text field is patched as though it were a card — is now treated as an empty base, which is how the nested-property patch had always behaved
- **`tcms schema:lint` no longer dies on the kind of schema it exists to report.** A property written with a JSON Schema type list (`"type": ["string", "null"]`) reached `array_key_exists()` as a non-scalar key and ended the command with a TypeError, so the one tool for finding malformed schemas crashed on one instead of naming it. Only a string can name a T3 property type; any other shape now passes through and the lint result is reported
- **A collection whose `collection.json` carries no `id` reads as missing instead of ending the request.** The guard that hides a stray directory — a manual `blog-bkp/` copy whose id still says `blog` — read the id without checking it had been set, and a meta file that never carried one is a fatal error rather than a mismatch. `tcms repair:index`, the command most likely to be pointed at a damaged install, was where this surfaced. A meta file too broken to name itself is now the same clean miss as a mismatched one
- **Downloading a depot subfolder returns 404 instead of a server error.** The download route tells a card- or deck-nested file apart from a flat depot filename by asking whether the path is a real directory — but a plain depot subfolder is one too, so browsing to a folder was resolved as a nested file, found no record behind it, and returned a 500. You cannot download a folder, and the route now says so with a 404
- **Clearing the cache while another request is clearing it no longer reports errors.** The recursive delete guarded its `unlink()` and `rmdir()` with a `catch` that could never fire, because PHP raises a warning here rather than throwing. An entry removed by a concurrent clear between the existence check and the delete, or a directory refilled between the scan and its removal, was therefore logged as a failure — when an entry that is already gone is the outcome the clear wanted. Both now use the same suppression the pattern-based clear already used

## [3.5.2] - 2026-09-05

### Upgrade notes

- **Zip installs: move your own files out of the Total CMS folder before you update.** An update replaces `config/`, `public/`, `resources/`, `src/` and `vendor/` whole — it installs the new release's copy over the old one rather than merging file by file — so a folder you added inside any of them is removed along with its parent. Earlier installation instructions told zip users to point their document root at the extracted `public/` directory, which leaves nowhere for a site's own stylesheets, scripts, fonts and media except inside the application. If that describes your install, move those files out to your site, alongside the Total CMS folder rather than within it, before updating. The [installation guide](https://docs.totalcms.co/get-started/installation) now describes the layout this updater is safe in, and [Updates](https://docs.totalcms.co/operations/updates) lists exactly what is replaced and what is left alone.
- **The new "keep a copy of the previous version" safety net does not cover the update that installs it.** An update is carried out by the version being replaced, so the run that brings you to this release still uses the old code — which deleted its backup as soon as it finished. Retention starts protecting you on the update *after* this one. Take your own backup before updating to this release, particularly if anything of yours currently lives inside the Total CMS folder.
- **A Site Builder page routed at `/rss` now serves `application/rss+xml`.** An extensionless route used to fall through to `text/html`; a route whose last segment is exactly `rss` is now treated as a feed. Only that exact segment counts — `/rss-help` is still a page, and no other type is matched this way. If you have an HTML page at `/rss`, rename its route
- **Enclosure types are no longer `application/octet-stream` for images and PDFs.** `/feed/rss/{collection}` guessed from a table covering only mp3, ogg, wav, mp4 and webm, so every other attachment was labelled as a generic download. Nothing needs changing; subscribers just start seeing the real type
- **An SVG that references an XML entity is now rejected rather than partially cleaned.** The sanitiser was upgraded, and it refuses a document whose body uses a `&name;` declared in a `DOCTYPE` instead of stripping the expansion and keeping the rest — the XXE and billion-laughs shapes. A plain `DOCTYPE` is still fine, and so is declaring an entity without using one, so ordinary Illustrator and Inkscape exports are unaffected. If a file is refused, re-export it from your design tool
- **`/mcp` now answers the 2026-07-28 MCP specification as well as the older ones.** Nothing needs changing and no client has to be reconfigured — each request is classified on arrival and routed to the lifecycle it belongs to. If you run PHP-FPM with a small worker pool, note that the new spec's `subscriptions/listen` holds one worker for the length of its window: `mcp.subscriptionStreamSeconds` defaults to 1 second and the existing `mcp.listeningStreamMaxConcurrent` cap bounds how many can be open at once
- **Regenerate your Designer Tokens.** Tokens issued before this release carry half the randomness they appear to — see below. Existing ones keep working and nothing breaks if you leave them, but a token generated from now on is genuinely 14 characters. To reissue one, turn the Template Designer toggle off and back on for that template, then update the token in your development tool
- **Template Designer remote sync starts working again.** If your production templates have been stuck at an old version — or sitting empty — since 3.5.0, the pushes were 404ing (see below) and the fix needs no configuration. Render the dev page once and the current content is pushed. Where a production `.twig` was left empty, the body is still on your development server: the sync will restore it, or the badge's "Copy Template" button hands it to you
- **Template ids resolve inside `builder/templates/` on every surface.** 3.5 moved `tcms-data/templates/*` into `tcms-data/builder/templates/*`, but the Twig loader's root became `builder/` — one level above — so `cms.render.loadMore('blog', {template: 'blog/card'})` started looking for `builder/blog/card.twig` and failing with "Unable to find template". Ids are now resolved relative to `builder/templates/` wherever one is accepted, so pages that worked before 3.5 work again with no edit. If you worked around this by writing `templates/blog/card`, that keeps naming the same file — the redundant prefix is ignored

### Security

- **Designer Tokens are no longer half as random as they look.** The token pattern interpolated the same 7-character random value twice, so a 14-character token like `mt1euuqmt1euuq` carried only 7 characters of entropy — and this token is the sole credential on a public endpoint that can overwrite template content. New tokens are drawn as a single 14-character value. Existing tokens are unchanged and still valid; see the upgrade note above to reissue one
- **A user can no longer rewind their own login quota or audit trail.** `maxLoginCount` was a protected field but `loginCount` — the counter it is measured against — was not, and both `LoginService` and `PasskeyLoginAction` gate on `loginCount >= maxLoginCount`. Because the profile form submits every schema field, a user who had reached their limit could save their profile with `loginCount: 0` and grant themselves unlimited logins, repeatedly. `loginCount`, `lastlogin` and `created` now join the privileged set: a non-super-admin's write to them is reverted to the stored value and logged. Nothing legitimate is affected — the login counter is written by `LastLoginUpdateService` through a domain service, and `created` is assigned server-side on every create — and a super-admin can still set all three by hand

### Added

- **Feeds in Twig**: `cms.feed.rss()` and `cms.feed.atom()` build a feed from two arguments — the feed's own details, and a list of items the template has already shaped. Choosing and shaping stays where `|filter`, `|sortBy` and `|map` already live, which is what the existing `/feed/rss/{collection}` endpoint cannot reach: it maps fields by name, so it cannot compose a title out of two fields or run a Markdown field through `|markdown`. Escaping, CDATA, RFC-2822 dates and the `atom:link` self reference are handled for you. Items take an optional `media` for enclosures — a bare URL, or `{url, type, length}` for a podcast, where image and file fields already carry `mime` and `size`. See [Feeds](https://docs.totalcms.co/twig/feeds)
- **An update refuses an incomplete archive instead of installing it.** Extraction reports failure when the disk fills, a permission cannot be satisfied, or an entry is damaged, and that result was not being read — so a partly-extracted release could be swapped over a working install one directory at a time, leaving a mix of versions or a truncated file. A single zero-length file in `config/` is enough to end every request with "Value of type int is not callable" before any of the checks that would explain it can run. The extraction result is now checked, and the staged files must contain the directories every release ships before anything is replaced. A refused update leaves the site running on the version it already had
- **A zip install now keeps the version it replaced.** A successful update used to delete its own backup the moment it finished, so `tcms update:rollback` only ever worked after an update that failed part-way — exactly the wrong way round for anyone who discovered a problem afterwards. One copy of the previous version is now kept at `tcms-data/.system/backups/` (about 60 MB), shown in the Update Manager with a button to remove it, and restorable with `tcms update:rollback`. Untick **Keep a copy of the previous version**, or pass `--no-backup` to `tcms update:apply`, to skip it. The copy goes in the data directory rather than beside the application on purpose: a directory next to the application sits inside the document root on most installs, which would leave the previous release's PHP reachable over the web — including whatever the update just patched. Where it cannot be placed there safely (a data directory on another filesystem) it is discarded rather than left behind, and the update log says so
- **Named validation patterns in schemas**: a property's Extra Schema Definitions can say `{"pattern": "patterns.version"}` instead of carrying a literal regex. It is the same name a form field uses, so both share one definition, and there are no backslashes to escape. Nested patterns use their dotted path (`patterns.postCode.usa`). Expansion happens once, on save, so the stored schema is still real JSON Schema for the validator, MCP and exports — and it adds the `^`/`$` anchors, which a literal pattern needs and often does not get
- **`patterns.version` and `patterns.versionExtended`**: a plain three-part release number (`3.5.0`), and full semver with an optional `v` prefix, prerelease and build metadata (`v3.5.1-rc.1`, `3.5.0+build.7`)
- **Support for the 2026-07-28 MCP specification**, served from the same `/mcp` URL as the older revisions. That revision drops the `initialize` handshake and the session that came with it: a client states who it is on every request instead, which means an agent can reconnect without re-establishing anything. Tools, resources and prompts are identical either way — the same registry, the same persona filtering, the same authorization — so a site gains the new clients without changing its surface. See [MCP server](https://docs.totalcms.co/mcp/server)
- **`subscriptions/listen`**, the new specification's replacement for `resources/subscribe`: one stream on which a client names the resource URIs it cares about and receives updates until the window closes. The stream is filtered by the caller's persona, so a client only ever receives updates for resources it could read directly — naming one it cannot reach is accepted but never delivers. `mcp.subscriptionStreamSeconds` sets how long a stream stays open

### Changed

- **The JSON field forgives unescaped backslashes.** The Extra Schema Definitions box holds JSON Schema fragments, and the common one is a regex — nearly all backslashes. JSON only permits a backslash before `" \ / b f n r t u`, so `{"pattern": "^\d+$"}` was a hard parse error even though the intent is plain. A backslash that starts no legal escape is now doubled, alongside the trailing commas the field already forgave. The repair is idempotent, and runs only when the value fails to parse — valid JSON is never rewritten
- **An access-group refusal is now written to the access log.** The 403 a user sees says only "Access denied", and until now nothing was recorded server-side either — `oauth-activity` covered API tokens, so a refusal for someone signed into the admin left no trace at all. Working out why a member could not save something meant reconstructing their session by hand. Every refusal now logs the resource, operation, user, route and path to the access channel, which names the check that refused rather than just the fact that something did
- **The MCP protocol revision is now negotiated rather than asserted.** A client that asks for a revision the server supports is answered on that revision instead of being told which one the server prefers, so editors and agents pinned to an older revision stop having to decide whether to continue against a mismatch. Where the server genuinely cannot speak what was asked for it still counter-offers, which is what the specification calls for
- **SVG sanitising is stricter about XML entities.** `enshrined/svg-sanitize` 1.0 refuses a document that references an entity rather than cleaning around it, which also fixes 0.x leaving an unresolved `&name;` in its own sanitised output. The release additionally carries two upstream fixes to `href` handling — one where cleaning was skipped when `href` and `xlink:href` appeared together — and a fix for quadratic sanitising time on element-dense files
- **`mcp.subscriptionsEnabled: false` now refuses `subscriptions/listen` outright** rather than accepting a stream that would deliver nothing for the length of its window. Handshake-era `resources/subscribe` calls are still accepted as before, so clients that error on a rejected subscription keep working

### Fixed

- **Deleting the file from an image or file field no longer fails.** The delete returned a 500 — `Cannot access offset of type string on string` — and the file vanished from disk while the field went on claiming it was there. One remover serves every field type without a dedicated one, and it was written for the gallery shape: a gallery holds a list of files to filter, while an image or file field holds a single file's details directly, so the filter was reading a field name as if it were a file. A single-value field is now emptied, which is what deleting its only file means
- **A schema file that is not valid JSON no longer breaks the tools that would tell you so.** One unparseable file in `.schemas/` threw out of the internal "does this schema exist?" check, and because nine places ask that question — the admin schema page and `schema:lint` among them — a single bad file could take out parts of the admin that had nothing to do with it. `tcms schema:lint` was the worst of them: the command for finding broken schemas died on the first one it met, showing a stack trace rather than naming the file. A corrupt schema is now reported as `<file> is not valid JSON: <reason>`, everything else keeps working, and lint tells you which file to fix
- **A form no longer hangs when a field cannot read its own value.** A JSON field holding invalid JSON threw out of value collection, and because the payload was gathered as an argument to the save request, the throw escaped before the error handler was attached. The form stayed in the processing state that blocks every later submit — a dead form, no request sent, and no message shown. The payload is now collected before the form is locked, and the error names the offending field
- **The Template Designer pushes to production again.** Every remote sync had been answered with a 404 since 3.5.0: the Designer endpoint moved under the site's `/api` prefix when the routes were reorganised, but the code composing the push was never told, so it kept addressing the old location. The failure was easy to miss — the local save still succeeded, the production file simply never changed, and a cached copy could keep serving the previous version until the cache was cleared. The push is now addressed to `/api/designer/templates/{path}`, which is where the endpoint has actually lived all along, and the documentation has been corrected to match. Subfolder installs are fixed by the same change, and a site at the domain root no longer emits a doubled slash after its hostname
- **A Template Designer id written with a leading slash is accepted.** `{% templatedesigner for '/templates/card' %}` produced an empty segment in the push URL and, locally, a folder named literally `/templates`. The id is now normalised where it is read, so both forms behave identically — the server already tolerated the stray slash
- **A template id now names the same file everywhere.** `{% templatedesigner for '...' %}`, the `template` option on `cms.render.loadMore()` and friends, and the load-more endpoint that serves the later pages each resolved an id their own way. The Designer's local save wrote `builder/myblog.twig` and reported a green "Local: ✓", while the remote half looked for the real template at `builder/templates/myblog.twig` and answered "Template not found" — a stray file on one side and a sync that could never succeed on the other. All four now resolve through one function: an id is relative to `builder/templates/`, a leading `templates/` is optional, and so is the `.twig` extension. The load-more endpoint was corrected alongside the Twig helper, so a server-rendered first page and the pages fetched after it cannot disagree about which template they are rendering
- **A user can update their own profile again.** Saving at `/admin/profile` returned "Access denied: Your access groups do not have permission to perform this action on this collection" for anyone whose groups did not separately grant write access to the auth collection — which is the point of having restricted groups at all. The carve-out that is supposed to let a user edit their own record compared the request's collection against the raw `AUTH_COLLECTION` session value, and that value is empty for everyone who signs in at the ordinary `/admin/login` URL, since it carries no `{collection}` segment. `'auth' === ''` never matched, so the write fell through to the group check and was refused. Everywhere else in the codebase an empty auth collection already means "the configured default", and the comparison now resolves it the same way. Sessions store the resolved value from now on, but no one has to sign in again for the fix to take effect. Only super-admins were unaffected, which is why this survived since 3.1.0

## [3.5.1] - 2026-08-31

### Upgrade notes

- **Regenerate any UPC-E or Codabar barcodes.** Both were being encoded incorrectly, and the fix below means existing ones are wrong wherever they have been printed or saved. UPC-E now takes the 6-digit payload; the 7- and 8-digit forms are still accepted and normalised, so no template needs changing. Codabar data must no longer contain A–D — the encoder supplies the start/stop characters itself
- **`tcms push --collections` has changed meaning.** It used to move *objects* from five allowlisted collections; it now moves collection **settings**, which is what the name should always have meant. Scripts calling `push --collections=builder-pages` expecting objects will silently push settings instead — use `--pages` for those objects
- **`tcms push --collection-meta` is removed.** Its job is now `--collections`. This one fails loudly as an unknown option
- **`cms.barcode.upce()` output**: the rendered `data-value` attribute now carries the 6-digit payload actually encoded rather than the input string, when a longer form was passed
- **Everyone is signed out once when you upgrade.** Session files move from the server's shared session directory into `tcms-data/.system/sessions` (see below), and sessions in the old location are not carried over. Anyone who used "keep me signed in" is restored automatically rather than bounced to the login form
- **Behind a CDN that is not Cloudflare, set `trustProxyHeaders`.** Total CMS now believes `CF-Connecting-IP` and `X-Forwarded-For` only when the request came from a private address or a Cloudflare edge. Cloudflare and a reverse proxy on the same server both keep working untouched; any other CDN in front of the site needs `$settings['trustProxyHeaders'] = 'always'` — and its origin firewalled first, or that setting is an open door. Settings → Server Info reports what your install is doing
- **CSV exports may gain columns.** A collection whose objects still hold properties its schema no longer declares now exports those properties instead of dropping them. Existing columns keep their positions — the new ones are appended at the end

### Security

- **Client IP is no longer taken on trust.** `CF-Connecting-IP` and `X-Forwarded-For` are set by whatever sits in front of the server — but a visitor can send them too, and seven places read them unconditionally. On a site reachable directly from the internet that let a caller hand itself a new identity on every request, walking straight past the per-IP rate limit on `POST /api/action/mailer`, the OAuth token endpoint, the MCP endpoint and the automation webhook throttle. One resolver now makes that decision for all of them, and `trustProxyHeaders` decides when the headers are believed. Cloudflare's published ranges ship with each release and are refreshed at build time, so Cloudflare sites need no configuration
- **Session files are no longer stored in the server's shared session directory.** PHP's default location is one directory for every site on the machine, so a neighbouring site's session cleanup could read or delete Total CMS session files. They now live in `tcms-data/.system/sessions`, which the shipped Apache and nginx rules already deny, with `0700` permissions

### Added

- **Seed content to production**: `tcms push --objects=blog` sends a collection's objects to your production server, skipping anything already there. Any collection can be seeded, not just the five that sync could already move — so a new feature's schema, collection and starter content can all travel together. `--objects=blog:welcome,about` narrows to specific objects; `--overwrite` (with `--force`) lets the local copy win instead
- **Seed Objects in the Sync Manager**: pick the collections whose objects should be seeded on push. All-or-nothing per collection, and the Sync Manager can only add — overwriting stays on the CLI where it has to be asked for explicitly
- **Feature-named sync flags**: `--pages`, `--dataviews`, `--mailer`, `--mcp-prompts` and `--automations`, each accepting an optional id list (`--pages=home,about`). They replace the old `--collections`, which named a gated set of collection ids and required knowing that Site Builder pages live in a collection called `builder-pages`
- **MCP: read-only Site Builder template tools** — `list_templates` and `get_template`, so an agent editing `builder-pages` can see which `page.data.*` keys a template actually consumes instead of guessing. Admin-scoped, and deliberately read-only: writing Twig reaches the whole `cms.*` surface, which is a larger authority grant than writing content

### Changed

- **A mixed push now sends two requests.** Seeded objects go to the skip-existing import endpoint while everything else keeps its upsert semantics, so `push --schemas=faq --objects=faq` deploys the schema *and* seeds its rows without either behaving like the other. Both routes already existed in 3.5.0, so a seed push works against a production server that has not upgraded yet
- **`tecnickcom/tc-lib-barcode` moves to `^2.14`**, which brings real input validation to the barcode encoders. Values that used to render an incorrect barcode now raise an error instead. In a Twig template that error renders as an HTML comment rather than breaking the page — so a bad barcode value degrades to a missing barcode, with the reason visible in View Source
- **Binaries still never travel.** Image, file, gallery and depot fields are omitted from every sync payload and the receiving side keeps what it already had, so a seeded post cannot blank a production image. The `image`, `gallery`, `file` and `depot` collections cannot be seeded at all — the binary *is* the object there, and seeding one would land a record pointing at a file the target does not have

### Fixed

- **UPC-E barcodes encoded the wrong product.** `upce()` accepted 7–8 digits, but UPC-E's payload is 6, and the encoder never decompressed the longer forms — it zero-padded the input and appended a check digit. `04252614` encoded UPC-A `0000042526148` instead of the correct `0042100005264`, scanning cleanly as a product that does not exist. All input forms now reduce to the same payload and the same barcode
- **Codabar barcodes did not scan.** A, B, C and D are reserved as Codabar's start/stop characters and the encoder adds them itself, so passing `A1234B` encoded literally as `AA1234BA`. Such values are now rejected with an explanation rather than silently producing an unreadable barcode
- **"Keep me signed in" survives an update.** Persistent-login tokens were stored inside the application directory, which a zip update replaces wholesale — so every update signed out everyone who had ticked the box. They now live in `tcms-data/.system/persistent_tokens` alongside logs, and existing tokens are carried across on the first run after upgrading
- **Sessions no longer expire early on shared hosting.** PHP's shared session directory is cleaned using whichever site triggers the cleanup, commonly on a 24-minute lifetime, so a neighbouring site's cleanup deleted Total CMS sessions regardless of the 24 hours Total CMS configures. With sessions in their own directory that can no longer happen. If the directory cannot be written, Total CMS falls back to PHP's default rather than leaving nobody able to log in
- **A single unreadable object no longer aborts a whole export.** One object whose stored data did not match its schema — usually after the schema was edited — threw out of `exportAllObjects()`, so the export produced nothing instead of the remaining objects. It now skips and logs, matching the JSON and CSV exports, and the export job records which object ids it skipped
- **CSV export no longer silently drops data.** Columns are built from the schema, so properties still stored on an object but removed from the schema had no column and vanished — while a JSON export of the same collection kept them. A CSV taken as a backup after a schema edit was quietly incomplete
- **Booleans inside cards survive a CSV round trip.** A card's `false` exported as an empty cell and `true` as `1`, while a top-level boolean column in the same file said `true` or `false`. Card booleans now use the same spelling and are restored as booleans on import, using the card's own sub-schema so a text field containing the word "true" stays text
- **A partial `auth` configuration no longer breaks every request.** Twenty places read `auth['enable']` directly. On installs that turn PHP warnings into exceptions, a settings array without that key made the authentication middleware throw on every request — a 500 rather than a login page. Missing now means enabled, as the shipped default always intended

- **A throwing extension route registrar can no longer take down the site.** An extension whose route callback threw took the exception straight out of the boot sequence, producing an empty HTTP 500 on every route — including `/admin`, so the operator could not reach the page to disable it. Route registrars now run through the existing extension guard: a thrower loses only its own routes, is logged with attribution, and surfaces as an error in the admin

- **Large collections could render an empty listing.** Collections over 500 objects build their index by streaming it straight to disk, and the build returned nothing because the content is deliberately never held in memory. Anything that triggered that build and used its result — a fresh install, a cleared index, a repair, the rebuild endpoint — got zero objects back, so the page rendered empty and the rebuild reported an empty index. The next request was already correct, because the file itself was written, but nothing reported the empty one
- **"This month" excluded the first of the month.** The window opened at the 1st at the current clock time rather than midnight, so a record dated the 1st — stored as midnight, therefore earlier — fell outside it. A post dated the 1st was missing from every "this month" filter for the whole month, not just on the 1st. "This week" was unaffected

## [3.5.0] - 2026-08-26

Total CMS 3.5 is a platform release. The jump from 3.2 reflects the scope: new top-level subsystems — Site Builder, Extensions, CLI, MCP server, OAuth, Automations, Internationalization, Composer distribution, Setup Wizard, Event system — sit alongside the existing collections and templates engine.

### Highlights

- **Site Builder** — build pages, routes, and templates in the admin, served dynamically at request time with no build step. Four starter kits (minimal, blog, business, portfolio), drag-and-drop page ordering, an optional Vite frontend pipeline, and git-first templates for teams that keep their site in a repo
- **Extension system** — extend Total CMS at every layer: Twig functions and filters, CLI commands, routes, admin pages, dashboard widgets, field types, event listeners, MCP tools, form actions. Capability detection turns what an extension actually does into per-capability permission toggles, backed by crash containment, auto-quarantine on production, a pre-enable review screen, and update re-consent
- **MCP server + OAuth 2.1** — AI agents read and write your content over a standards-based interface. Three personas (anonymous, API key, OAuth), content tools with full schema validation, saved-query tools, templated prompts, pluggable search providers, and a full OAuth 2.1 authorization server with PKCE, consent, revocation and an audit log. Every install also serves its own documentation to agents
- **Automations** — run your own PHP handlers on a schedule, a webhook, or a content event, with contained failures, auto-disable after repeated errors, run history, and replay. (Pro)
- **Internationalization** — localized field types with synced locale tabs, a BCP 47 locale registry with region fall-down, per-user admin language, and an admin shipping in seven languages
- **Publishing API** — publish from MarsEdit, Byword, Ulysses or Open Live Writer over a WordPress-compatible XML-RPC endpoint. Off by default behind an explicit toggle
- **Composer distribution & CLI** — `composer create-project totalcms/totalcms`, plus a full `tcms` command-line tool and a first-run Setup Wizard that takes a new install from welcome to dashboard
- **Event system** — a centralized, priority-ordered dispatcher with 20 core events, typed payloads, fault-isolated extension listeners, and import-time suppression so importers fire `import.*` rather than a save firehose
- **Security** — a per-site encryption key, security headers across admin, auth and setup, reduced error-report payloads, and extensions that can no longer override core services
- **Sync** — the Sync Manager now moves collection objects alongside schemas and templates, shows the diff before you commit to it, and backs up whatever it overwrites

The complete feature breakdown is in the 3.5.0 release notes at [docs.totalcms.co](https://docs.totalcms.co). Detail follows.

### Upgrade notes

- **API prefix**: API routes now live under `/api/`. External callers must add the prefix; server-side templating is unaffected
- **Template include paths**: the templates root is namespaced — prefix paths with `templates/`, e.g. `{% include 'templates/header.twig' %}`. The same applies anywhere a template path appears
- **Whitelabel location**: whitelabel templates must live under `whitelabel/`. Re-save each in the admin to migrate it
- **CSRF on API writes**: session-authenticated API writes require a CSRF token. A verified same-origin request is accepted in its place, so browser forms are unaffected — but anything scripted against the API with a session cookie needs updating. API-key callers are unaffected
- **Super-admin scope**: super admins are recognised only in the default auth collection. Sites running several auth collections may find an operator has lost privileges, and should be granted them in the default collection
- **API key path grants** now match on segment boundaries and across the `/api` prefix. A key that was unintentionally reaching neighbouring paths will stop
- **Install model**: new installs are Composer-based; existing zip installs continue to work (docroot → `public/`, writable dirs → project root)
- **Locale setting**: the site locale moved to Internationalization settings (`i18n.default`); affected sites self-heal
- **Templates permission retired** in favour of the Site Builder permission. Stored `templates` values in existing group files survive as the read-side fallback, so groups keep working, but the checkbox is gone from the access-group form
- **Settings → Installation removed**. Its one field (`datadir`) orphaned every collection, key, session and user at the old path when saved through the UI. `datadir` is now set exclusively in `config/tcms.php`, which the Setup Wizard still writes on first run
- **`multicheckbox` renamed to `checklist`**. The old type name still works, so this breaks nothing today

### Added

- **Site Builder**: dynamic page router matching `builder-pages` at request time; templated URLs like `/blog/{id}`; builder admin UI with hierarchical sidebar, live reload and a page-inspector overlay; starter kits via `tcms builder:init` each shipping a custom 404; optional Vite pipeline via `tcms builder:frontend`; git-first templates from a project-root `builder/` folder; Template Designer for inline token-gated template definition; per-page middleware with built-in `auth` gating; `cms.builder.url()` and `cms.builder.canonicalUrl()`
- **Extension system**: two-phase lifecycle behind a curated `ExtensionContext` API; extension points across Twig, CLI, routes, admin nav, dashboard widgets, field types, event listeners, container definitions, schemas, settings, form actions, MCP tools/resources/prompts and search providers; per-extension access control in Access Groups; a sanctioned per-extension storage API; extensions loadable from a project-level `extensions/` directory; bundled extensions for Protect, Scheduled, Maintenance, Pushover, Algolia search and Docs
- **MCP server**: built-in server at `/mcp`; query, search, fetch, create, update and patch tools; saved-query tools and templated prompts defined as data, targetable at a collection or a Data View; output schemas on every tool; ChatGPT and deep-research compatible `search`/`fetch`; an SSE listening stream on `GET`; a connection checker for the failures that are invisible from outside; access-group governed reach across read tools, write tools, resource reads and enumeration
- **OAuth 2.1**: authorization-code flow with PKCE, refresh tokens, consent screen, revocation, dynamic registration (off by default), RFC 9728 protected-resource metadata, replay detection, and garbage collection of stale self-registered clients
- **Automations**: schedule, webhook and event triggers; a pre-wired handler context covering object and deck CRUD, querying, counters, mailer, file and image savers, importers, sync and logging; `apiKey`, `sameOrigin` and `none` webhook auth modes; `ExtensionContext::addAutomation()` so extensions can ship their own
- **CLI (`tcms`)**: collections, objects, schemas, JumpStart import/export, sync, updates, builder scaffolding, extension management; a full object write surface with `object:create`, `object:patch` and `object:delete`; `schema:lint`, `search:reindex`, `repair:files`, `repair:index`, `jobs:process`, `automations:process`, `skill:install`, `deploy`; `--json` on every command
- **Composer distribution**: `totalcms/cms` and `totalcms/totalcms` on Packagist; `totalcms/cms` is itself a Composer plugin running project-side maintenance on install and update; subpath-aware routing, assets, OAuth and MCP discovery
- **Setup Wizard**: welcome → environment → data path → account → license → server config → complete, with auto-login. New trials register a name and a verified email at the license step so an evaluator can be told before their trial expires; skipping stays available throughout and existing trials are grandfathered
- **Internationalization**: `LocalizedText`, `LocalizedTextarea` and `LocalizedStyledText` field types with locale tabs that sync across fields; BCP 47 locale registry with site default and region fall-down; per-user admin locale; localized import/export; `cms.locale.*` Twig helpers including `htmlLang()`; a locale-aware price field; admin translations for en_US, en_GB, de_DE, es_ES, it_IT, nl_NL and pl_PL
- **Fields and forms**: singleton collections; card field for inline nested objects; secret field for masked storage; file and image fields inside cards and deck items; color field with matching `colors` Twig helpers; checklist field (formerly `multicheckbox`); form fieldsets via `[[ ]]` in `formgrid` or `cms.form.fieldset()`; conditional visibility gains a disable mode and works inside deck tables; tag suggestions on media fields including nested ones; `${uid-N}` autogen; public registration with an opt-in allow-list and optional email verification
- **Admin**: Permission Matrix auditing what each access group can reach, including an AI / MCP reach dimension; user impersonation; multi-select bulk actions in the collection table with bulk delete and bulk download; a needs-attention dashboard panel and an automations status widget; Collection and Object Visualizers under Utilities → Reporting, both filtered to what the viewing operator can read
- **Operations**: cron URLs at `GET /cron/automations` and `GET /cron/jobs` for hosts without shell cron; `cache.domainScoped` so installs sharing one `tcms-data` share a cache namespace; a rebuilt job queue with an execution deadline, a daily vacuum, real indexes and on-demand clearing of failed jobs; OPcache file-cache-only mode detected and reported
- **Caching, search and performance**: `{% cache %}` fragment cache tag with tag-based auto-invalidation and auth-safe defaults; the `listify` filter; relevance-scored search via `cms.collection.searchScored()`, shared with MCP search; Twig yield (streaming) mode; CodeMirror 6 and HTMX 4 across the admin
- **Sync**: collection objects sync alongside schemas and templates; push and pull operate as create-or-update; a diff preview with per-item badges, a consequence preview and Select Changed; overwrites backed up first; collection settings sync carrying a timestamp content cannot move
- **Developer experience**: a built-in agent skill teaching AI coding agents how to build a Total CMS site, installed automatically with an `AGENTS.md` pointer; a Cursor rules file giving Cursor the same grounding; `cms.assetsHead()` and `cms.assetsBody()` for injecting core and extension assets into any front end; a `totalcms` reference schema exercising every field type; docs reorganized into feature-first groups with the search index shipped in the package
- **DataViews**: views can depend on other views, with the rebuild scheduler resolving the full transitive set and rebuilding in dependency order

### Changed

- The **MCP server moves from Pro to Standard** — a Standard site can expose collections for an AI agent to read. Writing from an agent stays Pro, because both credentials granting a non-anonymous persona (API keys and the OAuth server) are Pro features. Lite does not include MCP. Text watermarks and barcodes also moved down to Standard
- Logging consolidated from 22 ad-hoc files into a nine-file taxonomy, with all warnings and errors mirrored into one place. Zip installs now log to `tcms-data/.system/logs/` so logs survive updates
- `mcp.publicAccess` defaults to on; each collection's own `mcp.access` remains the gate
- Site Builder pages are identified by their route rather than their title in the builder sidebar and the Sync Manager — a route is short, unique, and is what identifies a page in a router-driven builder

### Security

- **Per-site encryption key** — the `encrypt`/`decrypt` Twig filters are keyed to a secret generated at `tcms-data/.system/site.key` rather than a constant shipped in public source. Existing values keep working via a legacy fallback. **Include `site.key` in your data-directory backups**
- **Security headers** on admin, auth and setup routes: `X-Frame-Options: SAMEORIGIN`, `frame-ancestors 'self'`, `nosniff`, and a strict referrer policy
- **Error reports carry less data** — the error-monitoring SDK is explicitly configured never to attach personal data or request bodies; previously small POST bodies could ride along. The Setup Wizard now asks for consent rather than assuming it
- **Extensions can no longer override core services** — container definitions under the `TotalCMS\` namespace, or already defined by the core container, are denied with a logged warning. An extension could previously register `LoginService::class` and silently replace core authentication
- **Code-executing system collections are super-admin only on import** — collections carrying handler code such as `automations` could previously be imported by any admin
- Super admins are recognised only in the default auth collection; JumpStart is gated behind super-admin and no longer exports credentials; extension secrets are written with private permissions; dynamic OAuth client registration ships off by default

> Pre-release history for the 3.5 line (32 beta and RC entries) is archived in [CHANGELOG-3.5-prereleases.md](CHANGELOG-3.5-prereleases.md).

## [3.2.5] - 2026-04-21

### Enhanced

- **Styled Text Dialogs**: Link, Anchor, File, Image, Video, and Block Attributes dialogs in the styled text editor now use the native `<dialog>` element with proper focus management, ESC-to-close, and backdrop click handling
- **Choice Field Refactor**: Radio and Multicheckbox fields now share a common `ChoiceField` base class for consistent behavior and reduced duplication
- **Form Grid-Area Application**: Simplified how grid-area names are applied to form fields, removing special-case handling across Checkbox, Toggle, Radio, Multicheckbox, and DeckTable layouts
- **Centralized Help Text**: Field help text rendering consolidated into a single shared helper
- **FormField Attribute Builder**: New `buildFieldAttributes()` method on `FormField` reduces duplication across field types
- **Sentry Filtering**: Added ignore rules for reserved-name schema validation errors and the SortableJS touch-drag race condition when elements are detached during HTMX swaps

### Fixed

- **HTMX Confirm Handler**: Fixed `hx-confirm` dialog crashing on every confirmation request after the HTMX 4 upgrade. The handler now reads the element and confirm message from HTMX 4's updated event detail (`ctx` + event target) instead of the removed `detail.elt` property
- **Portrait Image Preview on Mobile**: Fixed scroll lock on the image preview info panel that prevented editing image metadata on portrait-oriented mobile screens

## [3.2.4] - 2026-04-17

### Added

- **Indent / Outdent Buttons**: New `indent` and `outdent` toolbar buttons for the styled text editor. Uses a stackable `data-indent` attribute on paragraphs and headings rather than nesting blockquotes, preserving semantic HTML. Inside lists, the buttons delegate to the native list sink/lift behavior
- **Standardized Confirm Dialog**: New `tcmsConfirm` dialog replaces the browser's native `confirm()` across the admin. Supports an optional auto-dismiss timer and consistent styling
- **Field Columns**: New `fieldColumns` setting for the Radio and Multicheckbox fields arranges options in multiple columns
- **Report API Access**: Access groups with read permission on a collection now automatically gain access to the matching `/report` API endpoint

### Enhanced

- **Image Cache Strategy**: Image cache keys now include a content hash so cached derivatives invalidate correctly when a source file is replaced without renaming
- **Code Field Performance**: Reduced initialization overhead for the code field editor
- **Playground Max Height**: Twig Playground code field now has a `maxHeight` cap to prevent runaway growth on long templates
- **Styled Text Content Styles**: Figure, image float/size, and indent styles moved to shared `styledtext-content.scss` so they render consistently on both the admin preview and the public site
- **Deck Form Formgrid**: Formgrid layouts now work inside deck item forms, and deck item setting presets are applied correctly
- **Collection Report Sorting**: Report property sorting now produces a predictable ordering
- **API Key Form Sorting**: Collections and data views in the API key form are now sorted alphabetically
- **Sentry Filtering**: Expanded ignore rules to drop reserved-name validation errors and the CodeMirror closetag addon null-check crash

### Fixed

- **DeckTableField Inheritance**: Property settings now inherit correctly for DeckTableField
- **Subfield Name Collisions**: Depot, file, and image subfield properties no longer collide with parent object property names
- **Duplicate JSON Fields**: Duplicating a property in the schema editor no longer produces duplicate JSON fields in the output
- **Duplicate Multicheckbox Options**: Fixed duplicate checkboxes rendering in the multicheckbox field
- **BaseAccessMiddleware Dependency**: Fixed missing dependency wiring for `BaseAccessMiddleware`

### Documentation

- **Indent / Outdent**: Documented the new `indent`/`outdent` toolbar buttons in the styled text toolbar reference
- **Field Columns**: Documented the new `fieldColumns` setting for radio and multicheckbox fields
- **README**: Trimmed and refreshed the project README
- **License**: Project license updated and migrated to `LICENSE.md`

## [3.2.3] - 2026-04-07

### Added

- **Element Attributes Dialog**: New `blockAttributes` toolbar button for the styled text editor that lets users set class, id, and custom data-* attributes on block-level elements (headings, paragraphs, list items, etc.) without using code view
- **Block Classes Setting**: New `blockClasses` setting for styled text provides autocomplete suggestions in the Element Attributes dialog via native datalist
- **Global Attributes Extension**: Class, id, and data-* attributes now survive code view round-trips on all block-level elements in the styled text editor
- **Heading Levels Setting**: New `headingLevels` setting for styled text controls which heading levels (1-6) appear in the Paragraph Format dropdown. Defaults to `[2, 3, 4]`
- **HTML Snippet Unwrap**: HTML snippet blocks in the styled text editor now have a remove button to unwrap the element and keep the inner content

### Enhanced

- **Styled Text Heading Support**: All heading levels (H1-H6) are now supported in the editor. Previously only H2-H4 were available
- **ImageWorks File Size Display**: Preview image file size now falls back to reading the response blob when the Content-Length header is missing, eliminating "Unknown" display on servers with chunked transfer or compression enabled

### Fixed

- **Collection Shuffle**: Fixed `sortCollection([{shuffle: true}])` Twig filter not properly randomizing collection items
- **Collection Sort Priority**: Fixed multi-criteria sort rules so the first rule is primary and subsequent rules are tiebreakers, matching expected behavior
- **SimpleForm Null Button**: Fixed TypeError crash on pages with `.simple-form` elements that lack a submit button (e.g., export pages)
- **HTML Snippet Type Guard**: Fixed crash when an `htmlSnippets` setting contains a non-string template value
- **List Item Attributes**: Element Attributes dialog now correctly targets the `<li>` element instead of the inner `<p>` when editing list items

### Documentation

- **Styled Text Settings**: Complete example now includes every toolbar button and all configuration options
- **Heading Levels**: Documented new `headingLevels` setting
- **Block Classes**: Documented new `blockClasses` setting
- **Element Attributes**: Added `blockAttributes` to the available toolbar buttons list
- **REST API**: Updated REST API documentation
- **AI Integration**: Added MCP server documentation for AI agent integration

## [3.2.2] - 2026-04-03

### Added

- **URL Filters Utility**: New `cms.utils.urlFilters()` Twig function converts URL query parameters into include/exclude/sort/search options for visitor-facing filtering with clean, shareable URLs
- **Deck CSV/JSON Import**: Import CSV or JSON data into deck properties via the collection import page with object and property selection, update mode, and auto-generated IDs
- **Deck CSV/JSON Export**: Export deck properties as CSV or JSON files from the collection export page with object and property selection and format choice
- **Index Filter Sort**: New `sort` option for `IndexFilter` and `DataViewFilter` supporting shorthand (`-date`) and colon (`date:desc`) formats
- **Relational Options Sort**: Sort support added to `relationalOptions` using the new IndexFilter sort capability
- **Multicheckbox Relational Options**: `relationalOptions` now works with the multicheckbox field type
- **Paste as Plain Text**: Styled text editor now defaults to pasting as plain text, stripping HTML formatting from clipboard content. Configurable via `pasteAsPlainText` setting
- **Collection Table Filter**: Admin collection table filter now uses substring contains matching instead of word-boundary search for more intuitive filtering
- **CalcService Decimal Precision**: Added support for decimal precision in `CalcService round()`
- **toSeconds Twig Filter**: New filter to convert time strings to seconds
- **Import Collection Options**: `importCollection` form now supports `update` and `queue` options with configurable defaults
- **Bulk Mailer Enhancements**: Bulk mailer moved to its own standalone form with configurable max per day settings
- **Commit Count in Version**: Version info now includes the commit count

### Enhanced

- **Autogen on Page Load**: Autogen fields now trigger on page load to pick up default values from other fields
- **Webhook Content-Type**: Form webhook POST requests now send `Content-Type: application/json` header
- **Styled Text Cleanup**: Improved cleanup of paragraphs inside styled text lists
- **Schema Inherited Properties**: Inherited properties now show in schema required and index lists
- **Sentry Error Filtering**: Expanded Sentry ignore rules for browser extensions, filesystem permission errors, stale deployments, and user schema errors
- **PHPStan Compliance**: Cleaned up all null coalesce warnings for stricter type safety
- **DateFieldResetter Utility**: Extracted date field reset logic from ObjectCloner into shared `DateFieldResetter` used by both ObjectCloner and ObjectSaver
- **Bundle Checker**: Removed swagger.php from bundle verification

### Fixed

- **Duplicate Object onCreate Date**: Duplicating an object now correctly sets `onCreate` date fields to the current time instead of copying the original object's creation date
- **Gallery Launcher on Mobile**: Fixed lightGallery not working on touch devices by using `template.content.textContent` instead of `innerHTML` for JSON parsing
- **DataView Timezone**: Fixed `lastBuilt` timestamp using UTC instead of configured timezone when processed via job queue
- **Depot Stream/Download Macros**: Fixed missing `path` parameter in stream macro output for depot files in subfolders
- **Numeric Filter Values**: Fixed include/exclude filters not matching numeric values (e.g., `mail_group:2`) due to strict type comparison
- **Autogen ID Override**: Fixed autogen overwriting existing IDs on page load for deck items and existing objects
- **Factory CSRF Token**: Fixed factory import attempting to use CSRF token as a Faker method
- **Factory Image Compatibility**: Fixed factory-generated images using palette-based PNGs incompatible with Intervention Image 3.x by switching to truecolor
- **Deck Item IDs**: Deck item IDs now correctly replace hyphens with underscores for Twig dot notation compatibility
- **License Caching**: Fixed caching license data by storing as array
- **License Validation Logging**: Corrected license validation logging
- **404 Logging**: Stopped logging 404 object-not-found errors
- **Code View Crash**: Fixed crash in code view within styled text editor
- **Collection Table Caching**: Fixed caching issue with new admin collection table
- **Bulk Mailer Tests**: Updated bulk mailer tests to match new `queueBulkSend` signature

### Documentation

- **URL Filters Utility**: New documentation for `cms.utils.urlFilters()` with usage examples, filter links, and search forms
- **Paste as Plain Text**: Documented `pasteAsPlainText` setting for styled text editor
- **Index Filter Sort**: Documented sort option with shorthand and colon format examples
- **Deck OID**: Clarified that `${oid}` is not supported for deck item IDs
- **Relational Options Sort**: Documented sort option for relational dropdown options
- **Nginx Configuration**: Added nginx deployment documentation
- **Calc Settings**: Updated calc documentation
- **Validation**: Added validation documentation
- **Site Builder Plans**: Added planning document for Site Builder feature

## [3.2.1] - 2026-03-12

### Added

- **Lock on Edit**: New `lockOnEdit` field setting to prevent editing after creation
- **Calc Field Settings**: New form field calc settings
- **Access Group Utils**: New utilities for accessing groups
- **Collection-Level Watermarks**: Watermark settings can now be set at the collection level for images

### Enhanced

- **Email Test Data Autosave**: Email test data now autosaves in the mailer form
- **Styled Text Cleanup**: Empty paragraphs are automatically cleaned from the start and end of Styled Text content
- **1Password Compatibility**: Reduced 1Password prompting on forms
- **DeckItemFactory**: New DeckItemFactory with related refactoring
- **Guzzle Error Handling**: Added connection exception catches for Guzzle HTTP calls

### Fixed

- **Passkey Login Control**: Passkey settings now control functionality in the login form
- **Mailer API Calls**: Fixed API calls on the Mailer form
- **ImageWorks Defaults**: Fixed imageworks default settings
- **Test Email**: Fixed Test Email functionality
- **Gallery Tags**: Fixed gallery tags
- **Image Captions**: Fixed loading images with captions on edit
- **Depot Drops**: Fixed depot drop validation errors
- **Property Naming**: Enforce properties to start with a letter

## [3.2.0] - 2026-03-09

### Added

- **Styled Text**: All-new rich text editor replacing our old one, built with image uploads, video/file embeds, table editing, custom inline styles/classes, custom elements, anchor links, audio support, auto-markdown, and code view
- **Passkey Authentication**: WebAuthn passkey support for passwordless admin login (Standard Edition), with setting to disable
- **Data Views**: New collection data views system with API access, edition-gated visibility, and auto-creation of dataviews collection
- **Load More System**: Frontend pagination with `loadMore` for progressive content loading, including empty state handling, dataview support, and blog templates
- **Template Designer**: `{% templatedesigner %}` Twig tag for inline template definition with API endpoints, token-gated access, and companion `.designer.json` metadata files
- **Collection Reports**: New reporting API and admin utility for collection data with form integration, include/exclude/search support, select-all, and translations
- **WordPress Import**: Full WordPress import system with security validation (Standard Edition)
- **RSS Import Utility**: Import content from RSS feeds (Standard Edition)
- **JSON Feed Support**: Parse and import JSON feed format
- **SVG Field**: New dedicated SVG form field with editing, dark mode support, ID sanitization, and drag and drop
- **Deck Table Field**: New table-style display for deck items with horizontal scrolling, hidden field support, and visibility controls
- **Setting Presets**: Configurable default settings for any field with preset overrides, migrated all setting forms to TotalForm
- **Pushover Notifications**: Push notification support for form actions with image attachments and group messaging
- **Localized Dashboard**: Multi-language admin interface with Dutch, German, Spanish, and UK English translations
- **L1 + L2 Cache Architecture**: Two-tier caching system with APCu (L1) and filesystem/Redis/Memcached (L2), cache sizing advisor, and signal service for cron-based cache clearing
- **Bulk Mailer**: Mailer form builder, bulk send to specific objects, and user data access in mailer templates
- **T1 Import Utility**: Import data from Total CMS 1 installations
- **Orphan Scanner Utility**: New admin utility to find orphaned files and data
- **CMS Grid Utility Classes**: New `cms-grid` CSS utility classes for content grid layouts
- **New Twig Functions**: `next`, `prev`, `setSessionData` functions and `cms.data` macros for image, gallery, file, and depot
- **Twig Adapter Namespacing**: Improved Twig adapter organization with proper namespacing
- **Gallery Sort Options**: Configurable sort order for gallery collections
- **Deck Min/Max Items**: New `min` and `max` item count settings for deck fields
- **Field Visibility in Deck**: Control field visibility within deck items
- **Custom Login Form**: `restrictPageAccess` now supports custom login form templates
- **Forgot Password Dropdown**: Password reset template setting converted to a dropdown selector
- **Autogen for Deck Items**: Auto-generate values when creating deck items via API
- **Gallery Launcher Filtering**: Include/exclude/search support for the gallery launcher
- **Export API Filtering**: Include/exclude options added to the `/export` API
- **Deck Export/Import**: Deck field support in the export and import APIs
- **Cache Signal Service**: Clear cache from cron jobs via signal files
- **Auto Cache Clear on Update**: Cache automatically clears when CMS is updated
- **Clear Watermark Cache**: New admin utility to clear watermark image cache
- **Clear All Image Cache**: Button to clear all processed image caches

### Enhanced

- **HTMX 4.0 Refactors**: Job queue, passkey UI, test data view, quickaction buttons, and collection sidebar refactored to use HTMX for reduced JavaScript complexity
- **Gallery Performance**: Significant performance improvements for large galleries including optimized image processing and EXIF/color extraction toggle
- **Index Builder Performance**: Improved performance for building ID-only indexes
- **Cache TTLs**: Longer cache durations with cleanup of legacy caching logic
- **Documentation**: Major reorganization with keyboard navigation, search improvements, SEO enhancements, and collapsible nav groups
- **Admin Navigation**: Darker active nav styling, better details open/close logic, scroll position maintained in docs
- **Admin Utilities**: Organized into logical groups with improved icons
- **ImageWorks EXIF Control**: New setting to disable EXIF and color extraction for images and galleries (GDPR compliance)
- **Property Meta Inheritance**: Better property meta resolution with new `PropertyMetaResolver` service
- **Relational Options**: View support and factory compatibility for relational option fields
- **Styled Text**: Default to no word count, fixed return of empty tags on no content
- **Form Grid**: Auto-add missing properties to form grid layout
- **Logout**: Now defaults to HTTP referer redirect, `cms.logout` supports redirect URL
- **Gallery Sizing**: Gallery image sizing now controllable via CSS variable
- **Collection Search**: Autofocus on collection search field on index pages
- **Wildcard Filtering**: `ObjectFilter` now supports wildcard-based filtering
- **HTMLUtils**: Centralized option and datalist generation with optimizations
- **Vendor Files**: Slimmed down distribution vendor files
- **Dev Environment**: Better watch script and dev environment prefix for CLI commands
- **Centralized HTTP Client**: Moved to central Guzzle client, replacing direct curl usage
- **License Simulator**: Pro Edition can now simulate any edition
- **Collection totalObjects**: Rebuild Index now updates totalObjects for the collection

### Fixed

- **Security Fixes**: CORS limited to specific routes, CSRF header fix, max download size protection, WordPress import security validation, caching security fix
- **Deck Items**: Fixed items not clickable, bad deck items ignored on save, validation fixes, fixed revert that broke deck
- **Setup Wizard**: Fixed first-time setup flow, hide passkey option during initial account setup
- **Collection Table**: Fixed delete object, layout fixes with autolink
- **Form Fixes**: Fixed code field scroll-to on new forms, password confirmPlaceholder, SMTP setting form labels, hidden fields in DeckTable
- **Gallery Fixes**: Fixed features gallery buttons, image height issues, proper error handling when gallery doesn't exist
- **Cache Fixes**: Cache advisor fix, improved filesystem cache clearing, L2 cache connection fixes, disabled cache in processJobs
- **Sentry Fixes**: JavaScript error fixes, proper domain default for processJobs
- **Login/Auth**: Fixed custom login URL, don't redirect to admin on logout
- **Template Fixes**: Fixed Twig syntax errors, macro documentation
- **Depot**: Fixed browser PDF embed, restored depot browser functionality
- **Build Fixes**: Fixed Inky email build, added translation JSONs to build, icon reference updates
- **Log Permissions**: Adjusted logfile permissions for better compatibility
- **Relational Options**: Graceful handling when data is not as expected
- **Settings**: Return blank string if setting doesn't exist
- **Feed/Blog Forms**: Fixed form configuration issues

## [3.1.8] - 2026-02-07

### Added

- **Depot Browser `reverseSort`**: New option to reverse the sort order of files and folders in the depot browser
- **Depot Browser `filterTags`**: New option to filter depot browser files by tags (OR logic, case-insensitive)

### Enhanced

- **Gallery Image Attributes**: Gallery images now support `class` and `loading` attributes
- **Image Serving**: Content-Length header now always reflects the actual file size on disk

### Fixed

- **EXIF Reading**: Fixed errors when reading EXIF data from non-JPEG/TIFF files (e.g., WebP, PNG)
- **Date Filter INTL Fallback**: Fixed `diffForHumans` Twig filter crashing when the intl extension is missing
- **Object Setting Overrides**: Fixed custom per-object property settings not being applied in forms
- **Deck Duplicate IDs**: Fixed duplicate element IDs when adding or duplicating deck items
- **Form Field Processing**: Fixed sub-fields being incorrectly skipped during form initialization
- **Depot Long Filenames**: Fixed long file names and comments overflowing in depot browser
- **Depot Keyboard Navigation**: Fixed keyboard navigation interfering when a depot dialog is open
- **Image `loading` Attribute**: Fixed missing `loading` attribute on single image output

## [3.1.7] - 2026-02-04

### Added

- **Depot Browser**: Full-featured file management UI with file preview, filtering, drag-and-drop uploads, keyboard navigation, folder renaming, and auto-saving file info
- **Depot Drop Field**: New form field for selecting files from depot with support for custom collection and property targeting
- **Manual Sort**: Define custom sort orders for collections via the `manualSort` collection setting with Twig filter support
- **Form Error Summaries**: Form validation errors now display a summary for easier identification of issues
- **Custom Form Status Banners**: Configurable status banner messages for form success and error states
- **Form Actions Completed Event**: New `actions-completed` custom event dispatched on form element after all form actions finish
- **Log Download**: Download log files directly from the log analyzer in admin utilities
- **Mailer Duplicate**: Duplicate existing mailer configurations from the admin interface

### Enhanced

- **Form Actions**: Success banner now displays and waits before executing navigation actions
- **Gallery Images**: `data-gallery` attributes are now always included on gallery images
- **Documentation Search**: Improved search functionality in admin documentation
- **Help Tooltips**: Fixed positioning and display issues with help tooltips
- **Sentry Error Filtering**: Improved filtering of non-actionable errors including corrupted installations, unhandled promise rejections, and license timeout errors

### Fixed

- **Keep Me Logged In**: Fixed persistent login (Remember Me) not working correctly
- **Login Redirect**: Fixed redirect behavior after login
- **Logout Redirect**: Fixed redirect on logout
- **Log Downloads**: Fixed log file download functionality
- **Formgrid Headers**: Fixed layout breaking when header text contained more words than grid columns
- **Manual Sort Save**: Fixed saving empty manual sort configurations
- **Page Access Groups**: Fixed `restrictPageAccess` when using only access groups
- **Password Reset Redirect**: Fixed redirect query parameter for password reset flow
- **Inherited Schema Unique**: Fixed unique field feature for inherited schemas
- **Sentry beforeSend**: Fixed crash when `error.name` is undefined in the Sentry JS error filter
- **Import Error Messages**: Fixed collection-not-found error messages not being filtered by Sentry

## [3.1.6] - 2026-01-31

### Added

- **Gallery Caption Templates**: Gallery captions now support Twig templating for fully customizable caption rendering
- **Lightbox Captions**: New option to display captions within the lightbox viewer
- **`cms.log()` Twig Function**: Custom logging directly from within Twig templates
- **`keyBy` and `sum` Collection Filters**: New Twig filters for grouping collections by key and summing numeric values
- **Field `hide` Setting**: New option to hide fields in the admin form while preserving their data
- **PHP API Documentation**: Comprehensive reference for the `TotalCMS` class covering CLI automation scripts, all public methods, and a complete example script

### Enhanced

- **Collection Self-Healing**: Better automatic recovery for corrupted or incomplete collection data
- **JSON Array Properties**: Improved handling of array property types during object creation
- **Sentry JS Filtering**: Better filtering of Froala editor errors and suppression of bad Twig function call errors
- **Filesize Display**: Now uses base-1000 bytes for more intuitive file size reporting
- **Boolean Import**: Now accepts "YES" as a truthy value during data import
- **Blog Legacy Support**: Media field moved to index for blog legacy compatibility
- **Twig Logging**: Enhanced logging throughout the Twig adapter for better debugging

### Fixed

- **Original Image Serving**: Fixed instances where the original image was not served correctly
- **ImageWorks Format**: Fixed image format option not working in ImageWorks presets
- **ImageWorks Upscaling**: Presets no longer scale images up beyond their original dimensions
- **ImageWorks Default Width**: Removed incorrect 600px default width that could affect image output
- **Image Macro Builder**: Fixed empty image options in the macro builder
- **RSS Builder**: Fixed bad date being passed to the RSS feed builder
- **Job Queue Stats**: Fixed job queue statistics display
- **Empty Image Options**: Fixed empty image options causing errors in macro builder

## [3.1.5] - 2026-01-22

### Added

- **Export Object to ZIP**: New functionality to export individual objects to ZIP archives
- **Twig `cms.objectCount()` Function**: New function to get the count of objects in a collection without loading all data
- **Offline License Support**: License validation now works offline with cached license data
- **Nginx No-Cache Header**: Special `X-No-Cache` header support for nginx reverse proxy configurations

### Enhanced

- **Admin Browser Titles**: Standardized browser title format across admin pages
- **Performance Improvements**: Significant caching and performance optimizations for license validation and index building
- **Job Queue Maintenance**: Improved job queue handling and maintenance routines
- **Mailer Collection**: Automatically creates mailer collection if it does not exist
- **INTL Extension Checks**: Better handling and validation of PHP INTL extension availability
- **Deck Requirements**: Made deck require statements more generic for broader compatibility
- **Defensive Error Handling**: Added additional error checks throughout the codebase

### Fixed

- **Styled Text Editor**: Fixed JavaScript error when deleting images with data URLs (e.g., dragged-in SVG images)
- **Code Field Mobile**: Fixed code field hiding incorrectly on mobile devices
- **Trial Expiration Workflow**: Fixed issues with trial expiration handling
- **Index Builder**: Index builder now consistently reads from disk to ensure data accuracy

## [3.1.4] - 2026-01-16

### Added

- **Localization Support**: Comprehensive internationalization for dates, numbers, currencies, and relative time strings
  - New `cms.locale()` and `cms.getLocale()` Twig functions
  - Support for 30+ languages including Arabic, Chinese, Japanese, Korean, and European languages
  - Khmer (Cambodian) locale support
- **Deployment Documentation**: New deployment guide with Git configuration, cache clearing instructions, and CI/CD examples
- **Featured Image Indicator**: Visual indicator for featured images in image fields
- **Color Field Datalist**: Color fields now support datalist for predefined color options

### Enhanced

- **Collection Sorting**: Improved sort with better shuffle support and text-aware key sorting
- **Schema Save**: Automatically cleans up required and index properties on save
- **CLI Cache Support**: CacheManager can now be used in TotalCMS CLI scripts
- **TotalCMS::clearCache()**: Now returns detailed results array for programmatic use
- **Diagnose Tool**: Added pdo_sqlite extension check
- **Sentry Error Filtering**: Now ignores Collection not found errors and license rate limit errors

### Fixed

- **Property Factory**: Fixed handling of array types in property factory
- **Canonical Redirects**: Removed id URL parameter from redirect canonical URLs
- **SVG Styles**: Fixed SVG rendering styles
- **INTL Extension**: Graceful fallback when PHP INTL extension is not installed
- **List Selection**: Fixed click-to-select behavior in lists

## [3.1.3] - 2026-01-07

### Added

- **Deck Item Autogen**: Deck item creation now supports autogen ID patterns from deck schemas
- **Deck Item Validation**: Deck items are now validated against their schema on create/update (same as objects)
- **Twig currentUrl Property**: New `cms.currentUrl` property for getting the current request URI in templates

### Changed

- **RSS Feed Library**: Migrated from mibe/feedwriter to laminas/laminas-feed for PHP 8.4 compatibility (fixes deprecation warnings)

### Fixed

- **API Error Status Codes**: Fixed multiple API actions returning 200 status on errors instead of proper error codes (400/404/500)
- **Form Error Display**: Fixed error messages not displaying in status banner when API returns string errors
- **Deck Item Forms**: Fixed addOnly deck item forms to properly skip ID field when autogen is configured
- **Deck Item Defaults**: Fixed schema default values not being applied to new deck items
- **Date Field Defaults**: Fixed date fields with default value "now" not being applied when value is empty

### Enhanced

- **Sentry Error Filtering**: Added file upload errors and missing PHP extension errors to ignore list

## [3.1.2] - 2026-01-07

### Added

- **Diagnose Tool**: New support diagnostic tool to help troubleshoot installations on servers


## [3.1.1] - 2026-01-06

### Added

- **Dashboard Dev Mode Toggle**: Quick toggle for development mode directly from dashboard
- **Property Field Documentation Links**: Direct links to documentation from property field dialogs
- **Object Form Navigation**: Cmd+click (Ctrl+click on Windows) to open object forms in new tab
- **Edit Object Action**: New edit action for object management in the collection table
- **Recurring Date Filters**: New `recurringMonthDate` Twig filters for recurring event handling
- **Automation Services**: Exposed additional services in TotalCMS for automations:
  - Mailer service for sending emails
  - Logger service for custom logging
  - Deck item saver for deck operations
  - Property incrementer for numeric property operations
- **Property Options Categories**: Extended `propertyOptions` to support Collection and Schema categories

### Enhanced

- **HEIC Image Conversion**: Now uses PHP ImageMagick extension instead of shell commands for improved reliability and compatibility
- **Mobile Form Layouts**: Better responsive layouts for form grids on mobile devices
- **Form Header Responsiveness**: Improved form header behavior on smaller screens
- **Job Queue Statistics**: Enhanced JavaScript for better job stats display
- **Sentry Error Filtering**: Updated ignore rules to reduce noise from user-caused errors

### Fixed

- **Deck Item Forms**: Resolved issues with deck item form handling
- **Deck Property Conflicts**: Fixed conflict when deck schema has same property name as parent schema
- **Form Layout Issues**: Various fixes for form layout rendering
- **Collection Form Styling**: Fixed collection form styles and labels
- **Temporary Files**: Moved away from `tmpfile()` for better server compatibility

### Changed

- **Dashboard**: Temporarily removed recent activity section
- **Test Suite**: Improved test coverage with new unit tests

## [3.1.0] - 2025-12-31

### Added

- **Logout Class Handler**: Elements with `.cms-logout` class now trigger logout redirect via API

### Enhanced

- **Twig Download Functions**: `cms.download()` and `cms.stream()` now accept full object arrays in addition to IDs
- **Schema Property Inheritance**: Inherited schema properties can now be overridden in child schema forms
- **Sentry Error Filtering**: Improved filtering of user-caused errors to reduce noise in error tracking
- **API Request Handling**: Better error handling for undefined fetch responses in JavaScript

### Fixed

- **Firefox Drag and Drop**: Fixed gallery image reordering not working in Firefox
  - Added SortableJS fallback mode for Firefox compatibility
  - Fixed MutationObserver interference during drag operations
  - Fixed order not saving after multiple drag operations
- **Firefox Save Animation**: Fixed success/error checkmark icon spinning instead of scaling in Firefox
- **Clipboard on HTTP**: Added fallback for clipboard copy functionality on non-HTTPS sites
- **Properties Field**: Fixed TypeError when getting values from uninitialized property fields
- **User Profile Permissions**: Users can now always update their own profile regardless of access group
- **Profile Form**: Fixed profile form submission issues
- **Access Group Defaults**: Fixed default access group assignment for users without explicit groups
- **Project Setup**: Fixed project setup utility issues
- **Mailer Settings**: Fixed type casting for SMTP port and timeout settings
- **PHP Namespace**: Fixed namespace declaration for global helper functions

### Changed

- **Encryption Algorithm**: Updated cipher algorithm for improved security

## [3.0.50] - 2025-12-21

### Added

- **Twig Debugger Utility**: New admin utility at `/admin/utils/twig-debugger` for checking Twig syntax errors
  - Shows error line number with surrounding context
  - Supports direct linking via `?filepath=/path/to/file` query parameter
  - Twig error pages now include a link to debug the file directly
- **Auth Collection Auto-Creation**: First admin login automatically creates the auth collection if it doesn't exist
- **ObjectUrlBuilder**: New URL template system for collections supporting Twig-like syntax
  - Template URLs like `/campsites/{{ region }}/{{ county | lower }}/{{ id }}`
  - Supports filters: `slug`, `lower`, `upper`, `trim`, `raw`
  - Auto-appends `{{ id }}` if not present in template
  - Admin UI shows URL template fields used and warnings for empty segments
- **Canonical URL Twig Functions**: New functions for generating absolute URLs
  - `cms.canonicalObjectUrl(collection, object)` - absolute URL for an object
  - `cms.objectUrl(collection, object)` - now supports full object array for templated URLs
  - `cms.objectUrlHasEmptySegments(collection, object)` - check for missing template data
  - `cms.collectionUrlFields(collection)` - get fields used in URL template
- **unique Twig Filter**: New filter to remove duplicate values from arrays
- **Documentation**: New guides for Form Grid Layout and Object Linking

### Enhanced

- **Sitemap & RSS Feeds**: Now use ObjectUrlBuilder for templated URL support
- **Twig Date Handling**: Date filters now default to the timezone configured in settings
- **Collection Table Performance**: Improved loading performance for collection tables
- **Index Builder Memory**: More memory-efficient index building for large collections
- **Job Queue Processing**: Improved verbose output, memory management, and in-progress job handling
- **Import ID Normalization**: IDs are now normalized during import for consistency
- **Warning Styles**: Standardized warning message styling across admin interface

### Fixed

- **PHP 8.5 Compatibility**: Fixed `imagedestroy()` and `curl` deprecation warnings
- **Collection Object Count**: Fixed `totalObjects` count display in collections
- **Collection Performance Warning**: Fixed performance warning appearing incorrectly
- **Pretty URLs Redirect**: Skip `redirectToCanonicalUrl` when pretty URLs are disabled
- **DNS Warning in Preview**: Fixed DNS verification warning appearing in preview mode
- **New Install Caching**: Fixed caching and cleanup issues during new installation setup

### Changed

- **Reserved Schema Collections**: Disabled automatic creation of reserved schema collections on startup

## [3.0.49] - 2025-12-11


### Enhanced

- **Import Performance Optimization**: Job queue automatically enables `queueRebuildOnSave` during import/update/factory jobs
  - Index rebuilds only once per collection after all jobs complete instead of after each object
  - Significantly improves bulk import performance
- **Deck Schema Select**: Schema options in deck field dropdown are now sorted alphabetically

### Fixed

- **Deck Autogen ID**: Fixed identifier autogeneration not working in deck items
  - Autogen like `${title}-${now}` now correctly updates when title field changes
  - Lock condition now checks for existing saved data instead of any value
- **Deck Required Field Validation**: Required fields in deck schemas now properly validate
  - JavaScript validation calls `validate()` on each field inside deck items
  - PHP properly passes `required` attribute to deck fields from schema definition
- **Froala in Deck**: Fixed duplicate Froala editors appearing in styled text and SVG fields inside decks
- **Preview License Validation**: Disabled license API calls in preview environment to prevent rate limiting
- **Cached License Compatibility**: Fixed "property must not be accessed before initialization" errors when license cache contains old data format

## [3.0.48] - 2025-12-11

### Added

- **Documentation Syntax Highlighting**: Code blocks in documentation now have syntax highlighting using highlight.js
  - Supports Twig, JSON, JavaScript, Bash, HTML, PHP, CSS, and Apache configs
  - Copy-to-clipboard button appears on hover for all code blocks
  - Light/dark theme support via `prefers-color-scheme`
- **DNS Verification Status**: License status icon shows warning when domain DNS is not verified
- **Standard Edition Whitelabel Templates**: Select whitelabel templates now available in Standard edition
  - `login-above`, `forgot-password-above`, `reset-password-above`, `download-auth-above`, `admin-welcome`
  - Form options templates for customizing form labels (login, forgot-password, reset-password, download-auth)
- **markdownInline Filter**: New Twig filter for inline markdown processing without wrapper tags

### Enhanced

- **Persistent Login**: Complete overhaul of "Keep Me Logged In" functionality
  - Safe token rotation prevents login loss on cookie failures
  - Direct cookie checking independent of PHP session garbage collection
  - Comprehensive logging for debugging persistent login issues
- **Whitelabel Documentation**: Updated with JSON template approach for form label customization
- **REST API Documentation**: Cleaned up to reflect actual available routes
- **Twig Filters**: `sortCollection` and `filterCollection` now accept null values gracefully


## [3.0.47] - 2025-12-05

### Added

- **Edition-Based Feature Limiting**: Comprehensive edition-level access control system
  - Middleware enforcement for templates, mailers, API keys, and access groups
  - Service-level edition checks throughout the application
  - Twig-level edition checks for template-based restrictions
  - Custom collection visibility based on edition
  - Whitelabel support for Standard edition
  - Edition simulation for testing different access levels
- **prefixSlug Twig Filter**: New filter to add prefixes to URL slugs
- **File Extension Property**: `file.ext` property now available for depot files
- **Watermark Cleanup Service**: New service to manage watermark file cleanup

### Enhanced

- **Depot Field**: Disable add-folder button on new object forms until object is saved
- **Admin Sidebar**: Hide empty sidebar groups when filtering
- **Form Actions**: Edition-based limits on form actions
- **Export Logging**: Improved logging for export operations
- **redirectIfNotFound**: More flexible redirect support
- **Toggle Field**: No longer required in schema definitions
- **Auth Active Field**: Changed to toggle field type
- **Default Collections**: Allow blank saves in default collections
- **License Status Icon**: Only shown to admin users
- **Dashboard**: Moved help content to documentation; fixed whitelabel display

### Fixed

- **Depot on New Objects**: Fixed depot field not working correctly when creating new objects
- **Gallery Macros**: Fixed `first` and `last` gallery macros
- **Number Fields with Autogen**: Fixed autogeneration for number fields and fields with question marks
- **depotDownload Macros**: Fixed issues with depot download macros
- **CSV Deprecations**: Fixed PHP deprecation warnings in CSV handling
- **Profile Picture**: Fixed alignment when licensed
- **Edition Simulation**: Fixed simulation mode in settings
- **Schema/Collection Access**: Fixed access denied handling for schemas and collections by edition

## [3.0.46] - 2025-11-19

### Added

- **Emergency License Cache Clear**: New `/emergency/cache/clear-license` endpoint for clearing license cache during debugging
- **Frontend Cache Control**: `noCacheIfAuthenticated()` method in TotalCMS PHP API to disable browser caching for logged-in users on custom pages
- **Admin Keyboard Shortcuts**: Cmd+P (or Ctrl+P) shortcut to preview objects in admin interface
- **Featured-Only Gallery Display**: New `featuredOnly` option for `cms.gallery()`
  - Grid displays only featured images
  - Lightbox shows all images from gallery
  - Clicking featured image opens lightbox at correct position

### Enhanced

- **Gallery Index**: `data-gallery-index` attribute now uses 1-based indexing for better user experience
- **Admin Caching**: No-cache headers automatically added to all admin routes to prevent stale content

### Fixed

- **Featured Toggle**: Featured button icon now updates immediately when clicked without requiring unhover/rehover

## [3.0.45] - 2025-11-18

### Added

- **Gallery Numeric Index**: Access gallery images by numeric index (1-based)
  - `cms.galleryImage(gallery, 1)` returns the first image
  - `cms.galleryImage(gallery, 3)` returns the third image
  - Works with `galleryPath()`, `galleryAlt()`, and `galleryImageData()`
- **Unique Property Support**: Schema properties can now enforce uniqueness across objects
- **SMTP Tester**: New utility to test SMTP email configuration
- **Deck Item Labels**: Custom labels for deck field items with `deckItemLabel` setting
- **Preview Action**: Object preview action in admin interface

### Enhanced

- **Performance Improvements**:
  - Major image processing performance optimizations
  - Request-level memoization for collection and object fetching
  - Reduced response times from ~2000ms to ~340ms in some cases
- **License Caching**: Improved resilience during license server outages
  - Separated cache refresh interval (24h) from storage TTL (7d)
  - License data preserved when clearing all caches
- **Asset Caching**: Better `/assets` endpoint caching
- **Image Caching**: Improved image cache headers with robots indexing support
- **Form System**:
  - Schema field settings now merge with Twig macro settings
  - Better property defaults when not set in request
  - Less strict field change event handling
  - Schema descriptions no longer required
  - Default to `equal` operator for `filterCollection()`
- **Password Reset**: User information included in password reset emails
- **Image Alt Text**: Improved automatic alt text generation
- **Focal Point Cropping**: Better crop focal point for blog post related images
- **Required Validation**: Enhanced validation for image, file, and gallery fields
- **Relational Options**: Can set to `false` to disable; validates array type
- **Data Organization**: Moved `.bundle` and job queue to `tcms-data` directory

### Fixed

- **Setup Flow**: Fixed login redirect to setup on first load
- **Preview Environment**: Skip setup check when in preview environment
- **License Validation**: Better handling when license server is unavailable
- **Deck Fields**:
  - Fixed deck ID setting form conflicts
  - Fixed form ID conflicts with deck items
- **Auth Settings**: Fixed settings being saved as strings instead of proper types
- **Empty Settings**: Fixed saving empty settings values
- **Single Field Forms**: Fixed ID field showing when no object exists
- **Access Controls**: Fixed access controls for non-default auth collections
- **Required Fields**: Fixed empty indexes when new required field is added
- **Checkbox/Toggle**: Fixed not saving when value is false
- **Custom Emails**: Fixed user name display in custom emails
- **Log Content**: Fixed log content ordering
- **Custom Path Setup**: Fixed custom path configuration in setup
- **Preview Admin Embed**: Fixed admin embed in preview mode

### Removed

- **imageFromData**: Removed deprecated `imageFromData` Twig function


## [3.0.44] - 2025-11-11

### Added

- **Blog Post Layout Template**: Complete ready-to-use blog post template (`layouts/blog-post.twig`)
  - Flexible macro-based template with extensive customization options
  - Related posts feature with smart tag/category matching and scoring algorithm
  - Support for compact mode (image + title) or detailed mode (full content)
  - Dynamic filtering using `filterCollection()` for optimal performance
  - Localization options for customizable text strings
  - Hero image with featured badge support
  - Summary, content, gallery, extra content sections
  - Categories and tags with optional links
  - Media embed support
  - Last updated footer with customizable text
- **Feed Layout Template**: Clean template for news feeds and updates (`layouts/feed.twig`)
- **Grid Templates**: New compact blog grid template (`grid/blog-compact.twig`)
- **Gallery Features**: New `galleryDynamic()` and `galleryLauncher()` Twig functions
- **ImageWorks Enhancements**:
  - Multiline text watermark support
  - Smart text mark scaling for better text rendering
  - Barcode generation improvements
  - QR code and embed improvements
- **Collection Management**:
  - Default code collection for storing code snippets
  - New setting to keep ID when duplicating objects
  - Duplicate/clone object action
  - Sort collections by name option
- **Admin Interface**:
  - Admin welcome template for new user onboarding
  - Sentry dashboard integration
  - Gallery view all styles

### Enhanced

- **Cache Performance**: Optimized cache TTL values for better Redis performance
  - Reserved schemas: 1h → 24h (2300% increase)
  - Object data: 1h → 4h
  - Collections list: 15m → 1h
  - Custom schemas: 2h → 4h
  - Improved cache hit rates from ~32% to 60-75%
- **Object Duplication**: Improved duplicate/clone logic across schemas and collections
  - Enhanced `ObjectCloner` with automatic `onCreate`/`onUpdate` date handling
  - Duplicate action renamed to "clone" for clarity
- **Collection Operations**:
  - Collection save efficiency improvements
  - Collections now sorted alphabetically by name
  - Enhanced word boundary checks for better searching
- **User Experience**:
  - Improved new user setup workflow
  - Better droplet error handling and reporting
  - No save warning in playground mode
  - Hide ID field when using `addOnly` with autogen
- **Dark Mode**: Fixed dark mode styling issues
  - Schema icons now properly styled in dark mode
  - Styled text field dark mode support
- **Form System**:
  - Gallery sizing improvements
  - Better error logging for field validation
  - Login form button styling matches other forms
- **Security**:
  - Default to no public access for new collections
  - Better license validation error handling

### Fixed

- **Deck Fields**: Multiple fixes for deck field handling
  - Fixed default values not appearing in deck fields
  - Fixed property settings (min, max, pattern) not making it into deck field settings
  - Fixed empty deck handling and validation
  - Schema now supports empty array or object with proper validation
- **Form Fields**:
  - Fixed default values overruling falsey actual values (0, false, etc.)
  - Fixed boolean default value handling
  - Fixed autogen ID save functionality
  - Fixed depot folder name input validation (now required)
  - Clear value for image and file fields when deleted
- **Admin Interface**:
  - Fixed recent collections display
  - Fixed simple form buttons styling
  - Fixed settings form saving
  - Fixed simple form validation error display
  - Fixed gallery launcher functionality
- **API & Data**:
  - Fixed backwards compatibility with `totalObjects` in Collections
  - Fixed gallery sizing issue
- **Testing**: Multiple test fixes and improvements for CI/CD pipeline

## [3.0.43] - 2025-10-27

### Added

- **Collection Filtering**: Comprehensive new filter system with 14 filter types
  - **Numeric Range**: `between` - Check if number is between min and max (inclusive)
  - **Calendar Periods**: `thisWeek`, `thisMonth`, `thisYear` - Filter by current time periods
  - **Text Length**: `longerThan`, `shorterThan` - Filter by text character count
  - **Array Counting**: `hasMin`, `hasMax`, `hasCount` - Filter by array item counts
  - **Day of Week**: `isWeekday`, `isWeekend`, `dayOfWeek` - Filter by day of week
  - **Relative Dates**: `todayPlusDays`, `todayMinusDays` - Filter by dates relative to today
- **Collection Metadata**: Enhanced collection statistics and tracking
  - `totalObjects` property automatically calculated on collection save
  - `lastUpdated` timestamp for tracking collection modifications
  - Dashboard now displays recent collections based on activity
- **Versioning**: New `cms.version` Twig variable for version information
  - Can be used as asset cache buster for automatic cache invalidation
- **Collection Form Settings**: Enhanced form configuration options for collections
  - Configure help styles of forms
  - Add new/edit/delete actions to forms

### Enhanced

- **Dashboard Improvements**: Better user experience and data visualization
  - Fixed dashboard statistics display with accurate counts
  - Added recent collections section showing recently modified collections
  - Fixed add button functionality
  - Improved cache information display
  - Fixed grid colors for better visual consistency
- **Data Directory Configuration**: Improved default tcms-data directory logic
  - Better automatic detection and configuration
  - Enhanced path resolution for various deployment scenarios
- **Authentication**: More flexible page acess control
  - If no collection is defined for restricting access, then it will only verify the user is valid.

### Fixed

- **Authentication**: Keep me signed in functionality improvements
  - Multiple iterations and fixes for persistent login reliability
  - Better session management and cookie handling
  - Fixed login for custom auth collections
- **UI Components**: Various interface and display fixes
  - Fixed details content overflow issues
  - Fixed details component inside ImageWorks builder
  - Improved buffer controller handling
- **Form & Field Issues**: Better form handling and validation
  - Fixed ID field comma removal for cleaner identifiers
  - Fixed schema import 404 errors
  - 404 error when trying to load an object that does not exist
- **Cache System**: Settings and cache management fixes
  - Fixed cache settings save bug that could cause configuration issues
  - Improved cache information reporting


## [3.0.41] - 2025-10-23

### New

- **Template Management System**: Complete admin interface for managing Twig templates
  - Full CRUD operations (create, read, update, delete) for templates
  - Support for nested template folders with recursive display
  - Template editing with syntax highlighting
  - Moved template API to JSON formatting for consistency
  - ID field now supports `allowCharacter` setting for custom character restrictions
- **Access Control System**: Comprehensive permission management
  - Access groups with granular permissions for collections, schemas, and templates
  - Public/private collection access controls
  - Collection metadata access controls
  - Access control middleware refactoring for better security
  - `accessGroupOptions` field setting for restricting options by access group
  - `protectedByCollection` setting for file and depot fields
  - Admin-only access to access groups and API keys management
- **Settings Architecture**: Settings now save to tcms-data for better portability
  - Settings refactored to store in tcms-data instead of config files
  - Settings form completely redesigned with improved UX
  - Locale setting added for internationalization support
  - Accent color customization in admin interface
  - Fixed Sentry integration enable/disable
- **Schema Inheritance**: Schemas can now inherit properties from parent schemas
  - Inheritance system for schema definitions
  - Improved inherited property handling
  - Collection schemas no longer allow clearValue to prevent accidental deletion
- **API Key Management**: Generate and manage API keys with permissions
  - API key generation and storage in `.system/apikeys.json`
  - API key admin interface with list and creation forms
  - x-api-key header support for API authentication
  - Multicheckbox field for permission selection
  - Copy to clipboard functionality for API keys
  - API key middleware for request validation
- **Password Reset Workflow**: Complete forgot password implementation
  - Forgot password form with email verification
  - Password reset email templates
  - Password reset workflow with secure tokens
  - Processing animations for better UX
- **Mailer Configuration**: SMTP settings and email testing
  - Mailer/SMTP configuration UI in admin
  - Email tester for validating SMTP settings
  - Form mailer action for sending form submissions via email
  - Mailer forms with improved error handling
- **Dark Mode**: Theme switcher for admin interface
  - Complete dark mode theme implementation
  - Dashboard theme switcher
  - Dark mode styles for all admin components
  - Playground dark mode support
  - Image rendering improvements in dark mode
  - List and form styling fixes for dark mode
- **Login Form Macro**: Reusable login form component
  - `cms.form.loginForm()` macro for custom login pages
  - Session-based redirect on login errors
  - Support for custom auth collections
  - Flash message integration
  - Configurable submit label and forgot password link
- **Deck Form**: New deck field type for card-based layouts
  - Initial deck form implementation
  - Deck items automatically sorted after creation
  - Deck form documentation

### Enhcancements

- **Admin Interface Improvements**: Better UX and mobile support
  - Mobile-responsive admin interface with improved navigation
  - Homepage dashboard with quick actions and collection overview
  - Collapsible sidebar groups (default to open)
  - Better form error display and handling
  - Dialog and detail style improvements
  - Gallery drag-and-drop improvements
  - New sortable class for improved drag behavior
- **Whitelabel Support**: Customize Total CMS branding
  - Support for custom admin pages
  - Custom admin logo upload
  - Whitelabel templates for login and error pages
  - Custom templates in `whitelabel/` directory
- **JumpStart Enhancements**: Improved data import/export
  - Streaming export for memory efficiency with large datasets
  - Templates included in JumpStart data
- **Image Support**: HEIC image upload and processing
  - HEIC format support for modern Apple devices
  - Automatic conversion and processing
- **Twig Filters & Functions**: Enhanced template capabilities
  - `markdownInline` filter for inline markdown rendering
  - `download` and `stream` macro fixes for custom collections
- **Property Increment/Decrement API**: Utility endpoints for numeric properties
  - POST `/collections/{collection}/{id}/{property}/increment[/{amount}]`
  - POST `/collections/{collection}/{id}/{property}/decrement[/{amount}]`
  - Respects min/max schema settings
  - Default increment/decrement amount is 1
- **Data Types**: New field types for advanced data structures
  - Code field type with syntax highlighting
  - Array field type for structured data
- **IndexFilter Service**: Advanced filtering for collections
  - Include/exclude options for index fetching
  - Array support for filtering
  - Filters for relational options
  - IndexFilter limits for RSS feeds

### Fixed

- **Forms & Validation**: Improved form handling
  - Simple form submit issues resolved
  - Form error display improvements
  - Form action array support for multiple actions
  - Delete form error handling
  - Save action fixes
  - SVG field saves properly when in code view
  - Profile image removal when not set up
- **Admin Interface**: UI and navigation fixes
  - Dashboard links now relative to /admin
  - Admin utils pages accessibility fixed
  - Fixed /admin 404 routes
  - CodeMirror bracket matching color in dark mode
  - Code view sizing improvements
  - Code autoclose fixes
  - HTML syntax highlighting improvements
  - Twig syntax highlighting inherits from HTML
- **Security & Authentication**: Enhanced security
  - CSRF token fixes in preview mode
  - Middleware organization improved
  - isAdmin fix for auth disabled mode
  - Better API route checking
- **Data Handling**: Object and property fixes
  - Template schema fixes
  - Duplicate schema handling
  - Settings schema fetcher fixes
  - Installation settings form fixes
- **Performance & Optimization**: Better resource handling
  - Emergency cache clear debug output improvements
  - UI icon cleanup and optimization
  - Better accordion animations
  - htaccess improvements to prevent redirect loops
  - Auto-creation of .htaccess in tcms-data for security
  - Increased download max attempts setting
- **Build & Development**: Developer experience improvements
  - Sample nginx configuration included
  - Parsedown dependency patch
  - Various test suite improvements

### Changed

- **API Settings**: API URL now dynamically set
  - API setting no longer in settings form (automatically configured)
  - Removed non-GET requests from collection meta API
- **Sitemap Builder**: Filter option renamed
  - Changed from filter to include for clarity
- **Download Attempts**: Increased default max download attempts
- **Image Settings**: Turned off image max height restriction

## [3.0.40] - 2025-09-30

### Enhanced

- **License System**: Streamlined license validation and display
  - Simplified LicenseData structure reduced from 15+ to 8 essential fields
  - Consistent camelCase throughout API responses and JWT tokens
  - JWT validation moved to dedicated LicenseValidator service
  - License status icon in sidebar with progressive trial urgency indicators
  - Domain-specific license caching for multi-site deployments
  - CLI and auth routes bypass license validation for better developer experience
- **Form Fields**: Enhanced select and list field functionality
  - Select fields now include clear button (×) that appears when value is selected
  - Clear button can be disabled with `clearValue: false` setting
  - Radio fields support `sortOptions` for alphabetical sorting
  - Fixed list field asString + required validation
  - Fixed list field data ordering with relational options
  - Schema select fields properly disable clear button to prevent accidental deletion
- **Session & Cache Management**: Improved isolation and security
  - Fixed session and cache leakage between domains
  - Fixed cookie leak between domains
  - Better session save path handling for cPanel servers
  - Cache license data stored outside devmode restrictions
  - Deep merge support for configuration arrays (with revert and refinement)
- **Logging & Debugging**: Replaced error_log with structured logging
  - All error_log calls replaced with PSR LoggerInterface
  - IndexBuilder now logs failed object loads instead of failing silently
  - CacheManager, TextWatermarkFactory, ImageGenerator use LoggerFactory
  - DeckCompatibilityChecker optional LoggerFactory integration
- **Admin Interface**: UI and UX improvements
  - New Total CMS logo in dashboard
  - License status icon size adjustments
  - Object count moved to collection header with better positioning
  - Performance warning for queue processing on save
  - Dashboard button no-wrap improvements
  - Server checker includes license information
  - Cache manager page performance optimizations

### Added

- **Sitemap Builder**: Filter and exclude capabilities
  - New documentation for sitemap filtering (`sitemap-filtering.md`)
  - Enhanced sitemap generation with filter options
- **Factory & Testing**: Job queue integration
  - Factory data generation uses job queue for better performance
  - Factory form improvements with better queue integration
- **Autogen Enhancements**: Special character handling
  - Improved autogen to handle special characters properly
  - Fixed autogen only replacing first dot occurrence

### Fixed

- **Authentication**: Login and session improvements
  - Keep me signed in refactor for better reliability
  - User download logging
  - Fixed session tmp dir issues
  - Better session path handling for problematic servers
- **Data Integrity**: Object and property handling
  - Fixed getvalue for list to preserve item order
  - Fixed color import issues
  - Duplicate objects now properly increment counters
  - Fixed list data ordering with relational options
- **Configuration**: Bundle and settings improvements
  - Added config validation to bundle check
  - Fixed setting hijack in test environment
  - Improved embedded store handling
- **Testing**: Test suite fixes
  - Multiple test fixes for improved reliability
  - License validation test coverage
  - Session and authentication test improvements

### Changed

- **Configuration System**: Deep merge arrays support (experimental, reverted, then refined)
  - Attempted deep merge for user configuration overrides
  - Reverted due to complexity concerns
  - Settings system remains with traditional override pattern

## [3.0.39] - 2025-08-28

### Enhanced

- **Admin Interface Performance**: Major AdminTable optimizations for large datasets
  - Event delegation reduces memory usage from hundreds to just 2 event listeners per table
  - Added grid initialization guards to prevent multiple executions
  - Dynamic throttling based on dataset size (rowCount/4, max 2000ms, no throttle <400 rows)
  - Event-driven pagination fixes using GridJS state transitions
- **Schema Property Management**: Improved sortable behavior in schema forms
  - Fixed drag-and-drop interference with text selection in Firefox, Chrome, and Safari
  - Long-press detection prevents accidental dialog opening after drag operations
  - Cross-browser compatibility with `forceFallback: true` for consistent drag behavior
- **Cache Management**: Renamed and improved cache interface
  - "Cache Cleaner" renamed to "Cache Manager" throughout admin interface
  - Updated navigation, templates, and documentation references
  - Better reflects comprehensive cache management capabilities

### Fixed
- **Browser Compatibility**: Fixed text selection issues in dialogs across all major browsers
  - Resolved SortableJS interference with form inputs in schema property dialogs
  - Implemented browser-specific workarounds for consistent drag-and-drop behavior
  - Long-press detection prevents unintended dialog triggers after dragging
- **AdminTable Performance**: Eliminated performance bottlenecks in large data grids
  - Fixed multiple grid initialization causing hundreds of redundant event listeners
  - Resolved pagination breaking issue with large datasets through event-based re-rendering
  - GridJS state management improvements for reliable initialization timing
- **Authentication & Session Management**: Enhanced login system reliability
  - Improved session handling and access control
  - Better redirect parameter support for login flows
  - Enhanced super admin access capabilities across auth collections
  - Fixed status banner animation issues

### Added
- **Form Enhancement**: New "addonly" form mode for restricted editing scenarios
- **ImageWorks**: Fixed border handling issues in image processing
- **Testing**: Expanded test coverage for login, session, and authentication workflows

## [3.0.38] - 2025-08-26

### Added
- **NEW**: Radio field type with enhanced grid display support
  - Comprehensive radio field implementation with JavaScript integration
  - Grid-specific radio field rendering and styling
  - Complete documentation for radio field configuration
- **NEW**: Price field type for e-commerce and pricing data
  - Dedicated price field with currency support
  - New currency icons and formatting options
  - Enhanced documentation for price field usage
- **NEW**: Auto-generated ID service for objects
  - `autogen` setting for automatic ID generation on object creation
  - Object creation counters for collections with unique ID generation
  - Better handling of ID fields in deck systems

### Enhanced
- **Testing & Code Quality**: Comprehensive test suite improvements
  - Extensive test coverage for authentication, properties, ImageWorks, and Twig systems
  - PHPStan Level 8 compliance improvements throughout codebase
  - Rector-based code modernization and cleanup
  - Enhanced CI/CD pipeline with improved test reliability
- **Form System**: Major improvements to form handling and validation
  - Fixed schema default values not populating in new object forms
  - Enhanced multi-file upload reliability with improved state management
  - Better form state handling for file upload processes
  - Improved droplet count logic and queue processing
- **Cache System**: APCu integration as primary cache backend
  - APCu cache service with zero-configuration setup
  - Optimized cache priority for single-server deployments
  - Enhanced cache management with detailed statistics
  - Better error handling and cache clearing mechanisms
- **Image Processing**: Enhanced EXIF metadata extraction
  - Native PHP EXIF implementation for PHP 8.4 compatibility
  - Improved camera info and location data extraction
  - Better image metadata processing with automatic alt text population

### Fixed
- **Browser Compatibility**: Safari dialog text selection issues
  - Fixed SortableJS interference with text selection in dialogs
  - Added proper drag handles to prevent unwanted drag behavior
  - Improved dialog interaction and form field accessibility
- **File Uploads**: Multi-file upload reliability improvements
  - Fixed gallery uploads stopping after first file
  - Enhanced Dropzone event handling from "success" to "queuecomplete"
  - Better parallel upload handling with data integrity protection
- **CI/CD**: GitHub Actions test environment fixes
  - Resolved session permission errors in CI environment
  - Fixed readonly class property initialization issues
  - Improved test environment compatibility
- **Code Quality**: PHPCBF and PHPCS configuration alignment
  - Separate PHPCBF configuration to prevent spacing conflicts
  - Better code formatting consistency across development environments
  - Enhanced development workflow with proper linting rules

### Changed
- **Color System**: Migration to enhanced Couleur library fork
  - Custom fork with improved OKLCH hue wraparound calculations
  - Better color manipulation and hex conversion reliability
  - Enhanced color data processing with proper mathematical operations
- **Development Workflow**: Improved build and publishing processes
  - Reduced publishing footprint for better deployment efficiency
  - Enhanced bundle creation and asset management
  - Better development mode handling and cache management

### Developer Notes
- Enhanced test coverage across core systems with focus on reliability
- Rector-based code modernization improving PHP 8+ compatibility
- Comprehensive CI/CD improvements for better development workflow
- Enhanced debugging and error handling throughout the system

## [3.0.36] - 2025-08-11

### Added
- **Gallery System**: Added `class` option to `cms.gallery()` function for custom CSS classes
  - Allows adding custom classes to the gallery wrapper while preserving the default `cms-gallery` class
  - Supports multiple classes via space-separated string (e.g., `class: 'featured-gallery large-gallery'`)
  - Works seamlessly with all existing gallery options (captions, maxVisible, etc.)

### Enhanced
- **Deck System**: Improved default value handling for deck items
  - Fixed default values not being applied when creating new deck items
  - Enhanced `DeckItem` form rendering to properly pass schema defaults to form fields
  - Better integration between deck schemas and form field default value system
- **Data Validation**: Strengthened deck schema compatibility checking
  - Added 'deck' type to incompatible property types to prevent nested deck structures
  - Enhanced PropertyFactory validation with clear error messages for incompatible deck properties
  - Better error handling when deck schemas contain unsupported field types

### Fixed
- **Forms**: Resolved form error display issues
  - Fixed form errors not displaying properly in certain scenarios
  - Improved error feedback for better user experience
- **Imports**: Enhanced Alloy CMS import functionality
  - Improved blog content import with better content processing
  - Enhanced styled text handling during import operations
- **Browser Compatibility**: Fixed HTML datetime input format issues
  - Resolved "value does not conform to required format" console warnings for date fields
  - Added proper format parameter to `DateData::cleanDate()` method for HTML form compatibility
  - Updated `DateField` and `DatetimeField` classes to use browser-compatible formats
- **Documentation**: Fixed broken documentation links

## [3.0.35] - 2025-08-08

### Added
- **NEW**: Deck field system - powerful structured object management
  - Full CRUD operations with dedicated UI for deck items
  - Advanced ID synchronization between deck items and dialog fields
  - Support for numeric IDs (e.g., "1", "123") alongside traditional identifiers
  - Real-time validation with comprehensive error handling
  - JavaScript integration with sorting, duplication, and validation
  - Schema compatibility checking with built-in warnings
- **NEW**: Alloy CMS import system for seamless migration
  - Complete import functionality from Alloy CMS platforms
  - Pre-import data analysis to identify compatible content structures
  - Background job queue processing for large imports
  - Streamlined admin interface for managing import operations
- **NEW**: Enhanced gallery system with semantic HTML5
  - All galleries now use proper `<figure>` and `<figcaption>` elements
  - Optional image captions below thumbnails via `captions` option
  - Better accessibility with semantic HTML structure
  - Enhanced LightGallery integration with proper data attributes

### Enhanced
- **Forms**: Modern layout improvements
  - New `useFormGrid` option for contemporary form layouts
  - Multi-field label support in relational options with configurable separators
  - Enhanced inline form fields with improved styling
  - Better field validation with real-time feedback
- **Development Experience**: Improved developer tools
  - Enhanced development mode with intelligent cache management
  - Fixed Twig playground HTML code view scrolling issues
  - Better error display and debugging capabilities
  - Comprehensive schema categorization system
- **API**: New utility methods and endpoints
  - Enhanced file upload capabilities including URL-based uploads
  - Complete deck management API with CRUD operations
  - Improved utility methods for common development tasks
  - Better error handling across all endpoints

### Fixed
- **Gallery & Media**: Resolved display and functionality issues
  - Fixed LightGallery `data-src` attribute placement for proper lightbox operation
  - Resolved maxVisible feature compatibility with new semantic HTML structure
  - Enhanced "View All" indicator placement within figure elements
  - Improved gallery item structure consistency
- **Deck System**: Comprehensive validation and UI fixes
  - Fixed numeric ID validation to allow flexible naming patterns
  - Resolved deck item ID synchronization issues with autogen fields
  - Fixed deck validation regex to properly handle mixed patterns
  - Enhanced deck item duplication and deletion workflows
- **Form & Field Operations**: Various field-specific improvements
  - Resolved tag field drag-and-drop functionality
  - Fixed form submission issues in import workflows
  - Better field synchronization across complex forms
  - Improved error handling in form validation

### Changed
- **BREAKING**: Gallery HTML structure now always uses `<figure>` elements
  - May require CSS updates for custom gallery styling
  - Improved semantic structure benefits accessibility and SEO
- **Deck Validation**: More permissive numeric ID validation
  - Now allows mixed patterns like "123feature" for greater flexibility
  - Maintains backward compatibility while expanding naming options
- **Performance**: Enhanced cache management
  - Better development mode detection and cache handling
  - Improved memory management for large datasets
  - Optimized collection processing and filtering

### Developer Notes
- Updated CLAUDE.md with comprehensive deck system documentation
- Enhanced import system guides with step-by-step migration instructions
- Improved API reference documentation with new endpoints
- Added practical examples for deck usage and gallery integration

## [3.0.34] - 2025-07-26

### Added
- **NEW**: Text watermarking system with custom font support
  - Support for TTF and OTF font files from depot storage
  - Configurable `watermarkFontsDepot` setting (default: 'watermark-fonts')
  - Text size, color, background, padding, and rotation angle support
  - Automatic caching for improved performance
- **NEW**: Enhanced object cloning functionality
  - Objects with `onCreate` date fields now get current timestamp when cloned
  - Objects with `onUpdate` date fields now get current timestamp when cloned
  - Automatic property processing for date field management
- **NEW**: Multi-field relational options documentation
  - Support for combining multiple fields in `relationalOptions` labels
  - Configurable join separators for field combinations
  - Enhanced field-settings.md with comprehensive examples
- **NEW**: File streaming API enhancements
  - Password protection support for streamed files
  - Enhanced download and stream endpoints with better error handling
  - Improved file access controls and security

### Enhanced
- **ImageWorks**: Complete text watermarking integration
  - Centralized Roboto font management in `resources/fonts/`
  - Custom font loading from depot with fallback to default font
  - Improved watermark cache management and clearing
  - Better text positioning and angle handling
- **Color System**: Fixed OKLCH color manipulation
  - Proper hue wraparound (360° cycling) for color adjustments
  - Fixed hex color conversion issues with ColorFactory library
  - Enhanced color math operations for design system variables
- **Forms**: Improved select options flexibility
  - Better depot file handling in select dropdowns
  - Enhanced form field rendering with updated icons
- **Documentation**: Comprehensive ImageWorks parameter documentation
  - Complete marktext options reference in twig-totalcms.md
  - Organized parameters into logical sections (Basic, Effects, Watermarks)
  - Practical examples for text watermark usage

### Fixed
- Object cloning now properly resets creation and update timestamps
- Text watermark font loading from depot with proper path structure
- Cache API now correctly clears watermark cache files
- Color hue calculations now properly wrap around 360° boundary
- PHPStan compliance improvements for color data processing
- Form field icon references updated (removed icon-url, added icon-font and icon-angle)
- SelectOptions template calls with proper parameter handling
- CMS depot functionality restored with proper adapter calls

### Changed
- Moved FakerImageGD.ttf to resources/fonts/RobotoRegular.ttf for centralized font management
- Enhanced TextWatermarkFactory with comprehensive font support and error handling
- Improved cache clearing integration across all cache services
- Updated blog schema to include proper created/updated field visibility
- Code style improvements and PHPStan Level 8 compliance throughout

## [3.0.32] - 2025-07-12

### Added
- **NEW**: Complete playground system for testing Twig templates with live data
- **NEW**: `{% cmsgrid %}` Twig tag for flexible content grids with helper methods
- **NEW**: JumpStart system for data import/export with factory generation
- New code field type with CodeMirror integration and syntax highlighting
- Copy-to-clipboard functionality for playground snippets
- `mailto` Twig filter for email links
- `htmlencode` filter with encoding options
- `clearcache` Twig variable for cache management
- Emergency cache clearing capabilities
- Grid renderer with date, tags, excerpt, and price helpers
- Factory system for generating test data with Faker
- Export/import functionality for playground snippets

### Changed
- **BREAKING**: `config` variable in Twig templates changed to `cms.env`
- Reorganized Factory, Twig, and Util classes for better structure
- Enhanced Total CMS 1 import functionality with better error handling
- Improved cache clearing mechanisms and OPcache integration
- Better form handling with disabled autosave on edit forms
- Enhanced dashboard with bundled CSS and improved responsiveness
- Autocapitalize disabled on ID, URL, and Email fields for better mobile UX

### Fixed
- Grid list layouts and template rendering
- Line numbers and code gutters in editors
- Collection factory import issues with images and galleries
- Dashboard JavaScript compatibility issues
- 404 security handling and API URL validation
- Cache issues with collection lists
- Form refresh warnings on playground page
- GitHub test compatibility and stacks preview directory handling

## [3.0.31] - 2025-06-27

### Added
- Form grid layout system with dividers and headers for better organization
- Custom form layout CSS class support (`custom-layout`)
- Natural language default date support (e.g., "today", "tomorrow", "next week")
- New Twig date filters for enhanced date formatting
- Comprehensive test suite for SettingsSaver
- Lazy loading for collection table images
- Password manager interference prevention
- Advanced form grid layouts with dividers and headers
- Enhanced form layout customization options

### Changed
- **CRITICAL**: Settings saver now preserves manual configuration in `tcms.php` when saving through admin
- Major cache management system refactor with new `CacheReporter` class
- Enhanced configuration merging with deep merge support for nested settings
- Smart index rebuilding - only rebuilds when objects are saved/updated
- Improved cache TTL management and reporting
- Enhanced styled text editor with improved toolbar
- Updated logger naming conventions
- Improved new installation detection and setup
- Cache system optimizations
- Better cache TTL management

### Fixed
- Settings being completely overwritten when saving through admin interface
- Empty records being cached unnecessarily
- Styled text styles not saving properly
- Duplicate schema issues in Safari browser
- Server checker version information display
- Batch image URL validation
- Styled text styles not saving
- Settings saver improvements

## [3.0.30] - 2025-06-25

### Added
- **Image Batcher**: New bulk image upload system for galleries
- CodeMirror themes with new syntax highlighting options
- Fire Code font for better code readability
- Updated playground theme

### Changed
- Complete CodeMirror refactor for better performance
- Enhanced styled text toolbar functionality
- Improved cache management error handling
- Automatic cache clear after settings changes
- Refactored IndexFetcher with bug fixes

### Fixed
- Styled text image upload issues
- Playground functionality
- Various code style fixes

## [3.0.29] - 2025-06-25

### Added
- **Security Enhancements**
  - Comprehensive CSRF token management with middleware
  - HTMLPurify integration for XSS attack prevention
  - SVG content sanitization
  - File path protection and upload security validation
  - Content Security Policy (CSP) middleware
  - Enhanced encryption cipher class

- **Import/Export Features**
  - Total CMS v1 import functionality
  - Gallery import with alt text support
  - Export collections to ZIP files
  - Improved CSV import with trimming and logging
  - Import warnings for existing objects

- **UI/UX Improvements**
  - Complete playground redesign with autosave
  - CSS Grid-based form layouts
  - Improved schema editing interface
  - Custom collection labels in dashboard
  - Job queue with retry functionality
  - Cache cleaner UI

- **Twig & Templating**
  - Parsedown for markdown processing
  - New Twig filters: phone, svgSymbol, barcode
  - Configurable markdown links (open in new tabs)

### Changed
- **Performance & Caching**
  - Multi-backend Twig caching system (filesystem, OPcache, Redis, Memcached)
  - Complete cache manager refactor
  - Collection filter/sort performance improvements (30-70% faster)
  - Image cache management with statistics
  - OPcache clearing on errors
  - New caching layer for collections/schemas/objects/indexes

- Session management migrated to Odan\Session\PhpSession
- Dashboard pagination size configuration

### Fixed
- AVIF image generation
- Form saving issues
- Job queue refresh problems
- Duplicate fields in schema forms
- Autogeneration when fields don't exist
- Bad links in pretty URL builder
- ColorThief palette generation errors

## Earlier Versions

For release history before version 3.0.29, please refer to the git history or release tags.

---

[3.0.32]: https://github.com/joeworkman/totalcms/compare/3.0.31...HEAD
[3.0.31]: https://github.com/joeworkman/totalcms/compare/3.0.30...3.0.31
[3.0.30]: https://github.com/joeworkman/totalcms/compare/3.0.29...3.0.30
[3.0.29]: https://github.com/joeworkman/totalcms/compare/3.0.28...3.0.29

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
