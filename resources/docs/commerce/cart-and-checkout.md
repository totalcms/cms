---
title: "Cart and Checkout"
description: "Put an add-to-cart button, a cart and a checkout form on your Total CMS site, and choose whether buyers pay on the provider's page or on yours."
since: "3.7.0"
related:
  - twig/commerce
  - commerce/discounts
  - extensions/stripe
---

# Cart and Checkout

Every part of the storefront is one line of Twig. Each prints plain HTML that you style, and each works without JavaScript.

## The pieces

```twig
{# On a product page #}
{{ cms.cart.addButton(product.id) }}

{# For a product with variants: a choice, a quantity and a button #}
{{ cms.cart.variantPicker(product.id) }}

{# In your header: a button with the count, and the cart it opens #}
{{ cms.cart.toggle() }}
{{ cms.cart.drawer() }}

{# On your cart page #}
{{ cms.cart.page() }}
{{ cms.cart.checkoutForm() }}
```

Your layout must print the site's assets, which most layouts already do:

```twig
{{ cms.assetsHead() }}
...
{{ cms.assetsBody() }}
```

On a site with Commerce these include the cart's own small script and stylesheet. With them, adding to the cart updates the page in place.

### A name-your-price product

For a product that lets the buyer choose the price, `cms.cart.addButton()` and `cms.cart.variantPicker()` print an amount field in place of the quantity. It starts at the product's price, accepts the product's minimum up to the store's highest price, and shows each suggested price as a button that fills it in. There is nothing to call differently.

You can style these classes:

| Class | What it is |
|---|---|
| `commerce-add-amount-field` | The wrapper around the currency and the number field. |
| `commerce-add-currency` | The currency code beside the field. |
| `commerce-add-amounts` | The row of suggested-amount buttons. |
| `commerce-add-amount` | One suggested-amount button. |

See [Name Your Price](docs/commerce/name-your-price).

## The slide-out cart

`cms.cart.drawer()` prints a cart that slides in from the side. Put it once on the page, usually in your layout, and put `cms.cart.toggle()` wherever the cart button belongs.

```twig
{{ cms.cart.toggle({label: 'Bag'}) }}
{{ cms.cart.drawer({side: 'left', title: 'Your bag', checkoutUrl: '/cart'}) }}
```

Point `checkoutUrl` at the page that holds your checkout form. In this example that is the cart page.

```twig
{# On /cart #}
{{ cms.cart.page() }}
{{ cms.cart.checkoutForm() }}
```

| Option | Default | What it does |
|---|---|---|
| `side` | `right` | Which edge it slides from: `right` or `left`. |
| `title` | `Your cart` | The heading. |
| `checkoutUrl` | `/checkout` | Where the Checkout button goes: the page that holds your checkout form. |
| `openOnAdd` | `true` | Open the cart when something is added to it. |
| `class` | | A class of your own on the cart. |

It opens when the buyer adds a product, and closes with its Close button, a click outside it, or the Esc key.

### Styling it

The cart takes its colors from your page. To set them, give it any of these CSS properties:

```css
.cart-drawer {
	--cart-drawer-width: 26rem;
	--cart-drawer-bg: #fffdf8;
	--cart-drawer-color: #1c1c1c;
	--cart-drawer-accent: #b4442c;      /* the Checkout button and the count */
	--cart-drawer-on-accent: #fff;      /* the text on them */
	--cart-drawer-radius: 0.75rem;
}
```

It sets no font, so it uses your site's.

## The mini cart and the cart page

`cms.cart.widget()` prints a small cart you can leave on every page. `cms.cart.page()` prints the full cart, with a quantity and a remove button on every line, and a box for a [discount code](docs/commerce/discounts).

Each reloads itself when the cart changes. You do not have to wire them to the add button.

To build a cart of your own, read it yourself:

```twig
{% for line in cms.cart.lines() %}
	<p>{{ line.qty }} × {{ line.title }}: {{ line.lineTotal|money }}</p>
{% endfor %}
<p>Subtotal: {{ cms.cart.subtotal()|money }}</p>
```

