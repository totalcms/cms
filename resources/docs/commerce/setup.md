---
title: "Set Up Your Store"
description: "Install Commerce, choose a currency, connect a payment provider, and decide who on your team can see orders."
since: "3.7.0"
related:
  - commerce/overview
  - extensions/stripe
  - auth/access-groups
---

# Set Up Your Store

## 1. Turn Commerce on

Open **Settings → Commerce** and switch on **Enable Commerce**, the first setting on the page. Save. Saving installs the store: step 2 says what that makes.

Commerce is off on every site until you do this, so a site that does not sell anything has no store in its admin. While it is off there is no Orders page, no Store block on the dashboard, no product schema, and no cart or checkout.

You can turn it off again. That hides the store and closes the cart and checkout. It takes nothing from a buyer: their download links keep working, and a subscriber can still cancel.

## 2. Install the store

Commerce needs its collections before it can do anything. Switching **Enable Commerce** on and saving makes them for you, so on most sites there is nothing to do here.

The **Store Setup** box at the top of **Settings → Commerce** says whether the store is installed and what is still missing. It has one button:

- **Install the Store** when something is missing. You see it on a site where Commerce was switched on in `config/tcms.php`, because no save ran there.
- **Update the Store** once everything is there. Press it after you update Total CMS: it makes anything a new version added, and brings the emails you have not edited up to date. An update does not do this by itself, and an email you have edited is never changed.

After either, the box lists what was created and what was already there. The command line does the same:

```bash
tcms commerce:install
```

The install adds the `products`, `orders`, `transactions`, `carts`, `discounts` and `subscriptions` collections, and four email templates: `commerce-receipt`, `commerce-payment-failed`, `commerce-account` and `commerce-refund`. It is safe to run again: it adds what is missing and leaves the rest alone.

