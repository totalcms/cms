<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Backup\Service;

/**
 * Which words of two texts differ, as parts a page can print with the changed
 * ones marked.
 *
 * A part is `['text' => string, 'changed' => bool]`, and the parts of a side
 * put together are that side's text. Two values with nothing in common come
 * back unmarked: when all of it changed, a mark says nothing.
 *
 * It only reads strings: no storage, no settings.
 */
final class TextDifference
{
	/** Past this many word pairs the middle is not compared word by word: all of it is marked. */
	private const int MAX_PAIRS = 250000;

	/** A value up to this long fits a line of the history whole. */
	private const int LINE = 40;

	/** What a line keeps of a long change. */
	private const int CHANGE = 28;

	/** What a line keeps around a change, at the least. */
	private const int AROUND = 20;

	/**
	 * Both texts in full, with the words that differ marked.
	 *
	 * @return array{before:list<array{text:string, changed:bool}>, after:list<array{text:string, changed:bool}>}
	 */
	public static function words(string $before, string $after): array
	{
		$old   = self::tokens($before);
		$new   = self::tokens($after);
		$plain = ['before' => self::plain($before), 'after' => self::plain($after)];
		if ($old === [] || $new === [] || $before === $after) {
			return $plain;
		}

		[$head, $tail] = self::shared($old, $new);
		$oldMiddle     = array_slice($old, $head, count($old) - $head - $tail);
		$newMiddle     = array_slice($new, $head, count($new) - $head - $tail);
		[$oldKept, $newKept] = self::common($oldMiddle, $newMiddle);

		// What both start and end with did not change; of the middle, what they do not share did.
		$flags = fn (array $kept): array => array_values([...array_fill(0, $head, false), ...array_map(fn (bool $same): bool => !$same, $kept), ...array_fill(0, $tail, false)]);
		$oldChanged = self::tidy($old, $flags($oldKept));
		$newChanged = self::tidy($new, $flags($newKept));

		// Nothing but spaces in common: all of it changed.
		if (!self::shares($old, $oldChanged) || !self::shares($new, $newChanged)) {
			return $plain;
		}

		return ['before' => self::parts($old, $oldChanged), 'after' => self::parts($new, $newChanged)];
	}

	/**
	 * Both texts for one line. Short ones whole and unmarked; long ones cut
	 * around what changed, with `…` where text was left out, so the words
	 * that differ are in view.
	 *
	 * @return array{before:list<array{text:string, changed:bool}>, after:list<array{text:string, changed:bool}>}
	 */
	public static function brief(string $before, string $after): array
	{
		if (mb_strlen($before) <= self::LINE && mb_strlen($after) <= self::LINE) {
			// Short enough to show whole: only the words that differ are marked.
			return self::words($before, $after);
		}

		$old           = self::tokens($before);
		$new           = self::tokens($after);
		[$head, $tail] = self::shared($old, $new);
		$start         = implode('', array_slice($old, 0, $head));
		$end           = $tail === 0 ? '' : implode('', array_slice($old, -$tail));
		$oldMiddle     = implode('', array_slice($old, $head, count($old) - $head - $tail));
		$newMiddle     = implode('', array_slice($new, $head, count($new) - $head - $tail));

		if ($start === '' && $end === '') {
			// Nothing in common: the start of each, unmarked.
			$cut = fn (string $text): string => mb_strlen($text) > self::LINE ? mb_substr($text, 0, self::LINE) . '…' : $text;

			return ['before' => self::plain($cut($before)), 'after' => self::plain($cut($after))];
		}

		// What is around the change is cut once, for both sides: it reads the same on each.
		$longest = min(self::CHANGE + 1, max(mb_strlen(trim($oldMiddle)), mb_strlen(trim($newMiddle))));
		$room    = max(self::AROUND, self::LINE - $longest);
		$lead    = $end === '' ? $room : (int)max(intdiv($room, 2), $room - mb_strlen($end));
		$trail   = $start === '' ? $room : (int)max(intdiv($room, 2), $room - mb_strlen($start));

		if (mb_strlen($start) > $lead) {
			// From the start of a word.
			$kept  = mb_substr($start, -$lead);
			$start = '…' . (preg_match('/^\S*\s+(.*)$/us', $kept, $m) === 1 && trim($m[1]) !== '' ? $m[1] : $kept);
		}
		if (mb_strlen($end) > $trail) {
			// To the end of a word.
			$kept = mb_substr($end, 0, $trail);
			$end  = (preg_match('/^(.*\S)\s+\S*$/us', $kept, $m) === 1 ? $m[1] : rtrim($kept)) . '…';
		}

		return ['before' => self::line($start, $oldMiddle, $end), 'after' => self::line($start, $newMiddle, $end)];
	}

	/**
	 * One side for a line: what both sides start with, what differs on this
	 * one, what both end with.
	 *
	 * @return list<array{text:string, changed:bool}>
	 */
	private static function line(string $start, string $middle, string $end): array
	{
		// Spaces at the edge of what differs belong to what is around it.
		$trimmed = trim($middle);
		$lead    = $trimmed === '' ? $middle : (string)substr($middle, 0, (int)strpos($middle, $trimmed));
		$start  .= $lead;
		$end     = (string)substr($middle, strlen($lead) + strlen($trimmed)) . $end;
		$middle  = mb_strlen($trimmed) > self::CHANGE ? mb_substr($trimmed, 0, self::CHANGE) . '…' : $trimmed;

		if ($middle === '') {
			// Nothing differs on this side: one run of text.
			return self::plain(trim($start . $end));
		}

		$parts = [];
		foreach ([[ltrim($start), false], [$middle, true], [rtrim($end), false]] as [$text, $changed]) {
			if ($text !== '') {
				$parts[] = ['text' => $text, 'changed' => $changed];
			}
		}

		return $parts;
	}