### Styling the cart page and the checkout form

The page they are on is your own Site Builder page. You decide what is on it and where: the cart beside the checkout form, or one above the other.

What `cms.cart.page()` and `cms.cart.checkoutForm()` print comes with a plain layout. The cart is a table that turns into stacked lines where it has little room. The form puts each field on a row, and pairs the short ones (city with region, postal code with country) where there is room. Both use your site's font and text color.

To match your design, set any of these on the page, or on whatever the cart and the form are inside:

```css
.shop {
	--commerce-accent: #b4442c;       /* the pay button */
	--commerce-on-accent: #fff;       /* the text on it */
	--commerce-border: #d9d2c5;       /* field and table lines */
	--commerce-radius: 0.75rem;       /* fields and buttons */
	--commerce-field-bg: #fff;        /* inside a field */
}
```

For anything more, write your own CSS for their classes, such as `.commerce-cart-table`, `.commerce-checkout-field` and `.commerce-checkout-submit`. Every built-in rule is one class deep, so a rule of yours for the same thing wins without `!important`.

## Checkout

`cms.cart.checkoutForm()` prints the form that starts a checkout: the buyer's email, a shipping address if anything in the cart ships, what the order comes to, and how they pay. It prints nothing for an empty cart, or when nobody can pay yet.

### What the order comes to

The form lists the goods, any discount, [shipping](docs/commerce/shipping), [tax](docs/commerce/tax) and the total. Shipping and tax depend on where the order is going, so the form works them out again each time the buyer changes their address or how they pay.

A figure the store does not have yet is said in words, not shown as zero: shipping before there is an address, and tax that the payment provider works out when the buyer pays.

Your own script can ask for the same numbers. Post the form's fields to `/commerce/checkout/quote` with `Accept: application/json`. It makes no order.

When the buyer sends it, Total CMS:

1. reads every price from your catalog, and checks stock and the discount code again;
2. builds the order and its total;
3. asks the payment provider to collect exactly that total.

The buyer is then sent to pay.

### After paying

The buyer comes back to the order's page. It says "Confirming your payment…" until the provider's webhook arrives, usually within a second or two, then shows the order as paid.

The address of that page carries a signed link. Without it, nobody can open the order.

The built-in page shows the order, its downloads, where it ships to and its tracking number once it has one. A buyer whose payment failed is given a link back to their cart.

To use your own design, make a Site Builder page and choose it under **Order Page** in **Settings → Commerce**. The page is given `order`:

```twig
<h1>Thank you. Order #{{ order.number }}</h1>
{% for line in order.lines %}
	<p>{{ line.qty }} × {{ line.title }}</p>
{% endfor %}
<p>Total: {{ order.grandTotal|money(order.currency) }}</p>
```

### Paying on your own page

Set **Checkout** to **On this site** in **Settings → Commerce**, and the provider's form is shown inside a page of your site. The buyer never leaves.

The provider must support it. If it does not, that checkout uses the provider's own page. Stripe supports it once it has [its publishable key](docs/extensions/stripe#taking-payment-on-your-own-page), and uses its own page until then.

Total CMS has a built-in page for the form. To use your own, make a Site Builder page, choose it under **Payment Page**, and print the form where you want it:

```twig
<h1>Order #{{ order.number }}</h1>
{{ cms.commerce.embed(order, token) }}
```

The form is the provider's, and its fields sit in a frame of the provider's. Your page never holds a card number.

Your page's styles do not reach inside that frame, and the form does not follow the browser's dark mode. The built-in page therefore does not follow it either: it takes the color the provider's form sits on, which is white unless the provider has a setting for it. Stripe has two, [**Checkout Background** and **Checkout Theme**](docs/extensions/stripe#matching-the-form-to-your-site). Your own page is given that color as `embed.background`, empty when none is set.

