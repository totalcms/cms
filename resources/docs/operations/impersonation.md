---
title: "User Impersonation"
description: "Super-admins can browse and edit the site as another user to debug permission and access issues. Every action is recorded in the access log."
updated: 2026-12-28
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

- **Super-admin only.** Only super-admins can start an impersonation session. The one exception is a site with [sign-in switched off](#when-sign-in-is-switched-off).
- **Cannot impersonate super-admins.** The target must not be a super-admin.
- **Cannot impersonate yourself.**
- **No nesting.** You cannot start a new impersonation while one is already active.

## When Sign-In Is Switched Off

A site with `auth.enable` set to `false` has an open admin and nobody signed in, so there is no super-admin to ask for. On such a site, whoever uses the admin can impersonate. It is how you test a members area on a development site without switching sign-in on.

- The action shows on the same rows and pages: users of the `auth` collection and of any collection that allows public registration, but never a super-admin.
- Closing the badge returns you to nobody signed in.
- Access groups are not enforced while sign-in is off. You get the user's identity (their name, profile, orders and reviews), not their limits. To test what a group can reach, switch sign-in on.
- The access log records the start and the stop without a super-admin's name, since there is none.
- A [demo site](docs/operations/demo-mode) never offers the action.

## Ending Impersonation

Click the **×** on the fixed badge. This works from any page — admin or front-end — and is the only way to end the session. The banner's return action is CSRF-protected.

## Audit Trail

Both the start and the stop of every impersonation session are recorded in the access log with the super-admin's identity, the target user, and the timestamp. Review the log in Admin → Access Log to audit impersonation activity.
