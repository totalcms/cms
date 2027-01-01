---
title: "Mailer"
description: "Create Twig email templates in Total CMS and send them from forms, password resets, automations, PHP, or as a bulk send to every object in a collection."
related:
  - collections/form-settings
  - forms/options
  - auth/password-reset
  - automations/handlers
  - operations/cron-urls
  - auth/access-groups
  - operations/licenses
  - operations/activity
---

# Mailer

The Mailer is Total CMS's email system. You write an email once as a **template** — recipient, subject, and body, all in Twig — and then send it from wherever you need it:

- a **form action**, after someone submits a form
- the **password reset** and **email verification** flows
- an **automation** handler, or its error notification
- your own **PHP** code
- a **bulk send** that mails every object in a collection, one email per object (Pro)

Templates are stored as objects in the reserved `mailer` collection, so they can be exported, imported, duplicated, and synced with `tcms push --mailer` like any other content. Email goes out over SMTP.

## Editions

| Feature | Edition |
|---|---|
| Mailer templates, form actions, and every other single send | Standard and above |
| Bulk Send | Pro and above |

On Lite, mailer form actions are removed from forms, and any attempt to send a template fails with *"Mailer actions require the Standard edition or higher"*. The built-in password reset and verification emails still send on Lite, as long as no template is picked for them in Settings → Auth. If one is picked, those emails fail on Lite, silently, because the auth flows never reveal whether an email went out. Clear the selection to go back to the built-in emails. See [Licenses](docs/operations/licenses) for the full edition matrix.

## Setting up SMTP

Before anything can send, point Total CMS at an SMTP server in **Settings → SMTP**.

| Setting | Key | Default | Notes |
|---|---|---|---|
| SMTP Host | `host` | `127.0.0.1` | Your mail server or provider's SMTP host |
| SMTP Port | `port` | `25` | Usually `587` for TLS or `465` for SSL |
| Encryption | `secure` | TLS | `tls` (STARTTLS), `ssl`, or none |
| SMTP Username / Password | `username`, `password` | — | Authentication is only used when a username is set |
| From Address | `from` | — | The default sender. Templates can override it |
| From Name | `fromName` | — | The default sender name |
| Send Delay (ms) | `sendDelay` | `0` | Milliseconds to wait between bulk emails |
| Max Emails Per Hour | `maxPerHour` | `0` | Bulk emails allowed per hour. `0` is unlimited |
| Max Emails Per Day | `maxPerDay` | `0` | Bulk emails allowed per 24 hours. `0` is unlimited |

You can also set these in `tcms.php` under `$settings['smtp']`, using the keys above. The page's **Default To Address** field isn't used by anything yet.

### Testing the connection

The **Test SMTP Configuration** section at the bottom of the SMTP settings page sends a plain test message to any address you enter. It uses the settings you have **saved**, so save first, then test. A successful test proves the server connection and credentials; it doesn't involve templates, editions, or the whitelist.

Most transactional providers (Postmark, Mailgun, Amazon SES, SendGrid, Fastmail, Google Workspace) offer SMTP credentials. Use them rather than your web host's local mail server — your emails are far more likely to be delivered.

## Mailer settings

**Settings → Mailer** controls who can receive email sent through the public send endpoint and how fast.

