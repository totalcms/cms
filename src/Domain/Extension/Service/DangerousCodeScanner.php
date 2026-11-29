<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Extension\Service;

/**
 * One-time heuristic scan of an extension's PHP source for high-risk calls.
 *
 * NOT a sandbox and NOT a guarantee — it surfaces patterns worth a human's
 * attention before enabling. Runs once at enable; zero runtime cost.
 *
 * Uses PHP's tokenizer so only REAL code is inspected: comments and the
 * contents of string literals are tokenized as their own tokens and skipped,
 * which avoids false positives (e.g. a backtick or `shell_exec(` inside a
 * comment or a quoted string).
 */
final class DangerousCodeScanner
{
	/**
	 * Function-call patterns: lowercased function name => finding label.
	 * Each is flagged when it appears as a real call (T_STRING + `(`) that is
	 * not a method/static call or a function declaration.
	 *
	 * @var array<string,string>
	 */
	private const array FUNCTION_CALLS = [
		'exec'              => 'exec',
		'shell_exec'        => 'shell_exec',
		'system'            => 'system',
		'passthru'          => 'passthru',
		'proc_open'         => 'proc_open',
		'popen'             => 'popen',
		'curl_exec'         => 'curl_exec',
		'fsockopen'         => 'fsockopen',
		'file_put_contents' => 'file_put_contents',
		'base64_decode'     => 'base64_decode',
	];

	/**
	 * The subset of finding patterns serious enough to BLOCK a save rather than
	 * merely warn — shell/eval primitives that are almost never legitimate in an
	 * operator-authored handler. The remaining (dual-use) patterns — file/network
	 * functions like `file_put_contents`, `curl_exec`, `base64_decode` — stay
	 * advisory, since a real handler may legitimately use them.
	 *
	 * @var list<string>
	 */
	public const array BLOCKING_PATTERNS = ['eval', 'backtick', 'exec', 'system', 'shell_exec', 'passthru', 'proc_open', 'popen'];

	/**
	 * Directories skipped during the walk — third-party dependencies and VCS
	 * metadata. We review the extension author's own code, not their libraries.
	 *
	 * @var list<string>
	 */
	private const array SKIP_DIRS = ['vendor', 'node_modules', '.git'];

	/**
	 * Findings as `pattern @ file` keys, unique and sorted. Lines are left out:
	 * an unrelated edit above a call moves its line, and that is not new code.
	 *
	 * @param list<array{pattern:string,file:string,line:int,snippet:string}> $findings
	 *
	 * @return list<string>
	 */
	public static function fingerprints(array $findings): array
	{
		$keys = array_unique(array_map(
			static fn (array $finding): string => $finding['pattern'] . ' @ ' . $finding['file'],
			$findings,
		));
		sort($keys);

		return $keys;
	}

	/**
	 * The fingerprints in $findings that $approved does not hold: what an update
	 * added beyond the code the operator already accepted.
	 *
	 * @param list<array{pattern:string,file:string,line:int,snippet:string}> $findings
	 * @param list<string>                                                    $approved
	 *
	 * @return list<string>
	 */
	public static function unapproved(array $findings, array $approved): array
	{
		return array_values(array_diff(self::fingerprints($findings), $approved));
	}

	/**
	 * @return list<array{pattern:string,file:string,line:int,snippet:string}>
	 */
	public function scan(string $extensionDir): array
	{
		$findings = [];

		if (!is_dir($extensionDir)) {
			return $findings;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($extensionDir, \FilesystemIterator::SKIP_DOTS),
		);

		foreach ($iterator as $file) {
			if (!$file instanceof \SplFileInfo || strtolower($file->getExtension()) !== 'php') {
				continue;
			}

			$relative = str_replace($extensionDir . DIRECTORY_SEPARATOR, '', $file->getPathname());

			// Skip dependency / VCS directories anywhere in the path.
			if (array_intersect(explode(DIRECTORY_SEPARATOR, $relative), self::SKIP_DIRS) !== []) {
				continue;
			}

			$contents = file_get_contents($file->getPathname());
			if ($contents === false) {
				continue;
			}

			foreach ($this->scanContents($contents) as $hit) {
				$findings[] = [
					'pattern' => $hit['pattern'],
					'file'    => $relative,
					'line'    => $hit['line'],
					'snippet' => $hit['snippet'],
				];
			}
		}

		return $findings;
	}

	/**
	 * Scan a single in-memory PHP source string (e.g. an automation handler)
	 * rather than a directory tree. Same heuristic, same finding shape minus the
	 * `file` key. Used by the automations admin to surface a non-blocking
	 * advisory next to a handler that reaches for high-risk calls.
	 *
	 * @return list<array{pattern:string,line:int,snippet:string}>
	 */
	public function scanCode(string $php): array
	{
		return $this->scanContents($php);
	}

	/**
	 * Scan a PHP source string and return only the findings serious enough to
	 * block a save (see {@see self::BLOCKING_PATTERNS}). Used at the object-save
	 * seam to reject a handler that reaches for shell/eval primitives.
	 *
	 * @return list<array{pattern:string,line:int,snippet:string}>
	 */
	public function scanCodeForBlocking(string $php): array
	{
		return array_values(array_filter(
			$this->scanCode($php),
			static fn (array $finding): bool => in_array($finding['pattern'], self::BLOCKING_PATTERNS, true),
		));
	}

