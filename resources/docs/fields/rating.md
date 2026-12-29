---
title: "Rating Field"
description: "Let signed-in members rate an object with stars or a number. The average and count are stored on the rated object."
since: "3.7.0"
updated: "2026-12-28"
related:
  - twig/ratings
  - fields/reviews
  - fields/like
  - fields/comments
  - auth/access-groups
  - extensions/cli
---

# Rating Field

The rating field lets signed-in members rate an object on a scale: a row of stars, or a number.

It is one of three fields that work the same way and differ in what a member gives:

| Field | A member gives | Use it for |
|---|---|---|
| [`like`](docs/fields/like) | One tap | A like or favorite button, an upvote |
| `rating` | A value on a scale | Star ratings, scores |
| [`reviews`](docs/fields/reviews) | A value with a title and text | Product reviews |

This page covers what the three share. The other two pages cover what differs.

Two things are stored:

- **The ratings.** Each rating is one object in a collection of its own, whose schema is `reviews` or inherits it. That is where you list and delete them. The same schema holds likes, ratings and written reviews, so the docs call these objects reviews.
- **The aggregate.** The rated object stores the count, the sum and the average of its approved reviews. Templates, `cms.collection.query()`, the admin table and MCP read it as a plain property: `product.rating.average`.

Nobody edits the field. The site keeps it up to date as reviews are saved, approved and deleted, and ignores any value a form or an API call sends for it.

## Setup

**1. Create a collection for the reviews.** Make a collection that uses the `reviews` schema, in the admin or from the command line:

```bash
tcms collection:create product-reviews --schema=reviews --name="Product Reviews"
```

**2. Add the property to the schema of the objects to rate.** Name the reviews collection in `reviews` and the top of the scale in `max`:

```json
"rating": {
	"$ref": "https://www.totalcms.co/schemas/properties/rating.json",
	"field": "rating",
	"label": "Rating",
	"help": "The average and count of the approved reviews.",
	"settings": { "max": 5, "reviews": "product-reviews" }
}
```

Add `rating` to the schema's [`index`](docs/schemas/reference#index) as well. Without it the admin table has no rating column and a query cannot sort or filter by it.

