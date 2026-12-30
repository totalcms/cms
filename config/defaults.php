<?php

use Monolog\Level;
use TotalCMS\Support\BasePath;
use TotalCMS\Support\Config;
use TotalCMS\Support\PathResolver;
use TotalCMS\Support\SiteOrigin;

// Configure defaults for the whole application.

// Error reporting
error_reporting(0);
ini_set('display_errors', '0');

if (PHP_SAPI === 'cli') {
	// The CLI/cron has no public HTTP response to protect, so suppressing
	// errors here buys nothing — it just turns a fatal into a silent exit 255
	// that's invisible on cron (and there's no ?debugstart query string to
	// flip). Surface problems to STDERR so operators and cron logs see them;
	// stderr (not stdout) keeps command output — tables and --json — clean.
	// Deprecations are masked so routine runs don't spam the logs.
	error_reporting(E_ALL & ~E_DEPRECATED);
	ini_set('display_errors', 'stderr');
} elseif (isset($_GET['debugstart'])) {
	error_reporting(E_ALL);
	ini_set('display_errors', '1');
}

// locale
setlocale(LC_ALL, 'C.UTF-8', 'en_US.UTF-8', 'en_US');

// JSON fix for saving float values
ini_set('serialize_precision', '-1');

// Settings
$settings = [];

// Sentry Error Tracking - set to false to disable
$settings['sentry'] = true;

// Default env to production
$settings['env'] = 'prod';

// Whether to believe the client-IP headers a proxy sets (`CF-Connecting-IP`,
// `X-Forwarded-For`). A client can set them too, so believing them
// unconditionally lets anyone forge an identity and walk past every per-IP
// rate limit. Resolved centrally by ClientIpResolver.
//
//   'auto'   (default) trust them only when the request arrives from a private
//            or loopback address — a reverse proxy on this host or LAN. Right
//            for nginx/Apache in front of PHP, and safe on a server exposed
//            directly to the internet.
//   'always' trust them unconditionally. Set this behind Cloudflare or any
//            proxy that connects from a public address, AFTER confirming the
//            origin cannot be reached directly — otherwise this is the hole.
//   'never'  ignore them; always use the connecting address.
//
// This replaced a line here that rewrote $_SERVER['REMOTE_ADDR'] from
// CF-Connecting-IP on every request, which made even the connecting address
// forgeable — for logging and Sentry as well as the rate limiters.
$settings['trustProxyHeaders'] = 'auto';

// Internationalization config.
//
// `default`   — Single canonical locale for the site. Drives runtime formatting
//               (PHP intl, CakePHP I18n, Faker — dates, numbers, currency), the
//               admin UI translation language, and (Pro) the default tab on
//               localized content fields plus the field-level fallback.
//               `$config->locale` mirrors this value.
// `available` — Pro only. Flat list of locale codes (from LocaleRegistry) used
//               by localized field types. Empty list = field types are disabled.
//               Order matters: the Twig helper uses it for region fall-down
//               (e.g., a request for bare `en` returns the first matching `en_*`).
//
// `picker`    — Pro only. How localized fields offer their languages: 'tabs',
//               'select' (a dropdown), or 'auto' — tabs while they fit on one
//               line, the dropdown when they don't.
//
// Codes use mixed-case POSIX format (en_US, pt_BR) to match PHP intl, CakePHP I18n,
// Faker, and T3's existing admin translation file naming.
//
// Example (Pro):
//   $settings['i18n'] = [
//       'default'   => 'en_US',
//       'available' => ['en_US', 'de', 'ar'],
//   ];
$settings['i18n'] = [
	'default'   => 'en_US',
	'available' => [],
	'picker'    => 'auto',
];

// Auto-detect the site domain. Prefer the request Host header, but when the app
// sits behind Docker / a reverse proxy that doesn't forward Host, HTTP_HOST is a
// loopback or bridge IP (127.0.0.1, 172.x, localhost). In that case fall back to
// SERVER_NAME — the web server's configured server_name — which is usually the
// real domain. Operators can always override `domain` in config/tcms.php.
$detectedHost = $_SERVER['HTTP_HOST'] ?? '';
$serverName   = $_SERVER['SERVER_NAME'] ?? '';

if (($detectedHost === '' || Config::isNonRoutableHost($detectedHost))
	&& $serverName !== '' && !Config::isNonRoutableHost($serverName)
) {
	$detectedHost = $serverName;
}

$settings['domain']   = $detectedHost !== '' ? $detectedHost : ($serverName !== '' ? $serverName : 'unknown');

// Human-readable site name (e.g. "Joe's Bistro"). When blank, T3 falls back
// to dashboard.title (if customized) and then $domain via Config::displayName().
// Used by the MCP server's serverInfo and get_site_info tool; future features
// (RSS, sitemap, setup wizard, email From, PWA manifest, JumpStart filenames)
// adopt the same helper. See docs/planning/site-name.md.
$settings['siteName'] = '';

$settings['is_https'] = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
					   || isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https'
					   || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
$settings['url']             = ($settings['is_https'] ? 'https://' : 'http://') . $settings['domain'];
$settings['notfound']        = '/404';
$settings['maxDownloadSize'] = 2048;

// Path settings
$settings['root']     = PathResolver::projectRoot();
$settings['tmpdir']   = $settings['root'] . '/tmp';
$settings['cachedir'] = $settings['root'] . '/cache';
$settings['public']   = $settings['root'] . '/public';
$settings['template'] = PathResolver::packageRoot() . '/resources/templates';
$settings['schemas']  = PathResolver::packageRoot() . '/resources/schemas';

