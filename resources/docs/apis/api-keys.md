---
title: "API Keys"
description: "Create and manage token-based API keys for Total CMS REST API authentication with scoped method and path permissions and usage tracking."
---

# API Keys

API keys provide secure, token-based authentication for accessing Total CMS's REST API without requiring user session authentication. They are ideal for headless CMS implementations, mobile applications, third-party integrations, and automated workflows.

## When to Use API Keys

API keys are recommended for:

- **Headless CMS Applications**: Frontend applications that consume content via the REST API
- **Mobile Applications**: iOS, Android, or cross-platform apps accessing CMS content
- **Third-Party Integrations**: External services or platforms integrating with Total CMS
- **Automated Workflows**: Scripts, cron jobs, or CI/CD pipelines that need API access
- **Microservices**: Distributed architectures where services communicate via APIs

For traditional web applications with user login, session-based authentication is typically more appropriate.

## Creating and Managing API Keys

### Accessing API Key Management

Navigate to **Utilities** → **API Keys** in the admin interface, or visit `/admin/utils/api-keys` directly.

### Creating a New API Key

1. Click **"Create New API Key"**
2. Enter a descriptive **Name** (e.g., "Mobile App", "Blog Integration", "Analytics Service")
3. Configure **Scopes** (HTTP methods and paths)
4. Click **"Create API Key"**
5. **Copy the generated key immediately** - it will only be displayed once

### Viewing Existing Keys

The API Keys page displays:
- **Name**: Descriptive identifier for the key
- **Masked Key**: Partial key display (e.g., `tcms_****...****1234`) for security
- **Last Used**: Timestamp of most recent API request with this key
- **Actions**: Delete button for revoking access

### Deleting API Keys

Click the **Delete** button next to any key to permanently revoke access. This action cannot be undone.

## Permission Scopes

API keys use a scope-based permission system with two dimensions: HTTP methods and path restrictions.

### HTTP Methods

Control which HTTP operations the API key can perform:

- **GET**: Read-only access (view collections, objects, schemas)
- **POST**: Create new resources (add objects, collections)
- **PUT**: Update existing resources (modify objects, collections)
- **DELETE**: Remove resources (delete objects, collections)
- **PATCH**: Partial updates to resources

**Examples:**
- Read-only key: `GET` only
- Content editor key: `GET`, `POST`, `PUT`
- Full access key: `GET`, `POST`, `PUT`, `DELETE`, `PATCH`

### Path Restrictions

Limit which API endpoints the key can access using path prefixes.

#### Universal Access

Use `*` to allow access to all API endpoints:

```
Allowed Paths: *
```

This key can access any API route.

#### Specific Collections

Restrict access to specific collections:

```
Allowed Paths: /api/collections/blog
```

This key can access:
- `/api/collections/blog` (list blog objects)
- `/api/collections/blog/123` (view/edit specific blog object)
- `/api/collections/blog/new` (create new blog object)

#### Multiple Paths

Add multiple path restrictions by clicking **"Add Path"**:

```
Allowed Paths:
  /collections/blog
  /collections/news
  /collections/events
```

This key can access blog, news, and events collections, but not products, gallery, etc.

#### Path Matching Behavior

**Important**: Total CMS uses prefix-based matching with `str_starts_with()`, so you do NOT need to add `/*` wildcards.

**Example:**
- Allowed path: `/api/collections/blog`
- Matches: `/api/collections/blog`, `/api/collections/blog/123`, `/api/collections/blog/456/edit`
- Does NOT match: `/api/collections/products`, `/api/settings`

**Common Patterns:**

