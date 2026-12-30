<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectFetcher;

/**
 * What the Server Check page and `tcms check` are told about email layout:
 * whether Inky 2 lays out email here, and when it does not, which mailer
 * templates use Inky tags. Those are sent as written, tags and all, which
 * is what a template made for the Inky of an earlier release would do
 * unnoticed.
 *
 * True of this PHP process: a web request and the cron job that sends
 * queued mail can differ, since FFI is often on for the CLI only.
 */
final readonly class InkyStatus
{
	private const string MAILER_COLLECTION = 'mailer';

	/** How many template ids a note names before it only counts the rest. */
	private const int NAMED = 5;

	public function __construct(
		private InkyRenderer $inky,
		private CollectionFetcher $collections,
		private IndexReader $index,
		private ObjectFetcher $objects,
	) {
	}

	/**
	 * `badge`, `level` and `note` are for the page: what lays out email,
	 * the color of its badge (`success` for Inky 2 at work, `muted` for a
	 * site without it, `warning` when something will not arrive as its
	 * author meant) and the sentence beside it.
	 *
	 * @return array{runs:bool,installed:bool,version:string,reason:?string,templates:list<string>,badge:string,level:string,note:string}
	 */
	public function status(): array
	{
		$state = $this->inky->state();
		if ($state['runs']) {
			return $state + ['templates' => [], 'badge' => 'Inky 2', 'level' => 'success', 'note' => $state['version']];
		}

		$templates = $this->templatesWithInkyTags();
		$note      = $state['reason'] !== null ? "Inky 2 is installed but cannot run here: {$state['reason']}" : 'Inky 2 is not installed.';
		if ($templates !== []) {
			$note = rtrim($note, '.') . '. ' . self::templatesNote($templates);
		}

		return $state + ['templates' => $templates, 'badge' => 'HTML only', 'level' => $state['reason'] !== null || $templates !== [] ? 'warning' : 'muted', 'note' => $note];
	}

	/** The status in one line. */
	public function summary(): string
	{
		$status = $this->status();
		if ($status['runs']) {
			return $status['version'] === '' ? 'Inky 2' : "Inky 2 ({$status['version']})";
		}

		return 'HTML only. ' . $status['note'];
	}

	/**
	 * The mailer templates whose body has an Inky tag. Nothing here may stop
	 * the page it is shown on, so a collection that cannot be read is none.
	 *
	 * @return list<string>
	 */
	private function templatesWithInkyTags(): array
	{
		$found = [];

		try {
			if (!$this->collections->collectionExists(self::MAILER_COLLECTION)) {
				return [];
			}
			foreach ($this->index->fetchIndex(self::MAILER_COLLECTION)->objects as $row) {
				$id = $row['id'] ?? null;
				if (!is_string($id) || $id === '') {
					continue;
				}
				$body = $this->objects->fetchStored(self::MAILER_COLLECTION, $id)['bodyHtml'] ?? '';
				if (is_string($body) && InkyRenderer::hasInkyTags($body)) {
					$found[] = $id;
				}
			}
		} catch (\Throwable) {
			return $found;
		}

		return $found;
	}

	/** @param list<string> $templates */
	private static function templatesNote(array $templates): string
	{
		$count = count($templates);
		$named = implode(', ', array_slice($templates, 0, self::NAMED));
		$more  = $count > self::NAMED ? ' and ' . ($count - self::NAMED) . ' more' : '';

		return ($count === 1 ? '1 mailer template uses' : "{$count} mailer templates use") . " Inky tags, which are sent as written: {$named}{$more}.";
	}
}