// Resolve DOCUMENT_ROOT: use server value if available, otherwise read from stored file.
// Web requests persist the docroot so CLI tools can discover it automatically.
$docrootFile         = $settings['cachedir'] . '/.docroot';
$settings['docroot'] = rtrim($_SERVER['DOCUMENT_ROOT'] ?? '', DIRECTORY_SEPARATOR);

if (!is_dir($settings['cachedir'])) {
	@mkdir($settings['cachedir'], 0755, true);
}

if ($settings['docroot'] !== '' && PHP_SAPI !== 'cli' && !file_exists($docrootFile)) {
	// Web request — persist for CLI tools (write once)
	@file_put_contents($docrootFile, $settings['docroot']);
} elseif ($settings['docroot'] === '' && file_exists($docrootFile)) {
	// CLI without DOCUMENT_ROOT — read stored value
	$storedDocroot = file_get_contents($docrootFile);
	if ($storedDocroot !== false && $storedDocroot !== '') {
		$settings['docroot']      = rtrim($storedDocroot, DIRECTORY_SEPARATOR);
		$_SERVER['DOCUMENT_ROOT'] = $settings['docroot'];
	}
}

// Web requests record their origin so the CLI, which has no Host header, runs
// as the same site (and so licenses as it). Same idea as the .docroot file
// above. `domain` in config/tcms.php still overrides both.
$siteOriginFile = $settings['cachedir'] . '/.siteurl';
if (PHP_SAPI !== 'cli') {
	SiteOrigin::remember($siteOriginFile, $settings['domain'], $settings['is_https']);
} else {
	// With no host, or with the site's own host and no scheme: see forCommandLine().
	$storedOrigin = SiteOrigin::forCommandLine($siteOriginFile, $settings['domain'], $settings['is_https']);
	if ($storedOrigin !== null) {
		$settings['domain']   = $storedOrigin['domain'];
		$settings['is_https'] = $storedOrigin['https'];
		$settings['url']      = ($storedOrigin['https'] ? 'https://' : 'http://') . $storedOrigin['domain'];
	}
}

// Last-resort fallback for CLI runs that happen before any web request
// has populated $docrootFile (the post-install hook is the canonical
// case — `composer create-project` runs `vendor/bin/tcms builder:init`
// before the operator has loaded the site once). Assume the standard
// Composer layout where the docroot is `<project>/public`. If that's
// wrong for a given install, the operator can override `datadir` (and
// other path-dependent settings) explicitly in `config/tcms.php`, OR
// the first web request will overwrite this on disk.
if ($settings['docroot'] === '') {
	$settings['docroot']      = $settings['root'] . '/public';
	$_SERVER['DOCUMENT_ROOT'] = $settings['docroot'];
}

// URL prefix where the front controller is mounted. For the typical
// install ("public/" is the doc root), this is empty. For subpath
// installs (e.g. https://example.com/cms/), this is the subpath ("/cms").
// For the Stacks layout a docroot rewrite hides "public/" from the URL even
// though SCRIPT_NAME still points inside it, so a naive dirname(SCRIPT_NAME)
// wrongly keeps "/public". BasePath::resolve() cross-checks SCRIPT_NAME
// against the request path to strip the right depth — and shares that logic
// with BasePathMiddleware so link-building and Slim routing always agree.
$scriptName = (string)($_SERVER['SCRIPT_NAME'] ?? '');
if ($scriptName === '' || !str_starts_with($scriptName, '/')) {
	// CLI, cli-server (after the bootstrap workaround rewrites
	// SCRIPT_NAME to a basename), or other unusual SAPIs.
	$settings['api'] = '';
} else {
	$requestPath     = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
	$settings['api'] = BasePath::resolve($scriptName, $requestPath);
}

$settings['debug'] = false; // Set to true for development

// Cache configuration
// Priority: APCu > Redis > Memcached > Filesystem (optimized for single-server deployments)
$settings['cache'] = [
	'apcu'        => true,
	'filesystem'  => true,
	'redis'       => true,
	'memcached'   => true,
	// When false, cache keys are namespaced by the data directory instead of the
	// domain, so several installs sharing one tcms-data share one cache. Leave
	// true for a normal single-site install.
	'domainScoped' => true,
	// Output (fragment) caching via the {% cache %} Twig tag.
	'fragments'   => true, // master on/off switch for {% cache %}
	'fragmentTtl' => 3600, // default fragment lifetime (seconds) when ttl= is omitted
	'redisConfig' => [
		'host'     => '127.0.0.1',
		'port'     => 6379,
		'timeout'  => 1,
		'password' => null,
		'database' => 0,
	],
	'memcachedConfig' => [
		'host'    => '127.0.0.1',
		'port'    => 11211,
	],
];

// Path to tcms-data folder: an existing folder above or inside the docroot,
// else outside the web root on a Composer install. See
// PathResolver::defaultDataDir(). config/tcms.php can override it.
$settings['datadir'] = PathResolver::defaultDataDir($settings['docroot']);

// Error Handling
$settings['error'] = [
	// Should be set to false in production
	'display_error_details' => false,
	// Parameter is passed to the default ErrorHandler
	// View in rendered output by enabling the "displayErrorDetails" setting.
	// For the console and unit tests it should be disabled too
	'log_errors' => true,
	// Display error details in error log
	'log_error_details' => true,
];

