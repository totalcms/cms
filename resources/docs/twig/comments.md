---
title: "Comments in Twig"
description: "Show an object's comments, the comment form and the comment count with the cms.comments helpers and the comment routes."
since: "3.7.0"
updated: "2026-12-27"
related:
  - fields/comments
  - twig/ratings
  - twig/htmx
  - forms/options
---

# cms.comments

`cms.comments` shows an object's comments and the form to add one. It works on any object whose schema has a [comments field](docs/fields/comments).

```twig
{# The comments and the form #}
{{ cms.comments.widget('blog', post) }}
```

The widget needs the [core assets](docs/twig/overview) on the page: `content.css` styles it, and htmx lets the form post without a page reload. Without htmx the form still works, as a plain form that returns to the page.

## Arguments

Every helper takes the same three arguments:

```twig
cms.comments.count(collection, objectOrId, options)
```

| Argument | What to pass |
|---|---|
| `collection` | The id of the collection that holds the **commented** object, such as `'blog'`. Not the comments collection. |
| `objectOrId` | The object, or its id |
| `options` | Optional. Each helper lists its own. |

Every helper takes the `property` option: the name of the comments property to use. You need it only when the schema has more than one comments field.

## Helpers

### widget()

The form and the first page of the thread, in one wrapper. This is the helper most pages need.

The newest comment comes first and the form sits above the list, so a comment a visitor posts appears right under the form. Pass `sort: 'created:asc'` for a thread read from the top down: the oldest comes first and the form moves below the list.

```twig
<section class="post-comments">
    <h2>Comments</h2>
    {{ cms.comments.widget('blog', post) }}
</section>
```

| Option | Type | Default | What it does |
|---|---|---|---|
| `limit` | integer | `10` | Comments shown before the **More** button, up to 50 |
| `sort` | string | `created:desc` | `created:desc` puts the newest first with the form above the list. `created:asc` puts the oldest first with the form below it. |
| `buttonLabel` | string | `More` | The label of the **More** button |
| `buttonClass` | string | | A class added to that button |
| `property` | string | | The comments property, when the schema has more than one |