The form's element says the color too, for a form that is swapped into a page already drawn, as the checkout form is when the buyer stays on your page. When a color is set, `.commerce-checkout-embed` has a `data-background` attribute and a `--commerce-checkout-bg` custom property, so one rule covers both places:

```css
.commerce-checkout-embed[data-background] {
	background: var(--commerce-checkout-bg);
	padding: 1rem;
	border-radius: 0.5rem;
}
```

With no color set, neither is printed. Stripe's form is then in its light theme, on whatever your page has under it.

The built-in page lists the order above the form. A provider's form shows what is owed and not always what is being bought, so print the order on a page of your own too.

### The built-in pages

The pay page, the order page, the subscription page and the page shown when a download cannot be given share one look, so a buyer who moves from one to the next stays in one place:

- **Your name or logo** is at the top, linked to your front page. The logo is the **Logo** of the Site SEO settings, or the site's **Icon** when there is none. With neither, the page prints the business name. A logo is drawn on the page's color: on a dark **Checkout Background**, use a logo that shows on it.
- **The colors** are worked out from the one color the payment provider draws its form on: readable text, softer text for dates and sizes, and the lines between rows. None of the pages follows the browser's dark mode.

They are meant to work as they come. For a different design, use a page of your own for the order and the payment form.

On a page of your own, the block that says where the payment stands (`commerce/order-status-poll.twig`) carries the payment status as a class: `commerce-order-pending`, `commerce-order-paid`, `commerce-order-failed`, `commerce-order-expired`, `commerce-order-review`, `commerce-order-partially_refunded`, `commerce-order-refunded` or `commerce-order-disputed`. The block replaces itself each time it asks again, so a script that wants to know listens for HTMX's `htmx:after:swap`.

## Carts and accounts

A visitor's cart is kept with their session. When a customer signs in, their cart is saved to their account, so it is there the next time they sign in, on any device.

Set **Customer Accounts Collection** in **Settings → Commerce** to let customers see their orders:

```twig
{% for order in cms.commerce.orders() %}
	<p>#{{ order.number }}: {{ order.grandTotal|money(order.currency) }}</p>
{% endfor %}
```

