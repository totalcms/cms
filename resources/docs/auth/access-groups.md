---
title: "Access Groups"
description: "Configure access groups in Total CMS to control CRUD permissions for collections, restrict admin dashboard access, and manage user roles."
---

# Access Groups

Access groups provide fine-grained permission control for Total CMS, allowing you to restrict what users can access and modify in both the admin dashboard and via the REST API.

## Overview

Access groups work at two levels:

1. **Middleware Enforcement**: Routes are protected by middleware that checks permissions before allowing access
2. **UI Controls**: Template helper functions hide/show UI elements based on permissions

Super admin users (members of the `admin` group in the default `auth` collection) bypass all access checks automatically.

### Users without a group

A user of the default `auth` collection who belongs to no group gets the built-in `default` group, which reads every collection and schema and changes nothing.

A member of any other auth collection, such as one that takes [public registrations](docs/forms/options#public-registration-forms), gets no permissions without a group. They can sign in, open pages gated to signed-in users, download files whose File Access Groups include `default`, and edit their own profile. They can't read or change collections through the admin, the REST API or MCP. To give members that, add a group to the collection's **Registration Groups** or assign one yourself.

Before 3.6.5, these members also got the `default` group, so anyone who signed up could read every collection through the REST API, including drafts and the admin users' names and email addresses.

## Access Group Structure

Access groups are defined in `tcms-data/.system/access-groups.json`:

```json
{
    "groups": [
        {
            "id": "editor",
            "description": "Blog and news editor",
            "permissions": {
                "collectionsMeta": {
                    "operations": ["read"],
                    "all": false,
                    "allowed": ["blog", "news"]
                },
                "collections": {
                    "operations": ["create", "read", "update", "delete"],
                    "all": false,
                    "allowed": ["blog", "news"]
                },
                "schemas": {
                    "operations": ["read"],
                    "all": false,
                    "allowed": ["blog", "news"]
                },
                "builder": true,
                "mailer": false,
                "playground": true,
                "docs": true,
                "utils": {
                    "all": false,
                    "allowed": ["cache-manager"]
                },
                "settings": {
                    "all": false,
                    "allowed": []
                }
            }
        }
    ]
}
```

Manage groups in **Utilities → Access Groups**, or from the command line with `tcms access-group:list`, `access-group:get`, `access-group:set` and `access-group:patch` — see [CLI](docs/extensions/cli#access-group-commands). Don't edit the file by hand: a misspelled section or operation saves a group that quietly grants nothing, which the CLI refuses.

## CRUD Operations

Total CMS uses CRUD (Create, Read, Update, Delete) operations for fine-grained permission control:

- **`create`** - Create new resources/objects
- **`read`** - View/list/fetch resources
- **`update`** - Modify existing resources
- **`delete`** - Delete/remove resources

These operations replace the older HTTP method approach and provide clearer, more intuitive permission control.

## Permission Types

### Collections

Collections have two separate permission levels:

#### Collection Settings (`collectionsMeta`)

Controls access to managing collection definitions (creating/editing/deleting collections themselves):

```json
"collectionsMeta": {
    "operations": ["read", "update"],
    "all": false,
    "allowed": ["blog", "news"]
}
```

- **`create`** - Create new collections
- **`read`** - View collection definitions
- **`update`** - Edit collection settings
- **`delete`** - Delete collections

#### Collection Objects (`collections`)

Controls access to objects within collections:

```json
"collections": {
    "operations": ["create", "read", "update", "delete"],
    "all": true,
    "allowed": []
}
```

- **`create`** - Create new objects
- **`read`** - View/list objects
- **`update`** - Edit objects
- **`delete`** - Delete objects
- **`all`** - If `true`, access all collections; if `false`, only those in `allowed`
- **`allowed`** - Array of specific collection IDs

**Owned collections.** A grant on a collection covers every object in it — unless the collection names an [`ownerProperty`](docs/collections/settings#ownerproperty). Then anyone who is not a super admin is limited to the objects they created: the same `read`/`update`/`delete` grant, applied to their own objects only, with the owner stamped on create. Access groups decide *which collections*; the owner property decides *which objects*. Use it for member-submitted content, guest authors, and anything where "yours" matters. The owner property can be a list of user ids for shared ownership, and [`ownerCollection`](docs/collections/settings#ownercollection) limits owners to one auth collection.

**User collections.** A collection of users (schema `auth`, or one that inherits it) has rules of its own, because its records decide who can sign in and what they can reach.

**The default auth collection** (the one named in the auth settings) holds the site's admins, so no access group grants a write to it:

- Only a super admin or an API key creates, changes or deletes its users. For anyone else the request is refused with `403`, whatever their group grants, and the admin shows a notice instead of the form.
- A signed-in user can still save their own record: name, email, password and the other profile fields. They cannot change their own `groups`, `active`, `expiration`, `maxLoginCount`, `passkeys`, `loginCount`, `lastlogin` or `created`: the save succeeds, those fields keep their stored values, and `access.log` records a "Privileged field write neutralized" warning.
- A grant of `read` still lets a group read the collection.
- Sign-up, password reset, email verification and passkeys are the site's own writes and work as before.

**Any other auth collection** follows its grants. This is how staff who are not admins manage members:

- A signed-in user whose group grants `update` there may change the account fields (`groups`, `active`, `expiration`, `maxLoginCount`, `passkeys`, `loginCount`, `lastlogin`, `created`) of existing users, and one whose group grants `create` may set them on new users.
- The `admin` group is never part of this. Only a super admin or an API key adds or removes it, in any collection.
- Everyone else is held to the stored values of those fields: a member saving their own profile without such a grant, an anonymous visitor, and an OAuth or MCP client.

Treat `update` on such a collection as the right to decide what its users can reach: whoever holds it can put a user of that collection in any group except `admin`. To keep one of these fields admin-only in your own auth schema, mark it [`"protected": true`](docs/schemas/validation#protected).

A refusal is the same `403` "Access denied" whichever check made it; the access log records which, as `reason: group` (the group did not grant the operation), `reason: admin-only` (a write to a user of the default auth collection by someone who is not an admin), `reason: owner` (the object belongs to someone else) or `reason: protected` (a non-admin write to a [protected](docs/schemas/validation#protected) property through a property route, or a clone or collection import refused on a collection with protected properties, or a clone whose body names another target collection).

### Schemas

```json
"schemas": {
    "operations": ["create", "read", "update", "delete"],
    "all": false,
    "allowed": ["blog", "product"]
}
```

- **`create`** - Create new schemas
- **`read`** - View schemas
- **`update`** - Edit schemas
- **`delete`** - Delete schemas
- **`all`** - If `true`, access all schemas; if `false`, only those in `allowed`
- **`allowed`** - Array of specific schema names

### Site Builder

```json
"builder": true  // or false
```

Simple boolean for full access or no access to the Site Builder (pages and templates). Groups saved before this permission existed fall back to their legacy `templates` value.

### Settings

```json
"settings": {
    "all": false,
    "allowed": ["general", "cache"]
}
```

- **`all`** - If `true`, access all settings sections
- **`allowed`** - Array of specific setting section names (e.g., "general", "cache", "auth", "mailer")

### Extensions

```json
"extensions": {
    "all": true,
    "allowed": []
}
```

- **`all`** - If `true`, the group can see and use every extension's admin surface
- **`allowed`** - Array of extension IDs (e.g., `"acme/seo-pro"`) when `all` is `false`

Controls which extensions' **nav items, dashboard widgets, and admin pages** this group can see and open. It only applies to extension pages registered with `permission: 'any'` — pages an extension marks `admin` always require a super admin, and groups cannot widen that. Groups saved before this block existed behave as `all: true`, so restricting is always an explicit operator choice. The form only lists extensions that actually register admin surface.

### Utils

```json
"utils": {
    "all": false,
    "allowed": ["cache-manager", "jumpstart"]
}
```

- **`all`** - If `true`, access all utility pages
- **`allowed`** - Array of specific utility page names

Some utilities also gate the API routes behind their page: `cache` for clearing caches and dev mode, `import` for the site importers, and `jobqueue` or `import` for clearing the job queue.

`rewrite-rules` lets a user open Utilities → Rewrite Rules and copy the rules. Installing them changes the site's `.htaccess` file, which only a super admin can do. (Before 3.7 this utility was the Pretty URL Builder, named `pretty-url`; a group that listed it needs `rewrite-rules` instead.)

### Boolean Permissions

Simple `true`/`false` for features without granular control:

- **`builder`** - Access to the Site Builder, including template editing (groups saved before this permission existed fall back to their legacy `templates` value)
- **`mailer`** - Access to mailer/email functionality
- **`playground`** - Access to Twig playground
- **`dataviews`** - Access to Data Views
- **`commerce`** - Access to the store's orders, on a site with [Commerce](docs/commerce/overview): see orders, mark items as sent, keep notes, resend a receipt. Refunds and cancelling stay with super admins. Groups saved before this permission existed read as `false`, and no built-in group has it except `admin`
- **`docs`** - Access to documentation
- **`inlineEdit`** - May edit values in place (the pencil in collection tables). Also requires `update` on the collection, and the site-wide **Settings → Dashboard → Inline Editing** switch. Groups saved before this permission existed read as `true`, so nothing changes on upgrade

## Twig Helper Functions

Total CMS provides helper functions to check permissions in your templates, allowing you to hide/show UI elements based on the current user's access groups.

### Collections

**Check specific collection object access:**
```twig
{% if cms.auth.canAccessCollection('blog', 'read') %}
    <a href="/admin/collections/blog">View Blog Posts</a>
{% endif %}

{% if cms.auth.canAccessCollection('blog', 'create') %}
    <a href="/admin/collections/blog/new">New Post</a>
{% endif %}

{% if cms.auth.canAccessCollection('blog', 'update') %}
    <button>Edit Post</button>
{% endif %}

{% if cms.auth.canAccessCollection('blog', 'delete') %}
    <button class="delete">Delete Post</button>
{% endif %}
```

**Check general collection object access:**
```twig
{% if cms.auth.canAccessCollectionsOperation('read') %}
    <p>You can view collections</p>
{% endif %}
```

**Check collection metadata access:**
```twig
{% if cms.auth.canAccessCollectionMeta('blog', 'read') %}
    <a href="/admin/collections/blog/settings">View Collection Settings</a>
{% endif %}

{% if cms.auth.canAccessCollectionMeta('blog', 'update') %}
    <button>Edit Collection Settings</button>
{% endif %}

{% if cms.auth.canAccessCollectionMeta('blog', 'delete') %}
    <button class="delete">Delete Collection</button>
{% endif %}
```

**Check general collection metadata access:**
```twig
{% if cms.auth.canAccessCollectionsMetaOperation('read') %}
    <a href="/admin/collections">View Collections List</a>
{% endif %}

{% if cms.auth.canAccessCollectionsMetaOperation('create') %}
    <a href="/admin/collections/new">New Collection</a>
{% endif %}
```

**Get list of accessible collections:**
```twig
{% for collection in cms.getAccessibleCollections('read') %}
    <li>{{ collection }}</li>
{% endfor %}
```

### Schemas

**Check specific schema access:**
```twig
{% if cms.auth.canAccessSchema('blog', 'read') %}
    <a href="/admin/schemas/blog">View Blog Schema</a>
{% endif %}

{% if cms.auth.canAccessSchema('blog', 'update') %}
    <a href="/admin/schemas/blog/edit">Edit Schema</a>
{% endif %}

{% if cms.auth.canAccessSchema('blog', 'delete') %}
    <button class="delete">Delete Schema</button>
{% endif %}
```

**Check general schemas access:**
```twig
{% if cms.auth.canAccessSchemasOperation('read') %}
    <a href="/admin/schemas">View Schemas</a>
{% endif %}

{% if cms.auth.canAccessSchemasOperation('create') %}
    <a href="/admin/schemas/new">New Schema</a>
{% endif %}
```

### Site Builder

**Check Site Builder access (boolean):**
```twig
{% if cms.auth.canAccessBuilder() %}
    <a href="/admin/builder">Builder</a>
{% endif %}
```

### Extensions

**Check extension access (boolean):**
```twig
{% if cms.auth.canAccessExtension('acme/seo-pro') %}
    <a href="/admin/ext/acme/seo-pro/reports">SEO Reports</a>
{% endif %}
```

### Utils

**Check specific utils page:**
```twig
{% if cms.auth.canAccessUtil('cache-manager') %}
    <a href="/admin/utils/cache-manager">Cache Manager</a>
{% endif %}

{% if cms.auth.canAccessUtil('jumpstart') %}
    <a href="/admin/utils/jumpstart">JumpStart</a>
{% endif %}
```

**Check general utils access:**
```twig
{% if cms.auth.canAccessUtils() %}
    <a href="/admin/utils">Utils</a>
{% endif %}
```

### Boolean Permissions

**Check mailer access:**
```twig
{% if cms.auth.canAccessMailer() %}
    <a href="/admin/mailer">Mailer</a>
{% endif %}
```

**Check playground access:**
```twig
{% if cms.auth.canAccessPlayground() %}
    <a href="/admin/playground">Twig Playground</a>
{% endif %}
```

**Check docs access:**
```twig
{% if cms.auth.canAccessDocs() %}
    <a href="/admin/docs">Documentation</a>
{% endif %}
```

### Admin Check

**Check if user is super admin:**
```twig
{% if cms.auth.isAdmin() %}
    <div class="admin-only-feature">
        <a href="/admin/utils/access-groups">Manage Access Groups</a>
    </div>
{% endif %}
```

Super admins bypass all access checks and have full access to everything.

## Practical Examples

### Conditional Navigation Menu

```twig
<nav>
    {% if cms.auth.canAccessCollectionsMetaOperation('read') %}
    <a href="/admin/collections">Collections</a>
    {% endif %}

    {% if cms.auth.canAccessSchemasOperation('read') %}
    <a href="/admin/schemas">Schemas</a>
    {% endif %}

    {% if cms.auth.canAccessBuilder() %}
    <a href="/admin/builder">Builder</a>
    {% endif %}

    {% if cms.auth.canAccessUtils() %}
    <a href="/admin/utils">Utils</a>
    {% endif %}

    {% if cms.auth.isAdmin() %}
    <a href="/admin/utils/access-groups">Access Groups</a>
    {% endif %}
</nav>
```

### Filtered Collection List

```twig
<ul>
{% for collection in collections %}
    {% if cms.auth.canAccessCollection(collection.id, 'read') %}
    <li>
        <a href="/admin/collections/{{ collection.id }}">{{ collection.name }}</a>

        {% if cms.auth.canAccessCollection(collection.id, 'create') %}
        <a href="/admin/collections/{{ collection.id }}/new">New Item</a>
        {% endif %}

        {% if cms.auth.canAccessCollectionMeta(collection.id, 'update') %}
        <a href="/admin/collections/{{ collection.id }}/settings">Settings</a>
        {% endif %}
    </li>
    {% endif %}
{% endfor %}
</ul>
```

### Collection Object Actions

```twig
<div class="object-actions">
    {% if cms.auth.canAccessCollection(collection, 'create') %}
    <a href="/admin/collections/{{ collection }}/new" class="btn">New Object</a>
    {% endif %}

    {% if cms.auth.canAccessCollection(collection, 'update') %}
    <button class="btn" data-action="edit">Edit</button>
    {% endif %}

    {% if cms.auth.canAccessCollection(collection, 'delete') %}
    <button class="btn btn-danger" data-action="delete">Delete</button>
    {% endif %}
</div>
```

### Schema Management Buttons

```twig
<div class="schema-actions">
    {% if cms.auth.canAccessSchemasOperation('create') %}
    <a href="/admin/schemas/new" class="btn">New Schema</a>
    {% endif %}

    {% if cms.auth.canAccessSchema(schema.id, 'update') %}
    <a href="/admin/schemas/{{ schema.id }}/edit" class="btn">Edit</a>
    {% endif %}

    {% if cms.auth.canAccessSchema(schema.id, 'delete') %}
    <button class="btn btn-danger" data-schema="{{ schema.id }}">Delete</button>
    {% endif %}
</div>
```

## Common Access Group Configurations

### Full Admin

```json
{
    "id": "admin",
    "description": "Full administrative access",
    "permissions": {
        "collectionsMeta": {
            "operations": ["create", "read", "update", "delete"],
            "all": true,
            "allowed": []
        },
        "collections": {
            "operations": ["create", "read", "update", "delete"],
            "all": true,
            "allowed": []
        },
        "schemas": {
            "operations": ["create", "read", "update", "delete"],
            "all": true,
            "allowed": []
        },
        "builder": true,
        "mailer": true,
        "playground": true,
        "docs": true,
        "utils": {
            "all": true,
            "allowed": []
        },
        "settings": {
            "all": true,
            "allowed": []
        }
    }
}
```

### Content Editor

```json
{
    "id": "editor",
    "description": "Full CRUD access to specific collections",
    "permissions": {
        "collectionsMeta": {
            "operations": ["read"],
            "all": false,
            "allowed": ["blog", "news"]
        },
        "collections": {
            "operations": ["create", "read", "update", "delete"],
            "all": false,
            "allowed": ["blog", "news"]
        },
        "schemas": {
            "operations": ["read"],
            "all": false,
            "allowed": ["blog", "news"]
        },
        "mailer": false,
        "playground": true,
        "docs": true,
        "utils": {
            "all": false,
            "allowed": []
        },
        "settings": {
            "all": false,
            "allowed": []
        }
    }
}
```

### Read-Only Viewer

```json
{
    "id": "viewer",
    "description": "Read-only access to all collections",
    "permissions": {
        "collectionsMeta": {
            "operations": ["read"],
            "all": true,
            "allowed": []
        },
        "collections": {
            "operations": ["read"],
            "all": true,
            "allowed": []
        },
        "schemas": {
            "operations": ["read"],
            "all": true,
            "allowed": []
        },
        "builder": true,
        "mailer": false,
        "playground": true,
        "docs": true,
        "utils": {
            "all": false,
            "allowed": []
        },
        "settings": {
            "all": false,
            "allowed": []
        }
    }
}
```

### Single Collection Specialist

```json
{
    "id": "blogger",
    "description": "Full CRUD access to blog collection only",
    "permissions": {
        "collectionsMeta": {
            "operations": ["read"],
            "all": false,
            "allowed": ["blog"]
        },
        "collections": {
            "operations": ["create", "read", "update", "delete"],
            "all": false,
            "allowed": ["blog"]
        },
        "schemas": {
            "operations": ["read"],
            "all": false,
            "allowed": ["blog"]
        },
        "mailer": false,
        "playground": true,
        "docs": true,
        "utils": {
            "all": false,
            "allowed": []
        },
        "settings": {
            "all": false,
            "allowed": []
        }
    }
}
```

## Letting Members Review

A [like](docs/fields/like), [rating](docs/fields/rating) or [reviews](docs/fields/reviews) field or a [comments field](docs/fields/comments) keeps its reviews or comments in a collection of its own. Access groups on that collection decide who may write and who may moderate. In the examples below, `product-reviews` and `product-comments` are those collections.

**Members who review.** A member needs `create` on the reviews collection, and nothing else:

```json
"collections": {
    "operations": ["create"],
    "all": false,
    "allowed": ["product-reviews"]
}
```

- Without the grant, the member sees the rating but gets no form, and the rating route answers `403`.
- The member does not need `read`, `update` or `delete`. They read, change and remove their own review through the rating route, and the list of reviews is public. Whether they may change a review is the field's `allowChange` setting, not a grant.
- The grant does not let a member create reviews any other way. A new review or comment through the ordinary collection API, a form or MCP is refused for everyone but a super admin or an API key. This is what keeps a member from writing a review in another member's name.
- Do not give members `update` or `delete` on the collection. Those are the moderator's grants, and they cover every review in it.

To give every new member the group, name it in the member collection's [Registration Groups](docs/collections/settings#registrationgroups).

**Members who comment.** It depends on the field's `requireLogin` setting:

| `requireLogin` | What a member needs |
|---|---|
| `false` (default) | Nothing. Visitors and members comment without a grant. |
| `true` | `create` on the comments collection |

**Moderators.** A moderator approves a review or a comment by setting its status, and rejects one by deleting it. Give them `read`, `update` and `delete` on the reviews and comments collections:

```json
"collections": {
    "operations": ["read", "update", "delete"],
    "all": false,
    "allowed": ["product-reviews", "product-comments"]
}
```

A moderator cannot change who wrote a review or a comment, or which object it is about. Those fields are set by the site.

## Best Practices

1. **Use UI Controls Everywhere**: Always check permissions before showing links, buttons, or forms. Don't rely on middleware alone - good UX means hiding what users can't access.

2. **Check Appropriate Operations**: Use the appropriate CRUD operation for the action:
   - `read` for viewing/listing
   - `create` for creating new resources
   - `update` for modifying existing resources
   - `delete` for deleting resources

3. **Distinguish Collections from Collection Settings**:
   - Use `canAccessCollection()` for working with objects within a collection
   - Use `canAccessCollectionMeta()` for managing collection definitions

4. **Graceful Degradation**: Hide buttons/actions users can't perform rather than showing disabled buttons.

5. **Admin-Only Features**: Use `cms.auth.isAdmin()` for features that should never be delegated (like managing access groups, API keys, or user accounts).

6. **Operation-Level Checks**: Use general operation checks (e.g., `canAccessCollectionsOperation()`) for listing pages where no specific resource is selected yet.

7. **Principle of Least Privilege**: Grant users only the minimum permissions they need to accomplish their tasks.

## Admin-Only Routes

Some routes require super admin access and cannot be delegated via access groups:

- **Access Groups Management**: `/admin/utils/access-groups`
- **API Key Management**: `/admin/apikeys/*`
- **User Management**: `/admin/users/*`

These routes use `AdminOnlyMiddleware` which only allows super admin users.

## CRUD Operations Reference

| Operation | Purpose | Example Use Case |
|-----------|---------|------------------|
| `create` | Create new resources | Add new blog post, create collection |
| `read` | View/list resources | View blog posts, list schemas |
| `update` | Modify existing resources | Edit blog post, update collection settings |
| `delete` | Remove resources | Delete blog post, remove collection |

## Related Documentation

- [Authentication & Authorization](docs/auth/auth)
- [REST API](docs/apis/rest-api)
- [API Keys](docs/apis/api-keys)