It also takes the [label options](#labels-and-languages), to change any word on the form.

The widget shows the approved comments, then a **More** button when there are more than `limit`, then the form.

What stands in the place of the form depends on the visitor:

| Who | What they see |
|---|---|
| A visitor | Name, Email (not shown), Website and Comment fields |
| A signed-in member | The Comment field only. Their name comes from their user record. |
| A visitor, where `requireLogin` is on | "Sign in to comment." |
| A member with no `create` on the comments collection, where `requireLogin` is on | "You may not comment here." |
| Anyone, on a closed thread | "Comments are closed." |

**Returns:** `string`

### form()

The form on its own, without the thread. Use it with `list()` when you print the comments yourself.

```twig
{{ cms.comments.form('blog', post) }}
```

It takes the [label options](#labels-and-languages). It returns an empty string when the visitor gets no form: the thread is closed, or it asks for a sign-in the visitor does not have.

**Returns:** `string`

### Labels and languages

The words on the widget are in the language of the site: the [locale](docs/operations/supported-locales) in the settings, when Total CMS ships text for it, and English otherwise. That covers the labels, the buttons and what the form tells a visitor, such as "Comments are closed."

To change a label, pass it to `widget()` or `form()`:

```twig
{{ cms.comments.widget('blog', post, {
    bodyLabel: 'Your thoughts',
    submitLabel: 'Send',
    buttonLabel: 'Older comments'
}) }}
```

| Option | Default | Where it shows |
|---|---|---|
| `nameLabel` | `Name` | The name field a visitor fills in |
| `emailLabel` | `Email (not shown)` | The email field |
| `websiteLabel` | `Website` | The website field |
| `bodyLabel` | `Comment` | The comment field |
| `submitLabel` | `Post comment` | The button |
| `buttonLabel` | `More` | The button that loads more comments (`widget()` only) |

A label you set is shown exactly as written, in every language. A site in several languages passes its own translated text, as it does for the rest of the page. The widget keeps your labels when an htmx request swaps it.

### count()

How many approved comments the object has. Pass the object when the template already holds it, as in a loop, and the count is read from it with no extra read.

```twig
{% for post in cms.collection.objects('blog') %}
    <h3>{{ post.title|e }}</h3>
    <span>{{ cms.comments.count('blog', post) }} comments</span>
{% endfor %}
```

**Returns:** `int`

### summary()

The count with a comment icon, as HTML. Made for a card in a list or a [`{% cmsgrid %}`](docs/twig/cmsgrid-tag) item.

```twig
{% cmsgrid cms.collection.objects('blog') from 'blog' %}
    <h3>{{ object.title|e }}</h3>
    {{ cms.comments.summary(collection, object) }}
{% endcmsgrid %}
```

It prints the icon and the number, from zero, and carries the count in words ("12 comments") for screen readers. Like `count()`, it reads the number from the object you pass. To print nothing for a post without comments, wrap the call in `{% if cms.comments.count('blog', post) %}`.

| Option | Type | Default | What it does |
|---|---|---|---|
| `property` | string | | The comments property, when the schema has more than one |

**Returns:** `string`

### list()

One page of the object's approved comments, the newest first.

```twig
{% set page = cms.comments.list('blog', post, {limit: 20}) %}

{% for comment in page.items %}
    <article id="comment-{{ comment.id|e }}">
        <strong>{{ comment.name|e }}</strong>
        <time datetime="{{ comment.created|e }}">{{ comment.created|date('M j, Y') }}</time>
        <p>{{ comment.body|e|nl2br }}</p>
    </article>
{% endfor %}
```

| Option | Type | Default | What it does |
|---|---|---|---|
| `limit` | integer | `10` | Comments per page, up to 50 |
| `page` | integer | `1` | The page to return |
| `sort` | string | `created:desc` | `created`, with `:asc` or `:desc` |
| `property` | string | | The comments property, when the schema has more than one |

**Returns:** `array`

| Key | What it holds |
|---|---|
| `items` | The comments of this page |
| `total` | How many approved comments there are |
| `page` | The page number |
| `pages` | How many pages there are |
| `hasMore` | `true` when another page follows |

### A comment item

| Key | What it holds |
|---|---|
| `id` | The comment's id |
| `targetCollection`, `targetId` | The commented object |
| `name` | The author's name |
| `website` | The address the author gave, or an empty string |
| `body` | The comment |
| `status` | `approved` |
| `created`, `updated` | Dates |
| `mine` | `true` when the signed-in member wrote it |

An author's email and who they are (`email`, `userCollection`, `userId`) are never in an item.

**A visitor wrote `name`, `website` and `body`. Always print them with `|e`.** Total CMS does not escape Twig output for you. If you turn `website` into a link, it is a link a stranger chose: add `rel="nofollow ugc"`. The template the site ships prints it as text.

If your comments collection uses a schema that inherits `comments` and adds properties, the ones listed in its `index` are in each item as well. Treat them as public.

### listUrl()

The address of the [list route](#list-comments) for the object, for an `hx-get`. The route renders each comment with the template you name and ends with a **More** button while there are more.

```twig
{% set page = cms.comments.list('blog', post, {limit: 20}) %}

{% for comment in page.items %}
    {% include 'templates/comments/item.twig' with {object: comment} %}
{% endfor %}

{% if page.hasMore %}
    <button type="button" class="cms-engagement-more"
        hx-get="{{ cms.comments.listUrl('blog', post, {template: 'comments/item', limit: 20, page: 2})|e }}"
        hx-swap="outerHTML">More</button>
{% endif %}

{{ cms.comments.form('blog', post) }}
```

Here `builder/templates/comments/item.twig` is a template of your own that prints one comment from `object`.

| Option | Type | Default | What it does |
|---|---|---|---|
| `template` | string | | The template for one comment, relative to `builder/templates/`. Without it, an htmx request gets the item template Total CMS ships. |
| `limit` | integer | `10` | Comments per page, up to 50 |
| `page` | integer | `1` | The page the address asks for |
| `sort` | string | `created:desc` | As for `list()` |
| `buttonLabel` | string | `More` | The label of the button that loads the next page |
| `buttonClass` | string | | A class added to that button |
| `property` | string | | The comments property, when the schema has more than one |

**Returns:** `string`. The address holds `&`, so print it with `|e` inside an attribute.

## How the Form Posts

The form is an htmx form and a plain form at the same time.

- **With htmx**, it posts to the [comment route](#routes) and swaps the widget for the one the route sends back.
- **Without htmx**, it posts to the same route, which redirects back to the page. The widget on that page shows the message once.

What the visitor sees next depends on the field's `moderate` setting:

- **Moderated** (the default): the form empties and says "Your comment is waiting for approval." The comment is not in the thread yet.
- **Not moderated:** the comment is in the thread that comes back.

When a comment is refused, for example because the name is missing, the widget comes back with the reason above the form and what was typed still in the fields.

Two things to know about the swap:

- It puts the thread back to its first page. Comments the visitor loaded with **More** collapse again. If the new comment is not on that first page, it is shown under the **More** button so its author sees it.
- A form printed with `form()` swaps only itself. A thread you printed with `list()` shows the new comment on the next page load.

A visitor's form carries two [bot protection](docs/forms/options#bot-protection) fields: a hidden honeypot and a signed timestamp. A member's form carries the CSRF token instead. See [Spam Protection](docs/fields/comments#spam-protection).

The shipped widget has no controls for a member to change or remove a comment. The [routes](#routes) for it are there if you build your own.

## Your Own Markup

The widget's templates are part of Total CMS, like the cart's. A file in your site's `builder/` folder does not take the place of one, so an update that changes the form or its bot fields reaches every site at once, and no site keeps an old copy of it.

To change how the widget looks, see [Styling](#styling). To change the markup, leave the widget out and build your own from the same parts:

| You want | Use |
|---|---|
| The count | [`count()`](#count) |
| The thread | [`list()`](#list) in a loop of your own, or [`listUrl()`](#listurl) with a `template` of your own |
| A form | [`form()`](#form) beside your own thread, or a form or a script of your own that sends to the [comment routes](#routes) |

A form of your own sends `body`, and for a visitor `name`, to the `POST` route. Ask for JSON (`Accept: application/json`): an htmx request gets the shipped widget back, which is not what your page shows.

**A visitor's form of your own has no bot fields.** Only the shipped form carries them. With Require Bot Protection on for the comments collection, a visitor's comment that arrives without them is dropped as a bot's, so keep `form()` for visitors there. A member's comment is not checked this way.

`|e` everything a visitor wrote: `name`, `website` and `body`.

## Styling

The styles are in `content.css`. Each rule is one class or weaker, so a rule of your own for the same class wins without `!important`. The colors follow the text color of your page.

Set these custom properties on the widget, or on anything around it:

| Property | What it sets | Default |
|---|---|---|
| `--cms-engagement-muted` | Dates, counts and notes | Two thirds of the text color |
| `--cms-engagement-line` | Field borders and the rule between comments | A quarter of the text color |
| `--cms-comments-icon` | The icon beside the count that `summary()` prints | `var(--icon-comment)` |

```css
.post-comments {
    --cms-engagement-muted: #6b7280;
    --cms-engagement-line: #e5e7eb;
}
```

The **Post comment** button also has the classes `btn` and `button`, the names most CSS frameworks style a button by, so it takes your site's button style with no CSS of your own. Total CMS gives those two classes no style.

The box for the words grows as a visitor writes, from four rows up to `24rem` (or 60% of the window's height, when that is less), and scrolls past that. Change the ceiling with `max-block-size` on `.cms-comments-form textarea` in your own CSS. A browser without CSS `field-sizing` keeps the four rows, with a corner to drag.

The **More** button (`cms-engagement-more`) is a button that looks like a link, so it does not compete with **Post comment**. To make it a filled button, pass `buttonClass`.

The main classes: `cms-comments-widget`, `cms-comments-summary`, `cms-comments-icon`, `cms-comments-count`, `cms-comments-list`, `cms-comment`, `cms-comment-name`, `cms-comment-website`, `cms-comment-date`, `cms-comment-body`, `cms-comments-form`, `cms-comments-note`, `cms-engagement-error`, `cms-engagement-notice` and `cms-engagement-more`.

## When There Is Nothing to Show

No helper throws an error into your page. Each returns its empty value instead: `''`, `0`, or an empty page (`items` empty, `total` 0, `pages` 0, `hasMore` false).

| Case | What you get | In the Twig log (`twig.log`) |
|---|---|---|
| The object is a draft | The empty value | Nothing |
| The collection or the object does not exist | The empty value | A warning, such as `cms.comments.widget: ...` |
| The schema has no comments field, or `property` names something else | The empty value | A warning |
| The field names no comments collection | The empty value | A warning |
| A `sort` that is not offered | The empty value | `cms.comments.list: Unsupported sort.` |
| The edition does not include comments | The empty value | One notice per request |

So a template can call the widget on every post. Where comments are not set up, nothing prints.

One exception to the draft row: `count()` reads the count a passed object already holds, without looking at its draft flag. A draft you pass as an object still prints its count. Passed as an id, it prints `0`.

## Routes

The form and the list use these routes. You can call them from your own script or your own htmx markup. All are under the API base, `/api` on most sites.

In each address, `{engagement}` is the comments collection, `{target}` is the collection of the commented object and `{targetId}` is the object's id.

| Method | Route | What it does |
|---|---|---|
| `POST` | `/api/comments/{engagement}/{target}/{targetId}` | Add a comment |
| `PUT` | `/api/comments/{engagement}/{target}/{targetId}/{commentId}` | Change your own comment |
| `DELETE` | `/api/comments/{engagement}/{target}/{targetId}/{commentId}` | Remove your own comment |
| `GET` | `/api/comments/{engagement}/{target}/{targetId}/list` | The approved comments, a page at a time |

`POST` is open to visitors unless the field has `requireLogin` on. `PUT` and `DELETE` need a signed-in member with a browser session, and work only on a comment that member wrote. The list is public.

### How a route answers

The `POST`, `PUT` and `DELETE` routes answer in one of three ways:

| The request | The answer |
|---|---|
| Has `Accept: application/json` or a JSON body | JSON |
| Comes from htmx (`HX-Request: true`) | The widget as HTML |
| Anything else: a plain form | `303` back to the page the form was on |

A refusal follows the same split:

- **JSON:** the status of the refusal and `{"error": {"message": "..."}}`.
- **htmx:** `200` with the widget, the reason above the form, and an `X-Response-Error` header that holds the status. For a `401` or a `404` there is no widget to show, so the answer is `<div class="cms-error cms-error-404" role="alert">` with the reason, sent with that status.
- **Plain form:** `303` back to the page, where the widget shows the reason once.

A plain form is sent back to the page it came from only when that page is on this site. Otherwise it goes to `/`.

### Add a comment

```http
POST /api/comments/blog-comments/blog/my-first-post
Content-Type: application/json

{"name": "Sam", "email": "sam@example.com", "website": "https://sam.example/", "body": "Looks good."}
```

| Field | Rules |
|---|---|
| `body` | Required, up to 5,000 characters |
| `name` | Required for a visitor, up to 80 characters. Ignored for a member. |
| `email` | Optional. A valid address. Never shown. Ignored for a member. |
| `website` | Optional. An `http` or `https` address. |

```json
{
    "comment": {
        "id": "c3f9a1c2b4d5e",
        "targetCollection": "blog",
        "targetId": "my-first-post",
        "name": "Sam",
        "website": "https://sam.example/",
        "body": "Looks good.",
        "status": "pending",
        "created": "2026-09-05T14:02:11+00:00",
        "updated": "2026-09-05T14:02:11+00:00",
        "mine": false
    },
    "visible": false,
    "aggregate": { "total": 0, "latest": "" }
}
```

`visible` is `true` when the comment is in the thread now, `false` when it waits for approval. `aggregate` is the object's stored value after the post.

A visitor's bot fields are checked when the request carries them, or when the comments collection has Require Bot Protection on. A submission that fails the check, including one sent less than 3 seconds after the form was made, gets this same answer, and nothing is saved. A valid API key skips the bot check, and its comment is stored as a visitor's, so it must send a `name`.

### Change a comment

```http
PUT /api/comments/blog-comments/blog/my-first-post/c3f9a1c2b4d5e
Content-Type: application/json

{"body": "Looks very good."}
```

Only `body` can change. The answer has the same shape as for a new comment. On a moderated field, a changed comment waits for approval again.

### Remove a comment

```http
DELETE /api/comments/blog-comments/blog/my-first-post/c3f9a1c2b4d5e
```

```json
{
    "deleted": true,
    "aggregate": { "total": 4, "latest": "2026-09-04T09:30:00+00:00" }
}
```

A session request to `PUT` or `DELETE` must carry the CSRF token, as a `csrf_token` field or an `X-CSRF-Token` header, or come from a page of this site.

### List comments

```http
GET /api/comments/blog-comments/blog/my-first-post/list?page=1&limit=10
```

| Parameter | Default | What it does |
|---|---|---|
| `page` | `1` | The page. A page past the end is `200` with no items. |
| `limit` | `10` | Comments per page, up to 50. Anything that is not a number of 1 or more gives 10. |
| `sort` | `created:desc` | `created`, with `:asc` or `:desc` |
| `template` | | Render each comment with this template (relative to `builder/templates/`) and answer with HTML |
| `buttonLabel` | `More` | The label of the button that loads the next page, in an HTML answer |
| `buttonClass` | | A class added to that button |

Without `template`, a plain request gets JSON: `items`, `total`, `page`, `pages` and `hasMore`, as [`list()`](#list) returns them. With `template`, or for an htmx request, the answer is HTML: each comment through the template, then a **More** button while there are more.

### Statuses

| Status | When |
|---|---|
| `200` | Done |
| `400` | The list was asked for a `sort` that is not offered ("Unsupported sort."), or for a `template` that is a path out of `builder/templates/` |
| `401` | The field asks for a sign-in and nobody is signed in ("Sign in to comment."). A `PUT` or `DELETE` with nobody signed in. |
| `403` | The thread is closed ("Comments are closed."). The member's access group has no `create` on the comments collection, where `requireLogin` is on ("You may not comment here."). The object does not take comments from this collection ("This object does not take comments here."); a collection none of whose objects keeps comments there gets this answer for every id, whether the object exists or not. A visitor's comment was sent by a page of another site ("This request must come from a page of this site."). The comment is someone else's ("You can only change your own comments."). An extension refused the comment. A `PUT` or `DELETE` used an API key or an OAuth token. The CSRF check failed. The edition does not include comments. |
| `404` | `{engagement}` is not a comments collection ("Comments collection not found."). The object does not exist or is a draft ("Not found."). The comment does not exist under this object ("Comment not found."). |
| `422` | The comment or the name is missing or too long. The email is not valid. The website is not an `http` or `https` address. The form is more than a day old ("This form has expired. Reload the page and try again."). |
| `429` | Too many requests from one IP address |

### Rate limit

One IP address may send 5 `POST`, `PUT` and `DELETE` requests in 10 minutes. Reading is not limited. See [Spam Protection](docs/fields/comments#spam-protection) for how to change the limit.
