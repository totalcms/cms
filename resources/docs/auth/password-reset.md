---
title: "Password Reset"
description: "Implement secure password reset workflows in Total CMS with token-based email verification, customizable templates, and configurable expiration."
---

# Password Reset

Total CMS includes a complete password reset workflow that allows users to securely reset their passwords via email.

## Features

- **Secure Token-Based Reset**: Uses cryptographically secure tokens with configurable expiration
- **Email Integration**: Sends password reset links via email with customizable templates
- **User Enumeration Prevention**: Never reveals whether an email exists in the system
- **Single-Use Tokens**: Tokens are automatically invalidated after successful password reset
- **Multi-Collection Support**: Works with custom authentication collections
- **Configurable Expiry**: Set how long reset tokens remain valid

## Configuration

Password reset settings are configured in the `auth` section of your Total CMS configuration:

```php
$settings['auth'] = [
    'enable' => true,
    'collection' => 'auth',

    // Password Reset Settings
    'forgotPasswordMailerId' => '',  // Optional: Custom mailer ID for password reset emails
    'resetTokenExpiry' => 30,        // Token expiration time in minutes (default: 30)
    'passwordChangeNotice' => true,  // Email the account when its password changes (3.7.0+)
    'passwordChangeMailerId' => '',  // Optional: Custom mailer ID for that email

    // Other auth settings...
    'maxAttempts' => 10,
    'deniedTimeout' => 7,
    'persistentLoginDays' => 30,
];
```

### Configuration Options

#### `forgotPasswordMailerId`
Optional mailer ID for custom password reset email templates. If empty, the system uses the built-in default template.

**Example**:
```php
'forgotPasswordMailerId' => 'custom-password-reset',
```

#### `resetTokenExpiry`
Number of minutes before a password reset token expires. Default is 30 minutes.

**Example**:
```php
'resetTokenExpiry' => 60,  // Tokens expire after 1 hour
```

## Default Email Template

Total CMS includes a beautiful, responsive HTML email template for password reset emails. It comes in seven languages: English (US and UK), German, Spanish, Italian, Dutch and Polish, and English for any other. Which one a person gets is decided in this order:

1. The **Preferred Language** of their account, when it has one.
2. The language of the page they asked from, when that page set its own with `cms.locale.set()`.
3. The language of the site (**Settings → General → Locale**). This is also what a member gets when somebody else caused the email, such as an admin who changes the member's password while reading the admin in another language.

The same goes for the other built-in account emails: email verification, password changed, and the two of an [email change](docs/auth/email-changes). A mailer template of your own says what you wrote, and a `t()` in it follows the same language.

The default template includes:

- Professional styling with your site branding
- Clear call-to-action button
- Token expiration notice
- Alternative link for copy/paste
- Security reminder

The default template is located at:
```
resources/templates/email/password-reset.twig
```

## Custom Email Templates

You can create custom password reset email templates using the Mailer collection. This allows you to fully customize the email design and content.

### Creating a Custom Mailer

1. Navigate to the **Mailer** collection in the Total CMS admin
2. Create a new mailer entry with a unique ID (e.g., `custom-password-reset`)
3. Design your email template using the available Twig variables
4. Set the `forgotPasswordMailerId` configuration to your mailer ID

### Available Twig Variables

When creating custom password reset email templates, the following variables are available via the `data` object:

| Variable | Type | Description |
|----------|------|-------------|
| `data.name` | string | User's name from their account (may be empty) |
| `data.email` | string | Email address receiving the reset link |
| `data.user` | array | Complete user object with all fields from the auth collection |
| `data.resetUrl` | string | Complete password reset URL with token |
| `data.expiryMinutes` | integer | Number of minutes before token expires |
| `data.collection` | string | Authentication collection name |
| `data.redirect` | string | Where the visitor started, such as `/es/private`, or empty. Use it to pick the email's language |

**Note**: All variables must be accessed via the `data` object (e.g., `{{ data.resetUrl }}`), which is consistent with all custom mailer templates in Total CMS.

### Example Custom Template

