---
title: "Ratings and Reviews in Twig"
description: "Show an object's rating, let members rate and review it, and list its reviews with the cms.rating helpers and the rating routes."
since: "3.7.0"
updated: "2026-12-27"
related:
  - fields/rating
  - twig/comments
  - twig/htmx
  - twig/load-more
---

# cms.rating

`cms.rating` shows an object's rating, the form a member rates it with, and its reviews. It works on any object whose schema has one of these fields:

| Field | The form a member gets |
|---|---|
| [`like`](docs/fields/like) | One **Like** button |
| [`rating`](docs/fields/rating) | Stars, or a number on a long scale |
| [`reviews`](docs/fields/reviews) | Stars or a number, with a **Title** and a **Review** field |

The helpers are the same for all three. The examples on this page use a `reviews` field.

```twig
{# Stars, average, count, and the form for a signed-in member #}
{{ cms.rating.widget('products', product) }}
```

The widget needs the [core assets](docs/twig/overview) on the page: `content.css` styles it, and htmx lets the form save without a page reload. Without htmx the form still works, as a plain form that returns to the page.

## Arguments

Every helper takes the same three arguments:

```twig
cms.rating.summary(collection, objectOrId, options)
```

| Argument | What to pass |
|---|---|
| `collection` | The id of the collection that holds the **rated** object, such as `'products'`. Not the reviews collection. |
| `objectOrId` | The object, or its id |
| `options` | Optional. Each helper lists its own. |

Every helper takes the `property` option: the name of the property to use. You need it only when the schema has more than one like, rating or reviews field.

```twig
{{ cms.rating.summary('products', product, {property: 'buildQuality'}) }}
```

## Numbers

Pass the object when the template already holds it, as in a loop. The numbers are then read from the object's own rating, with no extra read. Pass an id and the object is read for you.

### summary()

The stars, the average and the count, as HTML.

```twig
{{ cms.rating.summary('products', product) }}
```

An object nobody has rated gets unlit stars and "No reviews yet" in place of a zero average and a zero count. To print nothing instead, wrap the call in `{% if cms.rating.count('products', product) %}`.