// Logger settings.
// `path` is intentionally empty here: the default is layout-aware AND
// datadir-relative, and tcms.php can override `datadir` after this file
// loads (the same load-order trap as the OAuth key paths — see
// local.test.php). Config resolves it post-merge:
//   - Composer installs → <projectRoot>/logs (survives `composer update`)
//   - Zip installs      → <datadir>/.system/logs (survives app-directory
//     replacement during updates; the old <app>/logs was orphaned into the
//     backup on every update)
// Set `path` explicitly in tcms.php to override both.
$settings['logger'] = [
	'name'        => 'totalcms',
	'path'        => '',
	'filename'    => 'totalcms.log',
	'level'       => Level::Info,
	'maxFiles'    => 10,
	'permissions' => 0775,
];

// Per-channel log level overrides controlled from /admin/settings (general).
// Names are PSR-3 strings: debug, info, notice, warning, error, critical, alert, emergency.
// When set, these override $settings['logger']['level'] for the matching log file.
$settings['appLogLevel']        = 'info';

// Extension settings (/admin/settings/extensions). Namespaced under `extensions`,
// read in code as $config->extensions['logLevel'], ['profileSampleRate'], etc.
$settings['extensions'] = [
	'logLevel'             => 'info',
	'profileSampleRate'    => 50,
	'budgetMsPerExtension' => 200,
	'budgetMsPerStack'     => 500,
];

// Session
$settings['session'] = [
	// 'name'                   => 'tcms_' . md5($settings['domain']), // Domain-specific session name for isolation
	// No name: the admin and every page use PHP's own, so a login in the
	// admin is the session a Stacks page opens. The betas of Stacks 6 opened
	// a page's session as "Stacks" and an install under site-assets/stacks
	// was given that name here to match. The released Stacks 6 opens it with
	// a plain session_start(), and the name then set a second cookie: every
	// page wrote the page's session id over the signed-in one, and a
	// protected page looped back to the login page. A site published with
	// one of those betas needs publishing again.
	'name'                   => null,
	'cookie_domain'          => '', // Empty domain for maximum subdomain isolation
	'cookie_path'            => '/', // Explicit path for cookie isolation
	'cookie_samesite'        => 'Lax',
	'cache_expire'           => 0,
	'cache_limiter'          => '', // Empty string prevents PHP from sending cache headers, allowing responses to control their own caching
	'cookie_secure'          => $settings['is_https'], // Only secure cookies over HTTPS
	'cookie_httponly'        => true,
	'cookie_lifetime'        => 0,
	// Session timeout for non-persistent logins (24 hours = 86400 seconds)
	// Note: Users with "Keep me logged in" enabled never timeout (handled by persistent login tokens)
	// This value affects server-side session garbage collection only
	// Can be overridden in tcms.php if needed for specific use cases
	'gc_maxlifetime'         => 86400, // 24 hours - generous for long form sessions
	'use_trans_sid'          => false,
	'use_only_cookies'       => true,
	// 'sid_length'             => 64,
	// 'sid_bits_per_character' => 6,
	// Session file location. Left empty here and resolved in Config as
	// <datadir>/.system/sessions, because defaults.php cannot know the final
	// datadir (a tcms.php override lands after this file). Set it explicitly
	// to override.
	//
	// Why not PHP's default: that is one directory shared with every other
	// site on the server, and its garbage collection runs on whichever
	// vhost's gc_maxlifetime triggers it — often 24 minutes — so a neighbour
	// reaps our session files regardless of the 24 hours set below.
	'save_path'              => '',
	'conflictStrategy'       => 'preserve', // How to handle existing sessions: 'preserve', 'replace'
];

// SMTP settings
$settings['smtp'] = [
	'host'      => '127.0.0.1',
	'port'      => '25',
	'secure'    => 'TLS',
	'from'      => '',
	'fromName'  => '',
	'to'        => '',
	'sendDelay' => 0,
];

// Mailer settings (email sending system)
$settings['mailer'] = [
	// Only allow emails to these domains
	// 'whitelist' => [
	// '@yourcompany.com',
	// '@trustedclient.com',
	// ],
	'ratePerIp'       => 10,   // Max emails per IP per window
	'ratePerTemplate' => 50,   // Max emails per template per hour
	'rateWindow'      => 300,  // Time window in seconds (5 minutes)
	// Bulk Send one-click unsubscribe: a boolean property on recipient
	// objects. Collections whose schema has it get List-Unsubscribe headers,
	// an {{ unsubscribeUrl }} variable, and recipients with it set are
	// skipped. '' turns it off.
	'unsubscribeProperty' => 'unsubscribed',
	// Inky 2 only (the foundation/inky package, which a site installs
	// itself): theme variables for the look of Inky's components (a button,
	// a callout, an alert). Core already gives Inky the accent color as
	// 'primary-color' and the text color that reads on it as
	// 'button-color'. Add any variable Inky's styles guide lists, e.g.
	// ['button-radius' => '8px']. A name Inky does not have stops Inky from
	// building the email: it is sent without Inky's styles, with one
	// warning in the email log.
	'inkyVariables' => [],
	// The site's email layout: the page around a mail whose mailer
	// template has Layout set to Site Settings Default, and around every
	// mail sent without a template. 'default' is the layout core ships;
	// 'email/<id>' is an email layout of Site Builder
	// (builder/email/<id>.twig). A body that is a full page already is
	// never wrapped.
	'layout' => 'default',
	// The next three are handed to every layout as variables; the Default
	// layout uses all of them.
	// The site's name beside the logo (the Organization Logo of the SEO
	// settings, then the site Icon). false for a logo that spells the name.
	'layoutShowName' => true,
	// Button color, as a hex color.
	'layoutAccent' => '#2563eb',
	// Footer text, one line per line. '' uses the business name and
	// address of the Commerce settings, then the Organization Name and
	// address of the Site SEO settings, then the site's name.
	'layoutFooter' => '',
];

