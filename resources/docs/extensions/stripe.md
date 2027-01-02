---
title: "Stripe Payments (Bundled Extension)"
description: "Take payments in a Total CMS store with Stripe Checkout, on Stripe's page or on your own. Covers keys, the webhook endpoint, test mode and what happens when a payment goes wrong."
since: "3.7.0"
---

# Stripe Payments

The Stripe extension lets a Total CMS store take card payments. The buyer pays on Stripe's own checkout page, or in Stripe's form shown [on your own page](#taking-payment-on-your-own-page). Either way, card numbers never touch your site.

It needs the **Pro edition** and the **Commerce add-on**. A development license and a running trial include both.

## How a payment works

1. The buyer checks out. Total CMS builds the order from your catalog and works out the total. Nothing the browser sends can change a price.
2. Total CMS asks Stripe for a checkout page for exactly that total, and sends the buyer to it.
3. The buyer pays, and Stripe sends them back to your site.
4. Stripe tells your site the payment succeeded, with a signed message called a webhook. **Only then** is the order marked paid.

Step 4 is the one that counts. Coming back to your site in step 3 proves nothing, because anyone can open that address. So the order page says "Confirming your payment…" until Stripe's webhook arrives, usually within a second or two.

## Setup

### 1. Enable the extension

Stripe ships with Total CMS as a bundled extension, disabled by default. Enable it in **Admin → Extensions**, or from the command line:

```bash
tcms extension:enable totalcms/stripe
```

### 2. Add your test keys

Open the extension's settings from **Admin → Extensions**. Leave **Mode** on **Test** and paste your **Test Secret Key**. It starts with `sk_test_` and is in the Stripe dashboard under **Developers → API keys**.

Test keys come from a Stripe **sandbox**, which you open from the account menu at the top of the dashboard. Some accounts have a **Test mode** switch in its place. Either way the keys start with `sk_test_` and `pk_test_`, and nothing you do with them touches your live account or its payments.

### 3. Add the webhook endpoint

In the Stripe dashboard, add a webhook endpoint that points at your site:

```text
https://example.com/commerce/webhook/stripe
```

If Total CMS runs in a subfolder, put the folder first, such as `https://example.com/cms/commerce/webhook/stripe`.

When Stripe asks which **API version** the endpoint uses, choose the latest one. Stripe writes each event in the endpoint's version, and its default is your account's own, which on an older account can be years behind what Total CMS reads. The choice belongs to this endpoint only: it changes nothing else on your account.

Send these events to it:

| Event | What Total CMS does with it |
|---|---|
| `checkout.session.completed` | Marks the order paid |
| `checkout.session.async_payment_succeeded` | Marks the order paid, for a bank payment that clears later |
| `checkout.session.async_payment_failed` | Marks the payment failed |
| `checkout.session.expired` | Cancels an order nobody paid for |
| `charge.refunded` | Records a refund you made in the Stripe dashboard |
| `charge.dispute.created` | Flags the order as disputed |
| `charge.dispute.closed` | Records whether you won or lost the dispute |

Stripe then shows a **signing secret** that starts with `whsec_`. Paste it into **Test Webhook Signing Secret**. Every webhook is checked against it, and one without a good signature is refused.

### 4. Switch Stripe on in your store

Open **Settings → Commerce** and tick **Stripe** under **Payment Providers**. Stripe is offered to buyers once it is ticked there and both test values are filled in.

### 5. Make a test purchase

Add a product to your cart, check out, and pay with one of [Stripe's test cards](https://docs.stripe.com/testing), such as `4242 4242 4242 4242`. The order page should change from "Confirming your payment…" to "Payment received".

If it stays on "Confirming your payment…", the webhook is not reaching your site. Check the endpoint's address and its delivery log in the Stripe dashboard.

### 6. Go live

Add your **Live Secret Key** and a live webhook endpoint with its own **Live Webhook Signing Secret**, then set **Mode** to **Live**. If you take payment on your own page, add the **Live Publishable Key** too. The live endpoint has a different signing secret from the test one.

A key that does not match the mode is ignored. With a live secret key in test mode, or a test secret key in live mode, Stripe is not offered to buyers. This stops a store that says "test" from charging real cards.

## Taking payment on your own page

By default the buyer leaves your site to pay on Stripe's page and comes back. Stripe can show the same form inside your own page instead, so the buyer never leaves.

1. In the extension's settings, add your **Test Publishable Key**. It starts with `pk_test_` and sits beside the secret key in the Stripe dashboard.
2. In **Settings → Commerce**, set **Checkout** to **On this site**.

The buyer now pays on a page of your site. Total CMS has a built-in one. To use your own design, make a Site Builder page, choose it under **Payment Page**, and print the form where you want it:

```twig
<h1>Order {{ order.number }}</h1>
{{ cms.commerce.embed(order, token) }}
{{ cms.assetsBody() }}
```

The page is given `order`, `token` and `embed`. The form needs `cms.assetsBody()` on the page, which loads the script that mounts it.

Four things to know:

- **Stripe needs the publishable key for this.** With **Checkout** set to **On this site** and no publishable key for the mode in use, the buyer pays on Stripe's own page, as if **Checkout** were set to **Provider's page**. The same happens with a key of the wrong mode, such as a live key in test mode.
- **The form is still Stripe's.** Its fields are drawn by Stripe inside a frame from `js.stripe.com`. Your page holds the publishable key and a secret for that one checkout. Your secret key and webhook secret stay on your server.
- **The form shows what is owed, not what is being bought.** It has the ways to pay, the total and the Pay button. The built-in page lists the order above it; on a page of your own, print the order yourself from `order.lines`.
- **The webhook still decides.** The order is marked paid when Stripe's webhook arrives, exactly as with Stripe's own page.

### If your site sends a Content-Security-Policy

Total CMS does not limit where scripts come from. If your server or a template adds a `Content-Security-Policy` header that does, allow Stripe in it:

| Directive | Hosts |
|---|---|
| `script-src` | `https://js.stripe.com` `https://*.js.stripe.com` |
| `frame-src` | `https://js.stripe.com` `https://*.js.stripe.com` `https://hooks.stripe.com` `https://checkout.stripe.com` |
| `connect-src` | `https://api.stripe.com` `https://checkout.stripe.com` |
| `img-src` | `https://*.stripe.com` |

## Matching the form to your site

Stripe's form on your page has no background of its own. Its fields are Stripe's, in a frame your site's styles cannot reach, but its labels and its total sit straight on your page. So the form has to suit the page under it, and three settings see to that:

| Setting | What it does |
|---|---|
| **Checkout Theme** | The look of the form on your page: **Automatic**, **Light**, **Dark**, or **Flat** (light, with flat fields). |
| **Checkout Background** | The color the form sits on. The form's fields take it too. |
| **Checkout Button Color** | The Pay button. |

**Automatic** goes by the **Checkout Background**: a dark color gives Stripe's dark theme, and any other color, or none, gives the light one. A dark site sets a dark **Checkout Background** and needs nothing else.

Choose a theme yourself when the page under the form is one you drew and its color is not the **Checkout Background**: a dark Payment Page of your own, for example, with **Dark** chosen and no color set. The form's fields take the **Checkout Background** only when it suits the theme, since a light theme's dark text could not be read on a dark field.

The form does not follow the buyer's browser: it is light or dark for every buyer.

On Stripe's own page, with **Checkout** set to **Provider's page**, there is no theme. Stripe takes the two colors and picks light or dark text to suit the background. Both colors are empty by default: Stripe's own page then uses the branding of your Stripe account (Stripe dashboard → Settings → Branding), and the form on your page uses Stripe's light look.

The built-in Payment Page is drawn in the **Checkout Background**, so the page and the form are one surface, and so are the pages a buyer sees after it: the order page and the subscription page. With **Dark** chosen and no color, they are drawn in a dark gray of their own. None of them follows the browser's dark mode: with no color and a light theme, they are white. A Payment Page of your own is given the color as `embed.background` (empty for a light form with no color set), to use or not:

```twig
<main style="background: {{ embed.background ?: '#fff' }}">
	{{ cms.commerce.embed(order, token) }}
</main>
```

The fields inside the form stay on a light sheet, whatever the background. That part is Stripe's and cannot be changed from here.

## Testing on a local site

Stripe tells your store that a payment went through by calling its webhook address. It cannot call a site on your own computer, such as one at a `.test` address or on `localhost`. Stripe's own command line tool forwards the events to your site instead, and `tcms stripe:listen` runs that tool for you.

### What you need

- The [Stripe CLI](https://docs.stripe.com/stripe-cli), installed.
- The extension enabled, in **Test** mode, with a **Test Secret Key**: steps 1 and 2 of [Setup](#setup).
- **Stripe** ticked under **Payment Providers**: step 4.

Skip step 3. A local site needs no webhook endpoint in the Stripe dashboard, and you paste no signing secret.

### Start listening

Give the command the address you open the site at, and leave it running:

```bash
tcms stripe:listen --url=https://example.test
```

It does three things:

1. **It starts the Stripe CLI with your site's own test key.** The CLI then hears the same Stripe account the site charges, and not whichever account `stripe login` last chose.
2. **It saves the secret the Stripe CLI signs with** as your **Test Webhook Signing Secret**. Your site believes only events signed with it.
3. **It forwards every event to your site** until you stop it with Ctrl-C. Events arrive in Stripe's current API version, whatever your account's own is.

It works with test keys only, and it never shows a key or a secret.

| Option | What it does |
|---|---|
| `--url=…` | The address of your site, with its folder if Total CMS runs in one, such as `https://example.test/cms`. Without it, the command uses the address the site was last opened at in a browser. A site on `localhost` or an IP address always needs it, and so does any site just after its cache was cleared. |
| `--check` | Sets everything up and reports, without forwarding anything. |
| `--skip-verify` | Does not check the site's certificate. Use it when the Stripe CLI reports a certificate error for your local address. |

### Make a test purchase

1. Add a product to your cart and check out with an email address you can read.
2. Pay with the test card `4242 4242 4242 4242`, any future expiry date, any CVC and any postal code.

When it works:

- **The order page** changes from "Confirming your payment…" to "Payment received", a second or two after you pay.
- **The terminal** shows a line for each event, each ending in `[200]`. The store acts on `checkout.session.completed` and answers the others without using them.
- **The order** is under **Orders** in the admin as **Paid**.
- **The receipt** is sent the next time the job runner runs. On a local site, run `tcms jobs:process` to send it. See [Receipts](docs/commerce/setup#receipts).

To test payment on your own page, set **Checkout** to **On this site** and buy again. See [Taking payment on your own page](#taking-payment-on-your-own-page).

### If something goes wrong

| What you see | What to do |
|---|---|
| The order page stays on "Confirming your payment…" and the terminal shows no event | The command is not running, or it was started before you changed the Test Secret Key. Start it again. |
| Event lines end in `[400]` | The signature did not match. Stop the command and start it again: it saves the right secret each time it starts. |
| The Stripe CLI reports a certificate error | Add `--skip-verify`. |
| "The command line does not know this site's address" | Add `--url` with the address you open the site at. This happens on `localhost`, and on any site after `tcms cache:clear` until it is opened in a browser again. |
| "The Stripe extension is in Live mode" | The command is for test payments. Set **Mode** to **Test**. |
| `tcms` says there are no commands in the `stripe` namespace | The extension is not enabled, or **CLI Commands** is switched off for it under **Admin → Extensions**. |
| The order is paid and no receipt arrives | Run `tcms jobs:process`, and check that the site's email settings are filled in. |

## When a payment does not match

Total CMS compares what Stripe says was paid with the order's total. If the amount or the currency is different, the order is not fulfilled. It is set to **In review**, and Total CMS logs a warning. A super admin then accepts the payment on the order's page, or you refund it at Stripe and the order closes by itself. See [Orders in review](docs/commerce/orders#orders-in-review).

The same happens when a buyer pays for a checkout the store had already given up on, for example an old payment page left open in another tab.

## Stripe Tax

Stripe can work out the tax on each order for you: the exact rate for the buyer's address, added when they pay. In **Settings → Commerce**, turn **Tax** on and set **Tax Worked Out By** to **The payment provider, when it can**. [Tax](docs/commerce/tax#let-stripe-work-out-the-tax) explains how an order is taxed this way.

Stripe Tax is a paid Stripe service, and it is set up in your Stripe account: your head office address under **Tax**, and a registration for each place you collect tax under **Tax → Registrations**. Test mode has its own settings and registrations.

Check it with **Check Tax Setup**, in the **Store Setup** box at the top of **Settings → Commerce**, or from the command line:

```bash
tcms stripe:tax
```

```text
  ✓ Stripe Tax is set up (checked with the test key)
  ✓ Tax is collected in 2 places
  ✓ Settings → Commerce leaves the tax to the payment provider

Ready: Stripe works out the tax on an order paid with Stripe.
```

When something is missing it says what, and the command exits with an error. Until it is fixed a buyer can still pay, but is charged no tax.

For an order that ships, Total CMS gives Stripe the shipping address by creating a customer in your Stripe account with that address. Stripe then taxes the order by where it is going.

## Subscriptions

Stripe can bill the store's [subscriptions](docs/commerce/subscriptions). Stripe holds the schedule and charges the card each period. Total CMS records each payment as an order.

### Add four events to your webhook endpoint

| Event | What Total CMS does with it |
|---|---|
| `invoice.paid` | Makes an order for a renewal payment and marks it paid |
| `invoice.payment_failed` | Shows the subscription as **Payment due** and emails the subscriber once |
| `customer.subscription.updated` | Records a change: paused, resumed, or set to end with the period |
| `customer.subscription.deleted` | Ends the subscription and takes away what it gave |

Add them to the same endpoint as the others, for test mode and for live mode.

### Switch on the customer portal

The **Update your card** button on a subscriber's page opens Stripe's customer portal. In the Stripe dashboard, open **Settings → Billing → Customer portal** and activate it. Without it the button is not shown.

In the portal's settings you choose what a customer may do there. Let them update their payment method. If you let them cancel there too, the store hears about it and the subscription ends the same way.

### Turn off Stripe's failed-payment emails

Total CMS sends its own email when a renewal fails. In **Settings → Billing → Subscriptions and emails**, turn off the emails Stripe sends about failed payments, or your subscribers get two.

How many times Stripe retries a failed card, and what it does when every retry fails, is set on the same page. Choose **cancel the subscription** as the last step, so a subscriber who never pays loses access.

### What it costs

Stripe charges a fee for Stripe Billing on top of its card fee. See Stripe's pricing page for the current rate.

### Test a renewal

A renewal happens a period after the first payment, so to see one in test mode use a Stripe **test clock**: make the subscription with a test customer on a test clock, then advance the clock past the period's end. Card `4000 0000 0000 0341` attaches and then fails when charged, which shows you a failed renewal.

## Refunds and disputes

Refund a payment in the Stripe dashboard, and Stripe tells your site. The order shows as partly or fully refunded, and the refund is added to the order's transactions.

A dispute flags the order so you can respond to it at Stripe. When Stripe closes the dispute, the order goes back to paid if you won, or to refunded if you lost.

## Settings

| Setting | What it is |
|---|---|
| **Mode** | `Test` takes no real money. `Live` charges real cards. |
| **Test Publishable Key** | Starts with `pk_test_`. Needed only to take payment on your own page. |
| **Test Secret Key** | Starts with `sk_test_`. |
| **Test Webhook Signing Secret** | Starts with `whsec_`. From the test webhook endpoint. |
| **Live Publishable Key** | Starts with `pk_live_`. Needed only to take payment on your own page. |
| **Live Secret Key** | Starts with `sk_live_`. A restricted key (`rk_live_`) works if it may write Checkout Sessions and Refunds. For subscriptions it must also write Subscriptions, Coupons and Customer portal sessions, and read Invoices. |
| **Live Webhook Signing Secret** | Starts with `whsec_`. From the live webhook endpoint. |
| **Statement Descriptor Suffix** | Optional. Up to 22 characters added after your Stripe account's name on the buyer's card statement. |
| **Checkout Background** | Optional. The color Stripe's form sits on, the color of the built-in Payment Page, and the background of Stripe's own page. See [Matching the form to your site](#matching-the-form-to-your-site). |
| **Checkout Theme** | The look of Stripe's form on your page: **Automatic** (by the Checkout Background), **Light**, **Dark** or **Flat**. Stripe's own page has no theme. |
| **Checkout Button Color** | Optional. The color of the Pay button, on your page and on Stripe's. |

Your secret keys and webhook secrets are stored on your server and sent only to Stripe. They never appear in a page, a log or an error message. A publishable key is made to be seen: it appears in the page that shows Stripe's form, and can do nothing but show it.

## If your Commerce add-on lapses

Your store stops offering checkout, but Stripe's webhooks are still heard. A payment that was already in progress is still recorded, and so is a later refund or dispute of an old order. Subscriptions keep running at Stripe: renewals are still recorded, and a subscriber can still open their page and cancel.
