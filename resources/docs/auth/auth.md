---
title: "Page Lock"
description: "Protect pages and content sections with Total CMS authentication using page locks, section locks, and user data access in Twig templates."
related:
  - auth/access-groups
  - auth/password-reset
  - auth/twig
---

## Page Lock

This stack will lock a page. You can allow anyone who authenticates or also require that they be in a group. Another interesting feature is that you can also create a custom authentication collection. The default is the auth collection. That collection is required to be used to log into the admin dashboard. However, you can create your own for clients that can then be used to authenticate on your webpages. Users in these custom auth collections will not be allowed to log into the dashboard.

Unlike PageSafe, the user does get redirected to the centralized login page on the dashboard. However, after successful login, they should get sent back to the original page that they were attempting to access.

## Section Lock

This stack is like Stack Safe or Visilok. It will allow you to show/hide parts of the page based on the who is logged in or what groups they are assigned to. It has the same features as Page Lock in terms of a custom collection and groups. Although Section Lock currently only allows you to define a single group.

## User Data

This stack simply loads in the data for the currently logged in user. There are macro hints to make it easy for you to know how to insert that data onto the page.

SuperAdmin Access
If a user is inside of the default auth collection and is added to the admin group, that user is essentially a superadmin and will be able to access everything, even if you are using a custom auth collection.

## Customizing the login screen

You can customize the login screen through adding the following templates into the CMS. Check out the
[Whitelabel documentation](docs/admin/whitelabel) for more information on how to do this.

* `whitelabel/login-above.twig` : Contents that will be added above the login form. This will replace the default content that
already exists.
* `whitelabel/login-below.twig` : Contents that will be added below the login form.

## Using Your Own Login Pages

Build the login, forgot password and reset password pages in your own design, and Total CMS sends visitors there instead of to the built-in pages. Open the settings of the auth collection your members are in and fill in **Login Pages**:

| Setting | The page |
|---|---|
| **Login Page** | Where members sign in |
| **Forgot Password Page** | Asks for an email address and sends the reset link |
| **Reset Password Page** | Opened from the reset email, sets the new password |

Each is an address on your own site, such as `/portal/login`. Leave one empty to keep the built-in page for that step.

Nothing else needs to change. Protected pages, downloads, emails and the links in the forms keep using the built-in addresses (`/admin/login/{collection}` and so on), and the built-in pages send the visitor on.

Each page needs one form tag. On the login page:

```twig
{{ cms.form.loginForm({
    collection: 'clients',
    redirect: getData.redirect ?? '',
    flashMessages: flash.get('error'),
}) }}
```

On the forgot password page:

```twig
{{ cms.form.forgotPasswordForm({
    collection: 'clients',
    redirect: getData.redirect ?? '',
}) }}
```

On the reset password page:

```twig
{{ cms.form.resetPasswordForm({collection: 'clients'}) }}
```

Pass `redirect` as shown on the first two, so members return to the page they asked for. This also matters when a member connects an AI client: it brings them back to the approval screen. `flashMessages` shows a message such as a wrong password. The other two forms show their messages by themselves.

The reset form finds the link the member followed on its own, and the link's token is never in your page's address. Opened without a link, the page shows a link to the forgot password form.

| Form | Other options |
|---|---|
| `forgotPasswordForm` | `email`, `emailLabel`, `submitLabel`, `backToLoginLabel`, `class`, `fieldIcons` |
| `resetPasswordForm` | `passwordLabel`, `confirmPasswordLabel`, `submitLabel`, `class`, `fieldIcons` |

Set `fieldIcons: false` on a page that does not load the Total CMS styles.

### The Default Auth Collection

Admins sign in with the default auth collection, so its pages follow one extra rule. They are used for visitors who come from your site, and the admin keeps the built-in pages:

| The visitor | Gets |
|---|---|
| Is sent to log in by a protected page of your site | Your pages, for every step |
| Opens one of your pages directly and uses its form | Your pages, for every step |
| Opens `/admin/login`, or is sent there by an admin page | The built-in pages, for every step |

Set **Login Page** whenever you set the other two. A member who opens one of your pages directly has no page to return to, and Total CMS then uses your Login Page as that page. Without a Login Page, the next step is a built-in page.

Leave `collection` out of the form tags, or pass the default collection's ID.

**Good to know:**
- Opening `/admin/login` always shows the built-in page, and so do the forgot and reset password steps you start from there. If a page you built breaks, you can still sign in and fix it.
- Do not put your login page behind a login. Total CMS shows the built-in page when that happens, so nobody is locked out.
- Only super admins and API keys can change these settings, because they decide where people type their passwords.
- If you used an `.htaccess` rule to send visitors to your login page, remove it and use the setting. The rule cannot bring people back to the page they asked for, and it also moves the default login.
