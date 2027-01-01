<?php

declare(strict_types=1);

use TotalCMS\Domain\Engagement\Data\EngagementFlash;
use TotalCMS\Domain\Engagement\Data\EngagementKind;
use TotalCMS\Domain\Engagement\Service\ReviewWriter;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Template\Service\TemplateLister;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Domain\Twig\Service\TwigEngine;

use function TotalCMS\Slim\Pest\deleteJson;
use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\putJson;

/**
 * The widgets as a page and the routes render them: the templates the
 * install ships, the ones a site puts in their place, and what an HTMX form
 * gets back.
 */
const WIDGET_RATE_P1    = '/api/ratings/product-reviews/products/p1';
const WIDGET_COMMENT_P1 = '/api/comments/product-comments/products/p1';

beforeEach(function (): void {
	bootEngagementSite();
	signOutOfEngagementSite();
});

/** Render a template the way a page of the site would. */
function page(string $twig): string
{
	return engagementService(TwigEngine::class)->renderString($twig);
}

/** A file of the site's own in its Site Builder folder. */
function siteFile(string $path, string $twig): void
{
	$file = cmsDataDir() . 'builder/' . $path;
	if (!is_dir(dirname($file))) {
		mkdir(dirname($file), 0755, true);
	}
	file_put_contents($file, $twig);
}

test('a page reaches both helpers through cms', function (): void {
	seedReview('r1', ['value' => 4]);
	seedComment('c1');

	expect(page("{{ cms.rating.average('products', 'p1') }}|{{ cms.rating.count('products', 'p1') }}|{{ cms.comments.count('products', 'p1') }}"))->toBe('4|1|1');
});

test('a page loops over the reviews', function (): void {
	seedReview('r1', ['value' => 4, 'name' => 'Ada', 'title' => 'Good']);

	$html = page("{% for review in cms.rating.reviews('products', 'p1').items %}[{{ review.name|e }}:{{ review.value }}:{{ review.title|e }}]{% endfor %}");

	expect($html)->toBe('[Ada:4:Good]');
});

// The widgets are core's own templates, as the cart's are. A file of the
// site cannot take the place of one, so no site runs an old copy of a form
// after an update changes it.
test('a file of the site does not take the place of a widget template', function (string $path): void {
	siteFile($path, '<p class="mine">{{ aggregate.average }} from {{ aggregate.total }}</p>');
	seedReview('r1', ['value' => 4]);

	$summary = page("{{ cms.rating.summary('products', 'p1') }}");
	$widget  = page("{{ cms.rating.widget('products', 'p1') }}");

	expect($summary)->toContain('cms-rating-summary')->not->toContain('class="mine"')
		->and($widget)->toContain('cms-rating-summary')->not->toContain('class="mine"');
})->with([
	'the same name in the site folder'      => ['rating/summary.twig'],
	'the same name among its templates'     => ['templates/rating/summary.twig'],
	'where a default layer would look'      => ['templates/cms/rating/summary.twig'],
]);

// Whatever is listed here shows in the Site Builder's tree and travels in a
// JumpStart export, which would hand another site copies of core's forms.
test('the widget templates are not among the site\'s own templates', function (): void {
	$names = engagementService(TemplateLister::class)->listBuilderTemplates(null, true);

	expect(array_values(preg_grep('~(^|/)(rating|comments)/(widget|form|item|summary)(\.twig)?$~', $names) ?: []))->toBe([]);
});

