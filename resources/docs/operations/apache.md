---
title: "Apache & .htaccess Configuration"
description: "Apache and LiteSpeed rewrite rules for Total CMS: install them from Utilities → Rewrite Rules, the shipped .htaccess files, and common changes like HTTPS redirects, caching, and compression."
related:
  - operations/nginx
  - operations/security
  - operations/deployment
---

# Apache & .htaccess Configuration

Total CMS routes every request that does not match a real file or directory through its front controller (`public/index.php`). On Apache, that routing is expressed as `mod_rewrite` rules in `.htaccess` files. LiteSpeed reads `.htaccess` the same way Apache does — this page applies to both.

You rarely have to write these rules by hand. **Utilities → Rewrite Rules** shows the exact rules for *your* install, with the right paths for a sub-directory layout, and installs them for you. The last step of the Setup Wizard has the same Install button. The rest of this page explains what the rules do and how to change them.

## Install the Rules from the Admin

Open **Utilities → Rewrite Rules**. The page has two parts.

**Site rules** are the rules every install needs: they send each request that is not a real file or folder to Total CMS, and they block the `tcms-data` folder when it is inside your document root. The page shows the `.htaccess` file they belong in and whether they are there. Click **Install rules** to add them. Total CMS creates the file when it does not exist and adds to the end of it when it does.

**Pretty URLs** builds the rules that turn `/blog/my-post` into `/blog/post.php?id=my-post` for a collection whose pages are PHP files (a Stacks site, for example). Pick the collection, enter the page, click **Generate Rules**, then **Add to .htaccess**. The rules you added are listed on the page, each with a Remove button.

What Total CMS does to keep your site safe:

- **It tests first.** Before the first write it makes a small folder in your document root, puts a test rule in it and requests it. When the server answers the rule with an error, or ignores `.htaccess` rewrite rules, nothing is written and the page tells you what to ask your host for.
- **It keeps a copy.** The first time it changes a file that already exists, it saves the file beside it as `.htaccess.tcms-backup-<date>-<time>`.
- **It changes only its own block.** Everything it writes sits between `# BEGIN Total CMS` and `# END Total CMS`. Your own rules outside those lines are never touched. A change you make between the two lines is replaced the next time the rules are saved, so put your own rules outside the block.
- **It checks afterwards.** After the write it requests a plain file of your site again. When the site no longer answers, it puts the old file back.
- **It never replaces a file it cannot keep.** A file the web server cannot read is left alone, because Total CMS could not carry its contents over. A `.htaccess` that is a link to a file elsewhere stays a link, and the rules go into the file it points at.

Some servers cannot reach their own address, or sit behind a login, and then the test gets no clear answer. The page says so and offers **Install without the test**. Use it when you know rewrite rules already work on the server.

The page warns you when a rule earlier in the file already sends every request somewhere else (a WordPress block, for example): rules after such a rule are never reached. Move that rule below the Total CMS block or remove it.

Only a super admin can change the file. A user whose access group includes the **Rewrite Rules** utility can read the page and copy the rules. On Nginx there is no button, because Nginx does not read `.htaccess` files: the page shows the rules to copy into the [server configuration](docs/operations/nginx). On a Composer install whose document root is `public/`, the rules ship in `public/.htaccess` and the page reports them as in place.

**Utilities → Server Checker** shows the same status in one line.

## What Ships in the Box

A Composer install (`composer create-project totalcms/totalcms`) drops these `.htaccess` files into your project automatically:

| File | Purpose |
|------|---------|
| `public/.htaccess` | Front-controller rewrite — routes every non-file/non-directory request through `index.php`. |
| `tcms-data/.htaccess` | Hard-denies direct access to the data directory so collections, uploads, and secrets are never served by the web server. |
| `.htaccess` (project root) | **Only present when `public/` is NOT your docroot.** Redirects `/` into `public/` so subpath installs work without changing the docroot. |

Zip installs and the Stacks plugin layout ship the same files. If you are installing from a custom source and don't see them, the snippets below are the canonical content.

> **You only need the project-root `.htaccess` when your docroot is one level above `public/`.** If you point Apache's `DocumentRoot` directly at `public/` (the recommended layout — see [Filesystem](docs/operations/filesystem)), only the two files inside `public/` and `tcms-data/` matter.

## The Setup Wizard Snippet

The Setup Wizard's **Server Configuration** step inspects your environment and generates the exact rewrite rules you need, including:

