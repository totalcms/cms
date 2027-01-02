---
title: "Orders"
description: "Work with your store's orders in the Total CMS admin: find an order, mark items as sent, refund a payment, and deal with the orders that need attention."
since: "3.7.0"
related:
  - commerce/setup
  - commerce/events-and-extensions
  - extensions/stripe
---

# Orders

**Orders** is in the admin sidebar on a site with Commerce, for anyone [allowed to see orders](docs/commerce/setup#6-let-your-team-see-orders). A red number on its icon counts the orders and subscriptions that need someone. It is not a count of new orders: it goes down as each one is dealt with. See [Orders that need attention](#orders-that-need-attention).

## Find an order

The list shows the newest orders first: the number, the day, the buyer's email, the total, and where the payment and the fulfillment stand.

Filter it by payment, by fulfillment, by date, or to only the orders that need attention. Search takes an order number, with or without its `#`, or part of an email address.

The address bar keeps your filters, so a filtered list can be bookmarked.

## What the statuses mean

**Payment**

| Status | What it means |
|---|---|
| **Pending** | The buyer started to check out and has not paid. If the buyer says they did, see [Orders that stay pending](#orders-that-stay-pending). |
| **Paid** | The payment provider confirmed the payment. |
| **Failed** | The payment did not go through. |
| **Expired** | Nobody paid, and the checkout was given up or canceled. |
| **In review** | Money arrived that the store could not match to the order. Nothing was sent. See [Orders in review](#orders-in-review). |
| **Part refunded** | Some of the money went back. |
| **Refunded** | All of the money went back. |
| **Disputed** | The buyer disputed the payment with their bank. |

**Fulfillment**

| Status | What it means |
|---|---|
| **Unfulfilled** | Nothing has been sent. |
| **Part fulfilled** | Some items have been sent. |
| **Fulfilled** | Everything has been sent. |
| **Nothing to send** | The order has nothing that needs delivering: nothing in it ships, and its digital items have no download. |

## Orders that need attention

An order is flagged when something went wrong that only a person can settle. Its page says what, and what to do.

| Flag | What happened |
|---|---|
| **Payment mismatch** | The amount or currency paid is not the order's total. Nothing was sent. See [Orders in review](#orders-in-review). |
| **Paid after expiry** | The buyer paid a checkout the store had already given up on. Nothing was sent. See [Orders in review](#orders-in-review). |
| **Wrong provider** | The order was paid through a payment provider other than the one it was started with. Nothing was sent. See [Orders in review](#orders-in-review). |
| **Oversold** | More was sold than was in stock. |
| **Refund failed** | The payment provider refused a refund you asked for. No money moved. |
| **Disputed** | Answer the dispute at the payment provider. |
| **Not delivered** | The order was paid more than 15 minutes ago, and a digital item in it has still not been delivered. An item with a file is delivered by itself. This is an item that something else delivers, or one whose download could not be reached. See [Products with no file](docs/commerce/digital-delivery#products-with-no-file). |

### What takes an order off the count

Most flags clear by themselves when the problem is settled:

| Flag | What clears it |
|---|---|
| **Payment mismatch**, **Paid after expiry**, **Wrong provider** | **Accept this payment**, or a full refund. |
| **Disputed** | The payment provider's verdict on the dispute. |
| **Not delivered** | The item is delivered: **Run fulfillment again**, or **Mark as delivered**. A refund also takes the order off the count. |
| **Access not granted** | **Run fulfillment again**, once the buyer's account exists. |
| **Oversold**, **Refund failed** | Nothing clears these by itself. Deal with the order, then mark it as handled. |

### Mark as handled

Every flagged order has **Mark as handled**. Use it once you have dealt with the order: you sent or refunded the oversold item, the refund went through on a second try, or you settled it at the payment provider.

It takes the order off the count and nothing more. No money moves, nothing is delivered, and the order's payment and fulfillment statuses stay as they are. The order's page keeps a line saying what it had been flagged for, who marked it and when.

An order that is flagged again later, for any reason, is counted again.

### Orders that stay pending

Your store learns that an order was paid when the payment provider calls its webhook address. If that call never arrives, the buyer has paid and the order still says **Pending**. A wrong webhook address, a firewall, or a server that was down can each cause it.

This command asks the payment provider about every order that has waited more than 10 minutes, and records the answer exactly as the webhook would have:

```bash
tcms commerce:reconcile
```

```text
Order 1042: paid
Order 1043: its checkout ran out; given up on
Order 1044: still waiting
```

An order found to be paid gets everything a paid order gets, the receipt included. It is safe to run as often as you like: an order is only ever paid once.

**A store does this by itself.** A site with Commerce switched on has a [built-in automation](docs/automations/overview#built-in-automations), *Ask the payment provider about orders still waiting to be paid*, that runs every 15 minutes, so a missed webhook mends itself. It is listed under **Automations** in the admin with its last run, what that run settled, and a **Run now** button.

Like every scheduled automation it needs the automations cron job: `tcms automations:process` from cron, or the [cron URL](docs/operations/cron-urls) on a host without cron. The dashboard's Needs Attention card says so when that job is not running.

Each run spends at most about 10 seconds asking. On a store with more waiting orders than that allows, it starts somewhere else in the list each time, and the rest are asked about 15 minutes later.

A busy store can run the command from cron as well, which has no such limit:

```text
*/15 * * * * tcms commerce:reconcile
```

| Option | What it does |
|---|---|
| `--minutes=30` | Leave alone any order started less than this many minutes ago. The default is 10, so an order whose webhook is on its way is not asked about. |
| `--dry-run` | Ask, and say what was found, but change nothing. |
| `--json` | Print the result as JSON. |

It exits with an error when an order could not be checked, so cron tells you. If orders often turn out paid here, your webhook is not arriving: check its address at the payment provider.

### Orders in review

The payment provider says it was paid, but what it says does not match the order. So the store holds the order: the buyer gets no receipt, nothing is delivered, and stock is not counted. The money is at the payment provider the whole time.

You settle it one of two ways.

- **Accept the payment.** On the order's page, a super admin chooses **Accept this payment**. The order becomes **Paid**, the buyer gets their receipt, and what they bought is delivered, as if the payment had matched. The page says how much was paid and what the order's total is. **Payments** keeps a line with who accepted it.
- **Refund it at the payment provider.** When all of the money has gone back, the order closes by itself: it shows **Refunded** and is canceled.

If the buyer paid too much, refund the difference at the payment provider first, then accept the rest. If they paid too little and you accept it, the order can later be refunded up to what was paid, not up to its total.

A payment made in another currency can be accepted, but it cannot be refunded from the order's page afterward. Refund it at the payment provider.

## One order

An order's page shows the items as they were sold, the totals, the buyer and their address, and **Payments**: every movement of the order's money, oldest first. That list is written by the store as the payment provider reports. Nobody can edit it.

### Mark items as sent

Tick the items you are sending, add a tracking number and link if you have them, and choose **Mark as sent**. You can send an order in several parcels.

Tracking is only asked for while something that ships is still to send. When all that is left is a digital item that you or an extension delivers, the button reads **Mark as delivered** and there is nothing to fill in but an optional note.

When the last item is marked, the order becomes **Fulfilled**.

Only a paid order can be marked as sent.

### Keep a note

**Notes** are for your team. The buyer never sees them.

### Send the receipt again

**Send the receipt again** emails the receipt to the address on the order.

### Refund

**Refund** asks the payment provider to send money back. Choose the amount, up to what is left on the order, and give a reason if you like.

The order does not change at once. It shows **Part refunded** or **Refunded** when the provider confirms the money has gone back, usually within seconds. Until then the refund is listed under **Payments** as requested.

A refund made in the provider's own dashboard shows on the order the same way.

The buyer gets an email each time the provider confirms a refund, wherever it was made: it gives the order's total and what has gone back so far, and says when that is all of it. An order refunded in two parts sends two. The template is `commerce-refund`, which `tcms commerce:install` adds; edit it under **Mailer**, or choose another in **Settings → Commerce → Refund Email**. In the template the order is `data`: `data.refundedTotal` is what has gone back and `data.paymentStatus` is `refunded` once all of it has. A store installed before this email existed sends none until you run `tcms commerce:install` again. No email is sent for a dispute the buyer won at their bank, or for money returned on an order that was waiting for review.

Refunds are for super admins.

### Cancel

**Cancel this order** is for an order nobody has paid for. A paid order is refunded, not canceled.

### Run fulfillment again

If your site delivers something automatically when an order is paid, such as a license, and that failed, **Run fulfillment again** tells your code about the order a second time. See [Events and Extensions](docs/commerce/events-and-extensions).

## Who can do what

| | A team member with **Commerce Orders** | A super admin |
|---|---|---|
| See orders | Yes | Yes |
| Mark items as sent, keep notes, resend a receipt, mark as handled | Yes | Yes |
| Refund | No | Yes |
| Cancel an unpaid order | No | Yes |
| Accept a payment in review | No | Yes |
| Run fulfillment again | No | Yes |

## On the dashboard

The admin home page shows your store to anyone who can see orders: what it took in the last 30 days less refunds, how many orders need attention, the newest orders, and the products with 5 or fewer left. What the store needs fixed is listed with the rest of the site's alerts in the **Needs Attention** card beside it: digital products that have [nothing to deliver](docs/commerce/digital-delivery#a-file-you-forgot-to-add), and paid downloads that [anyone can fetch](docs/commerce/digital-delivery#who-else-can-get-the-file).

## Orders cannot be edited by hand

Orders and their payments are written only by the store. No one can change one through the collections admin, the API, an import or the MCP server, a super admin included. This is what lets you trust that an order marked paid was paid.

To correct an order, use the actions on its page.

## Where orders are kept

The `orders` collection is a [SQLite collection](docs/collections/storage-format#the-sqlite-format), and so are `transactions`, `carts` and `subscriptions`. Each keeps its records in one database file, `.collection.db`, in its folder. There is no file per order.

- **In the admin, nothing is different.** The Orders list, an order's page, its history and its exports work as described above.
- **To get orders as a file,** export the collection: `tcms collection:export orders --output=orders.json`. The export holds each order as JSON.
- **To back orders up,** copy the `orders` folder while the site is not taking orders, or export. See [backing up a SQLite collection](docs/collections/storage-format#backing-it-up). Do not put the database in git.
- **Do not delete `orders/.collection.db`.** In other collections that file is a copy that Total CMS rebuilds. Here it is the orders.

A store whose `orders` collection is still JSON files (one set up before 3.7.0's SQLite format) keeps working. Convert it when you choose, in a quiet moment: `tcms collection:convert orders --to=sqlite`. No file is removed until every order is known to be in the database.
