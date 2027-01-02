---
title: "Email Changes"
description: "On a collection that requires email verification, a member's change of their own email address waits until the new address confirms it. How the flow works, what forms and the API return, and how to show and cancel a pending change."
related:
  - forms/options
  - auth/twig
  - auth/password-reset
  - collections/settings
---

# Email Changes

When a collection has **Require Email Verification** on, an account's email address is one its owner has proven: a registrant has to click the link in a verification email before they can sign in. A member who then edits their own profile could swap that address for any other. So on these collections, a member's change of their own email address waits until the new address confirms it.

There is nothing to switch on. The behavior follows the collection's [`requireEmailVerification`](docs/collections/settings#requireemailverification) setting:

| Require Email Verification | A member changes their own email |
|---|---|
| Off (the default) | Saved at once |
| On | Held until the new address confirms it |

## What happens

1. The member saves a form (or calls the API) with a new email address.
2. The save goes through for every other field. The email is **not** changed: the account keeps its current address for signing in, password resets and every other mail.
3. Total CMS sends two emails:
   - to the **new** address, a link to confirm the change;
   - to the **current** address, a notice that a change was asked for, with a link to cancel it.
4. The member opens the link from the new address and presses **Confirm New Email** on the page it shows. The address is now changed.

If the link is never confirmed, nothing changes and the request expires. A typo in the new address therefore cannot lock anyone out.

Both links open a page with a button, and only the button acts. Mail scanners and link previews open every link in a message; they do not press buttons.

### Details

- **One pending change per member.** A new request replaces the older one, and the older links stop working.
- **Expiry.** Links live as long as `verificationTokenExpiry` (24 hours by default).
- **Taken addresses.** An address that another user of the collection already has is refused when the member asks, with the usual "must be unique" error. If someone takes the address while the change is pending, confirming fails and the account keeps its address.
- **Sessions.** Confirming does not sign anyone out; sessions do not depend on the email. A password reset link that was sent to the old address stops working.
- **Asking twice.** Saving the same new address again within 5 minutes sends no second email. After that, a save sends both emails again with fresh links, and the earlier links stop working.
- **Rate limit.** A member can ask `mailRatePerIp` times (5 by default) in 15 minutes; further requests are refused with a 400.
- **Letter case.** Changing only the case of the address (`Sam@…` to `sam@…`) is saved at once: sign-in treats both spellings as one address.

## Who is held, and who is not

Only a member's change of their **own** user record is held, however it is sent: a form, the REST API with their session, or an OAuth token acting for them.

Saved at once, as before:

- an admin editing any user, themselves included;
- API keys, the CLI, imports and automations;
- a user who manages other users editing someone else's record;
- every collection without Require Email Verification.

So support can still correct an address directly.

## Forms

A profile form needs no change to be safe: the server holds the email whatever the form does. To tell the member what happened, add an element marked `data-email-change-message`. The form reveals it when a change is held and writes the waiting address into any `data-pending-email` element inside it:

```twig
{% set user = cms.auth.userData() %}
{% set form = cms.form.builder('members', {id: user.id, method: 'patch'}) %}
{% do form.addField('name') %}
{% do form.addField('email') %}
{{ form.build() }}

<p data-email-change-message hidden>
    Check your inbox: we sent a link to <strong data-pending-email></strong>.
    Your email address changes once you confirm it.
</p>
```

Place the message inside the form or anywhere around it: the form reveals the nearest one. The form also:

- puts the current address back in the email field, since that is still the account's address;
- runs its usual after-save actions (the rest of the save went through);
- dispatches a `cms:form:email-change-pending` event, with `detail.pendingEmail` and `detail.response`, for custom scripts.

## Showing and canceling a pending change

`cms.auth.pendingEmail()` returns the address that is waiting for the signed-in user, or an empty string. `cms.auth.cancelEmailChange()` is the address a form posts to in order to cancel it:

```twig
{% set pending = cms.auth.pendingEmail() %}
{% if pending %}
    <p>
        Waiting for you to confirm <strong>{{ pending }}</strong>.
        Until then your address stays {{ cms.auth.userData().email }}.
    </p>
    <form method="post" action="{{ cms.auth.cancelEmailChange('/account') }}">
        <button type="submit">Cancel the change</button>
    </form>
{% endif %}
```

The argument is the page to return to; it must be on your own site. Without one, the member returns to the page the form is on. The owner of the current address can also cancel from the notice email, without signing in.

After confirming, the member lands on the page they made the change from, or on the collection's login page when that is not known. Both the confirm and the cancel set a flash message, so show it on the pages members land on:

```twig
{% for message in flash.get('success') %}
    <p class="cms-twig-info" role="alert">{{ message }}</p>
{% endfor %}
{% for message in flash.get('error') %}
    <p class="cms-twig-error" role="alert">{{ message }}</p>
{% endfor %}
```

## The API

A held change answers `200`, like any save. The object in `data` still has the old address, and `meta` says what waits:

```json
{
    "data": {
        "id": "sam",
        "email": "sam@old.example"
    },
    "meta": {
        "emailChangePending": true,
        "pendingEmail": "sam@new.example"
    }
}
```

This is the same for `PUT` and `PATCH` on the object. A save that does not change the email, or that is not held, has no such `meta`.

| Response | When |
|---|---|
| `200` with `meta.emailChangePending` | The change is held and the mails are sent |
| `400` | The new address is not a valid email address, another user has it, or the member asked too often |

| Route | What it does |
|---|---|
| `GET /admin/confirm-email/{token}` | Shows the new address and a confirm button |
| `POST /admin/confirm-email/{token}` | Changes the address |
| `GET /admin/cancel-email-change/{token}` | Shows the pending address and a cancel button |
| `POST /admin/cancel-email-change/{token}` | Cancels the pending change |
| `POST /admin/email-change/cancel` | The signed-in member cancels their own pending change. Redirects to `redirect` (query or body); answers JSON when the request asks for `application/json` |

## The emails

Both emails have built-in templates, written in [the language of the account](docs/auth/password-reset#default-email-template): its Preferred Language, else the language of the page the change was made on, else the site's. To send your own design, create [mailer templates](docs/notifications/mailer) and pick them in **Settings → Auth** under **Email Changes**:

| Setting | Config key | Sent to | Built-in template |
|---|---|---|---|
| Confirm New Email Template | `auth.emailChangeMailerId` | The new address | `email/confirm-email-change.twig` |
| Email Change Notice Template | `auth.emailChangeNoticeMailerId` | The current address | `email/email-change-notice.twig` |

A custom template receives these as `data`:

| Variable | Confirm email | Notice email |
|---|---|---|
| `email` | The recipient: the new address | The recipient: the current address |
| `name` | The member's name | The member's name |
| `newEmail` | The address asked for | The address asked for |
| `currentEmail` | The account's address now | The account's address now |
| `confirmUrl` | The confirm link | — |
| `cancelUrl` | — | The cancel link |
| `expiryMinutes` | How long the link lives | How long the link lives |
| `collection` | The collection of the account | The collection of the account |

Never put the confirm link in the notice: whoever reads the current mailbox must not be able to confirm for the new one.

Custom auth templates need the Standard edition.