| Setting | Key | Default | What it does |
|---|---|---|---|
| Email Domain Whitelist | `whitelist` | *(off)* | A JSON list of allowed recipient domains, e.g. `["@yourcompany.com"]`. When set, a template can only be sent **to** an address at one of them |
| Rate Limit per IP | `ratePerIp` | `10` | Requests one IP address can make to `POST /api/action/mailer` per window (1–1000) |
| Rate Limit per Template | `ratePerTemplate` | `50` | Requests for any one template through that endpoint per window (1–10000) |
| Rate Limit Window (seconds) | `rateWindow` | `300` | The window length (60–3600) |
| Unsubscribe Property | `unsubscribeProperty` | `unsubscribed` | The toggle property that records a [Bulk Send unsubscribe](#unsubscribe-links). Empty turns unsubscribe links off |
| Layout | `layout` | `default` | The [email layout](#the-email-layout) of the site: **Default**, or one of [your own email layouts](#your-own-email-layout) (`email/<id>`) |
| Show the Site Name | `layoutShowName` | `true` | The site's name beside the logo. Switch it off for a logo that already spells the name. Used by the Default layout, and by any layout that reads it |
| Accent Color | `layoutAccent` | `#2563eb` | The color of buttons and of the rule beside a code. Used by the Default layout, and by any layout that reads it |
| Footer | `layoutFooter` | *(business details)* | The small text under every email, one line per line. Empty uses the [business name and address](#logo-color-and-footer). Used by the Default layout, and by any layout that reads it |

These can also be set in `tcms.php` under `$settings['mailer']`.

Each whitelist entry is one domain, matched exactly and without regard to case: `@yourcompany.com` allows `Jane@YourCompany.com` but not `jane@mail.yourcompany.com` — list subdomains separately. The whitelist checks the **To** address only; CC, BCC, and Reply-To are not checked. It applies to every template send, including bulk sends and their override address. It does not apply to the built-in auth emails or the SMTP test, which don't use templates.

The rate limits apply only to the public endpoint described [below](#sending-from-the-api), and they count requests, including ones that fail. The admin **Test Email** button uses the same endpoint, so a burst of testing can hit the limit. The counters are kept in the cache; if no cache backend is available, the limits are not enforced.

## Creating a template

Go to **Mailer** in the admin sidebar and click **+ New Email**. Templates are grouped in the sidebar by **Category**.

| Field | Required | Notes |
|---|---|---|
| Active | | Inactive templates refuse to send |
| Require Bot Protection | | Refuse anonymous sends from the public endpoint that don't carry a form's bot-protection fields. See [Bot protection for form mail](#bot-protection-for-form-mail) |
| Template Name | ✓ | Internal name. The ID is generated from it plus a short unique suffix |
| Category | | Groups templates in the sidebar |
| Description | | What the email is for |
| To Email | ✓ | Recipient address. Twig: `{{ data.email }}` |
| To Name | | Twig: `{{ data.name }}` |
| From Email / From Name | | Leave empty to use the SMTP defaults |
| Reply-To Email | | Twig: `{{ data.email }}` |
| CC Emails / BCC Emails | | One address per line. Each line is rendered with Twig, and empty results are dropped |
| Layout | | The page around the HTML body. **None** sends the body exactly as written. **Site Settings Default** uses [the layout](#the-email-layout) chosen in Settings → Mailer. The rest are [your own email layouts](#your-own-email-layout). A new template starts on Site Settings Default |
| Subject | ✓ | Twig: `New message from {{ data.name }}` |
| Preheader | | The line an inbox shows after the subject. Twig: `Thank you, {{ data.name }}. Your receipt is inside.` [The email layout](#the-email-layout) adds it, hidden, at the start of the email, so a template with the layout **None** has none |
| Body (HTML) | ✓ | The email body, in Twig |
| Body (Plain Text) | | Optional plain-text version for mail clients that don't show HTML |
| Footer Note | | A line of this email's own for under the email, such as why the reader gets it. Twig and HTML, so it can link to where the email is turned off: `You get these because updates are on in <a href="{{ data.profileUrl|e }}">your profile</a>.` Escape a value with `|e`, as in the body. [The email layout](#the-email-layout) prints it above the site's footer lines, so a template with the layout **None** has none |

The template's **ID** is what you reference everywhere else — in form actions, auth settings, automations, and code.

### Template variables

The address, name, subject, and body fields are rendered as Twig templates. From Name can use Twig too; From Email is an email field, so it only accepts a plain address. Active, Template Name, Category, and Description are never rendered. Three variables are available:

- **`data`** — the data the email is about. What it contains depends on where the email was sent from (see below).
- **`user`** — the signed-in user who triggered the send, when there is one.
- **`inky`** — true when [Inky 2](#responsive-layouts-with-inky) builds the email on this site. See [one body for a site with and without Inky](#one-body-for-a-site-with-and-without-inky).

Templates render in the same Twig environment as the rest of your site, so filters and the `cms` global work as usual.

```twig
<h1>New message from {{ data.name }}</h1>
<p>{{ data.message|nl2br }}</p>
<p>Sent {{ "now"|date("F j, Y") }}</p>
```

If a field fails to render — a Twig syntax error, for example — the error is written to `email.log` and the field is sent as its raw template text, so check the log if an email arrives with `{{ }}` in it.

| Sent from | `data` contains | `user` |
|---|---|---|
| Form action | The submitted form's field values | The signed-in user, if any |
| Bulk Send | The full object being mailed | — |
| Password reset | `email`, `name`, `user` (the account), `resetUrl`, `expiryMinutes`, `collection` | — |
| Email verification | `email`, `name`, `verifyUrl`, `expiryMinutes`, `collection` | — |
| Confirm new email | `email` (the new address), `name`, `confirmUrl`, `newEmail`, `currentEmail`, `expiryMinutes`, `collection` | — |
| Email change notice | `email` (the current address), `name`, `cancelUrl`, `newEmail`, `currentEmail`, `expiryMinutes`, `collection` | — |
| Automation error | `automation`, `error` | — |
| Automations / PHP | The array you pass | The array you pass as the fourth argument, if any |

### The email layout

An email layout is the page around an email: what is above, below and behind the words. Put every email in the same one and a receipt, a password reset and a form notification look like they come from the same place. You write only the body.

Total CMS ships one layout, **Default**: the logo and the site's name, a white sheet with the email in it, and a small footer under the sheet. It is one layout among others: [write your own](#your-own-email-layout) in Site Builder and choose it instead.

Which layout an email gets:

- **Settings → Mailer → Layout** is the site's layout. It starts on Default.
- A template's **Layout** field decides for that template: **Site Settings Default** follows the setting above, a named layout uses that one, and **None** sends the body as written.
- Email with no template (the built-in [password reset and verification emails](#password-reset-and-verification-emails), and [mail from an extension](#from-an-extension-or-your-own-php)) follows the site's layout.

![An email in the layout: logo and site name, a white sheet with a title, detail rows and a button, and the footer under it](docs/notifications/images/email-layout.png)

Write the body as a **fragment**: no `<html>`, `<head>` or `<body>` tag, and no styles. Start with an `<h1>`, which is the title of the email.

```twig
<h1>Thank you, {{ data.name|e }}</h1>
<p>We received your message and will reply within one working day.</p>
<p><a class="button" href="{{ data.url|e('html_attr') }}">View your request</a></p>
<p class="note">If you did not send this, you can ignore this email.</p>
```

Headings, paragraphs, links, lists and `<hr>` are styled for you. Four building blocks need a class:

| Block | Markup | Looks like |
|---|---|---|
| Button | `<p><a class="button" href="…">View your order</a></p>` | A solid button in the accent color. Inky's `<button href="…">` is one too; with Inky 2, a `secondary` or `success` one keeps [Inky's color](#the-look-of-inky-components) |
| Detail rows | `<table class="details">` with two cells per row | Label on the left, value on the right, a hairline under each row |
| Total row | `<tr class="total">` in a details table | Bold |
| Code or key | `<p class="code">TCMS-7F2A-91C4</p>` | Monospace on a tint of the accent color, for a license key or a one-time code |
| Note | `<p class="note">This link works for 24 hours.</p>` | Small and muted, for the fine print |

```html
<table class="details">
  <tr><td>Edition</td><td>Pro</td></tr>
  <tr><td>Domain</td><td>example.com</td></tr>
  <tr class="total"><td>Total</td><td>$225.00</td></tr>
</table>
```

A table without the `details` class gets no border and no background. Its cells start with no padding, as in an email Inky builds: set the space in a `style` attribute on the cell, since `cellpadding` does not apply.

Mail apps such as Gmail and Outlook ignore most style sheets, so the layout's styles are written onto each tag when the email is sent. A `<style>` block of your own in the body is applied the same way, and a `style` attribute you write on a tag wins over the layout.

These classes are the same in every layout, so a body does not change when the site changes its layout. Both Default layouts style them, also on a site where Inky 2 builds the email. A class takes the Accent Color and not the [email theme](#the-email-theme), which is only for Inky's components.

#### One body for a site with and without Inky

A body gets the variable `inky`: true when Inky 2 builds the email. Use it to write Inky's component where it is built, so it follows the email theme, and plain HTML everywhere else:

```twig
{% if inky %}
<button href="{{ data.url|e('html_attr') }}">View your request</button>
{% else %}
<p><a class="button" href="{{ data.url|e('html_attr') }}">View your request</a></p>
{% endif %}
<p class="small">If you did not send this, you can ignore this email.</p>
```

Only what differs needs the test. `<p class="small">` is small print in both Default layouts, and headings, paragraphs, links and lists are the same in both. For detail rows, test the opening and the closing tag and share the rows:

```twig
{% if inky %}<data-table>{% else %}<table class="details">{% endif %}
  <tr><td>Edition</td><td class="text-right">Pro</td></tr>
  <tr><td><strong>Total</strong></td><td class="text-right"><strong>$225.00</strong></td></tr>
{% if inky %}</data-table>{% else %}</table>{% endif %}
```

The emails Total CMS ships are written this way: the account emails (password reset, verification, email change) and the Commerce emails. A body with no test is fine too: plain HTML looks the same on both kinds of site.

#### Logo, color and footer

The **logo** is the one your site already has: the **Organization Logo** of [the SEO settings](docs/site-builder/seo), or the site **Icon** when there is no logo. It is shown 36 pixels high. With neither, the site's name stands alone. There is no separate logo to set for email.

**Settings → Mailer → Email Layout** has the rest. The Default layout uses all three, and they are handed to every layout, so one of your own can use them too:

- **Show the Site Name**: the name beside the logo. Switch it off when the logo already spells the name.
- **Accent Color**: the button and the rule beside a code. The button text is dark or white, whichever is easier to read on your color.
- **Footer**: your own lines, one per line. Left empty, the footer is the business name and address on one line. The name is the Business Name of [Settings → Commerce](docs/commerce/setup#business-details), else the Organization Name of [the SEO settings](docs/site-builder/seo), else the site's name. The address is the Business Address of Settings → Commerce, else the address of the SEO settings. The tax ID is never printed. Most countries require a postal address on marketing email, so fill in one of the two before a bulk send.

A [Bulk Send](#bulk-send) email also gets its unsubscribe link in the footer, unless the body already has it.

#### Your own email layout

An email layout is a Twig template in Site Builder, in its own group, **email**, beside layouts, pages, partials and macros. The file is `builder/email/<id>.twig`, in the same place as the rest of the site's templates: `tcms-data/builder/`, or the `builder/` folder at the project root on a site that keeps its templates in git.

**Start from a copy of Default.** In **Site Builder → New Template**, open the actions menu (the three dots at the top of the page) and choose **New email layout**. The form opens with the type set to **Email Layout** and the Default layout's source in the editor. Give it an ID, save it, and change what you like. The copy is yours: an update of Total CMS never touches it. The Default layout itself is not a file of your site and cannot be edited. On a site with [Inky 2](#installing-inky-2) the copy is written with Inky's tags (`container`, `spacer`) and its style block is short, because the page and the text take their look from [the email theme](#the-email-theme). On a site without Inky 2 the copy is plain HTML and holds all of its own CSS. Both look the same.

**Preview** in the template editor shows your layout around a sample email with every building block in it: a title, a link, a button, detail rows with a total, a code, a list, a rule and a note.

**Choose it** in Settings → Mailer → Layout for the whole site, or in the Layout field of one template. Both list a layout by its id written as a name: `order-receipt` is listed as **Order Receipt**. Total CMS keeps its own mail templates under the same folder name, so an id it already uses (`password-reset`, `verify-email`, `confirm-email-change`, `email-change-notice`) cannot be a layout. In `tcms.php` the value is `email/<id>`:

```php
$settings['mailer']['layout'] = 'email/brand';
```

A layout is a whole page: a doctype, `<html>`, a `<head>` with a `<style>` block, and a `<body>` that prints `{{ body }}` where the email goes. This is a complete one:

```twig
<!DOCTYPE html>
<html lang="{{ cms.locale.translatorLocale()|replace({'_': '-'})|e }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ subject|e }}</title>
<style>
body { margin: 0; background: #ffffff; font-family: Helvetica, Arial, sans-serif; color: #1c1917; }
td.column { max-width: 560px; padding: 32px 24px; font-size: 16px; line-height: 1.6; }
h1 { font-size: 26px; margin: 0 0 16px; }
a { color: {{ accent }}; }
a.button { display: inline-block; padding: 12px 22px; background: {{ accent }}; color: {{ accentText }}; text-decoration: none; border-radius: 6px; }
table.details { width: 100%; border-collapse: collapse; }
table.details td { padding: 8px 0; border-bottom: 1px solid #e7e5e4; }
table.details td:last-child { text-align: right; }
table.details tr.total td { font-weight: bold; border-top: 2px solid #1c1917; border-bottom: 0; }
p.code, div.code { font-family: Menlo, Consolas, monospace; padding: 12px 16px; background: {{ accentTint }}; }
p.note, div.note { font-size: 13px; color: #78716c; }
p.footer { font-size: 12px; color: #78716c; }
</style>
</head>
<body>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">
<table role="presentation" cellpadding="0" cellspacing="0"><tr><td class="column">
	{% if logo %}<img src="{{ logo|e('html_attr') }}"{% if logoWidth %} width="{{ logoWidth }}"{% endif %} height="{{ logoHeight }}" alt="{{ siteName|e('html_attr') }}">{% endif %}
	{{ body }}
	<p class="footer">
		{% for line in footer %}{{ line|e }}<br>{% endfor %}
		{% if unsubscribeUrl %}<a href="{{ unsubscribeUrl|e('html_attr') }}">Unsubscribe</a>{% endif %}
	</p>
</td></tr></table>
</td></tr></table>
</body>
</html>
```

The `lang` on the first line is the language of the send: the site's [locale](docs/operations/supported-locales), or the language a queued email names for its reader, as a Commerce receipt does with the language of the order. Both Default layouts set it this way. It tells a screen reader which voice to use and a mail client which language to offer a translation from, so write the language code yourself (`<html lang="en">`) when your emails are written in another language than the site's locale.

A layout is given these variables:

| Variable | What it holds |
|---|---|
| `body` | The email's HTML, already rendered. Print it as it is: `{{ body }}` |
| `subject` | The subject line |
| `preheader` | The line an inbox shows after the subject: the template's **Preheader**, or an empty string |
| `siteName` | The site's name |
| `showName` | **Show the Site Name**, true or false |
| `logo` | The address of the site's logo (a PNG, 72 pixels high, to show at 36), or an empty string |
| `logoWidth` | The width to show the logo at, in pixels, worked out from the size it was uploaded at. `0` when that size is not known (an SVG) |
| `logoHeight` | The height to show the logo at: `36`, or less for a logo so wide that it would pass 220 pixels |
| `accent` | **Accent Color**, as `#rrggbb` |
| `accentText` | Dark or white, whichever reads better on the accent: the text color of a button |
| `accentTint` | The accent, nearly white: a background for a code |
| `footer` | The footer's lines, a list of plain text |
| `footerNote` | This email's own line for under the sheet: the template's **Footer Note**, or an empty string. HTML, to print as it is |
| `unsubscribeUrl` | The unsubscribe address of a [Bulk Send](#bulk-send), or an empty string. Empty too when the body already has the link |

Escape everything but `body` and `footerNote` with `|e`: nothing is escaped for you. `cms` works in a layout as it does in any template.

Both Default layouts print the preheader. In your own layout, print it first in the `<body>`. Where [Inky 2](#responsive-layouts-with-inky) builds the email, its tag hides the line for you:

```twig
{% if preheader %}<preheader>{{ preheader|e }}</preheader>{% endif %}
```

Without Inky 2, hide it yourself:

```twig
{% if preheader %}<div style="display: none; max-height: 0; overflow: hidden; opacity: 0; font-size: 1px; line-height: 1px; mso-hide: all;">{{ preheader|e }}</div>{% endif %}
```

Both Default layouts print the footer note above the site's footer lines. In your own layout, print it where the footer is. It is written by whoever writes the template, as the body is, so it is not escaped:

```twig
{% if footerNote %}<p class="footer">{{ footerNote }}</p>{% endif %}
```

What a layout has to style is what a body is written with:

- The plain tags: `h1`, `h2`, `h3`, `p`, `a`, `ul`, `ol`, `hr` and `img`.
- `a.button`, the button.
- `table.details`, the detail rows, and `tr.total` inside it.
- `p.code` and `div.code`, a code or a license key.
- `p.note` and `div.note`, the fine print, and `small` and `.small`, which the emails Total CMS ships use for it.

Leave a plain `table` unstyled: [Inky](#responsive-layouts-with-inky) lays an email out with tables.

Write the styles in `<style>` blocks. They are written onto each tag when the email is sent. A media query cannot be written onto a tag, so its rules reach only the mail apps that keep a style block. Email is laid out with tables for a reason: Outlook on Windows ignores `max-width`, flexbox and grid.

On a site with [Inky 2](#installing-inky-2), the whole page goes to Inky: your layout with the body in it. So a layout can use Inky's tags too (`container`, `row`, `columns`), and your style rules meet [Inky's own](#the-look-of-inky-components) as the rules of one page do: write a rule for `table.callout` or `table.button` to change how a component looks. Inky's colors and sizes are [the email theme](#the-email-theme), and a `<style type="text/scss">` block in the layout sets them for that layout. Use Inky's tags in a layout only on a site that has Inky 2: without it they are sent as written.

Inky styles the text of your layout as well: every heading, paragraph, link and table cell gets the theme's font, color, size and spacing written onto it. A rule of your own for the same tag wins. Text that only inherits its look does not: a paragraph in a dark cell that takes its white from the cell gets the theme's text color instead. Set the color on the paragraph (`.sheet p { color: #ffffff; }`), or set `$global-font-color` in a Sass block in the layout.

A mail always goes out. When a template names a layout that is no longer in Site Builder, it gets the site's layout. When the site's own layout is gone, or a layout fails to render, the email gets the Default layout. Each case is written to the email log.

#### Emails that keep their own design

Three kinds of email are sent exactly as written:

- A body that is a **full page**: it has a doctype, an `<html>` tag or a `<body>` tag. A template you designed with its own page and styles keeps its look, whatever its Layout says.
- A template with **Layout** set to **None**.
- Mail from PHP that passes `'layout' => false`.

The plain-text body is never changed.

> **Updating from 3.6 or earlier:** your templates are sent as they were, unless they use Inky's tags: see [Responsive layouts with Inky](#responsive-layouts-with-inky). A template saved before 3.7 has no layout, which is **None**. To put one in the layout, open it and set **Layout** to **Site Settings Default**. The body should be a fragment (it starts with a `<p>` or an `<h1>`, not with `<html>`). A template made through the API, the CLI or an import with no `layout` value is None too: send `"layout": "default"` for the site's layout.

#### From an extension or your own PHP

Mail sent with `EmailSender::send()` is put in the site's layout, so an extension writes the same fragment and uses the same classes. In the email array, `'layout' => false` sends a body exactly as written, `'layout' => 'email/brand'` names one of the site's own layouts, `'preheader'` is the line an inbox shows after the subject, `'footerNote'` is a line of HTML for under the sheet, and `'unsubscribeUrl'` puts that link in the footer.

```php
$sender->send([
    'to'       => $address,
    'subject'  => 'Your export is ready',
    'bodyHtml' => '<h1>Your export is ready</h1><p><a class="button" href="' . $url . '">Download it</a></p>',
]);
```

### Responsive layouts with Inky

[Inky](https://get.foundation/emails/docs/inky.html) is a small set of tags for email layouts that hold up across mail clients. On a site with Inky 2 installed, an email is run through it before sending:

```html
<container>
  <row>
    <columns>
      <h1>Hi {{ data.name }}</h1>
      <p>Thanks for signing up.</p>
      <button href="{{ data.url }}">Get started</button>
    </columns>
  </row>
</container>
```

Inky is optional, and Total CMS does not include it. An email is HTML: write a fragment for [the email layout](#the-email-layout), or a full page with your styles inline or in a `<style>` block. Install Inky 2 when you want Inky's tags.

**Without Inky 2, an Inky tag is sent as written.** A mail app does not know `<row>` or `<columns>`, so the columns collapse into running text, and a `<button href="…">` is no link. The email log says so once, and **Utilities → Server Check** names the mailer templates that use Inky tags, under **Email Layout Engine**.

> **Updating from 3.6 or earlier:** Total CMS 3.2 to 3.6 turned Inky's tags into tables itself, with an older Inky. 3.7 does not. Open **Utilities → Server Check** after you update: if it names templates under **Email Layout Engine**, install Inky 2, or rewrite those templates in HTML for the email layout. A template with no Inky tag is sent as before, with one difference you will not see in a mail app: a body that is a fragment is no longer wrapped in `<html>` and `<body>` when its Layout is None.

#### Installing Inky 2

Inky 2 is the current Inky, a native engine that PHP calls through its FFI extension. It needs a Composer install. Add the package to your project:

```bash
composer require "foundation/inky:^2.0@beta"
```

Inky 2 has beta releases only for now, which is why the command names one and why Total CMS does not install the package for you. Total CMS needs `2.0.0-beta.16` or later, and Composer will not install an older one beside it.

Inky 2 also needs PHP to allow FFI:

- **Command line** (the `tcms jobs:process` cron job that sends queued mail): FFI is on by default.
- **Web requests** (a form's mailer action, a test send, the `/cron/jobs` URL): PHP's default is `ffi.enable=preload`, which does not allow it. Set `ffi.enable=true` in `php.ini`, or keep `preload` and point `opcache.preload` at the `preload.php` file in the package, then restart PHP. Many shared hosts have no FFI at all.

**You do not have to get this right for mail to go out.** When Inky 2 is installed but cannot run, the email is sent as HTML, as on a site without it, and the reason is written once to the email log. If Inky 2 fails on one email, that email is sent without Inky's styles, or as written. **Utilities → Server Check** shows what lays out email as **Email Layout Engine**, with a badge: green **Inky 2** when it is at work, gray **HTML only** on a site that has not installed it, and amber **HTML only** when Inky 2 is installed and cannot run (with the reason beside it) or when mailer templates use Inky tags that nothing will read. It reports the PHP that answered the page: the cron job on the command line can differ, so run `tcms check` to see what queued mail gets.

A template written for the Inky of Total CMS 3.6 uses the same tags (`container`, `row`, `columns`, `button`, `spacer`, `callout` and the rest) and needs no change. The HTML Inky 2 writes is not identical. Send yourself a test of each template, and check these if your CSS or markup is unusual:

| | Total CMS 3.6 (Inky 1) | Inky 2 |
|---|---|---|
| A body that is a fragment | Wrapped in `<html><body>` | Left a fragment |
| Components | Tables only | [Inky's own look](#the-look-of-inky-components), written onto the tags |
| Headings, paragraphs, links and cells | As the layout styles them | The look of [the email theme](#the-email-theme), unless a rule of the layout says otherwise |
| A full document's `<!DOCTYPE>` | Dropped | Kept |
| Characters such as é, — and curly quotes | Written as named entities (`&eacute;`, `&mdash;`) | Written as the characters, in UTF-8 |
| Line breaks and spaces between tags | Removed, also between inline elements | Kept, so two links on two lines get a space between them |
| Generated tables | Plain `<table>`, some without `<tbody>` | `role="presentation"` and a `<tbody>` on each, so a rule like `table > tr` no longer matches |
| Container | `<td>` | `<td class="container-inner">` |
| Spacer and expander cells | No extra attributes | `aria-hidden="true"`; a spacer cell holds `&nbsp;` |
| Class order on a column | `first last columns` | `columns first last` |
| `&amp;` in a button's `href` | Kept as `&amp;` | Written as a bare `&` |

Inky 2 also has tags the older Inky did not: `divider`, `alert`, `card`, `blockquote` and `preheader` among them.

#### The look of Inky components

With Inky 2, Total CMS puts the body in its layout first and gives Inky the whole page. Inky makes its tags into tables, gives the page, the text and the components the look of [the email theme](#the-email-theme) (the color of the page, the size of a heading, a callout's border, an alert's color, the grid's gutters) and writes every style onto the tags, your layout's with its own. Where a rule of your layout and one of Inky's match the same tag, yours wins.

- **Color.** Inky's primary color is the **Accent Color** of Settings → Mailer, and a button's text is dark or white, whichever reads on it. The [email theme](#the-email-theme) changes this and every other value of Inky's.
- **Your layout's rules.** A rule in your layout for one of Inky's classes changes that component, as it would on any page. A rule for a plain tag (`p`, `h2`, `a`) changes the text.
- **Phones.** The rules that stack columns on a narrow screen cannot be written onto a tag. They stay in a style block in the head, beside your layout's own media queries. Only the rules for classes the email uses are kept.
- **Dark mode.** Inky has dark colors for a reader in dark mode: the page, the sheet, the text and each component. The Default layout uses them, so a reader in dark mode gets a dark email, in the theme's `$dark-` colors. A layout of your own gets them when it says that it is made for dark mode: with `<meta name="color-scheme" content="light dark">` in its head, as the Default layout has, or with a `prefers-color-scheme` rule of its own. On a layout that stays light, a dark callout on a white sheet would be hard to read. To keep the Default light, copy it and take the two `color-scheme` tags out.

Mail from PHP and the mail Total CMS sends itself (a password reset, a receipt) are built the same way, so on a site with Inky 2 their bodies can use Inky's tags too.

Two kinds of body are not given to Inky with a layout:

- A body that is a **full page**. Its design is yours: Inky makes its tags into tables and adds no styles.
- A fragment sent with **Layout** set to **None**. There is no page around it, so Inky 2 gives its components their look as a part of a mail, with the email theme and without dark mode, and leaves the phone rules in a style block after it. The text is sent as you wrote it: no layout was chosen, so headings and paragraphs get nothing from the theme.

#### The email theme

Inky's look is a set of Sass variables: the color of the page, the width of the email, the size of a heading, the color of a link, the radius of a button, the gutter between columns. The **email theme** sets them for every email that Inky builds in a layout. So the theme is the look of the whole email, and one file changes it for every layout.

Total CMS has a theme of its own, which holds the look of the Default layout. Every other variable keeps Inky's own value:

| Variable | Value |
|---|---|
| `$primary-color` | the **Accent Color** of Settings → Mailer |
| `$body-background` | `#f4f3f1`, the page behind the email |
| `$container-background` | `transparent`: a container is only a width, and the sheet is a card |
| `$card-background`, `$card-border`, `$card-radius` | `#ffffff`, `1px solid #e7e5e4`, `12px`: the sheet |
| `$card-padding`, `$card-margin-bottom` | `38px 40px 34px`, `0` |
| `$global-radius` | `8px`, the corners of a callout, a card and a code box |
| `$global-width` | `600px` |
| `$global-gutter-outer` | `0` |
| `$global-font-color` | `#292524` |
| `$global-line-height` | `1.3`, the line height of a heading |
| `$body-line-height` | `1.6`, the line height of the text |
| `$header-color` | `#1c1917` |
| `$header-font-weight` | `700` |
| `$h1-font-size`, `$h2-font-size`, `$h3-font-size` | `25px`, `18px`, `16px` |
| `$header-margin-bottom` | `12px` |
| `$paragraph-margin-bottom` | `16px` |
| `$small-font-color` | `#78716c`, the footer and any `<small>` or `class="small"` |
| `$divider-border` | `1px solid #e7e5e4`: the line of a `<divider>`, and of a `<hr>`, which Inky builds as one. The space around it is the tag's own: `<divider spacing="12">` |
| `$data-table-padding`, `$data-table-border`, `$data-table-header-background` | `10px 0`, `1px solid #e7e5e4`, `transparent`: the rows of a `<data-table>`, such as the lines of a receipt |
| `$anchor-color` | `#1c1917` |
| `$anchor-text-decoration` | `underline` |
| `$button-color` | dark or white, whichever reads on the accent |
| `$button-radius` | `8px` |
| `$dark-body-background`, `$dark-container-background` | `#0c0a09`, `#1c1917`: the page and the sheet for a reader in dark mode |
| `$dark-font-color`, `$dark-muted-color`, `$dark-link-color` | `#e7e5e4`, `#a8a29e`, `#f5f5f4` |
| `$dark-border-color` | `#44403c` |
| `$button-font-weight` | `600` |
| `$button-padding` | `12px 22px`, and less or more for a tiny, small or large button |

The fonts are Inky's own: the system font of the reader's device for text, and a monospace font for a code box.

A few things in the Default layout have no variable in Inky, so they are rules in the layout: the size of the logo, less padding in the sheet in a narrow window, and the [four classes](#the-email-layout) of a plain HTML body, which take the Accent Color. The markup is all Inky's tags (`<page>`, `<container>`, `<card>`, `<spacer>`), with no table written by hand. The layout that Inky builds has no rule for a mail body: write the body with Inky's components (`<button href>`, `<callout>`, `<code-box>`, `<divider>`, `<row>` and `<columns>`, and `class="small"` for small print), and the theme is their look. To change one of those, [make a layout of your own](#your-own-email-layout).

##### Your site's own theme

To change the theme, make an email template named `theme` in Site Builder: **New Template → New email theme**. It opens with every variable that Inky has, each on a line that is switched off by two slashes, with the value your email has now. Take the slashes off a line and change its value:

```scss
$body-background: #1c1917;
$card-background: #fdf6e3;
$h1-font-size: 32px;
$anchor-color: {{ accent }};
$button-radius: 2px;
```

That is a dark page, a cream sheet, a larger title, links in the Accent Color and a nearly square button, in every email, with no layout of your own.

- **Switch on only what you change.** A line that is off follows the rest: the border of a callout follows its background. A line that is on keeps the value written on it.
- **The file is Sass, with no style tag around it.** End every line with a semicolon.
- **The theme reaches an email that has a layout.** An email sent with Layout set to None gets the theme on Inky's components only, and a body that is a full page gets none of it.
- **A value can name `$primary-color` and `$button-color`**, or a variable you set on a line above it. Sass in an email cannot read Inky's other variables, so `$callout-background: $light-gray;` alone is a mistake. Use `darken()`, `lighten()` and `scale-color()` to work on a color. For `color.adjust()` or `math.floor()`, make `@use "sass:color";` or `@use "sass:math";` the first line of the theme.
- **Keep the name.** Total CMS reads the template named `theme` in the email folder, and no other. It is not an email layout, so the Layout fields do not list it.
- **`$primary-color` is for Inky's components.** The `a.button` of the Default layout is plain HTML, so it takes its color from the Accent Color setting, not from the theme. Change the Accent Color to change both.

##### Values from the CMS in a theme

Twig runs over the theme before Sass reads it. The theme gets `accent` (the Accent Color of Settings → Mailer), `accentText`, `accentTint`, `siteName` and `cms`, so a value can come from anywhere in the CMS.

A number and a color that you keep in the CMS, with a darker shade of the color made by the [color filters](docs/twig/colors):

```scss
{% set brand = cms.data.color('brand') %}
{% if brand %}
$primary-color: {{ brand | hex }};
$button-background-hover: {{ brand | lightness('-10') | hex }};
{% endif %}
$button-radius: {{ cms.data.number('email-button-radius') | default(8) }}px;
```

The **Theme Color** of the [Site SEO settings](docs/site-builder/seo), on a site that has set one:

```scss
{% set brand = cms.seo.data().site.themeColor %}
{% if brand %}$primary-color: {{ brand }};{% endif %}
$button-radius: 4px;
```

- **Write a color as `hex`.** Inky's Sass cannot work with `oklch()`, and few mail clients read it.
- **Say what to use when the value is missing.** `| default(8)` and `{% if brand %}` do that above. Without them a missing number leaves `$button-radius: px;`, which Sass accepts and no mail client reads: the button is square and nothing tells you. A missing color leaves `$primary-color: ;`, which is a mistake in the Sass: your theme is then left out of the email.
- **Twig reads `{{`, `{%` and `{#` before Sass does.** Sass's own `#{...}` is safe unless it comes right after a `{`. Put a space between them.

Site Builder shows the theme on a sample email in the layout your site uses, built by Inky with the Sass as it stands in the editor. The sample has Inky's button, a data table, a code box, a callout and two columns. On a site without Inky 2 the preview says that no email uses the theme.

##### One layout, or one email

A style block with the type `text/scss` sets Inky's variables for the layout or the email it is in:

```html
<style type="text/scss">
$button-radius: 0;
</style>
```

- **In a layout**, put it in the `<head>`, before your own `<style>` block. It wins over the site's theme.
- **In one email**, put it in the template's Body HTML. It wins over the layout's. This holds for a body that is a fragment. A body that is a full page is not given Inky's styles, so a block in it is left out.
- **Several layouts can share one block.** Put it in a partial of Site Builder (`partials/mail-theme.twig`) and write `{% include 'partials/mail-theme.twig' %}` in the head of each layout.
- **Twig works in it**, as in the rest of the layout.

Write the tag as shown, `<style type="text/scss">`, and end every line with a semicolon.

Only Inky 2 reads Sass, and Inky takes it out: no email is sent with Sass in it.

##### A mistake does not stop the email

Inky refuses a whole email for one mistake in its Sass, such as a value left empty. Total CMS then builds the email again with the default theme alone: it goes out with Inky's look and the site's Accent Color, and without what your theme or the block set. The same happens when Twig cannot render your theme. The email log has the error, with the line. You do not have to send an email to find out:

When Inky cannot build an email at all, the email is still sent: in the HTML version of the Default layout, or in your own layout, with the styles written onto the tags by Total CMS and Inky's tags in the body made into plain tables. In the HTML Default, Inky's `<button>` and `<data-table>` keep the look of the layout's own button and details table; other Inky components are plain.

- **Site Builder** shows the theme, and an email layout, as the mail that is sent. The error, or a warning of Inky's, is shown above it.
- The **Preview** of [Bulk Send](#preview) shows the same above the email.

A variable Inky does not have is not an error: Inky ignores it, and newer releases of Inky warn of it. Check the spelling when a value seems to do nothing.

### Testing a template

The **Test Email** section on a template's edit page sends the template for real, using JSON you enter as `data`:

```json
{ "name": "Jane", "email": "jane@example.com", "message": "Hello!" }
```

**Load test data from object** fills the box from an existing object — enter its `collection/id`. The test data is remembered in your browser for each template. Remember that the email goes to whatever **To** renders to, so use your own address in the test data. Test sends go through the same endpoint as form actions, so the whitelist and rate limits apply, and `user` is you. Loading from an object needs read access to its collection.

Attachments are not supported.

## Sending from a form

Add a `mailer` action to a form and the email is sent after the form saves successfully:

```twig
{% set form = cms.form.builder('contact', {
    newActions: [
        { action: 'mailer', mailerId: 'contact-notify' }
    ]
}) %}
{% do form.addField('name') %}
{% do form.addField('email') %}
{% do form.addField('message') %}
{{ form.build() }}
```

Use `newActions` for new objects, `editActions` for edits, and `deleteActions` for deletes. Actions run in order; if an email fails, the remaining actions stop unless the action has `continue: true`. To send it from the admin's own add and edit forms for a collection, put the action in the collection's [form settings](docs/collections/form-settings) — those settings don't apply to forms you build on your site, which need the action in their own options. More on building forms in [Form Builder](docs/forms/builder) and on actions in [Form Options](docs/forms/options).

`data` in the template is the form's field values as submitted, and `user` is the signed-in user, if there is one.

A common pair of templates for a contact form: one to you, and one confirming receipt to the visitor.

```text
contact-notify    To: you@yourcompany.com       Reply To: {{ data.email }}
contact-confirm   To: {{ data.email }}          Subject: Thanks, {{ data.name }}
```

## Password reset and verification emails

Total CMS has built-in emails for password resets and email verification. They use [the email layout](#the-email-layout), so they carry your logo, accent color and footer. To send your own wording or design instead, create a template and select it in **Settings → Auth** as the **Password Reset Email Template** or **Email Verification Template** (`forgotPasswordMailerId` and `verificationMailerId`). Use `{{ data.resetUrl }}` or `{{ data.verifyUrl }}` for the link; the full variable lists are in the [table above](#template-variables) and in [Password Reset](docs/auth/password-reset). The two emails of an [email change](docs/auth/email-changes) work the same way: **Confirm New Email Template** and **Email Change Notice Template** (`emailChangeMailerId` and `emailChangeNoticeMailerId`), with `{{ data.confirmUrl }}` and `{{ data.cancelUrl }}`. Custom auth templates need the Standard edition.

## Sending from automations and PHP

Automation handlers get the Mailer as `$ctx->mailer`:

```php
$ctx->mailer->sendEmail('weekly-digest', ['posts' => $posts->all()]);
```

Each automation can also name an **error mailer**, sent in production when a run fails, with `data.automation` and `data.error`. See [Automation Handlers](docs/automations/handlers).

In your own PHP, `$totalcms->mailer()` returns the same service ([PHP API](docs/apis/php-api)):

```php
$result = $totalcms->mailer()->sendEmail('order-confirmation', [
    'orderId' => 'order-123',
    'email'   => 'customer@example.com',
]);

if (!$result->success) {
    // $result->message and $result->error explain why
}
```

`sendEmail()` also takes two optional arguments: an address to send to instead of the template's **To**, and an array exposed to the template as `user`:

```php
$totalcms->mailer()->sendEmail('welcome', $data, null, ['name' => 'Jane']);
```

## Sending from the API

Form actions send through a public endpoint:

```http
POST /api/action/mailer
Content-Type: application/json

{ "mailerId": "contact-notify", "data": { "name": "Jane", "email": "jane@example.com" } }
```

It returns `{"success": true, "message": "..."}`. It responds with `400` for a missing `mailerId` or malformed `data`, `500` when the send fails, and `429` with a `Retry-After` header when a [rate limit](#mailer-settings) is hit.

> **This endpoint is public by design** — a visitor's browser calls it after submitting your contact form. That means anyone can call it with any template ID and any `data`. If a template's **To**, **CC**, or **BCC** comes from `data` (like `{{ data.email }}`), anyone can use that template to send your email to any address. Keep the recipient fixed for notification templates, keep the rate limits tight, and use the whitelist when a template only ever needs to reach your own domain. Deactivate templates you aren't using.

### Bot protection for form mail

A form's mailer action sends the form's data, so when the form has [bot protection](docs/forms/options#bot-protection) the mail request carries the same honeypot and signed token as the save, and the endpoint checks them. A failed check answers with the usual success and sends nothing; an expired token gets the `422` reload message.

As with the save, a request without the fields is not checked, so a bot can skip the form and post to the endpoint directly. Switch on **Require Bot Protection** on the template to refuse that: the endpoint then sends the template only for a request that passes the check, or for a signed-in visitor. A create or register form whose mailer action uses the template renders the fields by itself, without the `botProtection` option.

Only use it on templates sent from a form's mailer action. An edit form never carries the fields, and a send from your own JavaScript or another site has no token, so an anonymous send of a template that requires bot protection from either is answered as a success and dropped. Sends from PHP, automations, Bulk Send and the auth emails don't go through this endpoint and are never checked.

This is how to let a form email someone whose address the visitor must not see, such as a member's contact form. The visitor sends the member's id; the template's **To** looks the address up on the server, for example `{{ cms.object('members', data.member).email }}`. Nobody can point the template at an address of their own, and Require Bot Protection keeps bots from posting to it directly. Keep the rate limits tight anyway: anyone who loads the form can still send to any member.

## Bulk Send

*Pro edition.* Bulk Send mails a template to every object in a collection — a newsletter to your subscribers, a notice to every member, a reminder to everyone registered for an event. Each object becomes the `data` for one email, so `{{ data.email }}` and `{{ data.name }}` are that object's fields.

Bulk Send appears at the bottom of a template's edit page, once the template has been saved.

### Audience & Send

| Field | What it does |
|---|---|
| Collection | The collection to send to |
| Include Filter / Exclude Filter | [Index filters](docs/apis/index-filter) to narrow the audience, e.g. include `subscribed:true`, exclude `status:bounced` |
| Specific Objects | Pick individual objects instead. When any are picked, the filters are ignored |
| Override To Email | Send every email to this address instead — for proofing (see below) |
| Schedule | Send at a later date and time, in your site's timezone. Leave empty to send on the next queue run |

Click **Queue Bulk Send** and confirm. One email job is queued per object, and the result shows how many were queued. These choices apply to this send only; they aren't saved with the template.

### Preview

Pick an object under **Preview** to see the subject, recipient, and HTML body that object would get, without sending anything. Choose a Collection under Audience & Send first. The preview shows the email as it will arrive: after Inky has run and inside [the email layout](#the-email-layout). It doesn't show CC, BCC, or the plain-text body. When Inky 2 could not build the email as written (a mistake in the [email theme](#the-email-theme)), or built it with a warning, what Inky said is shown above the email.

### How sends are processed

Queuing doesn't send anything by itself. Emails go out as the job queue runs, from the `tcms jobs:process` cron job, or the `/cron/jobs` URL on hosts without cron (see [Cron URLs](docs/operations/cron-urls)). A site with no job runner set up will queue emails forever.

Each email job:

1. Checks the hourly and daily limits (**Max Emails Per Hour** and **Max Emails Per Day** in SMTP settings). If a limit is reached, the job goes back in the queue for a later run — it isn't failed, and it doesn't use up an attempt. The rest of that run stops too, so other queued jobs, including non-email ones, wait with it.
2. Checks the once-per-object rule below.
3. Skips the object if it has [unsubscribed](#unsubscribe-links) since the send was queued.
4. Waits **Send Delay** milliseconds, if set, to spread emails out.
5. Sends the email. A failed send gets three attempts in all, one per run of `tcms jobs:process` or of the `/cron/jobs` URL. After the third the job stays failed. Once the cause is fixed, [`tcms jobs:retry`](docs/extensions/cli#jobsretry) puts failed jobs back in the queue with three attempts more.

The limits count every bulk email sent, test sends included. Check your email provider's sending limits and set yours below them. Most providers throttle or suspend accounts that exceed their limits.

### Each template is sent to each object once

**A template is delivered to each object only once — ever.** When you queue a bulk send, objects that already received that template are left out, and the result tells you how many: *"Queued 12 emails for sending (40 left out: already received this email)"*. If every object has already received it, nothing is queued and you get an error that says so.

This makes a bulk send safe to repeat. If a send stopped partway, or new subscribers joined since, queuing it again reaches only the objects that were missed.

It also means **a recurring email needs a new template each time.** For a monthly newsletter, **Duplicate** last month's template (from the template's actions menu), edit it, and send the copy. The copy gets a new ID, so everyone receives it (unless **Keep ID on Duplicate Object?** is turned on in Settings → Dashboard — then change the ID yourself).

### Unsubscribe links

Give the recipient collection's schema a toggle named `unsubscribed` (or the name set in **Unsubscribe Property**) and every bulk email to it carries a one-click unsubscribe link:

```json
"unsubscribed": {
	"type": "boolean",
	"field": "toggle",
	"help": "Opted out of bulk email"
}
```

- Each email gets `List-Unsubscribe` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click` headers ([RFC 8058](https://www.rfc-editor.org/rfc/rfc8058)). Gmail and Yahoo require these from bulk senders, and mail apps show them as an **Unsubscribe** button.
- [The email layout](#the-email-layout) puts a visible **Unsubscribe** link in the footer, which most email laws require. An email that is sent without the layout needs the link in its body.
- Templates also get an `{{ unsubscribeUrl }}` variable to put the link where you want it. The footer then leaves its own out:

```twig
<p><a href="{{ unsubscribeUrl }}">Unsubscribe</a> from these emails.</p>
```

- The link opens a page at `/admin/unsubscribe/{token}` that asks the recipient to confirm. Mail scanners open links to check them, so opening the link changes nothing. Confirming, or using the mail app's button, sets the property to `true`.
- Objects with the property set are left out when you queue a send, and the result tells you how many: *"Queued 12 emails for sending (3 unsubscribed)"*. If someone unsubscribes after the send was queued, their email is skipped when its turn comes.
- To subscribe someone again, turn the toggle off in the admin.
- The links are signed with the site key and never expire. They keep working after updates and after `tcms push`/`pull`, which copy the key.
- Test sends to an **Override To** address carry no headers, and their link opens a page that changes nothing, so proofing cannot unsubscribe your recipients. Test sends still go out to recipients who have unsubscribed, because the email goes to you.
- A collection without the property sends as before, with no headers and no `unsubscribeUrl`.
- The page allows 30 requests per IP address per hour (`$settings['rateLimits']['unsubscribe']`; see [Rate Limits](docs/operations/security#rate-limits)).

### Proofing with Override To

To see exactly what your audience will get, fill in **Override To Email** with your own address and queue the send. Every object's email — rendered with that object's data — goes to you instead.

Test sends never count as delivered. When you clear the override and queue the real send, everyone receives it. You can proof as many times as you like, but you get one email per object, and they count toward the hourly and daily limits — for a quick proof of a large audience, pick a few **Specific Objects**.

The override replaces **To** only. If the template has **CC** or **BCC** addresses, they still receive every test email, so clear them while proofing a large audience.

### Send History

**Send History** on the template's edit page lists the template's recent batches:

| Column | Meaning |
|---|---|
| Queued | When the batch was queued |
| Audience | The collection; a **Test** badge and address for override sends; how many objects were left out as already sent |
| Status | *Scheduled*, *In progress*, *Complete*, *Failures*, *Nothing sent*, or *Canceled* |
| Sent / Failed / Skipped | Emails processed so far, counting each object once |
| Pending | Queued emails not yet sent, failed, skipped, or canceled |

The panel shows the 10 most recent batches and refreshes after each queue; click **Refresh** to update it while a batch is sending.

A batch with emails still waiting (*Scheduled* or *In progress*) has a **Cancel** button under its status. It asks first, then removes the emails not sent yet from the queue. Emails already sent stay sent, and the batch shows as *Canceled* with how many were called off. To send to the same audience later, queue the send again: objects that never got the email are still eligible. *Skipped* counts objects that received the email from another batch after this one was queued — two overlapping sends of the same template, for example. A failed email is one that couldn't be sent, or whose object was deleted after the send was queued; `email.log` in your logs folder has the reason.

The history is stored in `tcms-data/.system/bulkmailer`, a SQLite database. Deleting that file erases the send history and resets the hourly and daily counts — and **every object becomes eligible to receive every template again**.

Delivery is tracked by template and object ID. If you send the same template to a second collection, any object whose ID matches one already mailed from the first collection is left out; use a separate template for each collection.

### Bulk Send endpoints

The admin page uses these endpoints. They need the Pro edition and either a signed-in user whose access group has the `mailer` permission, or an API key whose grants include these paths.

| Endpoint | Purpose |
|---|---|
| `POST /api/action/mailer/bulk` | Queue a bulk send. Form fields: `mailerId`, `bulkCollection`, `bulkInclude`, `bulkExclude`, `bulkObjectIds[]`, `bulkOverrideTo`, `bulkscheduledAt` |
| `POST /api/action/mailer/bulk/preview` | Render one object's email: `mailerId`, `bulkPreviewObjectId`, `bulkCollection` |
| `GET /api/action/mailer/bulk/objects` | List a collection's objects for the picker: `bulkCollection`, `bulkInclude`, `bulkExclude` |
| `GET /api/action/mailer/bulk/history` | Recent batches for `mailerId` |
| `POST /api/action/mailer/bulk/cancel` | Cancel the emails of batch `batchId` not sent yet. `mailerId` must be the template the batch was queued from |

These return HTML fragments for the admin UI (except `objects`, which returns JSON), not a stable API. Errors from the endpoint itself also come back as HTML with status 200; only a refused sign-in or permission returns a 401 or 403.

### Bulk sends from an extension

An extension that writes its own email, such as a campaign tool, can send it through Bulk Send without a template. It gets the same queue, schedule, send limits, retries and Send History. `BulkMailerService::queueRenderedSend()` takes the Twig source, the collection the recipients live in, and their object ids:

```php
use TotalCMS\Domain\Mailer\Data\RenderedBulkMessage;

$message = new RenderedBulkMessage(
    sourceId: 'acme/campaigns:spring-2027',
    toTemplate: '{{ contact.email }}',
    toNameTemplate: '{{ contact.name }}',
    subjectTemplate: 'Spring news for {{ contact.name }}',
    bodyHtmlTemplate: $html,
    bodyTextTemplate: $text,
    from: 'news@example.com',             // optional, as are fromName and replyTo
    recipientFilter: SubscribedOnly::class, // optional
    variables: CampaignVariables::class,  // optional
);

// $this->bulkMailer is a BulkMailerService taken in your class's constructor
$result = $this->bulkMailer->queueRenderedSend($message, 'contacts', $contactIds, scheduledAt: '2027-03-01 09:00');
// $result->data: batchId, count, excluded, unsubscribed
```

- **The message is stored once for the batch and rendered for each recipient when its email goes out.** The recipient object is `contact`. A Twig error fails that email; it never sends the raw source.
- `scheduledAt` is in the site's timezone, like the admin's schedule field.
- **`sourceId` takes the place of the template id.** Each object receives a given source once, and Send History for it is `fetchMailerBatches($sourceId)`. It needs a prefix (`vendor/name:…`) so it can never match a template id.
- **`recipientFilter`** names a class implementing `BulkRecipientFilter`. Its `accepts(array $object): bool` runs when each email goes out, so someone who opts out after the send was queued is skipped and logged as *skipped*.
- **`variables`** names a class implementing `BulkVariableProvider`. Its `variables(array $object)` returns `['vars' => [...], 'headers' => [...]]` for that recipient. The variables are added to the template's, and can replace `contact` and `unsubscribeUrl`. The headers replace Bulk Send's [unsubscribe headers](#unsubscribe-links) of the same name, compared without regard to case.
- Both classes are built by the container, so their constructors can take services the same way.
- Pass `overrideTo` to send every email to one address as a test. Test sends skip the dedupe and the recipient filter.
- The Pro edition is required, as for Bulk Send.

`cancelBatch($batchId)` cancels the emails of a batch that have not gone out yet: a scheduled send called off, or the rest of one in progress. It works for template batches too. Emails already sent stay sent, and Send History shows the batch as *Canceled*.

To add headers to a single email, pass `headers` (name ⇒ value) to `EmailSender::send()`, or as the last argument of `sendEmail()`. Headers the mailer writes itself (From, To, Subject and the like), invalid names, and values containing line breaks are dropped and logged.

## Permissions

The **Mailer** page and the Bulk Send endpoints require the `mailer` permission in the user's [access group](docs/auth/access-groups). The built-in Admin and Editor groups have it; Viewer and Default don't. Admins always have access.

Templates are also ordinary objects in the `mailer` collection, so the collection permissions of an access group apply to reading and editing them through the REST API.

## Troubleshooting

**Did an email go out?** The [Activity Log](docs/operations/activity) has a `mailer.sent` row for every email outside a bulk send: who sent it, the template, the subject, the recipient, and the reason when it was not sent. Filter on the `mailer` collection to see one template's emails.

**Nothing arrives, and there's no error.** Check `email.log` first. Then check spam folders, and that the **From** address is one your SMTP provider allows you to send as — many providers reject or silently drop mail from unverified senders.

**The SMTP test works but a template doesn't send.** Check that the template is **Active**, that your edition is Standard or higher, and that the rendered **To** is a valid address that passes the whitelist, if you set one. A `429` means the rate limit was hit. The JSON response's `error` field and `email.log` have the details.

**Bulk emails are queued but never sent.** The job queue isn't running. Set up the `tcms jobs:process` cron job or the `/cron/jobs` URL. The **Job Queue Manager** under Utils shows what’s waiting.

**A bulk send stops partway and resumes later.** Either the hourly or daily limit was reached, or, on the `/cron/jobs` URL, the run used up its time budget. Both pick up again on the next run.

**"Nothing to send: all N matching objects have already received this email."** Each template reaches each object once. Duplicate the template to send the email again.

**An email shows `{{ data.something }}` literally.** The field failed to render. `email.log` has the Twig error.

**Emails go out without encryption.** Set **Encryption** to TLS or SSL in SMTP settings and match the port — `587` for TLS or `465` for SSL.
