<?php

declare(strict_types=1);

namespace TotalCMS\Domain\Setup\Service;

use TotalCMS\Domain\Twig\Adapter\AdminTwigAdapter;
use TotalCMS\Support\PathResolver;

/**
 * Computes server-specific install hints for the setup wizard:
 * detected web server family, URL prefix to the public/ directory,
 * and ready-to-paste rewrite rules so requests for routes that don't
 * exist on disk (like /sitemap) are routed through Total CMS.
 *
 * Every public method is one read-only fact about where the install sits on
 * the server; the wizard, Utilities → Rewrite Rules and the Server Checker
 * each read a few of them.
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
class ServerConfigAdvisor
{
	public function __construct(
		private readonly AdminTwigAdapter $adminTwig,
	) {
	}

	/**
	 * Detect web server family from SERVER_SOFTWARE.
	 * Returns 'apache', 'nginx', or 'unknown'.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	public function detectServer(): string
	{
		$software = strtolower((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
		if ($software === '') {
			return 'unknown';
		}
		// LiteSpeed reads .htaccess so it's grouped with apache
		if (str_contains($software, 'apache') || str_contains($software, 'litespeed')) {
			return 'apache';
		}
		if (str_contains($software, 'nginx') || str_contains($software, 'openresty')) {
			return 'nginx';
		}

		return 'unknown';
	}

	/**
	 * Raw SERVER_SOFTWARE value (for display).
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	public function serverSoftware(): string
	{
		return (string)($_SERVER['SERVER_SOFTWARE'] ?? '');
	}

	/**
	 * URL path from docroot to T3's public/ directory, e.g.
	 * '/rw_common/plugins/stacks/tcms/public', or empty string when
	 * public/ already serves as docroot.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	public function publicUrlPrefix(): string
	{
		$docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
		if ($docRoot === '') {
			return '';
		}

		$docRootReal = realpath($docRoot);
		$publicReal  = realpath(PathResolver::projectRoot() . '/public');
		if ($docRootReal === false || $publicReal === false) {
			return '';
		}

		// Normalize trailing slashes for the prefix check
		$docRootReal = rtrim($docRootReal, DIRECTORY_SEPARATOR);
		if ($publicReal === $docRootReal) {
			return '';
		}
		if (!str_starts_with($publicReal, $docRootReal . DIRECTORY_SEPARATOR)) {
			return '';
		}

		$relative = substr($publicReal, strlen($docRootReal));
		if (DIRECTORY_SEPARATOR !== '/') {
			$relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
		}

		return rtrim($relative, '/');
	}

	/**
	 * URL path from docroot to the install root (parent of public/).
	 * Empty string when public/ already serves as docroot.
	 */
	public function installUrlPrefix(): string
	{
		$publicPrefix = $this->publicUrlPrefix();
		if ($publicPrefix === '') {
			return '';
		}
		if (str_ends_with($publicPrefix, '/public')) {
			return substr($publicPrefix, 0, -strlen('/public'));
		}

		return $publicPrefix;
	}

	/**
	 * Whether tcms-data sits under docroot (so it's reachable by URL
	 * and needs an explicit deny rule).
	 */
	public function tcmsDataReachable(): bool
	{
		return $this->tcmsDataUrlPath() !== '';
	}

	/**
	 * URL path to tcms-data/ relative to docroot, or empty if not reachable.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	public function tcmsDataUrlPath(): string
	{
		$docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
		if ($docRoot === '') {
			return '';
		}

		$docRootReal = realpath($docRoot);
		$dataReal    = realpath(PathResolver::projectRoot() . '/tcms-data');
		if ($docRootReal === false || $dataReal === false) {
			return '';
		}

		$docRootReal = rtrim($docRootReal, DIRECTORY_SEPARATOR);
		if (!str_starts_with($dataReal, $docRootReal . DIRECTORY_SEPARATOR)) {
			return '';
		}

		$relative = substr($dataReal, strlen($docRootReal));
		if (DIRECTORY_SEPARATOR !== '/') {
			$relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
		}

		return rtrim($relative, '/') . '/';
	}

	/**
	 * Whether the project ships a working `public/.htaccess`. The Composer
	 * skeleton includes one out of the box; zip installs and bespoke setups
	 * don't. The wizard uses this to switch the Apache panel between
	 * "rules already in place" and "paste this in" messaging — so Composer
	 * users aren't nudged to do work that's already done for them.
	 *
	 * Conservative on purpose: only returns true when the file is at the
	 * canonical project location (`<projectRoot>/public/.htaccess`) AND has
	 * non-empty contents. Custom docroots or empty placeholder files fall
	 * through to the "paste this in" path.
	 */
	public function hasApacheHtaccess(): bool
	{
		$path = PathResolver::projectRoot() . '/public/.htaccess';

		return is_file($path) && filesize($path) > 0;
	}

	/**
	 * The site's document root as a real path, or null when the server does
	 * not name one that exists.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	public function documentRoot(): ?string
	{
		$docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
		$real    = $docRoot === '' ? false : realpath($docRoot);

		return $real === false ? null : rtrim($real, DIRECTORY_SEPARATOR);
	}

	/**
	 * Where public/ is from the document root: 'docroot' when it is the
	 * document root, 'subfolder' when it is inside it, 'unknown' when it is
	 * neither or there is no document root to compare with.
	 */
	public function layout(): string
	{
		$docRoot = $this->documentRoot();
		$public  = realpath(PathResolver::projectRoot() . '/public');
		if ($docRoot === null || $public === false) {
			return 'unknown';
		}

		return match (true) {
			$public === $docRoot                                      => 'docroot',
			str_starts_with($public, $docRoot . DIRECTORY_SEPARATOR)  => 'subfolder',
			default                                                   => 'unknown',
		};
	}

	/**
	 * The Apache rules for the document root's .htaccess, in two parts.
	 *
	 * The targets are absolute URL paths. Some hosts (IONOS, with its
	 * symlinked document roots) cannot map a relative target back to a URL,
	 * and answer such a rule with a 404.
	 *
	 * @return array{deny: list<string>, route: list<string>} `deny` refuses tcms-data (empty when it
	 *                                                        cannot be reached by URL); `route` sends
	 *                                                        what is not a file or a folder to Total CMS
	 */
	public function apacheRules(): array
	{
		$dataUrl = $this->tcmsDataUrlPath();

		return [
			'deny'  => $dataUrl === '' ? [] : ['RewriteRule ^' . ltrim($dataUrl, '/') . ' - [F,L]'],
			'route' => [
				'RewriteCond %{REQUEST_FILENAME} !-f',
				'RewriteCond %{REQUEST_FILENAME} !-d',
				'RewriteRule ^ ' . $this->publicUrlPrefix() . '/index.php [QSA,L]',
			],
		];
	}

	/**
	 * Apache .htaccess rules. Place in the document root .htaccess.
	 *
	 * Inside `<IfModule>`: on a server without mod_rewrite the rules are
	 * skipped, where a bare `RewriteEngine` line would be an error on every
	 * page of the site.
	 */
	public function apacheRewrite(): string
	{
		$rules = $this->apacheRules();
		$lines = ['<IfModule mod_rewrite.c>', 'RewriteEngine On', ''];

		if ($rules['deny'] !== []) {
			array_push($lines, '# Block direct access to tcms-data', ...$rules['deny']);
			$lines[] = '';
		}

		array_push($lines, '# Send every request that is not a file or a folder to Total CMS', ...$rules['route']);
		$lines[] = '</IfModule>';

		return implode("\n", $lines);
	}

	/**
	 * Nginx server-block snippet.
	 */
	public function nginxConfig(): string
	{
		$publicPrefix = $this->publicUrlPrefix();
		$indexUrl     = $publicPrefix . '/index.php';
		$dataUrl      = $this->tcmsDataUrlPath();

		$lines = [];

		if ($dataUrl !== '') {
			$lines[] = '# Block direct access to tcms-data';
			$lines[] = 'location ~* ' . $dataUrl . ' {';
			$lines[] = "\tdeny all;";
			$lines[] = "\treturn 403;";
			$lines[] = '}';
			$lines[] = '';
		}

		$lines[] = '# Route everything through Total CMS';
		$lines[] = 'location / {';
		$lines[] = "\ttry_files \$uri \$uri/ " . $indexUrl . '?$query_string;';
		$lines[] = '}';

		return implode("\n", $lines);
	}

	/**
	 * Cron command for processing the job queue.
	 */
	public function cronCommand(): string
	{
		return $this->adminTwig->processJobQueueCommand();
	}
}
