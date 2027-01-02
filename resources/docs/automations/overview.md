---
title: Automations
description: "Automations run PHP handlers in Total CMS on a cron schedule, an incoming webhook, or a content event, with no separate worker service to deploy."
related:
  - automations/triggers
  - automations/handlers
  - automations/webhooks
audience: intermediate
---

# Automations

Automations run a block of PHP you write — the **handler** — in response to a **trigger**: a schedule (cron), an incoming webhook, or a content event such as an object being created. They live entirely in the CMS; there's no separate worker service to deploy.

> Automations are a **Pro** feature.

## How it works

An automation is an object in the reserved `automations` collection. Each one has:

- **Triggers** — one or more of `schedule`, `webhook`, or `event` (see [Triggers](docs/automations/triggers)).
- **A handler** — the PHP that runs when a trigger fires (see [Writing Handlers](docs/automations/handlers)). The handler is stored in its own file alongside the object, so it's edited like any code field but never bloats the JSON.
- **An optional error mailer** — a [Mailer](docs/notifications/mailer) object used to email you when the handler throws in production.
- **A category** — groups automations in the admin sidebar (defaults to *Automations*).

Manage them under **Automations** in the admin (or `tcms` on the CLI). The editor shows the handler, the trigger list, a run history, a **Run now** button, and a non-blocking advisory if the handler reaches for high-risk calls (`exec`, `shell_exec`, `eval`, …).

## Scheduling: the process command

A synchronous webhook runs the moment it is called. Everything else needs a heartbeat: a **schedule** fires on it, and an event or a queued webhook waits for the next one. The heartbeat is a single command run by cron:

```bash
# Composer install
* * * * * php /path/to/site/vendor/bin/tcms automations:process

# Zip install
* * * * * php /path/to/site/resources/bin/tcms automations:process
```

Run `jobs:process` from cron the same way, for the job queue. If your host has no cron for command-line PHP, see [Cron URLs](docs/operations/cron-urls).

Each tick `automations:process`:

1. Drains any queued asynchronous runs (async webhooks + event triggers).
2. Fires every schedule whose cron expression is now due.

Run it **every minute**; the command itself decides what's actually due, evaluating cron expressions in your site timezone (Settings → General). A single-flight lock keeps overlapping ticks from double-firing.

A site can have automations nobody set this up for: an extension's, or a store's. When automations are waiting and the command has never run, or has not run for over two hours, the dashboard home says so in its **Needs Attention** card.

## Built-in automations

Some automations are part of Total CMS and appear when the feature they belong to is switched on. A store, for example, has one that [asks its payment provider about orders still waiting to be paid](docs/commerce/orders#orders-that-stay-pending), every 15 minutes.

They are listed on the Automations page under **Built-in Automations**, each with its schedule, its last run and what it returned, and a **Run now** button. Their id starts with `core:`. There is no handler to edit: the code is Total CMS's own. They run on the same `automations:process` heartbeat as your own automations.

## Failure handling

Automations are environment-aware:

- **Development / preview** — a handler exception surfaces loudly so you can debug, and the automation keeps running.
- **Production** — the exception is contained. If an `errorMailerId` is set, you're emailed. After **5 consecutive failures** the automation is **auto-disabled** (so a broken handler can't fail — and email — forever). The admin shows a banner with a one-click **Re-enable** that clears the failure count.

Every run is recorded (status, duration, return value or exception) and visible in the editor's run history.

## Next steps

- [Triggers](docs/automations/triggers) — schedule, webhook, and event configuration
- [Writing Handlers](docs/automations/handlers) — the `AutomationContext` API
- [Webhooks](docs/automations/webhooks) — authentication, sync vs. async
- [Extension Automations](docs/automations/extensions) — ship automations from an extension
