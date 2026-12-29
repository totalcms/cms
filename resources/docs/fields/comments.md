---
title: "Comments Field"
description: "Let visitors and members comment on an object. Comments wait for approval by default, and the count is stored on the commented object."
since: "3.7.0"
updated: "2026-12-27"
related:
  - twig/comments
  - fields/rating
  - auth/access-groups
  - extensions/cli
---

# Comments Field

The comments field puts a thread of comments on an object: a blog post, a product, a page. Visitors can comment with a name, or you can limit commenting to signed-in members.

Two things are stored:

- **The comments.** Each comment is one object in a collection of its own, whose schema is `comments` or inherits it. That is where you approve, read and delete them.
- **The aggregate.** The commented object stores how many approved comments it has and when the newest one was written. Templates, queries, the admin table and MCP read it as a plain property: `post.comments.total`.

Nobody edits the field. The site keeps it up to date as comments are saved, approved and deleted, and ignores any value a form or an API call sends for it.

The thread is flat: comments in the order they were written, with no replies to a comment.

## Setup

**1. Create a collection for the comments.** Make a collection that uses the `comments` schema, in the admin or from the command line:

```bash
tcms collection:create product-comments --schema=comments --name="Product Comments"
```

**2. Add the property to the schema of the objects to comment on.** Name the comments collection in `collection`:

```json
"comments": {
	"$ref": "https://www.totalcms.co/schemas/properties/comments.json",
	"field": "comments",
	"label": "Comments",
	"help": "How many approved comments there are, and when the newest was written.",
	"settings": { "collection": "product-comments" }
}
```

Add `comments` to the schema's [`index`](docs/schemas/reference#index) as well. Without it the admin table has no comments column and a query cannot sort or filter by it.

**3. Put the widget on the page.**

```twig
{{ cms.comments.widget('products', product) }}
```

The widget shows the approved comments and a form. See [cms.comments](docs/twig/comments) for every helper.

