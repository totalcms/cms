<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Admin\FormField;

use TotalCMS\Domain\Engagement\Data\CommentAggregate;

/**
 * An object's comments in the admin: "42 comments, latest 5 Sep 2026" and a
 * link to them. Only approved comments are counted; the link also reaches
 * the ones still waiting.
 */
class CommentsField extends EngagementField
{
	protected string $defaultFieldType = 'comments';

	#[\Override]
	protected function card(): string
	{
		$collection = $this->settings['collection'] ?? '';
		if (!is_string($collection) || $collection === '') {
			return $this->note($this->t('comments.unset', 'Comments are not set up for this collection'));
		}

		$aggregate = CommentAggregate::fromArray($this->stored);
		$link      = $this->engagementLink($collection, $this->t('comments.view', 'View comments'));

		if ($aggregate->total === 0) {
			return $this->note($this->t('comments.none', 'No comments yet')) . $link;
		}

		return $this->summary($this->sentence($aggregate)) . $link;
	}

	private function sentence(CommentAggregate $aggregate): string
	{
		$one    = $aggregate->total === 1;
		$latest = self::day($aggregate->latest);
		$values = ['{count}' => (string)$aggregate->total, '{date}' => $latest];

		if ($latest === '') {
			return $one
				? $this->phrase('comments.count_one', '{count} comment', $values)
				: $this->phrase('comments.count', '{count} comments', $values);
		}

		return $one
			? $this->phrase('comments.summary_one', '{count} comment, latest {date}', $values)
			: $this->phrase('comments.summary', '{count} comments, latest {date}', $values);
	}

	/** The day of a stored date as "5 Sep 2026", or '' when there is none to read. */
	private static function day(string $date): string
	{
		if ($date === '') {
			return '';
		}

		try {
			return new \DateTimeImmutable($date)->format('j M Y');
		} catch (\Exception) {
			return '';
		}
	}
}