On a scale of 1 it prints a heart and the number of likes, from zero. On a scale above 10 it prints the average, `/ max` and the count, with no stars. The stars are drawn with CSS and carry a text label such as "4.5 of 5" for screen readers. To draw another shape, see [The icon](#the-icon).

| Option | Type | Default | What it does |
|---|---|---|---|
| `noneLabel` | string | `No reviews yet` | The words for an object nobody has rated |
| `property` | string | | The rating property, when the schema has more than one |

**Returns:** `string`

### average()

The average of the approved reviews, rounded to two places. `0.0` when there are none.

```twig
{{ cms.rating.average('products', product) }}
```

**Returns:** `float`

### count()

How many approved reviews the object has.

```twig
{% set reviews = cms.rating.count('products', product) %}
{{ reviews }} {{ reviews == 1 ? 'review' : 'reviews' }}
```

**Returns:** `int`

### histogram()

How many reviews gave each value, from 1 up. On a scale of 5, `[2, 5, 14, 23, 84]` means two reviews of one star and 84 of five. Empty on a scale above 10, and empty for an object with no reviews.

```twig
{% set counts = cms.rating.histogram('products', product) %}
{% set total = cms.rating.count('products', product) %}
{% for n in counts|keys|reverse %}
    <div class="bar">
        <span>{{ n + 1 }} stars</span>
        <progress value="{{ counts[n] }}" max="{{ total }}"></progress>
        <span>{{ counts[n] }}</span>
    </div>
{% endfor %}
```

**Returns:** `array` of integers

### breakdown()

The same counts as HTML: a row for each rating, the highest first, with a bar as long as its share of the reviews and the count. It is not part of the widget, so a page that does not want it leaves the line out.

```twig
{{ cms.rating.breakdown('products', product) }}
```

Name the element your page lists its reviews in, and each row becomes a filter: choosing "4" replaces the list with the four-star reviews, and **All reviews** brings every review back. Pass the options of your list along, so a filtered list is rendered and paged the same way.

```twig
{% set listOptions = {template: 'reviews/item', limit: 5} %}
{% set page = cms.rating.reviews('products', product, listOptions) %}

{{ cms.rating.breakdown('products', product, listOptions|merge({target: '#review-list'})) }}

<div id="review-list">
    {% for review in page.items %}
        {% include 'templates/reviews/item.twig' with {object: review, max: 5} %}
    {% endfor %}
    {% if page.hasMore %}
        <button type="button" class="cms-engagement-more"
            hx-get="{{ cms.rating.reviewsUrl('products', product, listOptions|merge({page: 2}))|e }}"
            hx-swap="outerHTML">More</button>
    {% endif %}
</div>
```

The filter is a form of radio buttons that htmx sends to the [list route](#list-reviews) with `value` set, so it needs htmx on the page, as the widget does. A rating nobody gave cannot be chosen.

| Option | Type | Default | What it does |
|---|---|---|---|
| `target` | string | | The CSS selector of the element that holds your list of reviews. Without it the rows are an overview and nothing can be chosen. |
| `template`, `limit`, `sort`, `buttonLabel`, `buttonClass` | | | The options of your list, as for [`reviewsUrl()`](#reviewsurl). Used only with `target`. |
| `allLabel` | string | `All reviews` | The words of the choice that takes the filter off |
| `property` | string | | The rating property, when the schema has more than one |

**Returns:** `string` of HTML. Empty for an object nobody has rated, for a like, and on a scale above 10.

## The Member's Own Review

### mine()

The signed-in member's review of the object, or `null` when nobody is signed in or the member has not reviewed it. A review still waiting for approval is returned too, with `status` set to `pending`.

```twig
{% set mine = cms.rating.mine('products', product) %}
{% if mine %}
    <p>You gave this {{ mine.value }} of 5.</p>
{% endif %}
```

**Returns:** `array` or `null`. The keys are those of a [review item](#a-review-item).

## Form and Widget

### widget()

The summary and the form in one wrapper. This is the helper most pages need.

```twig
{{ cms.rating.widget('products', product) }}
```

| Option | Type | Default | What it does |
|---|---|---|---|
| `valueOnly` | boolean | `false` | Leave out the title and the review text: a rating and nothing else. A like and a rating field never have them, so the option only changes a reviews field. |
| `property` | string | | The rating property, when the schema has more than one |

It also takes the [label options](#labels-and-languages), to change any word on the form.

Once a member has reviewed, their form is folded away. What shows is the rating they gave and **Edit your review**, which opens the form with their review in it; a review that waits for approval says so on the same line. Once the form is open that line is gone, and the form stays open until the page is loaded again or the review is saved. The fold is an HTML `<details>` element (`cms-rating-mine`), so it needs no script. It comes back open when a change was refused, with the reason above the fields. A form of stars alone (`valueOnly`, or a `rating` field) is not folded, because its stars already show the rating given.

What the visitor sees depends on who they are:

| Who | What the widget shows |
|---|---|
| Not signed in | The summary only |
| A member whose access group has no `create` on the reviews collection | The summary only |
| A member who may review | The summary and the form |
| A member who has reviewed | The summary, and the form filled with their review, with **Update** and **Remove my review** |
| A member who has reviewed, where `allowChange` is off | The summary and "You rated this 4 of 5." |

A member whose review waits for approval sees "Your review is waiting for approval."

The form follows the field and its scale: one **Like** button for a like field, a row of stars up to 10, a number input above that. Only a reviews field adds the title and the review text. See [Scales](docs/fields/rating#scales).

A like is one control. A member who may like sees a single button: the icon and the number of likes. The icon is an outline until they like the object and filled after, and pressing the button again takes the like back. Where `allowChange` is off, a member who has liked sees the same button, filled and switched off. A visitor sees the count alone. The button works in a list or inside [`{% cmsgrid %}`](docs/twig/cmsgrid-tag) as it does on a page of its own: `{{ cms.rating.widget(collection, object) }}`. It looks up the member's own like for each object, so use `summary()` where the list is long and the count is all you need.

**Returns:** `string`

### A like button on a card

In a list, choose by what the visitor should be able to do there:

| On each card | Helper |
|---|---|
| The count only | `{{ cms.rating.summary('coffees', coffee) }}` |
| The like button, which a member presses without opening the object | `{{ cms.rating.widget('coffees', coffee) }}` |

A button cannot sit inside a link, so a card that is one big `<a>` cannot hold the like button. Link the title instead and stretch that link over the card, then lift the button above it:

```twig
<article class="card">
    <h3><a class="card-link" href="{{ cms.collection.objectUrl('coffees', coffee) }}">{{ coffee.name }}</a></h3>
    <p>{{ coffee.summary }}</p>
    <span class="card-likes">{{ cms.rating.widget('coffees', coffee) }}</span>
</article>
```

```css
.card { position: relative; }
.card-link::after { content: ""; position: absolute; inset: 0; }
.card-likes { position: relative; z-index: 1; }
```

The whole card still opens the object, and the like button is pressed on its own. It needs htmx on the page to update in place; without it the press reloads the page.

### form()

The form on its own, without the summary. Use it when the summary sits somewhere else on the page.

```twig
<header>{{ cms.rating.summary('products', product) }}</header>
...
<aside>{{ cms.rating.form('products', product, {valueOnly: true}) }}</aside>
```

It takes the same options as `widget()`. It returns an empty string when the visitor gets no form: nobody is signed in, or the member may not review.

A summary printed with `summary()` elsewhere on the page is not refreshed when this form saves. It shows the new numbers on the next page load. Use `widget()` when the numbers should change at once.

**Returns:** `string`

### Labels and languages

The words on the widget are in the language of the site: the [locale](docs/operations/supported-locales) in the settings, when Total CMS ships text for it, and English otherwise. That covers the labels, the buttons and what the form tells a member, such as "Your review is waiting for approval."

To change a label, pass it to `widget()` or `form()`:

```twig
{{ cms.rating.widget('products', product, {
    ratingLabel: 'How was it?',
    submitLabel: 'Post review',
    removeLabel: 'Delete my review'
}) }}
```

| Option | Default | Where it shows |
|---|---|---|
| `ratingLabel` | `Your rating` | Above the stars, or beside the number input |
| `titleLabel` | `Title` | The title field of a reviews field |
| `bodyLabel` | `Review` | The text field of a reviews field |
| `submitLabel` | `Submit` | The button, for a member who has not reviewed |
| `updateLabel` | `Update` | The button, for a member who has |
| `removeLabel` | `Remove my review` | The link that removes the member's review |
| `editLabel` | `Edit your review` | The words that open the form of a member who has reviewed |
| `likeLabel` | `Like` | The name of the like button for a screen reader, and its tooltip. The button shows the icon and the count, not the word. |
| `likedLabel` | `Liked` | The same, once the member likes the object |
| `noneLabel` | `No reviews yet` | The summary of an object nobody has rated |

A label you set is shown exactly as written, in every language. A site in several languages passes its own translated text, as it does for the rest of the page. The widget keeps your labels when an htmx request swaps it.

### How the form saves

The form is an htmx form and a plain form at the same time.

- **With htmx**, it sends the rating to the [rating route](#routes) and swaps the widget for the one the route sends back: new numbers, the member's stars, and a message when something was refused. Nothing else on the page reloads.
- **Without htmx**, it posts to the same route, which redirects back to the page. The widget on that page shows the message once.

When a rating is refused, for example because the value is missing, the widget comes back with the reason above the form and what the member typed still in the fields.

## Listing Reviews

### reviews()

One page of the object's approved reviews.

```twig
{% set page = cms.rating.reviews('products', product, {limit: 5, sort: 'value:desc'}) %}

{% for review in page.items %}
    <article>
        <h4>{{ review.title|e }}</h4>
        <p>{{ review.value }} of 5, by {{ review.name|e }}</p>
        <p>{{ review.body|e|nl2br }}</p>
    </article>
{% endfor %}
```

| Option | Type | Default | What it does |
|---|---|---|---|
| `limit` | integer | `10` | Reviews per page, up to 50 |
| `page` | integer | `1` | The page to return |
| `sort` | string | `created:desc` | `created` or `value`, with `:asc` or `:desc`. Without a direction it is ascending. |
| `value` | integer | | Only the reviews that gave this rating. `total` and `pages` then count those. |
| `property` | string | | The rating property, when the schema has more than one |

**Returns:** `array`

| Key | What it holds |
|---|---|
| `items` | The reviews of this page |
| `total` | How many approved reviews there are |
| `page` | The page number |
| `pages` | How many pages there are |
| `hasMore` | `true` when another page follows |

### A review item

| Key | What it holds |
|---|---|
| `id` | The review's id |
| `targetCollection`, `targetId` | The rated object |
| `name` | The reviewer's name |
| `value` | The rating |
| `title` | The headline, or an empty string |
| `body` | The text, or an empty string |
| `status` | `approved`, or `pending` for the member's own waiting review |
| `created`, `updated` | Dates |
| `mine` | `true` when the signed-in member wrote it |

Who wrote a review (`userCollection`, `userId`) is never in an item.

**A reviewer wrote `name`, `title` and `body`. Always print them with `|e`.** Total CMS does not escape Twig output for you.

If your reviews collection uses a schema that inherits `reviews` and adds properties, the ones listed in its `index` are in each item as well. Treat them as public.

### reviewsUrl()

The address of the [list route](#list-reviews) for the object, for an `hx-get`. The route renders each review with the template you name and ends with a **More** button while there are more.

```twig
{{ cms.rating.reviewsUrl('products', product, {template: 'reviews/item', limit: 5})|e }}
```

| Option | Type | Default | What it does |
|---|---|---|---|
| `template` | string | | The template for one review, relative to `builder/templates/`. It cannot name a file outside that folder. Without it, an htmx request gets the item template Total CMS ships. |
| `limit` | integer | `10` | Reviews per page, up to 50 |
| `page` | integer | `1` | The page the address asks for |
| `sort` | string | `created:desc` | As for `reviews()` |
| `value` | integer | | As for `reviews()`. The **More** button of a filtered list keeps the rating. |
| `buttonLabel` | string | `More` | The label of the button that loads the next page |
| `buttonClass` | string | | A class added to that button |
| `property` | string | | The rating property, when the schema has more than one |

**Returns:** `string`. The address holds `&`, so print it with `|e` inside an attribute.

## A Review Wall

This example prints the first five reviews in the page, so they are in the HTML a search engine reads, and loads the rest five at a time.

**1. The template for one review**, saved as `builder/templates/reviews/item.twig`. It receives the review as `object` and the scale as `max`.

```twig
<article class="review cms-review">
    <span class="cms-rating-stars" role="img" aria-label="{{ object.value }} of {{ max }}"
        style="--cms-rating: {{ object.value }}; --cms-rating-max: {{ max }}"></span>
    {% if object.title %}<h4>{{ object.title|e }}</h4>{% endif %}
    {% if object.body %}<p>{{ object.body|e|nl2br }}</p>{% endif %}
    <footer>{{ object.name|e }}, {{ object.created|date('M j, Y') }}</footer>
</article>
```

**2. The page.** The loop uses the same template, and the button asks the list route for page 2.

```twig
{% set options = {limit: 5, sort: 'created:desc'} %}
{% set page = cms.rating.reviews('products', product, options) %}

<section class="reviews">
    <h2>{{ page.total }} reviews</h2>

    {% for review in page.items %}
        {% include 'templates/reviews/item.twig' with {object: review, max: 5} %}
    {% else %}
        <p>No reviews yet.</p>
    {% endfor %}

    {% if page.hasMore %}
        <button type="button" class="cms-engagement-more"
            hx-get="{{ cms.rating.reviewsUrl('products', product, options|merge({template: 'reviews/item', page: 2, buttonLabel: 'More reviews'}))|e }}"
            hx-swap="outerHTML">More reviews</button>
    {% endif %}
</section>
```

The button replaces itself with the next five reviews and a new button for the page after. The last page has no button.

## Your Own Markup

The widget's templates are part of Total CMS, like the cart's. A file in your site's `builder/` folder does not take the place of one, so an update that changes the form reaches every site at once, and no site keeps an old copy of it.

To change how the widget looks, see [Styling](#styling). To change the markup, leave the widget out and build your own from the same parts:

| You want | Use |
|---|---|
| The numbers | [`average()`](#average), [`count()`](#count) and [`histogram()`](#histogram), with `reviews({value: 4})` for the reviews of one rating |
| The reviews | [`reviews()`](#reviews) in a loop of your own, or [`reviewsUrl()`](#reviewsurl) with a `template` of your own |
| The member's own review | [`mine()`](#mine) |
| A form | A form or a script of your own that sends to the [rating routes](#routes) |

A form of your own sends `value`, and `title` and `body` when it has them, to the `PUT` route. Ask for JSON (`Accept: application/json`): an htmx request gets the shipped widget back, which is not what your page shows. From a page of this site the request needs no token.

`|e` everything a member wrote: `name`, `title` and `body`.

## Styling

The styles are in `content.css`. Each rule is one class or weaker, so a rule of your own for the same class wins without `!important`. The colors follow the text color of your page.

Set these custom properties on the widget, or on anything around it:

| Property | What it sets | Default |
|---|---|---|
| `--cms-rating-color` | A lit star, and the filled part of a breakdown bar | The accent color |
| `--cms-rating-empty` | An unlit star, and the rest of the bar | A quarter of the text color |
| `--cms-rating-size` | The size of a star | `1.15em` |
| `--cms-rating-icon` | The shape a rating is drawn with | `var(--icon-star-filled)`, and `var(--icon-heart-filled)` for a like |
| `--cms-rating-icon-empty` | The shape on the **Like** button before the member likes it | `var(--icon-heart)`, the outline |
| `--cms-engagement-muted` | Dates, counts and notes | Two thirds of the text color |
| `--cms-engagement-line` | Field borders and the rule between entries | A quarter of the text color |

```css
.product-rating {
    --cms-rating-color: #e0a100;
    --cms-rating-size: 1.5em;
}
```

The **Submit** button also has the classes `btn` and `button`, the names most CSS frameworks style a button by, so it takes your site's button style with no CSS of your own. Total CMS gives those two classes no style.

The box for the words grows as a visitor writes, from four rows up to `24rem` (or 60% of the window's height, when that is less), and scrolls past that. Change the ceiling with `max-block-size` on `.cms-rating-form textarea` in your own CSS. A browser without CSS `field-sizing` keeps the four rows, with a corner to drag.

**Remove my review** (`cms-rating-remove-button`) and the **More** button under a list (`cms-engagement-more`) are buttons that look like links, so they do not compete with **Submit**. The **Like** button (`cms-rating-like`, and `cms-rating-liked` once given) is its icon and the count, with no box. To make **More** a filled button, pass `buttonClass`.

### The icon

The stars, the heart of a like and the icon on the **Like** button are one shape, drawn with CSS from `--cms-rating-icon`. `icons.css` has three made for it, each filled and as an outline:

| Icon | Filled | Outline |
|---|---|---|
| Star | `var(--icon-star-filled)` | `var(--icon-star)` |
| Heart | `var(--icon-heart-filled)` | `var(--icon-heart)` |
| Thumbs up | `var(--icon-thumbs-up-filled)` | `var(--icon-thumbs-up)` |

The **Like** button shows the outline until the member likes the object, then the filled shape and the count in the rating color. `--cms-rating-icon-empty` is that outline. Without it, the button shows `--cms-rating-icon` in both states.

```css
/* Thumbs up for every like on the site */
.cms-rating-like-form,
.cms-rating-likes {
    --cms-rating-icon: var(--icon-thumbs-up-filled);
    --cms-rating-icon-empty: var(--icon-thumbs-up);
}
```

Any `--icon-*` from `icons.css` works, and so does an SVG of your own:

```css
.product-rating {
    --cms-rating-icon: url("/assets/icons/bean.svg");
}
```

The icon is used as a mask, so only its shape counts, not its colors: the lit and unlit colors come from `--cms-rating-color` and `--cms-rating-empty`. A filled shape reads better in a row of stars than an outline. In your own markup, an element with the classes `cms-rating-stars` or `cms-rating-icon` is drawn the same way, as long as it sits inside an element with the class `cms-rating-widget`, `cms-rating-summary` or `cms-review`.

The main classes: `cms-rating-widget`, `cms-rating-summary`, `cms-rating-stars`, `cms-rating-average`, `cms-rating-count`, `cms-rating-none`, `cms-rating-form`, `cms-rating-star`, `cms-rating-icon`, `cms-rating-like`, `cms-rating-remove-button`, `cms-rating-given`, `cms-rating-mine` (the folded form of a member who has reviewed, with `cms-rating-mine-value` and `cms-rating-edit` in its summary), `cms-rating-pending` (the "waiting for approval" note beside a member's own rating), `cms-rating-breakdown` (with `cms-rating-breakdown-row`, `-value`, `-bar`, `-count`, `-all`, and `cms-rating-filter` when it filters), `cms-review`, `cms-engagement-error`, `cms-engagement-notice` and `cms-engagement-more`.

## When There Is Nothing to Show

No helper throws an error into your page. Each returns its empty value instead: `''`, `0`, `0.0`, `[]`, `null`, or an empty page (`items` empty, `total` 0, `pages` 0, `hasMore` false).

| Case | What you get | In the Twig log (`twig.log`) |
|---|---|---|
| The object is a draft | The empty value | Nothing |
| The collection or the object does not exist | The empty value | A warning, such as `cms.rating.summary: ...` |
| The schema has no rating field, or `property` names something else | The empty value | A warning |
| The field has no `max` or no `reviews` collection | The empty value | A warning |
| A `sort` that is not offered | An empty page | `cms.rating.reviews: Unsupported sort.` |
| The edition does not include ratings | The empty value | One notice per request |

So a template can call the helpers on every object. Where ratings are not set up, nothing prints.

One exception to the draft row: `summary()`, `average()`, `count()`, `histogram()` and `breakdown()` read the rating a passed object already holds, without looking at its draft flag. A draft you pass as an object still prints its numbers. Passed as an id, it prints nothing.

## Routes

The form and the list use these routes. You can call them from your own script or your own htmx markup. All are under the API base, `/api` on most sites.

In each address, `{engagement}` is the reviews collection, `{target}` is the collection of the rated object and `{targetId}` is the object's id.

| Method | Route | What it does |
|---|---|---|
| `GET` | `/api/ratings/{engagement}/{target}/{targetId}` | The signed-in member's own review |
| `PUT` | `/api/ratings/{engagement}/{target}/{targetId}` | Save the member's review: a new one, or a change to theirs |
| `DELETE` | `/api/ratings/{engagement}/{target}/{targetId}` | Remove the member's review |
| `GET` | `/api/ratings/{engagement}/{target}/{targetId}/list` | The approved reviews, a page at a time |

The first three need a signed-in member with a browser session. An API key or an OAuth token gets `403`. The list is public.

### How a route answers

The `PUT` and `DELETE` routes answer in one of three ways:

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

### Read your review

```http
GET /api/ratings/product-reviews/products/p1
```

```json
{
    "review": {
        "id": "r3f9a1c2b4d5e6f70",
        "targetCollection": "products",
        "targetId": "p1",
        "name": "Ada",
        "value": 4,
        "title": "Does the job",
        "body": "Two months in and no complaints.",
        "status": "approved",
        "created": "2026-09-05T14:02:11+00:00",
        "updated": "2026-09-05T14:02:11+00:00",
        "mine": true
    }
}
```

`404` with "No review." when the member has not reviewed the object.

### Save a review

```http
PUT /api/ratings/product-reviews/products/p1
Content-Type: application/json

{"value": 4, "title": "Does the job", "body": "Two months in and no complaints."}
```

| Field | Rules |
|---|---|
| `value` | Required. A whole number from 1 to the field's `max`. |
| `title` | Optional, up to 200 characters. A reviews field only. |
| `body` | Optional, up to 10,000 characters. A reviews field only. |

A like field takes `{"value": 1}` and a rating field takes a value. Either refuses a `title` or a `body` that is not empty.

When the member already has a review, the save changes it. A `title` or `body` you leave out keeps what is stored. Send an empty string to clear it.

```json
{
    "review": {
        "id": "r3f9a1c2b4d5e6f70",
        "targetCollection": "products",
        "targetId": "p1",
        "name": "Ada",
        "value": 4,
        "title": "Does the job",
        "body": "Two months in and no complaints.",
        "status": "approved",
        "created": "2026-09-05T14:02:11+00:00",
        "updated": "2026-09-05T14:02:11+00:00",
        "mine": true
    },
    "aggregate": { "max": 5, "total": 2, "sum": 6, "average": 3.0, "counts": [0, 1, 0, 1, 0] }
}
```

`review` is a [review item](#a-review-item). `aggregate` is the object's rating after the save. A review that waits for approval has `status` `pending` and is not in the aggregate yet.

A session request must carry the CSRF token, as a `csrf_token` field or an `X-CSRF-Token` header, or come from a page of this site. The shipped form sends it.

### Remove a review

```http
DELETE /api/ratings/product-reviews/products/p1
```

```json
{
    "deleted": true,
    "aggregate": { "max": 5, "total": 1, "sum": 2, "average": 2.0, "counts": [0, 1, 0, 0, 0] }
}
```

### List reviews

```http
GET /api/ratings/product-reviews/products/p1/list?page=1&limit=10&sort=created:desc
```

| Parameter | Default | What it does |
|---|---|---|
| `page` | `1` | The page. A page past the end is `200` with no items. |
| `limit` | `10` | Reviews per page, up to 50. Anything that is not a number of 1 or more gives 10. |
| `sort` | `created:desc` | `created` or `value`, with `:asc` or `:desc` |
| `value` | | Only the reviews that gave this rating, from 1 to the top of the scale. Empty means all of them; anything else is a `400`. |
| `template` | | Render each review with this template (relative to `builder/templates/`) and answer with HTML |
| `buttonLabel` | `More` | The label of the button that loads the next page, in an HTML answer |
| `buttonClass` | | A class added to that button |

Without `template`, a plain request gets JSON:

```json
{
    "items": [
        {
            "id": "r3f9a1c2b4d5e6f70",
            "targetCollection": "products",
            "targetId": "p1",
            "name": "Ada",
            "value": 4,
            "title": "Does the job",
            "body": "Two months in and no complaints.",
            "status": "approved",
            "created": "2026-09-05T14:02:11+00:00",
            "updated": "2026-09-05T14:02:11+00:00",
            "mine": false
        }
    ],
    "total": 12,
    "page": 1,
    "pages": 2,
    "hasMore": true
}
```

With `template`, or for an htmx request, the answer is HTML: each review through the template, then a button while there are more:

```html
<button type="button" class="cms-engagement-more" hx-get="/api/ratings/product-reviews/products/p1/list?page=2&amp;limit=10&amp;template=reviews%2Fitem" hx-swap="outerHTML">More</button>
```

Only approved reviews are listed. `mine` is `true` on the signed-in member's own.

### Statuses

| Status | When |
|---|---|
| `200` | Done |
| `400` | The list was asked for a `sort` that is not offered ("Unsupported sort."), or for a `template` that is a path out of `builder/templates/` |
| `401` | Nobody is signed in |
| `403` | The member's access group has no `create` on the reviews collection ("You may not review here."). The object does not take reviews from this collection ("This object does not take reviews here."); a collection none of whose objects keeps reviews there gets this answer for every id, whether the object exists or not. The member already has a review and `allowChange` is off ("Reviews here cannot be changed."). An extension refused the review. The caller used an API key or an OAuth token. The CSRF check failed. The edition does not include ratings. |
| `404` | `{engagement}` is not a reviews collection ("Reviews collection not found."). The object does not exist or is a draft ("Not found."). There is no review to read or remove. |
| `422` | The value is missing or not on the scale ("Rating must be a whole number from 1 to 5."). The title or the text is too long. A title or text was sent to a like or a rating field ("No title or text is taken here."). |
| `429` | Too many requests from one IP address |

### Rate limit

One IP address may send 30 `PUT` and `DELETE` requests in 10 minutes. Reading is not limited. Change the limit in `tcms.php`:

```php
return [
	'rateLimits' => [
		'ratings' => ['max' => 60, 'window' => 600],
	],
];
```

A `max` of `0` turns the limit off. See [Rate Limits](docs/operations/security#rate-limits).
