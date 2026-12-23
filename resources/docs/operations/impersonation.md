---
title: "User Impersonation"
description: "Super-admins can browse and edit the site as another user to debug permission and access issues. Every action is recorded in the access log."
updated: 2026-06-26
---

# User Impersonation

Super-admins can temporarily act as any other user — operator or front-end member — to reproduce and diagnose permission or access issues without sharing credentials.

## How It Works

Impersonation is a full session swap. While active, every request — reads **and writes** — executes as the target user. If you save, delete, or modify content while impersonating, those changes are attributed to the target, not to you. Use this feature carefully.

A fixed badge showing the user's name appears at the bottom of every page (admin and front-end) while impersonation is active. Click the **×** on the badge to end the session immediately and return to your own account.

## Starting Impersonation

1. Open an auth-enabled collection (the `auth` operator collection or any collection that allows public registration) in the admin.
2. In the list, click the **⋯** menu at the start of the user's row.
3. Select **Impersonate User**. The word after "Impersonate" is the collection's singular label, so a members collection reads **Impersonate Member**.

The same action is on the user's own page: open the user, click the **⋯** collection-actions menu, and select **Impersonate User**.

The action shows only where it will work. It is missing from your own row, from the rows of other super-admins, and from every row while you are impersonating someone.

Total CMS redirects you automatically based on the target's type:

- **Operator targets** land in the admin dashboard.
- **Member targets** land on the front-end home page (the admin is gated to operators).

## Restrictions

- **Super-admin only.** Only super-admins can start an impersonation session.
- **Cannot impersonate super-admins.** The target must not be a super-admin.
- **Cannot impersonate yourself.**
- **No nesting.** You cannot start a new impersonation while one is already active.

## Ending Impersonation

Click the **×** on the fixed badge. This works from any page — admin or front-end — and is the only way to end the session. The banner's return action is CSRF-protected.

## Audit Trail

Both the start and the stop of every impersonation session are recorded in the access log with the super-admin's identity, the target user, and the timestamp. Review the log in Admin → Access Log to audit impersonation activity.
