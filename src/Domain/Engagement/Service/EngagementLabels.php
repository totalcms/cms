<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Engagement\Service;

use TotalCMS\Domain\Translation\TranslationService;

/**
 * The words on the rating and comments widgets.
 *
 * Each is the option the page passed (`submitLabel`), else the admin
 * catalog's text in the site's language, else that catalog's English: the
 * order a depot drop field's `tagLabel` set. A label a page sets is shown
 * exactly as written, so a site in several languages passes its own text.
 *
 * What a page passed also rides in the widget's form, because the widget an
 * HTMX request gets back is rendered by the route, which never saw the
 * page's options.
 */
final readonly class EngagementLabels
{
	/** Label option => catalog key, for `cms.rating`. */
	public const array RATING = [
		'ratingLabel' => 'rating.rating_label',
		'titleLabel'  => 'rating.title_label',
		'bodyLabel'   => 'rating.body_label',
		'submitLabel' => 'rating.submit',
		'updateLabel' => 'rating.update',
		'removeLabel' => 'rating.remove',
		'likeLabel'   => 'rating.like',
		'likedLabel'  => 'rating.liked',
		'noneLabel'   => 'rating.none',
		'allLabel'    => 'rating.all',
		'editLabel'   => 'rating.edit',
	];

	/** Label option => catalog key, for `cms.comments`. */
	public const array COMMENTS = [
		'nameLabel'    => 'comments.name_label',
		'emailLabel'   => 'comments.email_label',
		'websiteLabel' => 'comments.website_label',
		'bodyLabel'    => 'comments.body_label',
		'submitLabel'  => 'comments.submit',
		'buttonLabel'  => 'comments.more',
	];

	/** A label is a few words: anything longer came from somewhere else. */
	private const int MAX_LENGTH = 200;

	public function __construct(private TranslationService $translator)
	{
	}

	/**
	 * The labels $source sets, of those in $labels: what a page's options
	 * passed, or what its form sent back.
	 *
	 * @param array<mixed>         $source
	 * @param array<string,string> $labels one of the maps above
	 *
	 * @return array<string,string>
	 */
	public function given(array $source, array $labels): array
	{
		$given = [];
		foreach (array_keys($labels) as $name) {
			$text = $source[$name] ?? null;
			if (is_string($text) && trim($text) !== '') {
				$given[$name] = mb_substr(trim($text), 0, self::MAX_LENGTH);
			}
		}

		return $given;
	}

	/**
	 * Every label in $labels: the one given, else the site's language.
	 *
	 * @param array<string,string> $given  from {@see given()}
	 * @param array<string,string> $labels one of the maps above
	 *
	 * @return array<string,string>
	 */
	public function resolve(array $given, array $labels): array
	{
		$resolved = [];
		foreach ($labels as $name => $key) {
			$resolved[$name] = $given[$name] ?? $this->translator->trans($key);
		}

		return $resolved;
	}
}