A buyer who is not signed in has no such list. To give them one, turn on **Create an Account for Guest Buyers**: their paid order is put in an account, which is made for them when there is none. See [Accounts for guest buyers](docs/commerce/setup#accounts-for-guest-buyers).

With that setting on, the checkout form tells a guest so under the email field: "An account will be created for this email address, so you can find your orders and receipts later." Give the form your own words, in your own language, with `accountNote`:

```twig
{{ cms.cart.checkoutForm({accountNote: 'We will make an account for this address.'}) }}
```

The line is not shown to a signed-in customer, or while the setting is off. Style it with `.commerce-checkout-account-note`.

## Languages

The store's own words come in seven languages: English (US and UK), German, Spanish, Italian, Dutch and Polish. That covers the cart, the checkout form, the built-in pages, the emails the store installs, what a buyer is told when the store refuses something ("Only 2 left in stock."), and the admin's orders and subscriptions pages. In any other language they are in English.

Which language a person reads is decided the way it is for the rest of Total CMS:

- **A buyer** reads the language of **Settings → General → Locale**.
- **On a site in more than one language**, a page that sets its own with [`cms.locale.set()`](docs/twig/locale#set) gets the cart and the checkout form in that language. The pieces of the cart reload themselves after every change, and each reload asks for the language in the page's `<html lang>`, so set that too:

  ```twig
  {{ cms.locale.set(page.data.lang) }}
  <html lang="{{ cms.locale.htmlLang() }}">
  ```

- **After checkout**, a buyer keeps the language they bought in. See [The language of an order](#the-language-of-an-order).
- **Staff** read the admin's orders and subscriptions in the language of their own account, dates included.

The labels you pass as options (`label`, `title`, `accountNote`) are yours and are printed as written. On a site in more than one language, leave them out to get the store's own words, or pass a different one per language.

Three things stay as you wrote them, in any language: your products' names and descriptions, the names of your shipping rates and taxes, and any words you write yourself in one of the store's emails, which are [mailers](docs/commerce/setup#the-words-of-the-emails) of your own.

### The language of an order

An order records the language its buyer checked out in, as a locale (`de_DE`) in its `locale` field. That is the language of the page the checkout form was on: the one the page set with `cms.locale.set()`, or the site's when the page set none. The checkout form sends it by itself. A checkout you post from your own script sends it as `locale` in the body, or in an `X-Locale` header.

Everything the store later shows or sends that buyer about the order is written in that language, whatever the site's own is:

- **The built-in pay, order and subscription pages**, and the page for a download that cannot be given. A buyer who checked out on your German pages reads "Zahlung eingegangen." after paying, on a site whose Locale is English.
- **Your own order or pay page**, when you have set one: the store's words on it (`t()`, `cms.locale.date()`, the widgets) follow the order. Your own text is yours to switch, on `order.locale`.
- **The emails**: the receipt, the refund notice, the new-account email and the failed-payment notice. Each is rendered in the order's language. The emails the store installs take every sentence from the store's own words with `t()`, so they need nothing from you. In an email you have written yourself, `t()` and `cms.locale.date()` follow the order too, and `data.locale` says which language it is:

  ```twig
  {% if data.locale starts with 'de' %}
  	<h1>Vielen Dank für Ihre Bestellung</h1>
  {% else %}
  	<h1>Thank you for your order</h1>
  {% endif %}
  <p>{{ t('commerce.label.total') }}: {{ data.grandTotal|money(data.currency) }} · {{ cms.locale.date(data.created) }}</p>
  ```

A subscription keeps the language of its first order, and every renewal order and receipt after it is written in that language.

The language is recorded as the page gave it, also when it is one the store has no words for (`fr_FR`): the store's own words are then in the site's language, and `order.locale` is still there for your own text. An order placed before orders kept a language has an empty `locale` and is written in the site's language, as before.

## For scripts

Every cart address also answers a script. Send `Accept: application/json` and you get the cart back as JSON.

| Address | What it does |
|---|---|
| `GET /commerce/cart` | The cart |
| `POST /commerce/cart/add` | Add `productId`, with `variantId` and `qty`. For a [name-your-price](docs/commerce/name-your-price) product, send the buyer's `amount` too |
| `POST /commerce/cart/update` | Set a line's `qty` |
| `POST /commerce/cart/remove` | Remove a line |
| `POST /commerce/cart/clear` | Empty the cart |
| `POST /commerce/cart/discount` | Apply a `code` |
| `POST /commerce/checkout` | Start a checkout. Send `locale` (or an `X-Locale` header) to record [the language of the order](#the-language-of-an-order) |

Every `POST` needs the site's CSRF token. A refusal is always the same shape:

```json
{"error": {"code": "out_of_stock", "message": "Only 2 left in stock."}}
```

A script cannot set the price of a fixed-price product. Any `price` or `total` it sends is ignored, and so is an `amount` sent for a product that does not let the buyer choose the price: the catalog price is charged.

### Amounts for a name-your-price product

A product that lets the buyer choose the price takes an `amount`: a plain decimal in the store's currency, such as `15` or `12.50`. These errors are particular to it:

| Code | Status | When | Message |
|---|---|---|---|
| `amount_required` | 422 | The product lets the buyer choose the price and no `amount` was sent. | Enter the amount you want to pay. |
| `amount_invalid` | 422 | The `amount` is not a plain decimal, or is outside the limits. | Enter an amount from {least} to {most}. Or "Enter 0, or an amount from {least} to {most}." when zero is allowed. |
| `subscription_unavailable` | 503 | The line is a subscription and no enabled provider can bill it. For a monthly amount the buyer named, that needs a provider that bills from the amount it is sent. | Subscriptions cannot be bought here right now. |

`{least}` and `{most}` are written for the store's currency. A named price is always quantity 1, and adding it again replaces the amount. The rules are on [Name Your Price](docs/commerce/name-your-price#the-rules-for-an-amount).