| Allowed Path | Matches | Use Case |
|-------------|---------|----------|
| `*` | All routes | Full API access |
| `/collections` | All content collections | Access to all content. A [collection of users](#user-collections) is reached only by naming it |
| `/api/collections/blog` | Blog collection only | Blog-specific integration |
| `/api/settings` | Settings API | Configuration management |
| `/schemas` | Schema reads | Reading schemas (creating, changing and deleting schemas needs an admin login, not a key) |

### Combining Scopes

Scopes work together - both HTTP methods AND paths must match for a request to be authorized.

**Example: Read-Only Blog Access**
- HTTP Methods: `GET`
- Allowed Paths: `/api/collections/blog`
- Result: Can view blog objects, cannot create/edit/delete

**Example: Full Blog Editor**
- HTTP Methods: `GET`, `POST`, `PUT`, `DELETE`
- Allowed Paths: `/api/collections/blog`
- Result: Complete blog management, no access to other collections

**Example: Multi-Collection Content Editor**
- HTTP Methods: `GET`, `POST`, `PUT`
- Allowed Paths: `/api/collections/blog`, `/api/collections/news`, `/api/collections/events`
- Result: Can view and edit three collections, cannot delete

### User Collections

**All Collections means the site's content.** A collection of users says who signs in and who runs the site, so a key reaches one only when you select that collection by name. A collection of users is the `auth` collection and any other collection on the `auth` schema or a schema that inherits from it (members, customers).

| The key has | Content collections | A collection of users |
|---|---|---|
| All endpoints (`*`) and every method | Yes | Yes. This is the full admin key |
| All endpoints (`*`) with fewer methods | Yes | No |
| All Collections (`/collections`) | Yes | No |
| All Collections plus `/collections/members` | Yes | `members` only |
| `/collections/members` | No | `members` only |

"No" covers reading as well as writing: a user record holds an email address and the user's groups. The call answers `403`.

A key that names a collection of users reaches it like any other collection, as far as its methods go. It creates, changes and deletes users there, and sets their groups, the `admin` group included. Name the `auth` collection only on a key you would trust with an admin login.

The rule is part of the key's path check, so it covers the REST API, the uploads API and webhooks. Three other permissions reach collections their own way:

- **MCP** (`/mcp`): a limited key reaches a collection over MCP only where that collection's MCP access is `apikey` or wider. The default is `admin`, which keeps user collections out.
- **Content Import** (`/import`): seeds the objects in the file it is sent, users included. It never creates or changes an admin account.
- **Sync Manager** (`/sync`): carries a super admin's authority for everything a push holds. Keep such a key as safe as an admin password.

In the form, choose **Specific endpoints**, then tick the user collections under **Choose Specific Collections**. Tick **All Collections** as well when the key also needs the site's content.

### Keys over MCP

Add `/mcp` to a key's paths to let it reach the [MCP server](docs/mcp/server#api-key-authorization). `/mcp` opens the endpoint only; what the key reaches there comes from its other paths. A key limited to `/api/collections/blog` reaches the blog collection and nothing else, and only while blog's MCP access is **API keys** or wider: a collection or data view left at **Admin only** stays closed to limited keys. Data views work the same way through `/dataviews/{id}/data`. The key's HTTP methods decide which MCP tools it gets, as they decide what it may do over REST: GET to read, POST to create, PUT or PATCH to update. Schemas and collection settings stay read-only to a limited key whatever its methods, as they are over REST. A GET-only key is a read-only MCP key; it needs no POST to connect, although every MCP call is a POST. Only an All endpoints (`*`) key with every method is an admin over MCP.

## Using API Keys

### Header Authentication (Recommended)

Include the API key in the `X-API-Key` header:

```bash
curl -H "X-API-Key: tcms_1234567890abcdef1234567890abcdef" \
     https://yoursite.com/api/collections/blog
```

**JavaScript Example:**
```javascript
fetch('https://yoursite.com/api/collections/blog', {
  headers: {
    'X-API-Key': 'tcms_1234567890abcdef1234567890abcdef'
  }
})
```

**PHP Example:**
```php
$ch = curl_init('https://yoursite.com/api/collections/blog');
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'X-API-Key: tcms_1234567890abcdef1234567890abcdef'
]);
$response = curl_exec($ch);
```

### Authorization: Bearer Header

You can also send the key as a standard Bearer token:

```bash
curl -H "Authorization: Bearer tcms_1234567890abcdef1234567890abcdef" \
     https://yoursite.com/api/collections/blog
```

**Note**: API keys are only read from the `X-API-Key` or `Authorization: Bearer` request headers. There is no query-parameter (`?api_key=…`) authentication.

### Authentication Precedence

On endpoints that accept both methods, Total CMS checks in this order:
1. OAuth Bearer token (if already validated upstream)
2. API key (if an `X-API-Key` or `Authorization` header is present — an
   invalid key is rejected with an error and never falls back to the
   session cookie)
3. Session authentication (state-changing requests additionally require
   the CSRF token — see [REST API](docs/apis/rest-api))

## Security Best Practices

### Key Management
- **Store keys securely**: Use environment variables or secure vaults, never commit to version control
- **Use specific scopes**: Grant minimum necessary permissions (principle of least privilege)
- **Rotate keys regularly**: Create new keys and revoke old ones periodically
- **Monitor usage**: Check "Last Used" timestamps to identify unused or compromised keys

### Scope Configuration
- **Avoid universal access (`*`)**: Use specific paths unless truly needed
- **Separate keys by purpose**: Create different keys for different integrations
- **Read-only when possible**: Use `GET` only for display-only integrations
- **No DELETE for external services**: Reserve deletion permissions for trusted systems

### Network Security
- **Use HTTPS**: Always use encrypted connections in production
- **Restrict by IP**: Consider firewall rules for server-to-server integrations
- **Header authentication**: Keys are only accepted via the `X-API-Key` or `Authorization: Bearer` headers — never in the URL

### Incident Response
- **Immediate revocation**: Delete compromised keys immediately
- **Audit access**: Review API access logs for unauthorized activity
- **Key regeneration**: Create new keys after security incidents

## Last Used Tracking

Total CMS automatically tracks the last time each API key was used. This helps:

- **Identify unused keys**: Revoke keys that haven't been used recently
- **Detect suspicious activity**: Unexpected usage patterns may indicate compromise
- **Audit compliance**: Demonstrate API access patterns for security reviews
- **Debugging**: Confirm integrations are actively using their assigned keys

Last used timestamps appear in the API Keys management interface and update with each successful API request.

## Related Documentation

- [REST API Documentation](docs/apis/rest-api) - Complete API endpoint reference
- [Field Settings](docs/fields/styled-text) - Field configuration options
- [Collections](docs/collections/settings) - Collection types and management

## Troubleshooting

### "Invalid API key" Error

The answer is `401`: the site does not know this key.

**Causes:**
- Key was deleted or revoked
- Key is not properly formatted (should start with `tcms_`)
- Key was not copied completely during creation

**Solution:** Create a new API key and update your integration.

### "This API key does not allow ..." Error

The answer is `403`: the key is right, but it does not grant this call. A new key will not help; the grants need to change. (Before 3.7.0 this case also answered `401`, with the message "Invalid API key or insufficient permissions".)

**Causes:**
- HTTP method not allowed in key scopes (e.g., trying POST with GET-only key)
- Path not allowed in key scopes (e.g., accessing `/api/collections/products` when only `/api/collections/blog` is permitted)
- The collection holds users and the key does not name it. All Collections and `*` with fewer than every method do not reach a collection of users: see [User Collections](#user-collections)

**Solution:** Edit the API key scopes or create a new key with appropriate permissions.

### Path Matching Not Working

**Common Mistake:** Adding `/*` to paths (not needed)

**Incorrect:**
```
Allowed Paths: /api/collections/blog/*
```

**Correct:**
```
Allowed Paths: /api/collections/blog
```

Path matching uses prefix matching, so `/api/collections/blog` automatically matches `/api/collections/blog/123` and all sub-paths.