	/**
	 * Tokenize a single file's contents and return its findings.
	 *
	 * @return list<array{pattern:string,line:int,snippet:string}>
	 */
	private function scanContents(string $contents): array
	{
		$hits  = [];
		$lines = explode("\n", $contents);

		/** @var list<array{0:int,1:string,2:int}|string> $tokens */
		$tokens = token_get_all($contents);
		$count  = count($tokens);

		// Operators that mean the T_STRING is NOT a plain function call.
		$prevDisqualifiers = [
			T_OBJECT_OPERATOR,
			T_DOUBLE_COLON,
			T_FUNCTION,
		];
		if (defined('T_NULLSAFE_OBJECT_OPERATOR')) {
			$prevDisqualifiers[] = T_NULLSAFE_OBJECT_OPERATOR;
		}

		$prevSignificant = null; // int|string|null : id (int) or literal char (string)

		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];

			// Backtick shell-exec operator: a bare "`" character token.
			if ($token === '`') {
				$line = $this->lineOfCharToken($tokens, $i);
				// Skip until the closing backtick so we record only ONE finding
				// per backtick expression (avoid double-counting the close).
				for ($j = $i + 1; $j < $count; $j++) {
					if ($tokens[$j] === '`') {
						$i = $j;
						break;
					}
				}
				$hits[] = [
					'pattern' => 'backtick',
					'line'    => $line,
					'snippet' => $this->snippet($lines, $line),
				];

				continue;
			}

			// Non-array tokens (single-char strings) carry no payload we need
			// beyond the backtick handled above. Track significance.
			if (!is_array($token)) {
				$prevSignificant = $token;

				continue;
			}

			$id   = $token[0];
			$text = $token[1];
			$line = $token[2];

			// Whitespace and comments are never significant and never code.
			if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			// eval is a language construct, tokenized as T_EVAL.
			if ($id === T_EVAL) {
				$hits[] = [
					'pattern' => 'eval',
					'line'    => $line,
					'snippet' => $this->snippet($lines, $line),
				];
				$prevSignificant = $id;

				continue;
			}

			if ($id === T_STRING) {
				$lower = strtolower($text);
				$call  = isset(self::FUNCTION_CALLS[$lower]) || $lower === 'file_get_contents';

				if ($call) {
					$nextSig   = $this->nextSignificantIndex($tokens, $i + 1);
					$isCall    = $nextSig !== null && $tokens[$nextSig] === '(';
					$qualified = is_array($prevSignificant) && in_array($prevSignificant[0], $prevDisqualifiers, true);

					if ($isCall && !$qualified) {
						if ($lower === 'file_get_contents') {
							if ($this->firstArgIsHttpString($tokens, $nextSig)) {
								$hits[] = [
									'pattern' => 'file_get_contents(http',
									'line'    => $line,
									'snippet' => $this->snippet($lines, $line),
								];
							}
						} else {
							$hits[] = [
								'pattern' => self::FUNCTION_CALLS[$lower],
								'line'    => $line,
								'snippet' => $this->snippet($lines, $line),
							];
						}
					}
				}
			}

			$prevSignificant = $token;
		}

		return $hits;
	}

	/**
	 * Index of the next significant token (skips whitespace + comments),
	 * or null if none remain.
	 *
	 * @param list<array{0:int,1:string,2:int}|string> $tokens
	 */
	private function nextSignificantIndex(array $tokens, int $start): ?int
	{
		$count = count($tokens);
		for ($i = $start; $i < $count; $i++) {
			$token = $tokens[$i];
			if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			return $i;
		}

		return null;
	}

	/**
	 * Given the index of the `(` token after file_get_contents, decide whether
	 * the first argument is an http(s) string literal.
	 *
	 * @param list<array{0:int,1:string,2:int}|string> $tokens
	 */
	private function firstArgIsHttpString(array $tokens, int $parenIndex): bool
	{
		$argIndex = $this->nextSignificantIndex($tokens, $parenIndex + 1);
		if ($argIndex === null) {
			return false;
		}
		$arg = $tokens[$argIndex];
		if (!is_array($arg) || $arg[0] !== T_CONSTANT_ENCAPSED_STRING) {
			return false;
		}
		// Strip surrounding quotes.
		$value = substr($arg[1], 1, -1);
		$lower = strtolower($value);

		return str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://');
	}

	/**
	 * Determine the line of a bare single-char token (which carries no line
	 * info) by scanning backward to the nearest array token with a line number.
	 *
	 * @param list<array{0:int,1:string,2:int}|string> $tokens
	 */
	private function lineOfCharToken(array $tokens, int $index): int
	{
		for ($i = $index - 1; $i >= 0; $i--) {
			$token = $tokens[$i];
			if (is_array($token)) {
				// Add any newlines contained in the token's text after it.
				return $token[2] + substr_count($token[1], "\n");
			}
		}

		return 1;
	}

	/**
	 * Trimmed source line for a 1-based line number, '' if out of range.
	 *
	 * @param list<string> $lines
	 */
	private function snippet(array $lines, int $line): string
	{
		$index = $line - 1;

		return isset($lines[$index]) ? trim($lines[$index]) : '';
	}
}