The four collections the store writes (`orders`, `transactions`, `carts`, `subscriptions`) are created as [SQLite collections](docs/collections/storage-format#the-sqlite-format). Creating one first checks that the data folder can hold a database; if it cannot, the install reports the reason for that collection. A collection of that name that already exists as JSON files is left as it is, and the install says how to convert it.

The button and the command both refuse on a site without the Commerce add-on, and while Commerce is switched off. If the command says the site's domain is not known, the license could not be checked: load any page of the site in a browser and run it again, or set `domain` in `config/tcms.php`. See [`tcms info`](docs/extensions/cli#info).

The install also gives a note when **Receipt Email**, **Failed Payment Email**, **New Account Email** or **Refund Email** in **Settings → Commerce** names a template other than the one it installs. If you did not choose that template, change the setting: the store sends whatever is named there.

## 3. Choose your currency

Open **Settings → Commerce** and set **Store Currency** to a three-letter code such as `USD`, `EUR` or `GBP`.

Choose it before your first order. Every price and every order is in this one currency, and changing it later does not convert what is already there.

## 4. Connect a payment provider

A payment provider is an extension. Enable one, give it its keys, then tick it under **Payment Providers** in **Settings → Commerce**.

The [Stripe extension](docs/extensions/stripe) and the [PayPal extension](docs/extensions/paypal) ship with Total CMS. Each one's page walks through its keys, the webhook and a test purchase. You can offer both.

A buyer can check out once a provider is enabled, has its keys, and is chosen here. Until then your pages can show products, and `cms.commerce.enabled()` is `false`.

## 5. Choose where the buyer pays

**Checkout** in **Settings → Commerce** has two choices:

| Choice | What the buyer sees |
|---|---|
| **On the provider's page** | They leave your site to pay, and come back. The default, and the least to set up. |
| **On this site** | The provider's form is shown inside a page of your site. The provider must support it, and may need another key. |

Either way the provider draws the form and takes the card. See [Cart and Checkout](docs/commerce/cart-and-checkout#paying-on-your-own-page).

## 6. Let your team see orders

Orders hold your buyers' names, addresses and what they paid, so seeing them is a permission of its own.

- A **super admin** sees and does everything.
- Anyone else needs an access group with **Commerce Orders** switched on. Open **Utilities → Access Groups**, edit a group, and tick it under **Dashboard Features**.

With that permission a team member can read orders, mark items as sent, keep notes and resend a receipt. Refunding, canceling and running fulfillment again stay with super admins.

No built-in group has the permission except `admin`. After you add Commerce to a site, grant it to whoever needs it.

## Settings

These are under **Settings → Commerce**.

| Setting | What it does |
|---|---|
| **Enable Commerce** | Turns the store on for this site. Off by default. |
| **Store Currency** | The currency of every price and order, chosen from a list. |
| **Customer Accounts Collection** | The collection customers sign in to, so they can see their orders, chosen from the collections people can sign in to. Empty means guest checkout only. |
| **Create an Account for Guest Buyers** | Puts the paid order of a buyer who was not signed in into an account, and makes the account when there is none. Off by default. See [Accounts for guest buyers](#accounts-for-guest-buyers). |
| **Payment Providers** | The ways a buyer can pay: tick each one to offer. Checkout lists them in the order shown here. |
| **Checkout** | Where the buyer pays: the provider's page, or this site. |
| **First Order Number** | The number your first order gets. Default `1001`. A number is never used twice. |
| **Order Number Prefix** | Shown before an order number, as in `#1001`. |
| **Business Name**, **Business Address**, **Tax ID** | The seller's legal details, for receipts and invoices. All three are optional. See [Business details](#business-details). |
| **Receipt Email** | The mailer template sent when an order is paid. Empty uses `commerce-receipt`. |
| **New Account Email** | The mailer template sent once to a guest buyer whose order made them an account. Empty uses `commerce-account`. |
| **Refund Email** | The mailer template sent to the buyer each time the payment provider confirms a refund. Empty uses `commerce-refund`. See [Refund](docs/commerce/orders#refund). |
| **Collections** | The collection each kind of store record is kept in: products, orders, transactions, carts, subscriptions and discount codes. Each list offers the collections on that record's schema. Most stores change only **Products**, to use a collection on [a product schema of their own](docs/commerce/products#make-a-product-schema-of-your-own). |
| **Order Page** | A Site Builder page that shows an order after payment. Empty uses the built-in page. |
| **Payment Page** | A Site Builder page that holds the payment form when checkout is on this site. Empty uses the built-in page. |
| **Shipping**, **Flat Rate**, **Free Shipping Over**, **Shipping Zones** | What an order is charged for shipping. See [Shipping](docs/commerce/shipping). |
| **Download Link Lifetime**, **Downloads per Purchase** | How long a buyer's download link works, and how many times they may download. See [Digital Delivery](docs/commerce/digital-delivery). |
| **Low Stock At** | A product that counts its stock is running low when this many or fewer are left. The dashboard lists it, and the `stock.low` event fires. Default 5; 0 for no warning before a product sells out. |
| **Tax**, **Tax Worked Out By**, **Tax Shipping**, **Tax Rates** | Whether the store charges tax, and who works it out: you, from your own table of rates, or Stripe Tax. See [Tax](docs/commerce/tax). |
| **Most Lines in a Cart** | Default `100`. |
| **Most of One Item** | The highest quantity of one item. Default `99`. |
| **Highest Price a Buyer Can Enter** | The most a buyer may type for a product that lets them choose the price. Default `10000`, in the store's currency. See [Name Your Price](docs/commerce/name-your-price). |
| **Checkout Attributes** | Extra values checkout may take from the buyer, by name, such as `giftNote`. Anything not named is dropped. |

**Groups a Product May Grant** and **Failed Payment Email** are for [memberships](docs/commerce/memberships) and [subscriptions](docs/commerce/subscriptions).

## Receipts

`tcms commerce:install` adds a mailer template called `commerce-receipt`. It is your receipt unless you choose another under **Receipt Email**. Edit it under **Mailer** like any other template. It is sent once when an order is paid. It comes from your site's name, which is **Site Name** under **Settings → General**. To have replies go to an address of your choice, fill in **Reply-To** on the template. In the template the order is `data`, as in `{{ data.number }}`, and `cms.commerce.storeName()` prints the site's name. The footer under it prints your [business details](#business-details).

Receipts go out through your site's email settings. If email is not set up, no receipt is sent.

### The words of the emails

The four emails the store installs take their sentences from the store's own words, which come in [seven languages](docs/commerce/cart-and-checkout#languages). In a template each one is a `t()` call, in the subject, the preheader, the HTML body and the plain text:

```twig
<h1>{{ t('commerce.mail.receipt.title') }}</h1>
<p>{{ t('commerce.mail.receipt.paid', {store: store|e}) }}</p>
```

An email is written in [the language of its order](docs/commerce/cart-and-checkout#the-language-of-an-order), so a buyer who checked out in German gets a German receipt.

To change a sentence, write your own words in place of the `t()` call. That sentence then reads the same in every language. On a store that sells in more than one, switch your own words on `data.locale`.

A receipt is put in the site's job queue when the order is paid, and the job runner sends it. A site with no job runner takes payments and never sends a receipt, so set one up before you sell: see [Cron URLs](docs/operations/cron-urls). On a local site, run `tcms jobs:process` by hand to send what is waiting.

Set up the second cron job, `tcms automations:process`, in the same place. The store's check on [orders whose payment was never reported](docs/commerce/orders#orders-that-stay-pending) runs on it, every 15 minutes. The dashboard's Needs Attention card tells you when it is missing.

## Business details

A receipt or an invoice names the seller, and the name a business trades under online is often not its legal one. **Settings → Commerce → Business Details** keeps the legal details in one place, for every template to read:

| Setting | What to enter |
|---|---|
| **Business Name** | The legal name of the business. Left empty, the **Organization Name** of [the SEO settings](docs/site-builder/seo) is printed, and the site's name when that is empty too. |
| **Business Address** | The address, typed as lines. It is printed line for line, so type it the way it should appear: two lines or five. Left empty, the address of the SEO settings is printed: the street lines, then the city, region and postal code, then the country. |
| **Tax ID** | Optional. A VAT number, an EIN, an ABN, written the way you write it. Nothing checks it. |

The store still goes by the site's name (**Site Name** under **Settings → General**): that is what a buyer sees in the subject line and as the sender. The business name is for the seller block.

**The receipt.** The business name, and the address when one is set, are in the footer under the receipt. [The email layout](docs/notifications/mailer#the-email-layout) prints them there, on every email the site sends, so the receipt's HTML body has no seller block of its own. The plain-text version ends with the same lines. Neither prints the tax ID: a tax number in every buyer's mailbox is not something every business wants. If yours has to show it, as a store in the EU may, add one line to the end of the template's HTML body under **Mailer**:

```twig
{% if cms.commerce.businessTaxId() %}<p class="note">{{ cms.commerce.businessTaxId()|e }}</p>{% endif %}
```

The footer stops printing the business details in two cases: you wrote your own **Footer** in **Settings → Mailer**, or the receipt is sent without the layout (the layout is switched off, or the template's **Layout** is **None**). Then put them in the template yourself:

```twig
<p>{{ cms.commerce.businessName()|e }}{% for line in cms.commerce.businessAddress() %}<br>{{ line|e }}{% endfor %}</p>
```

**A receipt template that is already installed.** The Commerce emails are your own copies once they are installed, and an update does not touch them. After an update, press **Update the Store** in **Settings → Commerce** (or run `tcms commerce:install`): an email whose HTML body nobody has edited gets the body the new version ships, and the report says which ones it changed. Its subject, preheader and plain text follow, each only where it is still as an earlier version shipped it. An email you have edited is never changed. To bring an edited one up to date by hand, compare it with the file in `resources/commerce/mailers/` of the package.

**On a page of your own**, such as an invoice, read the same three values:

```twig
<address>
	<strong>{{ cms.commerce.businessName()|e }}</strong>
	{% for line in cms.commerce.businessAddress() %}<br>{{ line|e }}{% endfor %}
	{% if cms.commerce.businessTaxId() %}<br>{{ cms.commerce.businessTaxId()|e }}{% endif %}
</address>
```

The values are typed by the store's owner and are printed where Twig does not escape for you, so print them with `|e` in HTML, as above. They are the store's details as they are today: an order does not keep a copy, so an invoice for last year's order shows this year's address.

## Accounts for guest buyers

A buyer who is not signed in gets a receipt with a signed link to their order, and nothing more. They have no page that lists their orders, and what they bought belongs to no account.

Turn on **Create an Account for Guest Buyers** in **Settings → Commerce** to put each of those orders in an account. It needs a **Customer Accounts Collection**. With none chosen, the setting does nothing.

When a guest's order is paid, the store looks for an account with the order's email address in that collection. Capital letters and spaces around the address make no difference.

| The address has | What happens |
|---|---|
| No account | An account is made, and the order is put in it. The buyer is emailed a link to set a password. |
| One active account | The order is put in that account. Nobody is signed in, and no email about the account is sent. |
| An account that is not active | The order stays a guest order. This is an account whose email address was never confirmed, or one you switched off. |
| More than one account | The order stays a guest order. |

An order that stays a guest order is paid and delivered as usual. Its buyer still has the signed link in the receipt.

The account is made when the payment is confirmed, never when checkout starts. A checkout that nobody finishes makes no account.

### The new account

The account gets the buyer's email address, and the name the order was billed to, or the name it ships to. An order that asks for no address has no name, so the account has none until its owner adds one.

It gets the access groups a visitor gets by registering for that collection: the collection's **Registration Groups** and the `publicRegistrationGroup` setting. It never gets the admin group.

It has a password that nobody knows, so nobody can sign in to it yet. The buyer gets there in one of two ways, and both go through their mailbox:

- The link in the new account email. It opens your reset password page, where they choose a password. The link works for 30 days, and stops working once the account has a password of its owner's choosing.
- **Forgot password** on your sign-in page, at any time.

The account is active from the start, also on a collection with **Require Email Verification** on. Only somebody who can read mail sent to the address can get in, and that is what verification proves.

Buying never signs anybody in.

> **Turn on Require Email Verification for the collection first.** Without it, somebody can register with another person's email address and choose the password. That account is active, so the other person's guest orders would be put in it. With verification on, the account is not active until its address is confirmed, and an account that is not active never receives an order.

### The new account email

`tcms commerce:install` adds a mailer template called `commerce-account`. Run the command again on a store that was installed before this setting existed: it adds the template and leaves the rest alone. Edit it under **Mailer**, or choose another template under **New Account Email**.

It is sent once, for the order that made the account. In the template the order is `data`, and `cms.commerce.accountUrl(data)` is the link where the buyer sets a password:

```twig
{% set link = cms.commerce.accountUrl(data) %}
{% if link %}
	<a href="{{ link|e('html_attr') }}">Set your password</a>
{% endif %}
```

The function gives a link only to a mailer, and only for the order that made the account. It gives nothing once the account has a password of its owner's choosing.

Like a receipt, this email is sent by the job runner.

### What a listener sees

The `customer` of the [`order.paid` event](docs/commerce/events-and-extensions) is the account the order was put in, new or old. An extension that delivers something to a customer's account needs no change for guest buyers.

A subscription that a guest buys belongs to the same account, and so does every renewal.

### What it does not change

- A guest still cannot buy a [membership](docs/commerce/memberships). A membership is added to an account, so its buyer signs in first.
- A signed-in customer's order is theirs, whatever email address they type at checkout.
- The checkout form tells a guest that an account will be made. See [Cart and Checkout](docs/commerce/cart-and-checkout#carts-and-accounts).

## Stacks sites

A site built with Stacks sends only listed addresses to Total CMS. Add this rule beside the others in your `.htaccess`, so the cart, checkout and webhook addresses reach it:

```apache
RewriteRule ^commerce/.+$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
```

See [Apache configuration](docs/operations/apache) for the full list.

## One server writes orders

Order numbers and stock are kept in files on your server. Run your store from one server. Two servers that each write their own copy of the data would hand out the same order number twice.