$settings['imageworks'] = [
	'gatherLocation'      => true,
	// Every <img> cms.render writes (image, picture, gallery, galleryImage)
	// carries draggable="false" and a disabled context menu, which stops the
	// casual drag-to-desktop and right-click-save. Set false to drop both
	// site-wide, or pass `protect: false` / `protect: true` per call.
	'protect'             => true,
	// Make plain images (a resize, a crop, a change of format) with libvips
	// where the server has it: several times faster than Imagick and far
	// lighter on memory. It needs PHP's FFI extension switched on for web
	// requests (ffi.enable=true) and the libvips library; without either,
	// nothing changes. Requests with a filter or a watermark always go to
	// Imagick or GD. Set false to keep every request there.
	'vips'                => true,
	'watermarksGallery'   => 'watermarks',
	'watermarkFontsDepot' => 'watermark-fonts',
	// Round w and h in public /imageworks/ URLs up to the next multiple of
	// this many pixels (never past the source), so a visitor cannot force a
	// new render per pixel. The picture widths and preset sizes below stay
	// exact. 0 turns rounding off and serves exact sizes; 50 is a good value.
	'sizeStep'            => 0,
	// How many renders of uncached images may run at once (0 = two per CPU
	// core), and how many seconds a request waits for a free slot before it
	// gets a 503 with Retry-After. Waiting costs no CPU, and the long wait
	// lets a gallery's first view render every thumbnail instead of failing
	// the last ones. Cached images never wait.
	'renderSlots'         => 0,
	'renderWait'          => 30,
	// Once a day, clear the renders nobody has requested in this many days
	// (Utilities → Image Cache does the same by hand, `tcms imageworks:prune`
	// from a shell). A cleared render is made again when it is next asked
	// for. It runs with the job queue's cron; 0 never clears.
	'cacheUnusedDays'     => 0,
	// Photo filters for the `filt` parameter, name => recipe, e.g.
	// 'site-look' => ['label' => 'Site look', 'steps' => [['sepia', 0.2]]].
	// A name that matches a built-in filter replaces it; greyscale cannot be
	// redefined.
	'filters'             => [],
	// A recipe filter refuses an output larger than this many pixels, every
	// frame counted (nothing is cached): on GD all of them, since GD filters
	// in PHP; on Imagick only those with a vignette, grain or leak step.
	// 0 or less: no limit.
	'filterMaxPixels'     => 25000000,
	'defaults'            => [
		'fm' => 'jpg',
		'q'  => 92,
	],
	'presets' => [
		'small' => [
			'w'   => 300,
			'h'   => 200,
		],
		'small-crop' => [
			'w'   => 300,
			'h'   => 300,
			'fit' => 'crop-focalpoint',
		],
		'medium' => [
			'w'   => 600,
			'h'   => 400,
		],
		'medium-crop' => [
			'w'   => 600,
			'h'   => 600,
			'fit' => 'crop-focalpoint',
		],
	],
	// cms.render.picture() defaults. `widths` are the srcset candidates (any
	// wider than the source image are dropped, and the source width joins as
	// the top one); `formats` become <source> elements, best first; `sizes`
	// is the attribute's value — 100vw is what a browser assumes without it,
	// so narrow it per call for images that don't span the viewport.
	'picture' => [
		'widths'  => [480, 768, 1024, 1440, 1920],
		'formats' => ['avif', 'webp'],
		'sizes'   => '100vw',
	],
];

$settings['auth'] = [
	'enable'                  => true,
	'usePasskeys'             => true,
	'loginWith'               => 'both',  // 'email', 'id', or 'both'
	'collection'              => 'auth',
	'maxAttempts'             => 10,  // Failed logins per IP (counted on the server) before a lockout
	'downloadMaxAttempts'     => 25,  // Wrong download passwords per IP (counted on the server) before a lockout
	'deniedTimeout'           => 7,   // Minutes an IP is locked out after maxAttempts failed logins; doubles per repeat, up to a day
	'mailRatePerIp'           => 5,   // Forgot-password + resend-verification sends per IP per 15 minutes (0 = no limit)
	'registerRatePerIp'       => 20,  // Public registrations per IP per hour (0 = no limit)
	'deniedDefaultRedirect'   => '/',
	'persistentLoginDays'     => 30,  // Number of days to keep user signed in when "Keep me signed in" is checked
	'forgotPasswordMailerId'  => '',  // Optional custom mailer ID for password reset emails (leave empty for default template)
	'resetTokenExpiry'        => 30,  // Minutes before password reset token expires
	// An account is told by email when its password is changed, by any
	// route: the reset link, a profile form, an admin, the API. false turns
	// the mail off; the mailer ID replaces the built-in template.
	'passwordChangeNotice'    => true,
	'passwordChangeMailerId'  => '',
	'verificationMailerId'    => '',  // Optional custom mailer ID for email verification (leave empty for default template)
	'verificationTokenExpiry' => 1440,  // Minutes before email verification token expires (default: 24 hours)
	// On a collection with Require Email Verification, a member's change of
	// their own email waits until the new address confirms it. These name
	// optional custom mailers for its two mails (leave empty for the default
	// templates): the confirm link sent to the new address, and the notice
	// with a cancel link sent to the current one. The link lives as long as
	// verificationTokenExpiry; mailRatePerIp also caps requests per member.
	'emailChangeMailerId'       => '',
	'emailChangeNoticeMailerId' => '',
	// Allow-list of collection IDs that accept public (unauthenticated) user
	// registration via POST /admin/register/{collection}. Empty by default
	// because the default auth collection is operator-only — opt your member /
	// customer collections in explicitly, or enable **Allow Public Registration**
	// on the collection's settings page; the two are combined (a collection
	// listed here registers whatever its toggle says). Whether new users are
	// auto-logged in or sent a verification email is controlled per-collection
	// via the "Require Email Verification" toggle on the collection's settings
	// page.
	// Bot abuse note: with auto-login enabled, any visitor (or bot) that fills
	// the form gets a logged-in session in whatever default access group new
	// users land in. With verification required, the account is created
	// inactive — bots can still fill the table with junk records, so gate
	// this with a CAPTCHA or rate limit even when verification is on.
	'publicRegistration'      => [],
	// Access group id force-assigned to users created via public registration.
	// Empty = no access group (safest default; registrants get no gated access
	// until an operator grants it). Set to a member/customer group id to grant
	// new signups that group. A `groups` value submitted in the form is always
	// ignored — only server-side groups are honored. Collections can add further
	// groups through their **Registration Groups** setting; registrants receive
	// the union.
	'publicRegistrationGroup' => '',
];

