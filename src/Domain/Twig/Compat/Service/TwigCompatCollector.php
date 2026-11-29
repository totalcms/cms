<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Twig\Compat\Service;

use TotalCMS\Domain\Twig\Compat\Data\TwigCompatIssue;
use TotalCMS\Domain\Twig\Compat\Data\TwigCompatKind;
use Twig\Parser;
use Twig\Template;

/**
 * Catches the deprecation notices Twig raises while a template compiles or
 * renders — each one something Twig 4 (Total CMS 3.8) will refuse.
 *
 * Twig raises them with `@trigger_error(E_USER_DEPRECATED)`, which PHP shows
 * nowhere by default, so a site that uses a dropped feature gets no warning
 * until the upgrade breaks it. capture() puts a handler in place for the
 * length of one call; every other error goes on to whatever handler was there
 * before, so it changes nothing else.
 *
 * Captures nest (TwigEngine wraps every render, and the playground wraps
 * TwigEngine). Every level sees what was raised inside it; only the
 * outermost decides whether the issues are kept in the store, so a preview
 * of unsaved edits is not recorded as a problem with the site.
 *
 * Compiled templates are cached, and a compile-time notice (an operator's
 * precedence, `spaceless`) fires only when the template compiles. Renders
 * alone would miss those, so {@see TwigCompatScanner} compiles every
 * template afresh as well.
 */
final class TwigCompatCollector
{
	/** @var list<array<string,TwigCompatIssue>> one list per open capture, outermost first */
	private array $levels = [];

	/** @var callable|null the handler that was in place when the outermost capture began */
	private $previous = null;

	private bool $recordOutermost = true;

	public function __construct(private readonly TwigCompatStore $store)
	{
	}

	/**
	 * Run $fn and return what it returned with the Twig issues it raised.
	 * With $record false the issues are only returned, and nested captures
	 * do not record them either.
	 *
	 * @template T
	 *
	 * @param \Closure(): T $fn
	 *
	 * @return array{0:T,1:list<TwigCompatIssue>}
	 */
	public function capture(\Closure $fn, bool $record = true): array
	{
		if ($this->levels === []) {
			$this->recordOutermost = $record;
			$this->previous        = set_error_handler($this->handle(...));
		}
		$this->levels[] = [];

		try {
			$result = $fn();
		} finally {
			$issues = array_values(array_pop($this->levels) ?? []);
			if ($this->levels === []) {
				restore_error_handler();
				$this->previous = null;
				if ($this->recordOutermost && $issues !== []) {
					$this->store->record($issues);
				}
			}
		}

		return [$result, $issues];
	}

	/**
	 * Twig notices are kept and go no further, @-suppressed or not; anything
	 * else is handed to the handler that was in place before, or back to PHP.
	 */
	private function handle(int $errno, string $errstr, string $errfile = '', int $errline = 0): bool
	{
		if (($errno === E_USER_DEPRECATED || $errno === E_DEPRECATED) && str_starts_with($errstr, 'Since twig/')) {
			$this->add($this->issueFrom($errstr));

			return true;
		}

		if (is_callable($this->previous)) {
			return (bool)($this->previous)($errno, $errstr, $errfile, $errline);
		}

		return false;
	}

	private function add(TwigCompatIssue $issue): void
	{
		foreach (array_keys($this->levels) as $i) {
			$this->levels[$i][$issue->key()] ??= $issue;
		}
	}

	private function issueFrom(string $message): TwigCompatIssue
	{
		[$template, $line] = self::locationIn($message) ?? self::locationFromStack() ?? ['', 0];
		if (str_starts_with($template, '/')) {
			$template = self::nameForPath($template);
		}

		return new TwigCompatIssue(
			TwigCompatKind::classify($message),
			$message,
			$template,
			$line,
			TwigCompatIssue::SOURCE_RENDER,
			self::requestPath(),
		);
	}

	/**
	 * A deprecated filter, function or test is reported by the file's path
	 * when it has one (`/…/builder/pages/about.twig`), where every other
	 * notice uses the loader name (`pages/about.twig`) that the report and
	 * the editors look templates up by. The notice is raised while the file
	 * parses, so the parser on the stack knows which name that path has.
	 */
	private static function nameForPath(string $path): string
	{
		foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 50) as $frame) {
			$parser = $frame['object'] ?? null;
			if (!$parser instanceof Parser) {
				continue;
			}
			try {
				$source = $parser->getStream()->getSourceContext();
			} catch (\Error) {
				continue; // not parsing yet
			}
			if ($source->getPath() === $path) {
				return $source->getName();
			}
		}

		return $path;
	}

	/**
	 * Most Twig notices end `in "pages/about.twig" at line 12` (some leave out
	 * the quotes). The last match wins: a message can name a macro's own
	 * template earlier on.
	 *
	 * @return array{0:string,1:int}|null
	 */
	public static function locationIn(string $message): ?array
	{
		if (preg_match_all('/[ (]in "?([^"]+?)"? at line (\d+)/', $message, $m, PREG_SET_ORDER) === 0 || $m === []) {
			return null;
		}
		$last = end($m);

		return [$last[1], (int)$last[2]];
	}

	/**
	 * A notice without a location (calling a macro by the wrong case) was
	 * raised while a compiled template ran: find the innermost one on the
	 * stack and map its PHP line back to the Twig line, as Twig's own errors do.
	 *
	 * @return array{0:string,1:int}|null
	 */
	private static function locationFromStack(): ?array
	{
		$frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 40);
		foreach ($frames as $i => $frame) {
			$object = $frame['object'] ?? null;
			if (!$object instanceof Template || $i === 0) {
				continue;
			}
			// Frame $i is a call into the template; the call it made in turn
			// is frames[$i - 1], at a line of the compiled file. Twig's own
			// Template methods (yield, display) sit in Template.php: skip them.
			$inner = $frames[$i - 1];
			if (($inner['file'] ?? '') !== new \ReflectionObject($object)->getFileName()) {
				continue;
			}

			return [$object->getTemplateName(), self::twigLine($object, $inner['line'] ?? 0)];
		}

		return null;
	}

	private static function twigLine(Template $template, int $phpLine): int
	{
		// getDebugInfo() maps compiled lines to template lines, highest first.
		foreach ($template->getDebugInfo() as $codeLine => $templateLine) {
			if ($codeLine <= $phpLine) {
				return $templateLine;
			}
		}

		return 0;
	}

	/**
	 * The page the notice came from, without its query string (which can hold
	 * a token). Empty from the CLI.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals") no request object reaches a render; the URI is all there is
	 */
	private static function requestPath(): string
	{
		if (PHP_SAPI === 'cli') {
			return '';
		}
		$uri  = $_SERVER['REQUEST_URI'] ?? '';
		$path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;

		return is_string($path) ? substr($path, 0, 500) : '';
	}
}