- The right URL prefix when `public/` lives below your docroot.
- An explicit deny rule for `tcms-data/` when it sits inside your docroot.

On Apache and LiteSpeed the step has an **Install these rules** button under the snippet. It does what [Utilities → Rewrite Rules](#install-the-rules-from-the-admin) does and takes you to that page in the admin, which shows the result. Copy the cron command first; you can also find it later under Utilities → Job Queue.

The wizard closes when setup is complete. After that, find the same rules and the same button in **Utilities → Rewrite Rules**.

## Standalone Install — `public/` as the Docroot

This is the recommended layout: point Apache's `DocumentRoot` at `public/` and only the front-controller rule is needed.

`public/.htaccess`:

```apacheconf
# Redirect to front controller
RewriteEngine On
# RewriteBase /
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [QSA,L]
```

`tcms-data/.htaccess`:

```apacheconf
# Deny direct access to all files and folders in tcms-data
# This protects sensitive data including API keys, collections, and user data
<IfModule mod_authz_core.c>
	Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
	Order deny,allow
	Deny from all
</IfModule>
```

The `mod_authz_core` block is the Apache 2.4+ syntax; the fallback covers older Apache 2.2 hosts.

## Subdirectory Install — Docroot Above `public/`

If your docroot is the project root (so URLs look like `https://example.com/index.php` but the front controller is actually at `public/index.php`), add this `.htaccess` at the **project root** to bridge them:

```apacheconf
RewriteEngine On

# Don't rewrite if "public/" is already in the path
RewriteCond %{REQUEST_URI} !public/
RewriteRule ^$ public/ [L]

RewriteCond %{REQUEST_URI} !public/
RewriteRule ^(.*)$ public/$1 [L]
```

`public/.htaccess` is still required — the project-root file rewrites the URL *into* `public/`, then the rules in `public/.htaccess` take over and route the request through `index.php`.

## Stacks Plugin Install

When Total CMS is installed as a Stacks plugin at `/rw_common/plugins/stacks/tcms/`, the document root sits well above `public/`. Stacks does not publish an `.htaccess` file, so the rules have to be added on the server. The quick way is **Install rules** in [Utilities → Rewrite Rules](#install-the-rules-from-the-admin), which writes the catch-all rules described under Option 2 below, with the paths of your install. To write them by hand instead, add the following to your docroot `.htaccess` to bridge the gap:

```apacheconf
RewriteEngine On

# Redirect all other requests to /rw_common/plugins/stacks/tcms/public
RewriteCond %{REQUEST_URI} ^/rw_common/plugins/stacks/tcms/
RewriteCond %{REQUEST_URI} !^/rw_common/plugins/stacks/tcms/public/
RewriteRule ^(.*)$ rw_common/plugins/stacks/tcms/public/$1 [L]

# Process requests through index.php if not a file or directory
RewriteCond %{REQUEST_URI} ^/rw_common/plugins/stacks/tcms/public/
RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-f
RewriteCond %{DOCUMENT_ROOT}%{REQUEST_URI} !-d
RewriteRule ^rw_common/plugins/stacks/tcms/public/.*$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
```

Adjust the install path if you mounted the plugin somewhere other than `/rw_common/plugins/stacks/tcms/`.

### Root-level Endpoints (MCP, OAuth, `.well-known/*`)

The rules above only route requests *inside* `/rw_common/plugins/stacks/tcms/`. Several Total CMS endpoints live at the **site root** and won't be reached without additional rewrites:

| Endpoint | Used by |
|---|---|
| `/.well-known/mcp.json` | AI-agent MCP discovery |
| `/mcp` | The MCP endpoint itself (JSON-RPC + SSE) |
| `/.well-known/oauth-authorization-server` | OAuth 2.1 discovery (RFC 8414) — Claude/Cursor fetch this first |
| `/.well-known/jwks.json` | JWK Set for access-token verification (RFC 7517) |
| `/oauth/authorize`, `/oauth/token`, `/oauth/register`, `/oauth/revoke` | OAuth authorization, token exchange, dynamic client registration, revocation |

Without these wired up, MCP can still work with API-key auth (`X-API-Key` header), but Claude/Cursor's "connect to my CMS" flows — which depend on OAuth discovery — will fail. Pick one of the two options below.

#### Option 1 — Targeted rewrites (recommended default)

Route only the specific T3 root-level endpoints. Add **above** the two existing Stacks rules in your docroot `.htaccess`:

```apacheconf
# MCP discovery + endpoint
RewriteRule ^\.well-known/mcp\.json$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
RewriteRule ^mcp(/.*)?$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]

# OAuth discovery + endpoints
RewriteRule ^\.well-known/oauth-authorization-server$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
RewriteRule ^\.well-known/jwks\.json$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
RewriteRule ^oauth/(authorize|token|register|revoke)$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]

# Automation webhooks (POST /automations/<id>)
RewriteRule ^automations/.+$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]

# Commerce: the cart, checkout, order pages and payment webhooks
RewriteRule ^commerce/.+$ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
```

This preserves the host site's 404 behavior — any URL not on this list and not a real file still falls through to Apache's `ErrorDocument 404` (or the host's custom 404 page).

#### Option 2 — Catch-all (anything-not-on-disk routes through T3)

If you want Total CMS to own every unmatched URL at the site root — useful when T3 is the primary content layer and Stacks is just hosting it — append this **after** the two existing Stacks rules:

```apacheconf
# Route everything that isn't a real file or directory through Total CMS
RewriteCond %{REQUEST_FILENAME} !-d
RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ rw_common/plugins/stacks/tcms/public/index.php [QSA,L]
```

**Trade-off:** typos and missing pages anywhere on the site now hit Total CMS's 404 instead of the host's. Stacks-built pages survive (they exist on disk as `/about/index.html` directories), and any future root-level T3 endpoint works automatically without touching `.htaccess` again. If your Stacks site has a hand-styled 404 page you want to keep, use Option 1 instead.

Both options are compatible with the [common customizations](#common-customizations) below — HTTPS redirect, security headers, compression, etc.

## Common Customizations

The snippets below are optional. Add them to `public/.htaccess` (or your docroot `.htaccess`) to harden, accelerate, or shape your install. Each block is independent — pick the ones you need.

### Force HTTPS

Redirect every request to HTTPS. Run after `RewriteEngine On`, before the front-controller rule:

```apacheconf
# Force HTTPS
RewriteCond %{HTTPS} off
RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```

If you are behind a proxy or load balancer that terminates TLS, swap the condition for the forwarded-protocol header:

```apacheconf
RewriteCond %{HTTP:X-Forwarded-Proto} !https
RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```

### Force `www` (or strip it)

Canonicalize the host name. Force `www`:

```apacheconf
RewriteCond %{HTTP_HOST} ^example\.com [NC]
RewriteRule ^(.*)$ https://www.example.com/$1 [L,R=301]
```

Strip `www`:

```apacheconf
RewriteCond %{HTTP_HOST} ^www\.example\.com [NC]
RewriteRule ^(.*)$ https://example.com/$1 [L,R=301]
```

### Security Headers

The `public/.htaccess` that ships with Total CMS already sends `X-Frame-Options`, `X-Content-Type-Options` and `Referrer-Policy`, with HSTS commented out. It uses `setifempty`, so the admin's own headers aren't doubled. To set them in the server config instead, or to add `Permissions-Policy`:

```apacheconf
<IfModule mod_headers.c>
	Header set X-Content-Type-Options "nosniff"
	Header set X-Frame-Options "SAMEORIGIN"
	Header set Referrer-Policy "strict-origin-when-cross-origin"
	Header set Permissions-Policy "geolocation=(), microphone=(), camera=()"
	# Only enable HSTS once you're confident HTTPS is fully working.
	# Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
</IfModule>
```

Total CMS already sets a Content Security Policy via middleware — don't add a `Content-Security-Policy` header here unless you intend to override it.

### Compression

Compress text-based responses with `mod_deflate`:

```apacheconf
<IfModule mod_deflate.c>
	AddOutputFilterByType DEFLATE text/html text/plain text/css text/javascript
	AddOutputFilterByType DEFLATE application/javascript application/json application/xml
	AddOutputFilterByType DEFLATE image/svg+xml
</IfModule>
```

### Static Asset Caching

Far-future cache headers on hashed assets:

```apacheconf
<IfModule mod_expires.c>
	ExpiresActive On
	ExpiresByType image/jpeg "access plus 1 year"
	ExpiresByType image/png "access plus 1 year"
	ExpiresByType image/webp "access plus 1 year"
	ExpiresByType image/svg+xml "access plus 1 month"
	ExpiresByType text/css "access plus 1 month"
	ExpiresByType application/javascript "access plus 1 month"
	ExpiresByType font/woff2 "access plus 1 year"
</IfModule>
```

Vite-built assets carry content hashes in their filenames, so they can safely use immutable caching:

```apacheconf
<IfModule mod_headers.c>
	<FilesMatch "\.([0-9a-f]{8,})\.(js|css|woff2)$">
		Header set Cache-Control "public, max-age=31536000, immutable"
	</FilesMatch>
</IfModule>
```

### Block Hidden Files

Belt-and-braces protection for any other dotfiles in your tree (`.env`, `.git`, etc.):

```apacheconf
<FilesMatch "^\.">
	Order Allow,Deny
	Deny from all
</FilesMatch>
```

Note that `tcms-data/.htaccess` already blocks `tcms-data/` entirely. This rule covers stray dotfiles elsewhere.

### Disable Directory Listings

If you ever serve a directory that has no `index.php` or `index.html`, this prevents Apache from listing its contents:

```apacheconf
Options -Indexes
ServerSignature Off
```

## PHP Settings via `.htaccess`

The `public/.htaccess` shipped with Total CMS contains a commented hint for session lifetime:

```apacheconf
# Session Configuration
# Set session timeout to 24 hours (86400 seconds) for non-persistent logins
# php_value session.gc_maxlifetime 86400
```

Uncomment it if your host runs PHP as an Apache module (`mod_php`). It will have **no effect** under PHP-FPM or PHP-CGI — those configurations ignore `php_value` directives in `.htaccess`. For PHP-FPM, set the value in your pool's `www.conf` instead:

```ini
php_admin_value[session.gc_maxlifetime] = 86400
```

Total CMS's "Keep me logged in" persistent sessions are handled separately from `session.gc_maxlifetime` and aren't affected by this setting.

## Required Apache Modules

The rewrite rules need `mod_rewrite` enabled. The header and caching customizations rely on additional modules:

| Module | Used by |
|--------|---------|
| `mod_rewrite` | Front-controller routing (required) |
| `mod_headers` | Security headers, immutable asset caching |
| `mod_deflate` | Response compression |
| `mod_expires` | Far-future cache headers |
| `mod_authz_core` | Modern `Require all denied` syntax in `tcms-data/.htaccess` |

On Debian/Ubuntu, enable them with `a2enmod rewrite headers deflate expires` and restart Apache.

The vhost (or virtual host configuration) for the site must also include `AllowOverride All` (or at minimum `AllowOverride FileInfo Limit AuthConfig`) for the `.htaccess` files to take effect:

```apacheconf
<Directory /var/www/totalcms/public>
	AllowOverride All
	Require all granted
</Directory>
```

If `.htaccess` rules appear to be ignored, this is the first thing to check.

## Verifying Your Configuration

After installing or editing `.htaccess` files:

1. Reload Apache: `systemctl reload apache2` (Debian/Ubuntu) or `apachectl graceful` (other distros).
2. Visit your Total CMS admin URL — you should land on the login page or the wizard.
3. Request a route that doesn't map to a file, e.g. `/sitemap`. If you get a 404 from Apache (not Total CMS), the rewrite rule isn't firing — check `AllowOverride` in the vhost and that `mod_rewrite` is loaded.
4. Try to fetch a `tcms-data/` file directly (e.g. `https://example.com/tcms-data/auth/.meta.json`). Apache should respond with 403. If you see the file content, the `tcms-data/.htaccess` rule isn't being applied — again, check `AllowOverride`.

## Troubleshooting

**500 Internal Server Error after editing `.htaccess`.** Apache rejects malformed `.htaccess` files with a 500. Check `error.log` — the failing line number is in the message. Common culprits: a stray `<IfModule>` without a matching `</IfModule>`, or a `Header` directive when `mod_headers` isn't loaded.

**Rules appear to be ignored.** `AllowOverride None` in the vhost disables `.htaccess` processing site-wide. Set it to `All` for the directory containing your Total CMS files.

**404 on `/admin` or other Total CMS URLs.** The front-controller rewrite isn't firing. Confirm `mod_rewrite` is loaded (`apachectl -M | grep rewrite`) and that the `.htaccess` files are present and readable.

**Static assets return 404.** The "pass through real files" guard (`RewriteCond %{REQUEST_FILENAME} -f`) should let real files through untouched. If it isn't, check that the request path matches a real file relative to the directory containing the `.htaccess` — symlinks across docroots can break the check.