$settings['htmlclean'] = [
	'enabled'                => true,  // Set to false to disable HTML sanitization globally
	'allowed_css_properties' => [
		'color',
		'background-color',
		'font-size',
		'font-weight',
		'font-style',
		'font-family',
		'text-align',
		'text-decoration',
		'margin',
		'margin-left',
		'margin-right',
		'margin-top',
		'margin-bottom',
		'padding',
		'padding-left',
		'padding-right',
		'padding-top',
		'padding-bottom',
		'border',
		'line-height',
		'list-style-type',
		'width',
		'height',
		'max-width',
		'max-height',
		'display',
	],
	// 'allowed_tags' => ['p', 'strong', 'em'],
	// 'allowed_iframe_domains' => ['www.youtube.com']
];

$settings['presets'] = [
	'definitions' => '',
];

// Core frontend assets that cms.assetsHead() / cms.assetsBody() emit on public
// pages. A site that never renders a feature's markup can leave its files out
// by name; a stylesheet and a script for the same feature share one name, so
// `gallery` drops both files and the script's preload hint. Names: icons,
// content (the mailto decoder and styled-text styles — keep it), cms-grid,
// gallery, pagination, htmx. Extension assets are never affected.
$settings['frontendAssets'] = [
	'except' => [],
];

$settings['dashboard'] = [
	'pagination'        => 50, // Default pagination for dashboard tables
	'title'             => 'Total CMS Admin', // Browser title for admin dashboard pages
	'confirmCountdown'  => 2, // Seconds the confirm button stays disabled in destructive dialogs (0 = no countdown)
	'moreMenu'          => [], // Sidebar item ids moved into the More (⋮) menu, e.g. ['automations', 'ext:vendor/name:ext/vendor/name']
	// 'quickActions'   => ['new-collection', 'new-schema', 'new-template', 'logs', 'jobqueue', 'cache-manager'], // Dashboard Quick Actions, in order (QuickActions::items() lists the ids)
	'inlineEditing'     => true, // Master switch for inline (in place) editing; off hides the pencil and refuses inline saves for everyone
	// 'accent'            => '#F97318', // Dashboard accent color
	// 'keepIdOnDuplicate' => false, // Keep ID when duplicating objects (default: false - ID is cleared)
];

// License settings
// Only applicable for development and trial editions
$settings['license'] = [
	'simulateEdition' => null, // Set to 'lite', 'standard', or 'pro' to test edition restrictions
];

// Site Builder
$settings['builder'] = [
	'pagesCollection' => 'builder-pages', // Collection ID for page metadata
	'assetsPath'      => 'assets',        // Public assets directory relative to docroot
];

