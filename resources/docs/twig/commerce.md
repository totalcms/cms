---
title: "Commerce"
description: "Twig reference for a Total CMS store: cms.commerce for products, prices and orders, cms.cart for the cart and checkout, and the money filter."
since: "3.7.0"
related:
  - commerce/cart-and-checkout
  - commerce/products
  - commerce/discounts
---

# Commerce in Twig

Two objects and one filter. `cms.commerce` reads your catalog and orders. `cms.cart` is the visitor's cart. `money` writes an amount for a person.

On a site without Commerce none of these throws: lists are empty, and everything else is `null`, `false` or `''`.

## Amounts are whole numbers

Every amount in a cart or an order is a whole number of the currency's smallest unit: `1999` is $19.99. Print one with the `money` filter:

```twig
{{ 1999|money }}            {# $19.99, in the store's currency #}
{{ 1999|money('EUR') }}     {# €19.99 #}
```

A product's own `price` field is different: it is written as you typed it (`19.99`). Use `cms.commerce.price()` to get what a product costs, ready to print.

## `cms.commerce`

| Function | Returns |
|---|---|
| `enabled()` | `true` when the store can sell: Commerce is on, and a payment provider is ready. |
| `available()` | `true` when the site has Commerce, even before a provider is set up. |
| `currency()` | The store's currency code. |
| `storeName()` | What the store goes by: the site's name, set under **Settings → General**. |
| `businessName()` | The seller's legal name for a receipt or an invoice, from [Business Details](docs/commerce/setup#business-details). Until one is set, the Organization Name of the SEO settings, then the site's name. Print it with `\|e`. |
| `businessAddress()` | The seller's address as a list of lines: the Business Address, or the address of the SEO settings when that is empty. Empty when neither is set. Loop over it in HTML (`{{ line\|e }}<br>`), or `\|join("\n")` in a text body. |
| `businessTaxId()` | The seller's tax ID as they wrote it, or an empty string. Print it with `\|e`. |
| `products(options)` | Active products. Takes the options of `cms.collection.query()`: `filter`, `sort`, `search`, `limit`, `page`. Returns `{objects, total, page, pages, hasMore}`. |
| `product(id)` | One product, with all its fields, or `null`. Visitors get active products only. |
| `price(productId, variantId)` | What it costs this buyer: `{amount, listAmount, currency, formatted, listFormatted, source, billing, interval, intervalCount}`, or `null`. For a [name-your-price](docs/commerce/name-your-price) product, `amount` is only where the amount field starts, and `minAmount` and `minFormatted` are the least the buyer may enter (`0` and `''` when there is no minimum). |
| `inStock(productId, variantId)` | Whether it can be bought now. |
| `providers()` | The ways to pay: a list of `{id, label}`. |
| `order(orderId, token)` | One order, for someone holding its signed link, or `null`. |
| `orders(limit)` | The signed-in customer's orders, newest first. Empty for a guest. |
| `subscriptions()` | The signed-in customer's [subscriptions](docs/commerce/subscriptions), newest first. Each has `status`, `lines`, `recurringTotal`, `interval`, `intervalCount`, `currentPeriodEnd`, `cancelAtPeriodEnd` and `url`, its signed page. Empty for a guest. |
| `subscription(id, token)` | One subscription, for the customer it belongs to or for someone holding its signed link. Also has `orders`, the payments made for it. `null` when it is not theirs. |
| `subscriptionUrl(subscription)` | The signed address of a subscription's own page. In a mailer, give it `data`. |
| `accountUrl(order)` | For the new account email: the link where a guest buyer sets the password of the [account their order made](docs/commerce/setup#accounts-for-guest-buyers). Give it `data`. Empty for any other order, and once the password has been set. |
| `embed(order, token)` | The payment form for an order, on [your own payment page](docs/commerce/cart-and-checkout#paying-on-your-own-page). |
| `format(amount, currency)` | The same as the `money` filter. |

```twig
{% set price = cms.commerce.price(product.id) %}
{% if price.listAmount > price.amount %}<s>{{ price.listFormatted }}</s>{% endif %}
<strong>{{ price.formatted }}</strong>
{% if not cms.commerce.inStock(product.id) %}<p>Sold out</p>{% endif %}
```

## `cms.cart`

### Reading the cart

| Function | Returns |
|---|---|
| `count()` | How many items are in the cart, counting quantities. |
| `isEmpty()` | `true` for an empty cart. |
| `lines()` | The lines: `lineKey`, `productId`, `variantId`, `title`, `variantTitle`, `image`, `qty`, `unitPrice`, `lineTotal`, `discountTotal`, and `priceSource`: `custom` for an amount the buyer named. Such a line is always one, so show its quantity as text, not as a field. |
| `subtotal()` | The lines added up. |
| `discount()` | The code on the cart, `{code, type, amount, formatted}`, or `null`. |
| `total()` | The subtotal less the discount. |
| `notices()` | What changed since the buyer last looked, such as a product that was removed. Each is given once. |
| `attribute(key)` | A value the buyer gave at the cart, such as a gift note. |

### Ready-made pieces

Each prints HTML. See [Cart and Checkout](docs/commerce/cart-and-checkout) for how they fit together.

| Function | Prints |
|---|---|
| `addButton(productId, options)` | An "Add to cart" button. Options: `variant`, `qty`, `label`, `class`. For a [name-your-price](docs/commerce/name-your-price) product it also prints an amount field and the suggested amounts. |
| `variantPicker(productId, options)` | A choice of variants, a quantity and a button. Options: `qty`, `label`, `class`. For a name-your-price product, an amount field takes the place of the quantity. Style it with `commerce-add-amount-field`, `commerce-add-amounts` and `commerce-add-amount`. |
| `toggle(options)` | The button that opens the slide-out cart, with the count. Options: `label`, `class`. |
| `drawer(options)` | The slide-out cart. Options: `side`, `title`, `checkoutUrl`, `openOnAdd`, `class`. |
| `widget()` | The mini cart. |
| `page()` | The full cart. |
| `discountForm()` | The discount code box. |
| `checkoutForm(options)` | The checkout form. Options: `label`, `class`, `accountNote` (your words for the line that tells a guest an account will be made, on a store that [makes one](docs/commerce/setup#accounts-for-guest-buyers)), and `registerUrl`: your page for making an account. A guest whose cart holds a [membership](docs/commerce/memberships) gets a note to sign in first in place of the form, with a link there. |

```twig
{{ cms.cart.addButton(product.id, {label: 'Buy now', qty: 2, class: 'button primary'}) }}
```

Every piece writes its own words in [the page's language](docs/commerce/cart-and-checkout#languages). A label you pass as an option is printed as you wrote it.