**3. Let members review.** Give your members an access group with `create` on the reviews collection. See [Letting Members Review](docs/auth/access-groups#letting-members-review).

**4. Put the widget on the page.**

```twig
{{ cms.rating.widget('products', product) }}
```

The widget shows the stars, the average and the count, and a form for a signed-in member. See [cms.rating](docs/twig/ratings) for every helper.

## Settings

| Setting | Type | Default | What it does |
|---|---|---|---|
| `max` | integer | required | The top of the scale, 1 or more. See [Scales](#scales). |
| `reviews` | string | required | The id of the collection that holds the reviews. Its schema must be `reviews` or inherit it. |
| `allowChange` | boolean | `true` | Members may change and remove their own review. Set it to `false` and a member's first review stands. |

```json
{ "max": 5, "reviews": "product-reviews", "allowChange": true }
```

### Where the settings can live

The settings are read from the schema first, then from the collection's [Schema Overrides](docs/collections/settings#schema-overrides), then from the object's own overrides. A schema that several collections share can leave `reviews` out, and each collection names its own:

```json
{
	"properties": {
		"rating": {
			"field": "rating",
			"settings": { "max": 5, "reviews": "product-reviews" }
		}
	}
}
```

A field with no `max` or no `reviews` is off. The admin card says "Ratings are not set up for this collection", the rating routes refuse it, and the Twig helpers return nothing.

Two properties of one schema cannot name the same reviews collection, whichever of the three fields they are: the site could not tell which one a review belongs to. An object with a like and a rating needs a collection for each.

### Checking a schema

`tcms schema:lint` reports the mistakes that keep a rating field from working:

- a `max` that is not a whole number of 1 or more
- a `reviews` collection that does not exist, or whose schema is not `reviews` and does not inherit it

It warns when `max` or `reviews` is not set in the schema (every collection then has to set it), and when the property is not in the schema's `index`.

## Scales

`max` decides what a member sees.

| `max` | The form | The summary |
|---|---|---|
| `1` | One **Like** button: a heart and the count, an outline until pressed. Pressing it again takes the like back. | A heart and the number of likes |
| `2` to `10` | A row of stars | Stars, the average and the count |
| above `10` | A number input | The average, `/ max` and the count |

A rating is always a whole number from 1 to `max`.

A `max` of 1 is what the [like field](docs/fields/like) is. Use that field for a like button: it has no `max` to set.

A rating takes a value and nothing else. A title or text sent to a rating field is refused with `422` ("No title or text is taken here."). For a rating members can write about, use the [reviews field](docs/fields/reviews).

## The Stored Value

```json
{ "max": 5, "total": 128, "sum": 566, "average": 4.42, "counts": [2, 5, 14, 23, 84] }
```

| Key | What it holds |
|---|---|
| `max` | The top of the scale when the numbers were last counted |
| `total` | How many approved reviews there are |
| `sum` | The sum of their values |
| `average` | `sum / total`, rounded to two places. `0` when there are no reviews. |
| `counts` | How many reviews gave each value: `counts[0]` is for 1. Only on a scale of up to 10. |

Only **approved** reviews count. A pending review changes nothing until a moderator approves it.

An object nobody has rated holds an empty value (`[]`) until its first review. The Twig helpers read that as zero reviews. In your own template, use a default: `{{ product.rating.total|default(0) }}`.

When the numbers change, the site saves the rated object. Its `updated` date stays as it was, because a new review is not a change to the product. The save does fire `object.updated` for the rated object, with a `system` actor. It is not kept as a version in the object's [history](docs/operations/backups), so a run of reviews does not push your own edits out of it.

## Who Can Review

- **Signed-in members only.** A review belongs to a person. A visitor who is not signed in sees the summary and no form. An API key or an OAuth token cannot leave a review.
- **The member needs `create` on the reviews collection**, through an [access group](docs/auth/access-groups#letting-members-review). Nothing else is asked of their groups.
- **The object must be published.** A draft takes no new reviews.
- **A copy starts empty.** Duplicating a rated object copies its fields, not its reviews: the copy has no rating until someone reviews it.
- **One review per member per object.** The review's id is worked out from the object and the member, so a second save changes the first review instead of adding another.

**Reviews are public.** Anyone can read the approved reviews of a published object through the [list route](docs/twig/ratings#list-reviews), whether or not the page that shows the object asks for a sign-in. Do not put a rating field on content whose reviews must stay among members.

The review records who wrote it and what it is about. Those fields are set by the site and cannot be sent by the member or changed by a moderator. The name shown on a review is the `name` on the member's user record when they saved it. If the record has no name, it is the part of their id before an `@`, and failing that "Member".

Members cannot create a review any other way. A post to the collection's ordinary REST endpoint, a form built for the reviews collection or an MCP `create_object` is refused for everyone but a super admin or an API key.

### What a review holds

| Property | What it holds |
|---|---|
| `id` | `r` and 16 hex digits, derived from the object and the member |
| `targetCollection`, `targetId` | The rated object |
| `userCollection`, `userId` | The member who wrote it |
| `name` | The member's name when they saved it |
| `value` | The rating, from 1 to `max` |
| `title` | Optional headline, up to 200 characters. Empty unless the field is a [reviews field](docs/fields/reviews). |
| `body` | Optional text, up to 10,000 characters. Plain text. Empty unless the field is a reviews field. |
| `status` | `approved` or `pending` |
| `created`, `updated` | Set by the site |

`userCollection` and `userId` are never shown to the public: not by the Twig helpers, and not by the list route.

## Moderation

A rating has no words, so nothing waits for a moderator: every rating is `approved` when it is saved. Written reviews can be held for approval. See [Moderation](docs/fields/reviews#moderation) on the reviews field.

A moderator can still hide a rating by setting its **Status** to Pending, and remove one by deleting it. A pending rating is not counted.

## Sorting and Filtering by Rating

With `rating` in the schema's `index`, a query can sort and filter on the stored numbers:

```twig
{% set top = cms.collection.query('products', {
    sort: 'rating.average:desc',
    filter: [{property: 'rating.total', operator: 'greater', value: 10}],
    limit: 12
}) %}

{% for product in top.objects %}
    <h3>{{ product.title|e }}</h3>
    {{ cms.rating.summary('products', product) }}
{% endfor %}
```

`cms.rating.summary()` reads the numbers from the object the loop already holds, so a list of rated products costs no extra read per row.

## In the Admin

- **The object form** shows a card in place of an input: the stars for the average, a line such as "4.42 from 128 reviews", a bar for each value of the scale, and a **View reviews** link. The link opens the reviews collection's table with only the reviews of this object, the ones still waiting included. The filter box then searches within them, and **Show all** in the header leads back to every review. A scale of 1 reads "12 likes". A scale above 10 reads "14.67 of 20 from 3 reviews", with no stars and no bars. An object with no reviews says "No reviews yet". A new object has an empty card.
- **The collection table** shows the stars, the average and the count in the rating column.
- **The reviews collection's table** shows each review's `value` as that many stars. Its header has a **Pending** button, which keeps the table to the reviews whose status is `pending`. While the table is narrowed, **Show all** takes the button's place and leads back.

## Recounting

The numbers follow every save, approval and delete, including imports and bulk deletes. For what happens behind the site's back, recount:

```bash
tcms engagement:rebuild product-reviews
```

Run it after you restore a backup, edit or remove review files by hand, lower `max`, or point `reviews` at another collection. See [`engagement:rebuild`](docs/extensions/cli#engagement-rebuild).

Things to know:

- **Deleting a rated object** leaves its reviews in the reviews collection. `engagement:rebuild` reports them as orphans, and `--prune` deletes them.
- **Making an object a draft** keeps its reviews and its numbers. It takes no new reviews until it is published again.
- **Lowering `max`** leaves the stored reviews as they are. A value above the new scale is counted as the top of it.

## Edition

Ratings, reviews and comments are part of the Standard edition and above. On Lite, the `reviews` schema cannot be used for a collection, the routes answer `403`, and the Twig helpers return nothing.

Adding a `rating` property means editing a schema. A schema of your own is a custom schema, which needs the Pro edition.