// MCP (Model Context Protocol) Server
// Exposes /mcp and /.well-known/mcp.json. Pro+ only — see EditionFeature::MCP_SERVER.
// When `enabled` is false the endpoint returns 404 and discovery reports disabled.
// `publicAccess` is the master switch for the anonymous persona; individual collections
// must additionally opt in via their `mcp.access` schema setting (Phase 1).
// `toolPrefix` is an optional namespace prepended to every tool name — useful when
// running multiple T3 sites in the same AI agent (e.g. 'bistro' → bistro_list_collections).
$settings['mcp'] = [
	'enabled'              => true,
	'publicAccess'         => true,
	'allowedOrigins'       => [],
	'publicIpPerMinute'    => 60,
	'toolPrefix'           => '',
	// Operator kill switch for resource subscriptions. When off, handshake-era
	// resources/subscribe still succeeds (so clients that error on a rejected
	// subscription keep working) but T3 won't push
	// notifications/resources/updated when content changes, and modern-era
	// subscriptions/listen is refused outright by McpEndpointAction — that one
	// is a long-lived stream, and accepting it only to deliver nothing would
	// hold a worker for the whole window.
	'subscriptionsEnabled' => true,
	// Modern-era (2026-07-28) `subscriptions/listen` stream lifetime, seconds.
	//
	// That era replaced `resources/subscribe` with a long-lived SSE stream: the
	// SDK's StatelessProtocol::listen() holds the worker for this long, polling
	// the notification bus every 250ms. It is the same worker-occupancy problem
	// documented at length below for `listeningStreamSeconds`, and the SDK's own
	// default is 30 seconds — thirty times the value that incident settled on.
	// So T3 sets it explicitly rather than inheriting it, and bounds the
	// aggregate with `listeningStreamMaxConcurrent` like the GET stream.
	//
	// Unlike the GET keepalive stream this one carries real notifications, so
	// there is a reason to hold it open: a client learns about a change within
	// the window rather than on its next poll. Raise it only with worker
	// headroom to spare.
	//
	// Clamped to 0.25-30 in code, and — unlike `listeningStreamSeconds` — zero
	// is NOT a valid "cheapest setting" here. StatelessProtocol reads its
	// deadline as `0.0 >= $lifetime ? INF : ...`, so zero or negative means the
	// stream never closes and pins a worker for the life of the process. Any
	// such value falls back to the default. To stop serving these streams
	// entirely, set `subscriptionsEnabled` false — McpEndpointAction refuses
	// subscriptions/listen outright in that case.
	'subscriptionStreamSeconds' => 1,
	// Bounded SSE "listening stream" for GET /mcp. The mcp/sdk transport only
	// dispatches OPTIONS/POST/DELETE — a bare GET falls through to a spec-legal
	// 405 (no server-initiated stream to offer). That's compliant, but some
	// strict clients (e.g. OpenAI's plugin submission scanner) probe with an
	// SSE GET (Accept: text/event-stream) and treat 405 as a failure. When
	// true, T3 answers those probes with a real SSE stream carrying nothing
	// but keepalive comments, auth-gated identically to POST and only for
	// requests that actually ask for an SSE upgrade — a plain GET (browser,
	// crawler, uptime monitor) still gets the SDK's normal 405.
	//
	// Worker-occupancy math. Each open stream holds one PHP-FPM worker for the
	// full `listeningStreamSeconds` window. Behind a buffering reverse proxy
	// (Cloudflare, nginx with proxy_buffering on) the proxy holds the origin
	// connection independently of the real client, so `connection_aborted()`
	// never fires there — assume every stream holds its worker for the FULL
	// window regardless of whether the real client is still listening.
	//
	// An earlier version of this note reasoned per-IP — "at `publicIpPerMinute:
	// 60` and a 5s window one IP holds ~5 workers, within policy on a 5-20
	// worker pool" — and concluded the feature was self-limiting. It is not,
	// for two reasons, both observed in production:
	//
	//   1. The per-IP limiter exempts every caller sending `Authorization:
	//      Bearer ...` (see McpRateLimitMiddleware), which is every
	//      OAuth-authenticated MCP client. Those callers have no per-IP bound
	//      at all.
	//   2. Even for anonymous callers it bounds one IP, not the aggregate. 17
	//      clients at ~5 workers each is ~85 workers of demand against a pool
	//      of 20 — which is exactly what pinned a production pool at its
	//      ceiling around the clock until `listeningStreamMaxConcurrent`
	//      landed.
	//
	// A client cycles `listeningStreamSeconds` occupied then
	// `listeningStreamRetryMs` idle, so a well-behaved one holds
	// `seconds / (seconds + retry)` of a worker continuously — 71% at the old
	// 5s/2s defaults, ~6% at today's 1s/15s. Clients that ignore `retry:` (some
	// do; they reconnect within the same second) are bounded only by
	// `listeningStreamMaxConcurrent`.
	//
	// `listeningStreamSeconds` is clamped to 0-30 in code no matter what's set
	// here. Zero is legal and is the cheapest setting that still satisfies a
	// probe: the opening keepalive and `retry:` are written before the wait
	// loop, so the client still gets a real 200 `text/event-stream` response
	// with an event in it while the worker is released in milliseconds. Set
	// `listeningStream` false to skip the stream entirely under worker pressure
	// and let the SDK return its normal 405.
	'listeningStream'        => true,
	'listeningStreamSeconds' => 1,
	// Hard ceiling on listening streams opened site-wide per window, across all
	// callers, authenticated or not. This is the only bound that applies to
	// OAuth clients and the only one that bounds the aggregate. Keep it a small
	// fraction of `pm.max_children` — the streams carry nothing but keepalives,
	// so anything they take is taken from real request handling. 0 or less
	// disables the cap (matching McpRateLimitMiddleware's convention); over the
	// cap, callers get the SDK's normal spec-legal 405.
	'listeningStreamMaxConcurrent' => 2,
	// `retry:` value (milliseconds) sent to the client, telling it how long to
	// wait before reconnecting once the window closes. Raising this is the
	// cheapest reduction in steady-state worker cost for well-behaved clients;
	// the trade is that a client is disconnected for longer, which costs
	// nothing here because T3 never pushes unsolicited JSON-RPC messages over
	// this stream (subscription notifications are flushed on the client's next
	// POST response by the SDK transport, not here).
	'listeningStreamRetryMs' => 15000,
];

// WordPress-compatible XML-RPC publishing endpoint. Off by default: the path is
// a standard security-scanner finding, and an operator enabling it is already in
// the admin creating the API key their writing app needs.
$settings['xmlrpc'] = [
	'enable'    => false,
	'ratePerIp' => 60,
];

// Event webhooks (POST /api/webhooks). A webhook may only call a host with a
// public address, so that nobody can point one at this server's own network.
// `allowHosts` names the exceptions: hosts on that network the operator
// trusts, such as a self-hosted workflow tool ('n8n.lan', '192.168.1.20').
// A host named here may also be called over http. Empty by default.
$settings['webhooks'] = [
	'allowHosts' => [],
];

