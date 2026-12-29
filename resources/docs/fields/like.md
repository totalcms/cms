---
title: "Like Field"
description: "A like button for signed-in members. The number of likes is stored on the liked object."
since: "3.7.0"
updated: "2026-12-28"
related:
  - fields/rating
  - fields/reviews
  - twig/ratings
  - auth/access-groups
---

# Like Field

The like field gives an object a **Like** button for signed-in members and keeps the number of likes on the object.

It is the [rating field](docs/fields/rating) on a scale of one, with the settings made for you, in the way the price field is a number field made for prices. Everything on the rating page applies: where the likes are stored, who can like, the admin card and recounting. This page covers what differs.

## Setup

**1. Create a collection for the likes.** It uses the `reviews` schema, as ratings and reviews do:

```bash
tcms collection:create post-likes --schema=reviews --name="Post Likes"
```

**2. Add the property to the schema of the objects to like.** Name the collection in `reviews`. There is no `max`:

```json
"likes": {
	"$ref": "https://www.totalcms.co/schemas/properties/rating.json",
	"field": "like",
	"label": "Likes",
	"help": "How many members liked this.",
	"settings": { "reviews": "post-likes" }
}
```

Add `likes` to the schema's [`index`](docs/schemas/reference#index) to sort and filter by it.

**3. Let members like.** Give your members an access group with `create` on the likes collection. See [Letting Members Review](docs/auth/access-groups#letting-members-review).

**4. Put the button on the page.**

```twig
{{ cms.rating.widget('blog', post, {property: 'likes'}) }}
```

For a signed-in member the widget is one button: a heart and the count, an outline until they like the object and filled after. Pressing it again takes the like back. A visitor sees the heart and the count, which nothing can press. `property` is only needed when the schema has more than one like, rating or reviews property. See [cms.rating](docs/twig/ratings) for every helper.

## Settings

| Setting | Type | Default | What it does |
|---|---|---|---|
| `reviews` | string | required | The id of the collection that holds the likes. Its schema must be `reviews` or inherit it. |
| `allowChange` | boolean | `true` | Members may take their like back. Set it to `false` and a like stands. |

A `max` in the settings is ignored: a like is always on a scale of 1.

## What a Member Sends

A like is the value `1` and nothing else:

```http
PUT /api/ratings/post-likes/blog/my-first-post
Content-Type: application/json

{"value": 1}
```

Any other value is refused with `422`, and so is a title or text ("No title or text is taken here."). `DELETE` on the same address takes the like back. The shipped button does both.

A like is never held for approval.

## The Stored Value

```json
{ "max": 1, "total": 12, "sum": 12, "average": 1, "counts": [12] }
```

`total` is the number of likes. In a template:

```twig
{{ cms.rating.count('blog', post, {property: 'likes'}) }} likes
```

To list the most liked first, sort a query by `likes.total:desc`.

## A Like and a Rating on One Object

An object can have both. Each property needs a collection of its own, and each helper call names its property:

```twig
{{ cms.rating.widget('products', product, {property: 'likes'}) }}
{{ cms.rating.widget('products', product, {property: 'rating'}) }}
```

## In the Admin

The object form shows a card that reads "12 likes", with a **View likes** link to the likes of this object. An object nobody has liked says "No likes yet". The collection table shows a heart and the count.