```twig
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Password Reset Request</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
    <div style="max-width: 600px; margin: 0 auto; padding: 20px;">
        <h2>Password Reset Request</h2>

        {% if data.name %}
            <p>Hello {{ data.name }},</p>
        {% else %}
            <p>Hello,</p>
        {% endif %}

        <p>We received a request to reset your password for your account at {{ data.email }}.</p>

        <p style="margin: 30px 0;">
            <a href="{{ data.resetUrl }}"
               style="background-color: #007bff; color: white; padding: 12px 24px;
                      text-decoration: none; border-radius: 4px; display: inline-block;">
                Reset Your Password
            </a>
        </p>

        <p>This link will expire in {{ data.expiryMinutes }} minutes for security reasons.</p>

        <p>If you didn't request this password reset, you can safely ignore this email.
           Your password will remain unchanged.</p>

        <hr style="border: none; border-top: 1px solid #ddd; margin: 30px 0;">

        <p style="font-size: 12px; color: #666;">
            If the button doesn't work, copy and paste this link into your browser:<br>
            <a href="{{ data.resetUrl }}">{{ data.resetUrl }}</a>
        </p>
    </div>
</body>
</html>
```

**Note**: The `data.user` variable provides access to all fields from the user's account. For example:
- `{{ data.user.name }}` - User's name
- `{{ data.user.email }}` - User's email address
- `{{ data.user.customField }}` - Any custom fields you've added to your auth collection

## User Workflow

### Requesting a Password Reset

1. User clicks "Forgot Password?" on the login page
2. Enters their email address
3. System generates a secure token and sends reset email
4. User receives success message (regardless of whether email exists)

### Completing Password Reset

1. User clicks the reset link in their email
2. Token is validated for expiration and authenticity
3. User enters new password, at least as long as the `minLength` of the collection's `password` property (4 on the built-in `auth` schema)
4. Password is updated and user is redirected to login
5. Token is invalidated (single-use)

## Security Features

### Token Security
- **Cryptographically Secure**: Tokens are generated using `random_bytes()` (64-character hex)
- **Expiration**: Configurable expiration time (default 30 minutes)
- **Single-Use**: Tokens are deleted after successful password reset
- **Invalidation**: New reset requests invalidate previous tokens for the same user

### User Enumeration Prevention
The system never reveals whether an email address exists in the database. Whether the email exists or not, users always see:

> "If an account exists with that email, you will receive a password reset link."

This prevents attackers from discovering valid email addresses.

### Password Change Notice

*Since 3.7.0.* When the password of an account changes, the account gets an email that says so. It is sent for every way a password changes: the reset link, the member's own profile form, an admin's edit, the API and the CLI. Someone who takes over an account changes its password first, and this mail is how the owner learns of it at once and not at their next failed sign-in.

- It goes to the address the account had **before** the save. A save that changes both the password and the email does not send the notice to the new address.
- It carries a button to the forgot password form, and no token. A link that sets a password has to be asked for.
- It is not sent for the first password of an account stored with none, nor for an import. A guest buyer whose order made them an account does get it when they set their password: that account starts with a random one.
- It applies to every collection on the `auth` schema or on a schema that inherits from it.

**Email When a Password Changes** in **Settings → Authentication** turns it off (`auth.passwordChangeNotice`). **Password Changed Email Template** (`auth.passwordChangeMailerId`) replaces the built-in template, `email/password-changed.twig`, with a mailer of your own. That mailer receives `email`, `name`, `collection` and `forgotPasswordUrl` as `data`.

Turn it off before a script that sets many passwords in one run through the API, or every account gets the mail.

### Cache Storage
Password reset tokens are stored in the cache system (APCu, Redis, Memcached, or filesystem) with automatic TTL-based expiration. Tokens are not stored in user files for security.

## URLs and Routes

The password reset system uses the following routes:

| Route | Method | Description |
|-------|--------|-------------|
| `/forgot-password[/{collection}]` | GET | Display forgot password form |
| `/forgot-password[/{collection}]` | POST | Process forgot password request |
| `/reset-password/{token}` | GET | Display reset password form |
| `/reset-password/{token}` | POST | Process password reset |