test('a review is shown with nothing of its author\'s markup', function (): void {
	// What is stored has been through the sanitizer; what it lets through
	// is still text here, not markup.
	seedReview('r1', ['name' => 'Ada <b>', 'title' => '<img src=x onerror=alert(2)>', 'body' => "Line one\n<b>bold</b>"]);

	$html = (string)get(WIDGET_RATE_P1 . '/list', ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('Ada &lt;b&gt;')
		->and($html)->toContain('&lt;img src=x&gt;')
		->and($html)->toContain("Line one<br />\n&lt;b&gt;bold&lt;/b&gt;")
		->and($html)->not->toContain('<b>')
		->and($html)->not->toContain('<img');
});

test('a comment is shown without its email, and its website as words', function (): void {
	seedComment('c1', ['name' => 'Ada <b>', 'email' => 'private@example.com', 'website' => 'https://ada.example/?a=1&b=2', 'body' => "First\n<i>second</i>"]);

	foreach ([
		(string)get(WIDGET_COMMENT_P1 . '/list', ['HX-Request' => 'true'])->getBody(),
		page("{{ cms.comments.widget('products', 'p1') }}"),
	] as $html) {
		expect($html)->toContain('Ada &lt;b&gt;')
			->and($html)->toContain('https://ada.example/?a=1&amp;b=2')
			->and($html)->toContain("First<br />\n&lt;i&gt;second&lt;/i&gt;")
			->and($html)->not->toContain('private@example.com')
			->and($html)->not->toContain('<a ')
			->and($html)->not->toContain('<i>');
	}
});

// --- what an HTMX form gets back -------------------------------------------

test('rating by HTMX returns the widget with the new numbers and the member\'s stars', function (): void {
	seedReview('r1', ['value' => 2, 'user' => 'somebody']);
	signInMember();

	$html = (string)putJson(WIDGET_RATE_P1, ['value' => 4], ['HX-Request' => 'true'])->getBody();

	expect($html)->toStartWith('<div class="cms-rating-widget"')
		->and($html)->toContain('(2)')
		->and($html)->toContain('aria-label="3 of 5"')
		->and($html)->toContain('value="4" checked')
		->and($html)->toContain('Remove my review');
});

test('removing by HTMX returns the widget with an empty form', function (): void {
	signInMember();
	putJson(WIDGET_RATE_P1, ['value' => 4])->assertOk();

	$html = (string)deleteJson(WIDGET_RATE_P1, [], ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('cms-rating-widget')
		->and($html)->toContain('No reviews yet')
		->and($html)->not->toContain('checked')
		->and($html)->not->toContain('Remove my review');
});

test('a refused rating returns the widget with the reason and the form', function (): void {
	signInMember();

	$response = putJson(WIDGET_RATE_P1, ['value' => 9], ['HX-Request' => 'true']);
	$html     = (string)$response->getBody();

	expect($response->getStatusCode())->toBe(200)
		->and($response->getHeaderLine('X-Response-Error'))->toBe('422')
		->and($html)->toContain('role="alert"')
		->and($html)->toContain('Rating must be a whole number from 1 to 5.')
		->and($html)->toContain('<form');
});

test('a saved review comes back folded, and a refused change comes back open', function (): void {
	signInMember();

	$saved = (string)putJson(WIDGET_RATE_P1, ['value' => 4, 'body' => 'Fine.'], ['HX-Request' => 'true'])->getBody();
	expect($saved)->toContain('<details class="cms-rating-mine">')
		->and($saved)->toContain('<span class="cms-rating-edit">Edit your review</span>');

	$refused = (string)putJson(WIDGET_RATE_P1, ['value' => 9, 'body' => 'Typed again.'], ['HX-Request' => 'true'])->getBody();
	expect($refused)->toContain('<details class="cms-rating-mine" open>')
		->and($refused)->toContain('role="alert"')
		->and($refused)->toContain('Typed again.');
});

test('a form that stood alone gets only the form back', function (): void {
	seedReview('r1', ['value' => 2, 'user' => 'somebody']);
	signInMember();

	$html = (string)putJson(WIDGET_RATE_P1, ['value' => 4, 'only' => 'form'], ['HX-Request' => 'true'])->getBody();

	expect($html)->toStartWith('<div class="cms-rating-widget"')
		->and($html)->toContain('<form')
		->and($html)->toContain('name="only" value="form"')
		->and($html)->not->toContain('cms-rating-summary');
});

test('a form that stands alone says so when it posts', function (): void {
	signInMember();

	expect(page("{{ cms.rating.form('products', 'p1') }}"))->toContain('name="only" value="form"')
		->and(page("{{ cms.rating.widget('products', 'p1') }}"))->not->toContain('name="only"');
});

test('the review form lets a member type as much as the site accepts', function (): void {
	signInMember();

	$html = page("{{ cms.rating.widget('products', 'p1') }}");

	expect($html)->toContain('name="title" maxlength="' . ReviewWriter::TITLE_MAX . '"')
		->toContain('name="body" rows="4" maxlength="' . ReviewWriter::BODY_MAX . '"');
});

test('an option sent as a list does not break the widget that comes back', function (): void {
	$response = postJson(WIDGET_COMMENT_P1, ['body' => 'Mine.', 'name' => 'Sam', 'limit' => ['x'], 'sort' => ['y']], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(200)
		->and((string)$response->getBody())->toStartWith('<div class="cms-comments-widget"');
});

test('commenting by HTMX returns the widget, saying the comment waits', function (): void {
	seedComment('c1', ['body' => 'Already here.']);

	$html = (string)postJson(WIDGET_COMMENT_P1, ['body' => 'Mine.', 'name' => 'Sam'], ['HX-Request' => 'true'])->getBody();

	expect($html)->toStartWith('<div class="cms-comments-widget"')
		->and($html)->toContain('Already here.')
		->and($html)->toContain('role="status"')
		->and($html)->toContain('Your comment is waiting for approval.')
		->and($html)->not->toContain('Mine.')
		->and($html)->toContain('<form');
});

test('where comments are not moderated, the new comment is in the widget that comes back', function (): void {
	engagementFieldSettings('comments', ['moderate' => false]);

	$html = (string)postJson(WIDGET_COMMENT_P1, ['body' => 'Mine.', 'name' => 'Sam'], ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('Mine.')
		->and($html)->toContain('Sam')
		->and($html)->not->toContain('waiting for approval');
});

test('a refused comment returns the widget with the reason, and what was typed', function (): void {
	$response = postJson(WIDGET_COMMENT_P1, ['body' => 'Kept <words>.', 'name' => ''], ['HX-Request' => 'true']);
	$html     = (string)$response->getBody();

	expect($response->getHeaderLine('X-Response-Error'))->toBe('422')
		->and($html)->toContain('Name is required.')
		->and($html)->toContain('Kept &lt;words&gt;.');
});

test('a comment sent to a thread that has closed returns the widget, saying so once', function (): void {
	engagementFieldSettings('comments', ['closed' => true]);

	$response = postJson(WIDGET_COMMENT_P1, ['body' => 'Too late.', 'name' => 'Sam'], ['HX-Request' => 'true']);
	$html     = (string)$response->getBody();

	expect($response->getHeaderLine('X-Response-Error'))->toBe('403')
		->and(substr_count($html, 'Comments are closed.'))->toBe(1)
		->and($html)->not->toContain('<form');
});

test('a request for an object that takes no comments gets a bare error, not a widget', function (): void {
	$response = postJson('/api/comments/product-comments/products/gone', ['body' => 'Hello.', 'name' => 'Sam'], ['HX-Request' => 'true']);

	expect($response->getStatusCode())->toBe(404)
		->and((string)$response->getBody())->toContain('cms-error')
		->and((string)$response->getBody())->not->toContain('cms-comments-widget');
});

// --- what a plain form finds on the page it returns to ----------------------

test('a plain form\'s refusal is on the page it returns to, once', function (): void {
	signInMember();
	post(WIDGET_RATE_P1, ['_METHOD' => 'PUT', 'value' => '9'], ['Referer' => 'https://totalcms.test/products/p1']);

	$first  = page("{{ cms.rating.widget('products', 'p1') }}");
	$second = page("{{ cms.rating.widget('products', 'p1') }}");

	expect($first)->toContain('Rating must be a whole number from 1 to 5.')
		->and($second)->not->toContain('Rating must be');
});

test('a plain form\'s comment is acknowledged on the page it returns to', function (): void {
	post(WIDGET_COMMENT_P1, ['body' => 'By form.', 'name' => 'Sam'], ['Referer' => 'https://totalcms.test/products/p1']);

	expect(engagementService(PhpSession::class)->getFlash()->has(EngagementFlash::notice(EngagementKind::Comment, 'products', 'p1')))->toBeTrue()
		->and(page("{{ cms.comments.widget('products', 'p1') }}"))->toContain('Your comment is waiting for approval.')
		->and(page("{{ cms.comments.widget('products', 'p1') }}"))->not->toContain('waiting for approval');
});

test('a page sets the words on the rating form, and the widget that comes back keeps them', function (): void {
	signInMember();

	$html = page("{{ cms.rating.widget('products', 'p1', {ratingLabel: 'How was it?', titleLabel: 'Headline', bodyLabel: 'Your thoughts', submitLabel: 'Send <it>', noneLabel: 'Be the first'}) }}");

	expect($html)->toContain('>How was it?</legend>')
		->toContain('<label class="cms-rating-title">Headline')
		->toContain('<label class="cms-rating-body">Your thoughts')
		->toContain('>Send &lt;it&gt;</button>')
		->toContain('<span class="cms-rating-none">Be the first</span>')
		->toContain('<input type="hidden" name="submitLabel" value="Send &lt;it&gt;">')
		// A label the page left alone is not carried: it stays the site's.
		->not->toContain('name="updateLabel"');

	$back = (string)putJson(WIDGET_RATE_P1, ['value' => 4, 'updateLabel' => 'Change it', 'removeLabel' => 'Take it down'], ['HX-Request' => 'true'])->getBody();

	expect($back)->toContain('>Change it</button>')
		->toContain('>Take it down</button>')
		->toContain('<input type="hidden" name="removeLabel" value="Take it down">');
});

test('the summary alone takes the words for an object nobody rated', function (): void {
	expect(page("{{ cms.rating.summary('products', 'p1', {noneLabel: 'Not rated'}) }}"))->toContain('<span class="cms-rating-none">Not rated</span>')
		->and(page("{{ cms.rating.summary('products', 'p1') }}"))->toContain('<span class="cms-rating-none">No reviews yet</span>');
});

test('a page sets the words on the comment form and its More button, and both keep them', function (): void {
	seedComment('c1', ['body' => 'One.']);
	seedComment('c2', ['body' => 'Two.']);

	$html = page("{{ cms.comments.widget('products', 'p1', {limit: 1, nameLabel: 'Who are you?', bodyLabel: 'Say something', submitLabel: 'Send', buttonLabel: 'Older comments', buttonClass: 'btn small'}) }}");

	expect($html)->toContain('<label class="cms-comments-name">Who are you?')
		->toContain('<label class="cms-comments-body">Say something')
		->toContain('>Send</button>')
		->toContain('class="cms-engagement-more btn small"')
		->toContain('>Older comments</button>')
		->toContain('buttonLabel=Older+comments')
		->toContain('buttonClass=btn+small')
		->toContain('<input type="hidden" name="submitLabel" value="Send">');

	$back = (string)postJson(WIDGET_COMMENT_P1, ['body' => '', 'name' => 'Sam', 'limit' => '1', 'submitLabel' => 'Send', 'buttonLabel' => 'Older comments', 'buttonClass' => 'btn small'], ['HX-Request' => 'true'])->getBody();

	expect($back)->toContain('>Send</button>')
		->toContain('class="cms-engagement-more btn small"')
		->toContain('>Older comments</button>');
});

test('the widgets speak the site\'s language, and so do their refusals', function (): void {
	$translator = engagementService(TranslationService::class);
	$translator->setLocale('de_DE');

	try {
		signInMember();
		$rating   = page("{{ cms.rating.widget('products', 'p1') }}");
		$refused  = (string)putJson(WIDGET_RATE_P1, ['value' => 9], ['HX-Request' => 'true'])->getBody();
		$comments = page("{{ cms.comments.widget('products', 'p1') }}");
		// A label the page sets is shown as written, whatever the language.
		$own = page("{{ cms.rating.widget('products', 'p1', {submitLabel: 'Envoyer'}) }}");
	} finally {
		$translator->setLocale('en_US');
	}

	expect($rating)->toContain('>Ihre Bewertung</legend>')
		->toContain('>Absenden</button>')
		->toContain('Noch keine Bewertungen')
		->toContain('aria-label="3 von 5"')
		->and($refused)->toContain('Die Bewertung muss eine ganze Zahl von 1 bis 5 sein.')
		->and($comments)->toContain('>Kommentar senden</button>')
		->and($own)->toContain('>Envoyer</button>');
});

test('stars and the heart are drawn from the icon, with no character standing in for one', function (): void {
	seedReview('r1', ['value' => 4]);
	signInMember();

	$widget = page("{{ cms.rating.widget('products', 'p1') }}");
	$item   = (string)get(WIDGET_RATE_P1 . '/list', ['HX-Request' => 'true'])->getBody();
	$like   = page("{{ cms.rating.widget('articles', 'a1', {property: 'likes'}) }}");
	// Nobody signed in: the count alone, which nothing can press.
	signOutOfEngagementSite();
	$visitor = page("{{ cms.rating.widget('articles', 'a1', {property: 'likes'}) }}");

	expect($widget)->toContain('<span class="cms-rating-icon" aria-hidden="true"></span></label>')
		->and($item)->toContain('class="cms-review-value cms-rating-stars" role="img" aria-label="4 of 5" style="--cms-rating: 4; --cms-rating-max: 5"')
		->and($like)->toContain('<span class="cms-rating-icon" aria-hidden="true"></span><span class="cms-rating-count">0</span></button>')
		->and($visitor)->toContain('<span class="cms-rating-heart cms-rating-icon" aria-hidden="true"></span>')
		->not->toContain('<button')
		->and($widget . $item . $like)->not->toContain('★')
		->not->toContain('♥');
});