Blog posts already have the field. See [Blog Posts](#blog-posts).

## Settings

| Setting | Type | Default | What it does |
|---|---|---|---|
| `collection` | string | required | The id of the collection that holds the comments. Its schema must be `comments` or inherit it. |
| `moderate` | boolean | `true` | A new comment waits for approval. Set it to `false` and comments show at once. |
| `requireLogin` | boolean | `false` | Only signed-in members may comment. |
| `closed` | boolean | `false` | No new comments on any object. The comments already there stay visible. |
| `closedProperty` | string | `""` | The name of a boolean property of the same schema. An object with that property on takes no new comments. |

```json
{ "collection": "product-comments", "moderate": true, "requireLogin": false, "closed": false, "closedProperty": "" }
```

The settings are read from the schema first, then from the collection's [Schema Overrides](docs/collections/settings#schema-overrides), then from the object's own overrides. A schema that several collections share can leave `collection` out, and each collection names its own.

A field with no `collection` is off. The admin card says "Comments are not set up for this collection", the comment routes refuse it, and the Twig helpers return nothing.

Two comments properties of one schema cannot name the same comments collection.

### Checking a schema

`tcms schema:lint` reports the mistakes that keep a comments field from working:

- a `collection` that does not exist, or whose schema is not `comments` and does not inherit it
- a `closedProperty` that is not a property of the schema, or is not a boolean

It warns when `collection` is not set in the schema (every collection then has to set it), and when the property is not in the schema's `index`.

## The Stored Value

```json
{ "total": 42, "latest": "2026-09-05T14:02:11+00:00" }
```

| Key | What it holds |
|---|---|
| `total` | How many approved comments there are |
| `latest` | When the newest approved comment was written. Empty when there are none. |

Only **approved** comments count.

An object with no comments holds an empty value (`[]`) until its first approved comment. `cms.comments.count()` reads that as `0`. In your own template, use a default: `{{ post.comments.total|default(0) }}`.

When the numbers change, the site saves the commented object. Its `updated` date stays as it was. The save does fire `object.updated` for the commented object, with a `system` actor.

## Who Can Comment

| `requireLogin` | Who can comment |
|---|---|
| `false` (default) | Anyone. A visitor gives a name. A signed-in member comments under the name on their user record. |
| `true` | Signed-in members whose [access group](docs/auth/access-groups#letting-members-review) has `create` on the comments collection |

The object must be published. A draft takes no comments. A copy of an object starts with no comments: duplicating copies its fields, not what was written about it.

**Comments are public.** Anyone can read the approved comments of a published object through the [list route](docs/twig/comments#routes), whether or not the page that shows the object asks for a sign-in. Do not put a comments field on content whose comments must stay among members.

A signed-in member can change and remove their own comments through the [comment routes](docs/twig/comments#routes). The widget the site ships has no buttons for it. A visitor cannot: nothing ties a visitor to a comment after it is sent.

Nobody can create a comment any other way. A post to the collection's ordinary REST endpoint, a form built for the comments collection or an MCP `create_object` is refused for everyone but a super admin or an API key.

### What a visitor fills in

| Field | Rules |
|---|---|
| Name | Required, up to 80 characters |
| Email | Optional. Must be a valid address. Never shown to the public. |
| Website | Optional. Must be an `http` or `https` address. |
| Comment | Required, up to 5,000 characters. Plain text. |

A signed-in member's form asks for the comment only. Their name comes from their user record: the record's `name`, or the part of their id before an `@`, or "Member".

### What a comment holds

| Property | What it holds |
|---|---|
| `id` | `c` and 12 hex digits |
| `targetCollection`, `targetId` | The commented object |
| `userCollection`, `userId` | The member who wrote it. Empty for a visitor. |
| `name` | The name shown with the comment |
| `email` | A visitor's email. Empty for a member. |
| `website` | The address the author gave |
| `body` | The comment. Plain text. |
| `status` | `pending` or `approved` |
| `created`, `updated` | Set by the site |

`email`, `userCollection` and `userId` are never shown to the public: not by the Twig helpers, and not by the list route. A moderator sees the email in the admin. MCP does not expose it.

The public does see `website`. The template the site ships prints it as text, not as a link.

## Moderation

Comments are moderated unless you turn it off. With `moderate` on:

- A new comment is stored as `pending`. It is not counted and not listed. Its author is told "Your comment is waiting for approval."
- A member who changes the text of their approved comment sends it back to `pending`.

To **approve** a comment, set its **Status** to Approved, in the comment's form or [in the table](docs/admin/dashboard#editing-in-the-table). To **reject** one, delete it. A moderator is anyone whose access group has `update` and `delete` on the comments collection.

With `moderate` off, a new comment is approved and shows at once.

## Spam Protection

Four things stand between a comment form and a bot.

**The bot check.** A visitor's form carries the same honeypot and signed time trap as other public forms. See [Bot Protection](docs/forms/options#bot-protection). A submission that fails is answered as if the comment had been accepted, and nothing is saved. A form that was open for more than a day is refused with "This form has expired. Reload the page and try again."

The check runs when the submission carries the bot fields. A script that posts to the route with neither field is not checked, unless the comments collection has [**Require Bot Protection**](docs/collections/settings#requirebotprotection) on. Turn that on for a comments collection that takes visitors' comments. Signed-in members and API keys are not checked.

**The same-site check.** A visitor's comment is refused with `403` when the browser says a page of another site sent it. A hidden form on someone else's page cannot post as each of its visitors. A script that sends no browser headers is not affected.

**Moderation.** With `moderate` on, which is the default, nothing a bot sends reaches the page until you approve it.

**The rate limit.** One IP address may send 5 comment requests in 10 minutes. That covers new comments, changes and removals. The next one gets `429 Too Many Requests`. Change the limit in `tcms.php`:

```php
return [
	'rateLimits' => [
		'comments' => ['max' => 10, 'window' => 3600],
	],
];
```

`max` is the number of requests and `window` is the number of seconds. A `max` of `0` turns the limit off. See [Rate Limits](docs/operations/security#rate-limits).

To check each comment with a service of your own, such as a spam filter, listen for [`comments.before_write`](docs/extensions/events#guard-events) in an extension.

## Closing Comments

**For every object:** set `closed` to `true`.

```json
{ "collection": "product-comments", "closed": true }
```

**For one object:** add a toggle to the schema and name it in `closedProperty`.

```json
"commentsClosed": {
	"type": "boolean",
	"field": "toggle",
	"label": "Close Comments"
},
"comments": {
	"$ref": "https://www.totalcms.co/schemas/properties/comments.json",
	"field": "comments",
	"label": "Comments",
	"settings": { "collection": "product-comments", "closedProperty": "commentsClosed" }
}
```

Switch **Close Comments** on for an object and it takes no new comments.

A closed thread keeps its comments on the page. The form is replaced by "Comments are closed." Closing stops new comments only: a member can still change or remove a comment they wrote before.

## Blog Posts

The `blog` schema has a `comments` property. It names no comments collection, so comments are off until you set one. An existing blog shows a **Comments** row that says "Comments are not set up for this collection".

To switch comments on for a blog:

1. Create a collection with the `comments` schema, for example `blog-comments`.
2. Open the blog collection's settings and add this to its [Schema Overrides](docs/collections/settings#schema-overrides):

```json
{
	"properties": {
		"comments": {
			"field": "comments",
			"settings": { "collection": "blog-comments" }
		}
	}
}
```

3. Put `{{ cms.comments.widget('blog', post) }}` in the post template.

The Site Builder **blog** starter ships with all three: a `blog-comments` collection, the override with `moderate` on and `requireLogin` off, and the widget under each post.

## In the Admin

- **The object form** shows a card in place of an input: a line such as "42 comments, latest 5 Sep 2026", and a **View comments** link. The link opens the comments collection's table with only the comments on this object, the ones still waiting included. The filter box then searches within them, and **Show all** in the header leads back to every comment. An object with no comments says "No comments yet". A new object has an empty card.
- **The collection table** shows the count in the comments column.
- **The comments collection's table** has a **Pending** button in its header, which keeps the table to the comments whose status is `pending`. While the table is narrowed, **Show all** takes the button's place and leads back.

## Recounting

The numbers follow every save, approval and delete, including imports and bulk deletes. For what happens behind the site's back, recount:

```bash
tcms engagement:rebuild product-comments
```

Run it after you restore a backup, edit or remove comment files by hand, or point `collection` at another collection. See [`engagement:rebuild`](docs/extensions/cli#engagement-rebuild).

Deleting a commented object leaves its comments in the comments collection. `engagement:rebuild` reports them as orphans, and `--prune` deletes them.

## Edition

Ratings, reviews and comments are part of the Standard edition and above. On Lite, the `comments` schema cannot be used for a collection, the routes answer `403`, and the Twig helpers return nothing.

The `blog` schema is also Standard, so a Standard site can run blog comments with no schema of its own. Adding a `comments` property to another schema means a custom schema, which needs the Pro edition.