### Collection-Specific URLs

For custom authentication collections:
```
/forgot-password/clients
/reset-password/{token}  (automatically uses correct collection from token)
```

The link in the email also names the collection (`?collection=clients`), so someone who opens it too late is sent to the right forgot password form.

To use pages in your own design for these steps, see [Using Your Own Login Pages](docs/auth/auth#using-your-own-login-pages).

### URL Parameters

The forgot password form supports an `email` query parameter to pre-fill the email field:

```
/forgot-password?email=user@example.com
/forgot-password/clients?email=client@company.com
```

This is useful for:
- Directing users from other parts of your application
- Pre-filling the email when you already know their address
- Creating custom "reset password" links in user profiles

**Example usage:**
```html
<a href="/forgot-password?email={{ user.email }}">Reset your password</a>
```

It also takes `redirect`, the same address the login form takes. When the login page has a `redirect`, its Forgot Password link passes it on, and it stays with the visitor through each step: the forgot-password form, the link in the reset email, and the reset form, which sends them there once the password is saved. Only an address on your own site is kept.

That lets a whitelabel template on each step tell where the visitor started. On a bilingual site, `whitelabel/forgot-password-above.twig` and `whitelabel/reset-password-above.twig` can switch the page to Spanish for someone who came from an `/es` page, so the form's labels and messages follow:

```twig
{% if redirect|default('') matches '{^/es(/|\\?|$)}' %}
	{% do cms.locale.set('es') %}
{% endif %}
```

The reset email itself is still sent in English. To send it in another language, set up a custom mailer (see [Custom Email Templates](#custom-email-templates)) and choose the wording from `data.redirect`.

## Template Customization

### Whitelabel Templates

You can customize the forgot password and reset password forms using whitelabel templates:

**Forgot Password**:
- `whitelabel/forgot-password-above.twig` - Content above the form
- `whitelabel/forgot-password-below.twig` - Content below the form

**Reset Password**:
- `whitelabel/reset-password-above.twig` - Content above the form
- `whitelabel/reset-password-below.twig` - Content below the form

See the [Whitelabel documentation](docs/admin/whitelabel) for more information.

## Troubleshooting

### Email Not Received

1. **Check SMTP Configuration**: Verify your SMTP settings in `config/settings.php`
2. **Check Spam Folder**: Password reset emails may be flagged as spam
3. **Verify Email Service**: Check `email.log` in the [logs directory](docs/operations/filesystem) for sending errors
4. **Test Email Service**: Use the Mailer collection to send a test email

### Token Expired Error

If users consistently report expired tokens:

1. Increase the `resetTokenExpiry` value in auth configuration
2. Check cache backend is working properly (APCu, Redis, etc.)
3. Verify server time is correct (`date_default_timezone_set`)

### Custom Mailer Not Working

1. Verify the mailer ID exists in the Mailer collection
2. Check `forgotPasswordMailerId` matches exactly (case-sensitive)
3. Ensure mailer template includes all required variables
4. Check `email.log` in the [logs directory](docs/operations/filesystem) for template rendering errors

## API Reference

### PasswordResetService Methods

The `PasswordResetService` provides the following public methods:

#### `createResetToken(string $email, string $collection): array`
Creates a password reset token for the specified email and collection.

**Returns**:
```php
[
    'success' => bool,
    'token' => string,  // Only present if success is true
    'message' => string,
]
```

#### `validateToken(string $token): array`
Validates a password reset token.

**Returns**:
```php
[
    'valid' => bool,
    'email' => string,      // Only present if valid is true
    'collection' => string, // Only present if valid is true
    'message' => string,
]
```

#### `resetPassword(string $token, string $newPassword): array`
Resets a user's password using a valid token.

**Returns**:
```php
[
    'success' => bool,
    'message' => string,
]
```

## Related Documentation

- [Authentication Configuration](docs/operations/configuration)
- [Whitelabel Templates](docs/admin/whitelabel)
- [Email/SMTP Configuration](docs/operations/configuration)
- [Mailer Collection](docs/notifications/mailer)