	/**
	 * Words, and the spaces between them, each as its own piece.
	 *
	 * @return list<string>
	 */
	private static function tokens(string $text): array
	{
		if ($text === '') {
			return [];
		}

		// Words, the spaces between them, and the punctuation that ends a word:
		// "news," is the word "news", so a list keeps its items when one is
		// added. Punctuation inside a word stays in it (8:00, 1,234.50).
		$pieces = '/(\s+|[,.;:!?]+(?=\s|$))/';
		$tokens = preg_split($pieces . 'u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
		// Not valid UTF-8: split it as bytes.
		$tokens = $tokens !== false ? $tokens : preg_split($pieces, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

		return $tokens !== false ? $tokens : [$text];
	}

	/**
	 * How many pieces both start with, and how many both end with.
	 *
	 * @param list<string> $old
	 * @param list<string> $new
	 *
	 * @return array{0:int, 1:int}
	 */
	private static function shared(array $old, array $new): array
	{
		$most = min(count($old), count($new));
		$head = 0;
		while ($head < $most && $old[$head] === $new[$head]) {
			$head++;
		}
		$tail    = 0;
		$oldLast = count($old) - 1;
		$newLast = count($new) - 1;
		while ($tail < $most - $head && $old[$oldLast - $tail] === $new[$newLast - $tail]) {
			$tail++;
		}

		return [$head, $tail];
	}

	/**
	 * For each piece of both lists, whether it is part of what they have in
	 * common, in order (their longest common subsequence).
	 *
	 * @param list<string> $old
	 * @param list<string> $new
	 *
	 * @return array{0:list<bool>, 1:list<bool>}
	 */
	private static function common(array $old, array $new): array
	{
		$rows    = count($old);
		$columns = count($new);
		$oldKept = array_fill(0, $rows, false);
		$newKept = array_fill(0, $columns, false);
		if ($rows === 0 || $columns === 0 || $rows * $columns > self::MAX_PAIRS) {
			return [$oldKept, $newKept];
		}

		$length = array_fill(0, $rows + 1, array_fill(0, $columns + 1, 0));
		for ($row = $rows - 1; $row >= 0; $row--) {
			for ($column = $columns - 1; $column >= 0; $column--) {
				$length[$row][$column] = $old[$row] === $new[$column]
					? $length[$row + 1][$column + 1] + 1
					: max($length[$row + 1][$column], $length[$row][$column + 1]);
			}
		}

		$row    = 0;
		$column = 0;
		while ($row < $rows && $column < $columns) {
			if ($old[$row] === $new[$column]) {
				$oldKept[$row++]    = true;
				$newKept[$column++] = true;
			} elseif ($length[$row + 1][$column] >= $length[$row][$column + 1]) {
				$row++;
			} else {
				$column++;
			}
		}

		return [array_values($oldKept), array_values($newKept)];
	}

	/**
	 * Makes marks read as words: a space between two changed words is part of
	 * the change, and a space at the edge of a change is not.
	 *
	 * @param list<string> $tokens
	 * @param list<bool>   $changed
	 *
	 * @return list<bool>
	 */
	private static function tidy(array $tokens, array $changed): array
	{
		$last = count($tokens) - 1;
		foreach ($tokens as $index => $token) {
			if (trim($token) === '' && !$changed[$index] && $index > 0 && $index < $last && $changed[$index - 1] && $changed[$index + 1]) {
				$changed[$index] = true;
			}
		}
		// A mark opens on a word: not on a space, and not on the comma that
		// closed the word before it.
		foreach ($tokens as $index => $token) {
			if ($changed[$index] && ($index === 0 || !$changed[$index - 1]) && preg_match('/[^\s,.;:!?]/', $token) !== 1) {
				$changed[$index] = false;
			}
		}
		// And it does not close on a space.
		for ($index = $last; $index >= 0; $index--) {
			if ($changed[$index] && trim($tokens[$index]) === '' && ($index === $last || !$changed[$index + 1])) {
				$changed[$index] = false;
			}
		}

		return $changed;
	}

	/**
	 * Whether a word of this side is also on the other.
	 *
	 * @param list<string> $tokens
	 * @param list<bool>   $changed
	 */
	private static function shares(array $tokens, array $changed): bool
	{
		foreach ($tokens as $index => $token) {
			// A comma both have is not a word both have.
			if (!$changed[$index] && preg_match('/[^\s,.;:!?]/', $token) === 1) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $tokens
	 * @param list<bool>   $changed
	 *
	 * @return list<array{text:string, changed:bool}>
	 */
	private static function parts(array $tokens, array $changed): array
	{
		$parts = [];
		foreach ($tokens as $index => $token) {
			$last = count($parts) - 1;
			if ($last >= 0 && $parts[$last]['changed'] === $changed[$index]) {
				$parts[$last]['text'] .= $token;
			} else {
				$parts[] = ['text' => $token, 'changed' => $changed[$index]];
			}
		}

		return $parts;
	}

	/** @return list<array{text:string, changed:bool}> */
	private static function plain(string $text): array
	{
		return $text === '' ? [] : [['text' => $text, 'changed' => false]];
	}
}