// Collection queries (cms.collection.query(), the REST query endpoint, MCP
// query_collection, the admin table) are answered by the collection's SQLite
// table: the filter, the sort and the page run there, and only the page's
// rows are read. `false` goes back to reading the whole listing into PHP and
// filtering it there. Both give the same result; this is the way back if a
// site ever finds a query where they do not.
$settings['query'] = [
	'sql' => true,
];

// Packages: an extension, a theme or a JumpStart installed from a link, with
// the command line (`tcms jumpstart:import <url> --add-only`, `theme:install`,
// `extension:install`) or the admin's JumpStart page, which a store link
// opens. The admin page downloads only from totalcms.co and its subdomains, so that a
// link on some other site cannot walk a signed-in admin into installing a
// stranger's package. `allowHosts` names more hosts the admin page may
// download from, such as your agency's own package server
// ('packages.example.com'). The command line takes any public address: a
// person with a shell is already trusted. Empty by default.
$settings['packages'] = [
	'allowHosts' => [],
];

// Demo mode: a public, read-only showroom of the admin, such as an online copy
// of a starter. Sign-in is off, every admin page opens, and every request that
// would change something (anything but GET, HEAD or OPTIONS) is refused with a
// message saying so. The Log Analyzer is hidden, since the logs hold visitors'
// IP addresses. Set it here in tcms.php, never in the admin, so nobody browsing
// the demo can switch it off.
$settings['demo'] = [
	'enable' => false,
];

// Per-IP limits on public routes, by name. Each route or extension that uses
// one supplies its own default; an entry here overrides it, and `max` 0 turns
// that limit off. Example:
//   $settings['rateLimits']['ratings'] = ['max' => 10, 'window' => 3600];
$settings['rateLimits'] = [];

// Security check (`tcms check`, admin dashboard). `ignore` lists check ids the
// operator has accepted; an ignored finding still shows, marked ignored, but
// does not count toward the exit code or the dashboard alert.
$settings['security'] = [
	'ignore' => [],
];

// Object snapshot history. Every save keeps the record's pre-save state and
// every delete keeps its final state, under tcms-data/.system/backups/objects/.
// Records only, unless the file settings say otherwise. `keepImages` and
// `keepFiles` are how many earlier files every image / file field of an
// object keeps when its file is replaced or removed, including a field inside
// a card or a deck item; both start at 0 (off). `trash` keeps the files
// removed from a gallery or a depot until they are `maxAgeDays` old (30 days
// when that is 0). A kept file is the full original, so all of this costs
// real disk; `maxFileSizeMB` is the largest file that is ever kept (0 for no
// limit), and anything larger is deleted as before. Sync's pre-overwrite
// snapshots land in the same tree. `keep` is per object; `maxAgeDays` prunes
// snapshots and kept files regardless of count (0 disables the age rule).
// A store's carts keep no snapshots: one is saved on every change to it.
// Editable under Settings → Backups; restore with `tcms backup:list` /
// `tcms backup:restore`.
$settings['backups'] = [
	'enable'        => true,
	'keep'          => 10,
	'maxAgeDays'    => 30,
	'keepImages'    => 0,
	'keepFiles'     => 0,
	'trash'         => false,
	'maxFileSizeMB' => 100,
];

// Commerce: a paid add-on on top of Pro (the `totalcms/commerce` entitlement).
// Editable under Settings → Commerce; read through CommerceSettings, which
// turns a missing or mistyped value into a safe one.
//
// A tax rate is a decimal STRING, so "8.875" is never a float. A shipping
// amount (`shippingFlatRate`, `shippingFreeOver`, a zone's rate) is saved by a
// price field as a number, as a product's price is; CommerceSettings reads
// either and hands on the digits.
$settings['commerce'] = [
	'enabled'              => false,            // the switch at the top of Settings → Commerce; off, a licensed site has no store
	'currency'             => 'USD',
	'collections'          => ['products' => 'products', 'orders' => 'orders', 'transactions' => 'transactions', 'carts' => 'carts', 'subscriptions' => 'subscriptions', 'discounts' => 'discounts'],
	'customerCollection'   => '',               // auth collection for customer accounts; '' = guest checkout only
	'guestAccounts'        => false,            // put a guest's paid order in an account, made for them when no account has their email
	'providers'            => [],               // enabled payment provider ids, in the order checkout shows them
	'orderNumberStart'     => 1001,
	'orderNumberPrefix'    => '#',              // display only; the number is stored as an integer
	'taxMode'              => 'none',           // none | exclusive | inclusive
	'taxBy'                => 'table',          // table | provider (the payment provider when it can, e.g. Stripe Tax; else the table)
	'taxShipping'          => false,
	'taxRates'             => [],               // [{country, region, rate, label}]; rate is a percent, e.g. "8.875"
	'shippingMode'         => 'none',           // none | flat | zones
	'shippingFlatRate'     => 0,
	'shippingFreeOver'     => 0,                // 0 = never free
	'shippingZones'        => [],               // [{id, label, countries[], regions[], rate, freeOver}]
	'receiptMailer'        => 'commerce-receipt',
	'downloadTtlHours'     => 72,
	'downloadMaxCount'     => 5,
	'lowStockAt'           => 5,               // a count at or under this is running low; 0 = no line
	'pendingOrderTtlHours' => 24,
	'cartMaxLines'         => 100,
	'cartMaxQty'           => 99,
	'customPriceMax'       => 10000,            // the most a buyer may name for a product that lets them choose the price
	'checkoutAttributes'   => [],               // extra values checkout may take from the buyer, by name, e.g. ['licenseKey']
	'returnPage'           => '',               // Site Builder page id for the order page; '' = the built-in page
	'checkoutMode'         => 'hosted',         // hosted | embedded; embedded falls back to hosted when the provider cannot do it
	'payPage'              => '',               // Site Builder page id for on-page checkout; '' = the built-in page
	'grantableGroups'      => [],               // access group ids a product may grant its buyer; never the admin group
	'paymentFailedMailer'  => 'commerce-payment-failed', // sent once for each failed renewal payment
	'accountMailer'        => 'commerce-account', // sent once to a guest buyer whose order made them an account
	'refundMailer'         => 'commerce-refund', // sent to the buyer each time the provider confirms a refund
	'businessName'         => '',               // the seller's legal name on receipts and invoices; '' = the site's name
	'businessAddress'      => '',               // the seller's address, one line to a line
	'businessTaxId'        => '',               // the seller's tax ID as they write it; not printed on the default receipt
];

