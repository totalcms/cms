---
title: "Reviews Field"
description: "Let signed-in members rate an object and write a review of it, with optional moderation. The average and count are stored on the reviewed object."
since: "3.7.0"
updated: "2026-12-28"
related:
  - fields/rating
  - fields/like
  - twig/ratings
  - auth/access-groups
---

# Reviews Field

The reviews field lets signed-in members rate an object and write about it: a value on a scale, with an optional title and text.

It is the [rating field](docs/fields/rating) with words. Everything on the rating page applies: the setup, the scales, where the reviews are stored, who can review, the admin card and recounting. This page covers what differs.

## Setup

Follow the [rating field's setup](docs/fields/rating#setup) and name the field `reviews`:

```json
"rating": {
	"$ref": "https://www.totalcms.co/schemas/properties/rating.json",
	"field": "reviews",
	"label": "Reviews",
	"help": "The average and count of the approved reviews.",
	"settings": { "max": 5, "reviews": "product-reviews", "moderate": true }
}
```

The property can have any name. The Twig helpers are the same for all three fields:

```twig
{{ cms.rating.widget('products', product) }}
```

On a reviews field the form has the stars, a **Title** field and a **Review** field. See [cms.rating](docs/twig/ratings) for the helpers that list the reviews.

## Settings

| Setting | Type | Default | What it does |
|---|---|---|---|
| `max` | integer | required | The top of the scale, 1 or more. See [Scales](docs/fields/rating#scales). |
| `reviews` | string | required | The id of the collection that holds the reviews. Its schema must be `reviews` or inherit it. |
| `moderate` | boolean | `false` | A review with a title or text waits for approval. A rating with no words is approved at once. See [Moderation](#moderation). |
| `allowChange` | boolean | `true` | Members may change and remove their own review. Set it to `false` and a member's first review stands. |

## What a Member Sends

| Field | Rules |
|---|---|
| `value` | Required. A whole number from 1 to `max`. |
| `title` | Optional, up to 200 characters |
| `body` | Optional, up to 10,000 characters. Plain text. |

A member may leave the title and the text out. That review is a rating and nothing else.

To show the stars without the two text fields in one place on a page, pass `valueOnly` to the widget:

```twig
{{ cms.rating.form('products', product, {valueOnly: true}) }}
```

Reviewer text is written by your visitors. In a template of your own, escape it: `{{ review.title|e }}`.

## Moderation

With `moderate` on, words wait for a moderator and stars do not:

- A new review with a title or text is stored as `pending`. A rating with no words is `approved` at once.
- Changing the title or text of an approved review sends it back to `pending`. Changing only the rating keeps its status.
- Taking all the words out of a pending review approves it.

A pending review is not counted and not listed. Its author sees "Your review is waiting for approval." in their form.

To **approve** a review, set its **Status** to Approved, in the review's form or [in the table](docs/admin/dashboard#editing-in-the-table). To **reject** one, delete it. A moderator is anyone whose access group has `update` on the reviews collection.

Without `moderate`, a review keeps the status it has when its author edits it. So a review you set to Pending by hand stays hidden until you approve it.

## Choosing a Field

| You want | Use |
|---|---|
| Stars and a written review | `reviews` |
| Stars only, with no text to moderate | [`rating`](docs/fields/rating) |
| A like button | [`like`](docs/fields/like) |
| A thread visitors can write in without an account | [`comments`](docs/fields/comments) |

Changing a property from `reviews` to `rating` keeps the reviews already written. Their words stay stored and listed until their authors rate again, which clears them.
