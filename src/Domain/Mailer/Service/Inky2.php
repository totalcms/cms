<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Mailer\Service;

/**
 * The foundation/inky package (Inky 2), when a site has installed it.
 *
 * Core does not require the package: it has no stable release, and it calls
 * a native library through PHP's FFI, which many hosts do not allow. So its
 * classes are named here as strings and called only when they exist.
 * InkyRenderer decides whether to use it.
 */
class Inky2
{
	/**
	 * @param string $library the package's entry class
	 * @param string $driver  its FFI driver, which knows whether FFI can be used
	 */
	public function __construct(
		private readonly string $library = 'Inky\\Inky',
		private readonly string $driver = 'Inky\\Driver\\FfiDriver',
	) {
	}

	public function installed(): bool
	{
		return class_exists($this->library);
	}

	/**
	 * Why the package cannot run in this PHP process, or null when it knows
	 * of nothing against it. Cheap, and not proof: the released beta answers
	 * null with its native library missing, so follow it with a real call.
	 */
	public function whyUnavailable(): ?string
	{
		if (method_exists($this->driver, 'whyUnavailable')) {
			$reason = $this->call($this->driver, 'whyUnavailable');

			return is_string($reason) && $reason !== '' ? $reason : null;
		}
		if (method_exists($this->driver, 'isAvailable') && $this->call($this->driver, 'isAvailable') === false) {
			return 'PHP cannot use FFI in this request: the ffi extension is missing, or ffi.enable does not allow it.';
		}

		return null;
	}

	/**
	 * The engine's version. The cheapest call that loads the native library,
	 * so it is the one that finds out whether the library is there.
	 *
	 * @throws \Throwable when the library cannot be loaded
	 */
	public function version(): string
	{
		$version = $this->call($this->library, 'version');

		return is_string($version) ? $version : '';
	}

	/**
	 * Inky tags to email tables. Markup only: no CSS is added or inlined.
	 *
	 * @throws \Throwable when the engine cannot be loaded, or fails on this HTML
	 */
	public function transform(string $html): string
	{
		$out = $this->call($this->library, 'transform', $html);
		if (!is_string($out)) {
			throw new \RuntimeException('Inky 2 returned no HTML.');
		}

		return $out;
	}

	/**
	 * A mail as it is sent: Inky tags made into tables, and every style
	 * written onto the tags it matches. The package's full build, with the
	 * styles of the grid and the components only (no page or text styles, so
	 * text keeps the look the page gives it). The page's own style blocks are
	 * written onto the tags in the same pass. What cannot be written onto a
	 * tag, the media queries, stays in a style block, cut down to the rules
	 * for classes the mail uses.
	 *
	 * @param array<string,string> $variables Inky theme variables, such as `primary-color`
	 * @param bool                 $fragment  the HTML is a part of a mail: no html, head or body is put around it
	 *
	 * @throws \Throwable when the package refuses a variable, or fails on this HTML
	 */
	public function build(string $html, array $variables = [], bool $fragment = false): string
	{
		$callable = [$this->library, 'build'];
		if (!is_callable($callable)) {
			throw new \RuntimeException("{$this->library}::build() is not available.");
		}

		$options = ['framework_css' => 'components', 'inline_css' => true, 'trim_css' => true];
		if ($fragment) {
			$options['fragment'] = true;
		}
		if ($variables !== []) {
			$options['variables'] = $variables;
		}

		$result = $callable($html, null, $options);
		$out    = is_object($result) ? (get_object_vars($result)['html'] ?? null) : null;
		if (!is_string($out) || trim($out) === '') {
			throw new \RuntimeException('Inky 2 returned no HTML.');
		}

		return $out;
	}

	private function call(string $class, string $method, string ...$arguments): mixed
	{
		$callable = [$class, $method];
		if (!is_callable($callable)) {
			throw new \RuntimeException("{$class}::{$method}() is not available.");
		}

		return $callable(...$arguments);
	}
}