// Activity log: who changed, downloaded or called what, recorded from core
// events into tcms-data/.system/activity (SQLite) and shown under Utilities →
// Activity. Anonymous downloads are never recorded; anonymous MCP tool calls
// only when `mcpAnonymous` is on, since a public MCP server listed in an AI
// directory would otherwise fill the log with docs lookups. Rows older than
// `retentionDays` are pruned once a day. Editable under Settings → Activity.
$settings['activity'] = [
	'enable'        => true,
	'retentionDays' => 90,
	'mcpAnonymous'  => false,
];

// `tcms push` / `tcms pull` remote. Normally set in Settings → Sync, which
// writes settings.json. Set it here (or in config/tcms.php) instead when
// several installs share one tcms-data folder: settings.json is shared, so a
// remote configured there sends every site to the same server with the same
// deploy key. A tcms.php value is per-install and keeps the key out of the
// shared data folder.
$settings['sync'] = [
	'url' => '',
	'key' => '',
];

// Identifies this install among several sharing one tcms-data folder. When
// set, settings are read from `.system/settings.json` and then
// `.system/settings-{siteId}.json`, so each site can override the sections it
// needs while the rest stay shared. Must be a plain slug ([a-z0-9-]); any
// other value is ignored. Empty = single-site, nothing changes.
//
// This is the install's identity, not just a settings switch — but today the
// settings overlay is the only thing keyed off it. Pairs with `siteName`,
// which is the human-readable label.
$settings['siteId'] = '';

// Settings sections this install owns when several share one tcms-data folder.
// Listed sections are read from, and written to, `.system/settings-{siteId}.json`;
// everything else stays in the shared `.system/settings.json`. Section names are
// the settings schema basenames — 'i18n', 'general', 'smtp', 'builder', ...
// Ignored unless `siteId` is also set. Empty = this install owns nothing.
//
// Example:
//   $settings['siteOverrides'] = ['i18n', 'general'];
$settings['siteOverrides'] = [];

// Search providers — Phase 5.
// activeProvider: 'text' (built-in) or any registered provider id (e.g. 'algolia').
// indexOnSave: when true, T3 pushes object.created/updated events to the active
//   provider's index() method. Disable during bulk imports to avoid embedding-API
//   load; re-enable + run `tcms search:reindex` after.
$settings['search'] = [
	'activeProvider' => 'text',
	'indexOnSave'    => true,
];

// OAuth 2.0 Server
// RSA key pair for signing access tokens (JWTs) and encrypting auth code payloads.
// Generate with: tcms oauth:setup (creates keys at the paths below).
// accessTokenTtl / refreshTokenTtl / authCodeTtl are PHP DateInterval specs.
$settings['oauth'] = [
	'enabled'                  => true,     // off = public-only MCP: OAuth well-knowns and endpoints 404, so MCP clients connect anonymously instead of demanding a login
	'signingKeyPath'           => $settings['datadir'] . '/.system/oauth-keys/private.key',
	'publicKeyPath'            => $settings['datadir'] . '/.system/oauth-keys/public.key',
	'accessTokenTtl'           => 'PT1H',   // 1 hour
	'refreshTokenTtl'          => 'P30D',   // 30 days
	'authCodeTtl'              => 'PT10M',  // 10 minutes
	'clientMetadataDocuments'  => true,     // CIMD — a client names itself with the URL of a JSON document, which this server reads when a signed-in user connects it. Claude, ChatGPT and VS Code use it instead of registering
	'dynamicRegistration'      => true,     // RFC 7591 self-registration — MCP clients (Claude, ChatGPT, Cursor) need it to connect without manual setup; the consent screen shows where the code goes
	'dynamicRegistrationLimit' => 60,  // /oauth/register requests per IP per hour; hosted AI clients share backend IPs and re-register per connect attempt. 0 = no limit
	// The auth collection whose members sign in to connect an AI client. '' = the
	// default auth collection. When set, a logged-out authorize request goes to that
	// collection's login page (staff from the default collection can sign in there
	// too), and sessions from any other auth collection cannot authorize.
	'loginCollection'          => '',
	// Scopes granted when a client requests none. Without this, scope-less tokens
	// authenticate but fail every MCP call with insufficient_scope. '' disables.
	'defaultScope'        => 'cms:read mcp:tools mcp:resources mcp:prompts',
];

// https://www.php.net/manual/en/timezones.php
// DateTimeZone::listIdentifiers()
$settings['timezone'] = date_default_timezone_get();

return $settings;
