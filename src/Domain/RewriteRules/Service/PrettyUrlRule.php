<?php

declare(strict_types=1);

namespace TotalCMS\Domain\RewriteRules\Service;

/**
 * The Apache rule that gives a collection pretty URLs: `/blog/my-post` is
 * answered by `/blog/post.php?id=my-post`.
 */
final class PrettyUrlRule
{
	/**
	 * A page path that can go into a rule as it is: an absolute path to a PHP
	 * page, made of plain characters. Anything else could end the rule and
	 * start another one.
	 */
	public static function isValidPath(string $path): bool
	{
		return preg_match('#^/[A-Za-z0-9._~/-]+\.php$#D', $path) === 1
			&& !str_contains($path, '..')
			&& !str_contains($path, '//');
	}

	public static function isValidCollection(string $id): bool
	{
		return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $id) === 1;
	}

	/**
	 * @return list<string> The conditions and the rule, without `RewriteEngine On`
	 */
	public static function apacheLines(string $url): array
	{
		$path = strval(parse_url($url, PHP_URL_PATH));

		return [
			'RewriteCond %{REQUEST_FILENAME} !-f',
			'RewriteCond %{REQUEST_FILENAME} !-d',
			'RewriteRule ^' . self::startPath($url) . '([\w-]+)/?$ ' . $path . '?id=$1 [L,QSA]',
		];
	}

	/** The folder the pretty URLs live in, without a leading slash: `blog/` for `/blog/post.php`. */
	public static function startPath(string $url): string
	{
		$path  = strval(parse_url($url, PHP_URL_PATH));
		$start = $path;

		if (str_ends_with($path, 'php')) {
			$start = dirname($path) . '/';
		}
		if (!str_ends_with($start, '/')) {
			$start .= '/';
		}

		return ltrim($start, '/');
	}
}
