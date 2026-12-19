<?php

namespace TotalCMS\Middleware\Development;

use DI\Definition\Exception\InvalidDefinition;
use DI\DependencyException;
use DI\NotFoundException;
use FastRoute\BadRouteException;
use League\Csv\SyntaxError;
use League\Flysystem\CorruptedPathDetected;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToWriteFile;
use Opis\JsonSchema\Exceptions\InvalidKeywordException;
use Opis\JsonSchema\Exceptions\UnresolvedReferenceException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\State\IsolationScope;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpUnauthorizedException;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use TotalCMS\Domain\Extension\Service\ExtensionDiscovery;
use TotalCMS\Domain\License\Exception\LicenseException;
use TotalCMS\Domain\Security\Encryption\Cipher;
use TotalCMS\Infrastructure\Filesystem\UnsafePathException;
use TotalCMS\Support\PathResolver;
use TotalCMS\Support\Version;

use function Sentry\captureException;
use function Sentry\configureIsolationScope;
use function Sentry\init;

class SentryMiddleware implements MiddlewareInterface
{
	public const SALT = 's3ntryR0cks';

	/** Tag CliApplication sets to 'extension' while an extension's command runs. */
	public const COMMAND_SOURCE_TAG = 'command_source';

	/** @var array<string,mixed> */
	private const array DEFAULT_OPTIONS = [
		'dsn'                  => 'p16xTYgwpMx9Z9UBsuOuqV7N7v9NgKpf_3RN7XSvTAiFs3OQXJcSlY5n4IGK-4dbKnAhOvY59eZujBuqmIJN7kAlximb86OwSyrMs9lzODhTfr6jMGXQp2Vs1fLlHRY',
		'traces_sample_rate'   => 0,
		'profiles_sample_rate' => 0,
		// Privacy guarantees: no cookies, headers, client IPs, auth user info,
		// request bodies or function arguments. Only the exception, the stack
		// trace, and the request URL and method reach the monitoring service,
		// with values such as `token` or `key` masked in the URL. Every category
		// is named here because the SDK collects what is left out, and it ignores
		// an option it does not know. SentryPrivacyTest reads a real report.
		'data_collection'       => [
			'user_info'             => false,
			'cookies'               => ['mode' => 'off'],
			'http_headers'          => ['mode' => 'off'],
			'http_bodies'           => [],
			'url_query_params'      => ['mode' => 'denyList'],
			'stack_frame_variables' => false,
			'database_query_data'   => false,
			'queues'                => false,
			'gen_ai'                => ['inputs' => false, 'outputs' => false],
		],
		'max_request_body_size' => 'never',
		'ignore_exceptions'     => [
			HttpNotFoundException::class,
			HttpMethodNotAllowedException::class,
			HttpUnauthorizedException::class,
			HttpForbiddenException::class,
			HttpBadRequestException::class,
			SyntaxError::class,
			UnableToCreateDirectory::class,
			UnableToMoveFile::class,
			CorruptedPathDetected::class,
			// Flysystem refused a `..` path — a probe with a crafted ID was blocked
			// as designed (the guard working, not a bug).
			PathTraversalDetected::class,
			// The same guard in T3's own path checks: an ID that can't be a
			// filename was refused, often one typed at the CLI.
			UnsafePathException::class,
			BadRouteException::class, // Duplicate route registration - user configuration issue
			InvalidKeywordException::class, // Invalid schema definition - user error
			UnresolvedReferenceException::class, // User schema $ref points at a missing/external schema
			\ParseError::class, // Corrupted PHP files - user installation issue
			// Every Symfony Console exception is a CLI-usage mistake at the
			// terminal (unknown command/namespace, unknown option, wrong arg
			// count) — never a T3 bug. A genuine failure inside a command body
			// throws an application exception, not a Console\Exception.
			ExceptionInterface::class,
		],
		'user_error_exceptions' => [
			\DomainException::class,
			\InvalidArgumentException::class,
			\RuntimeException::class,
			\UnexpectedValueException::class,
			UnableToWriteFile::class,
			\TypeError::class,
			\Error::class,
			LicenseException::class,
			// PHP warnings/fatals promoted to exceptions (includes Sentry's
			// FatalErrorException). Only dropped when the message matches a
			// known environment pattern below — e.g. "Failed to open stream"
			// includes on half-uploaded installs, "Permission denied" writes.
			\ErrorException::class,
		],
		'user_error_messages' => [
			'Required field(s) cannot be empty',
			'already exists in',
			'Unable to delete schema',
			'is reserved',
			'Schema Validation Failed',
			'Collection does not exist',
			'Invalid email',
			'Invalid JSON structure',
			'duplicate column names',
			'must be unique',
			'Cannot override a built-in template',
			'Cannot delete a built-in template',
			'File was only partially uploaded',
			'No file found in request',
			'Unknown format',
			'Upload target path is not writable',
			// The MCP SDK's session store: the install's tmp folder is not
			// writable by the web server user. A hosting permission, not T3.
			'Session directory "',
			'Cannot enable maintenance mode',
			'it could not be created: Read-only file system',
			'Permission denied',
			'contains invalid json type',
			'File name too long',
			'Uploaded file already moved',
			'Invalid Collection data provided',
			'Invalid URL',
			'Deck must be a dictionary of named objects',
			'Cannot save object with a reserved name',
			'Unable to fetch object',
			'installation has been corrupted',
			'Invalid SVG content',
			'must contain an ID or schema must have autogen',
			'Collection for Schema not found',
			'Does not match object ID',
			'Unable to retrieve file data',
			'Unable to locate object property',
			'Error fetching Collection with id',
			// PHP file upload errors
			'File exceeds upload_max_filesize',
			'Uploaded file exceeds MAX_FILE_SIZE',
			'No file was uploaded',
			'Missing temporary upload directory',
			'Failed to write file to disk',
			'File upload stopped by PHP extension',
			// Server configuration errors
			'Class "finfo" not found',
			'No space left on device',
			// SQLite's wording for the same thing, from the job queue.
			'database or disk is full',
			// The hosting account's disk quota is full (EDQUOT) — usually first
			// seen as Monolog failing to write a log line. Same story as above.
			'Disk quota exceeded',
			// session_start() returned false: session.save_path is missing,
			// unwritable, or the account is out of inodes/quota. Seen on shared
			// hosting where crawler traffic fills the session directory. PHP
			// could not give us a session; there is nothing for T3 to fix.
			'Failed to start the session',
			// session_start() found the session file but could not read it:
			// the file belongs to another user, typically a site script run
			// from the CLI against the web server's session folder
			// (TOTAL-CMS-RZ). A hosting permission, not T3.
			'Failed to read session data',
			// Slim binds a closure middleware to the container, which PHP
			// refuses for a `static` closure. T3 never adds one, so this is a
			// site's own middleware in its index.php (TOTAL-CMS-RY).
			'Cannot bind an instance to a static closure',
			// Filesystem-level locking conflict — typically when the install
			// lives on iCloud Drive / Dropbox / OneDrive where the sync daemon
			// holds locks that conflict with PHP's file writes (EDEADLK).
			'Resource deadlock avoided',
			// Corrupted installation - missing class/function files or DI wiring mismatch
			'Callable TotalCMS\\',
			'" not found',
			'must be of type',
			// Covers both wordings PHP uses when a file the autoloader or
			// bootstrap expected is absent: require says "Failed opening
			// required 'x'", include says "Failed opening 'x' for inclusion".
			// Either way a file that shipped with the package is missing, so
			// the install is incomplete — a truncated upload or a partial zip
			// extraction, not something T3 can fix at runtime.
			'Failed opening',
			// Free-function from a vendor namespace undefined — only happens
			// when Composer's `files` autoload didn't load (incomplete upload,
			// corrupted autoload_files.php, vendor package missing entirely).
			// T3 code doesn't call vendor namespaced free functions directly,
			// so realistic sources of this in production are all broken installs.
			'Call to undefined function',
			// Method exists in one file but not its declaring class on disk —
			// caused by partial uploads where the caller got the new version
			// but the callee is still the old version. PHPStan catches real
			// missing-method bugs in T3 CI before merge, so by the time this
			// reaches production Sentry it's overwhelmingly install drift.
			'Call to undefined method',
			// License API rate limiting (not a bug, user/bot issue)
			'Rate limit exceeded',
			// License API unreachable (server network issue, not a bug)
			'License validation failed and no cached data available',
			// Bot/scanner probing for non-existent collections
			'Collection not found',
			// Built-in or user schema missing from the install — either the
			// operator deleted a schema in production, the install is corrupted,
			// or the data dir lives on a sync-managed filesystem (iCloud,
			// Dropbox, etc.) where the schema cache has been evicted.
			'Schema type does not exist',
			// File-save endpoint hit on a property whose schema type isn't a
			// file-class (image/file/depot/gallery). Schema misconfiguration
			// on the customer's side — the system is correctly rejecting an
			// invalid request, not a T3 bug.
			'Unknown saver service type for object',
			// User schema misconfiguration
			'is marked as unique but is not included in the schema index',
			// User Twig template passing null to adapter methods
			'TotalCMSTwigAdapter',
			// Logging infrastructure couldn't open its file — the data dir or
			// <datadir>/.system/logs isn't writable/present on this install
			// (permissions, or a sync-managed filesystem). An environment/
			// operator issue, not a T3 bug; a failed log write must not page us.
			'could not be opened in append mode',
			// Bot/user passed a malformed UUID to the MCP endpoint — input
			// validation correctly rejecting bad input, not a bug.
			'Invalid UUID',
			// Object data carries invalid byte sequences (bad import / paste);
			// schema validation correctly refuses to re-encode it.
			'Malformed UTF-8 characters',
			// User schema references a property type that doesn't exist.
			'Unknown property type "',
			// Operator never ran `tcms oauth:setup`, so the OAuth signing key is
			// missing/invalid (see OAuthServerFactory::loadSigningKey).
			'OAuth signing key is missing or invalid',
			// Request body stream couldn't be read — a truncated/aborted upload
			// or client disconnect, not a server bug.
			'Could not read from stream',
			// include/require/fopen warnings on files that should exist —
			// half-uploaded or corrupted installs (missing vendor files, absent
			// config). Same family as 'Failed opening required' above.
			'Failed to open stream',
			// Corrupted vendor tree — an abstract class resolved where its
			// concrete provider file is missing (e.g. broken Faker install).
			'Cannot instantiate abstract class',
			// PDO has no sqlite driver: the host's PHP (often a different binary
			// for cron than for the web) was built without pdo_sqlite, which the
			// job queue and mailer log need. Server configuration, and a cron
			// every minute reports it every minute.
			'could not find driver',
			// User Twig template calling an adapter/function without its
			// required arguments. This surfaces at shutdown as an
			// ErrorException — a genuinely thrown ArgumentCountError is our own
			// bug and is reported ahead of this list.
			'Too few arguments to function',
			// User Twig template arithmetic on incompatible values — e.g.
			// `{{ user-response }}` parses as subtraction, not a variable name.
			'Unsupported operand types',
			// A chunk vanished from tmp between upload and assembly — host tmp
			// cleaner or a same-named concurrent upload, not a T3 bug.
			'Unable to open chunk file',
			// Template/form references a depot file that no longer exists on
			// disk — operator deleted or moved user data.
			'Unable to load file from depot',
			// Filesystem refuses a recursive delete (permissions / sync-managed
			// storage) — same family as the Permission denied pattern above.
			'Unable to delete directory',
			// Correct rejection of a save aimed at a singleton collection that
			// already holds its object (form resubmission / API misuse).
			'is a singleton and already holds its object',
			// Correct rejection of a file save aimed at a nonexistent object.
			'does not exist in collection',
			// Stored JSON hand-edited or imported with a wrong-typed field —
			// the serializer is correctly refusing it, and the operator sees
			// the message directly. T3's writers can't produce these shapes.
			'Failed to denormalize attribute',
			// A T3 class constant that exists in the source but not on disk —
			// the caller file was updated and its collaborator was not. Same
			// install-drift family as 'Call to undefined method' above.
			'Undefined constant TotalCMS',
			// EINTR from a directory scan. The OS interrupted the syscall (a
			// signal arrived mid-scandir); it says nothing about the directory
			// or our code, and the next request succeeds.
			'Interrupted system call',
			// Deck item names are read in Twig with dot notation, so hyphens
			// can't work. The exception message tells the operator exactly what
			// to rename — validation doing its job, not a fault.
			'hyphens are not allowed because item names are read in Twig',
			// A download URL pointed at a depot SUBFOLDER rather than a file.
			// Correctly a 404; these are the pre-3.6 builds that still raised
			// it as a RuntimeException from the fetcher.
			'Nested file data missing at',
			'Unable to locate nested file at',
			// A file-property save was given a URL to fetch and the remote host
			// answered with an error status or refused the connection. The URL
			// is caller-supplied (API clients, importers); nothing in T3 fixes
			// the other server.
			'HTTP error when downloading file',
			'Failed to download file from URL',
		],
	];

	/**
	 * DI / container-resolution exceptions. On the WEB these are pure noise —
	 * almost always a bot hitting a half-uploaded site (container.php and class
	 * files briefly out of sync), so they're ignored. On the CLI there are no
	 * bots, and the same exception means a real, actionable failure: a wiring
	 * regression that hard-downs a command (e.g. `jobs:process`). So these are
	 * surfaced in CLI context and ignored only in web context.
	 *
	 * @var array<class-string>
	 */
	private const array WEB_ONLY_IGNORE = [
		DependencyException::class,
		NotFoundException::class,
		InvalidDefinition::class,
	];

	/** @var array<string,mixed> */
	private static array $filterConfig = [];

	/** @var list<string>|null where Composer installed each extension; null until first asked */
	private static ?array $composerExtensionRoots = null;

	/** @SuppressWarnings("PHPMD.BooleanArgumentFlag") */
	public function __construct(private readonly bool $enabled = true)
	{
	}

	#[\Override]
	public function process(
		ServerRequestInterface $request,
		RequestHandlerInterface $handler,
	): ResponseInterface {
		if ($this->enabled) {
			self::initSentry();
		}

		return $handler->handle($request);
	}

	/**
	 * The effective ignore list for the given context. Web ignores the DI /
	 * install-corruption family; CLI surfaces it (see {@see WEB_ONLY_IGNORE}).
	 *
	 * @return array<class-string>
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public static function ignoredExceptions(bool $cli = false): array
	{
		$ignore = self::DEFAULT_OPTIONS['ignore_exceptions'];

		if (!$cli) {
			return array_merge($ignore, self::WEB_ONLY_IGNORE);
		}

		return $ignore;
	}

	/** @SuppressWarnings("PHPMD.BooleanArgumentFlag") */
	public static function initSentry(bool $cli = false): void
	{
		try {
			init(self::clientOptions($cli));

			// Add build hash as a tag for tracking beta builds
			configureIsolationScope(function (IsolationScope $scope): void {
				$scope->setTag('build', Version::build());
			});
		} catch (\Throwable $exception) {
			captureException($exception);

			throw $exception;
		}
	}

	/**
	 * The options the Sentry client starts with. Separate from initSentry() so
	 * a test can send a report through them and read what it holds.
	 *
	 * @return array<string,mixed>
	 *
	 * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
	 */
	public static function clientOptions(bool $cli = false): array
	{
		$options = self::DEFAULT_OPTIONS;

		// Surface DI/container failures on the CLI; keep ignoring them on the web.
		$options['ignore_exceptions'] = self::ignoredExceptions($cli);

		// Store config for use in before_send callback (uses the same list, so
		// the belt-and-suspenders filter stays consistent with the native one).
		self::$filterConfig = $options;

		// Decode the DSN
		$options['dsn'] = Cipher::deobfuscate($options['dsn'], self::SALT);

		// Add release version for tracking errors by release
		$options['release'] = Version::formatted();

		// Set up the before_send callback to filter events
		$options['before_send'] = (static fn (Event $event, ?EventHint $hint): ?Event => self::filterEvent($event, $hint));

		// Remove our custom keys that Sentry doesn't understand
		unset(
			$options['user_error_exceptions'],
			$options['user_error_messages']
		);

		return $options;
	}

	/**
	 * Filter events before sending to Sentry.
	 * Returns null to drop the event, or the event to send it.
	 *
	 * @SuppressWarnings("PHPMD.Superglobals")
	 */
	private static function filterEvent(Event $event, ?EventHint $hint): ?Event
	{
		if (!$hint instanceof EventHint || $hint->exception === null) {
			return $event;
		}

		$exception = $hint->exception;
		$config    = self::$filterConfig;

		// An extension's own code: its files, or a fatal during its CLI command.
		$file = $exception->getFile();
		if (self::raisedByAnExtension($event, $exception, $file)) {
			return null;
		}

		// Thrown by a site's own script that loads T3: a test harness in the
		// project's tests/ or a `php -S` router in a scratch folder
		// (TOTAL-CMS-QN, -R2, -R3). Nothing in T3 ran on the way, so nothing in
		// T3 is at fault. A fatal error (ErrorException) is exempt: it carries
		// no trace, so a memory or time limit hit inside a library during a T3
		// request would look the same.
		if (!$exception instanceof \ErrorException && self::raisedOutsideTotalCms($exception)) {
			return null;
		}

		// Slim could not resolve a middleware or route handler class. T3's own
		// are checked by PHPStan and the test suite, so this is a class a site
		// added in its public/index.php (or a half-uploaded install) — the
		// message names the class, and nothing in T3 fixes it.
		if ($exception instanceof \RuntimeException && preg_match('/^Callable \S+ does not exist$/', $exception->getMessage()) === 1) {
			return null;
		}

		// One of T3's own files caught unreadable, mid copy (see caughtMidCopy).
		if (self::caughtMidCopy($exception, $file)) {
			return null;
		}

		// Belt-and-suspenders on `ignore_exceptions`. The Sentry SDK applies
		// this option natively, but its `IgnoreErrorsIntegration` doesn't
		// reliably walk deeply-chained exceptions (e.g. PHP-DI wraps its own
		// `InvalidDefinition` 4 levels deep when an autowire chain fails),
		// so events that should be dropped occasionally slip through to
		// Sentry. Re-check here against the same list — `instanceof` will
		// match the outermost exception's class even when the SDK's chain
		// walk misses it.
		$ignoreExceptions = $config['ignore_exceptions'] ?? [];
		foreach ($ignoreExceptions as $exceptionClass) {
			if ($exception instanceof $exceptionClass) {
				return null;
			}
		}

		// Check if this exception class should be filtered as a user error
		$userErrorExceptions = $config['user_error_exceptions'] ?? [];
		$userErrorMessages   = $config['user_error_messages'] ?? [];

		// A THROWN ArgumentCountError is always our bug — we called something
		// with the wrong arguments. It reaches here only because it extends
		// TypeError extends Error, and `\Error` is in the list below, so the
		// "Too few arguments to function" pattern would swallow it. That
		// pattern exists for the OTHER shape: a user's Twig template calling an
		// adapter without its arguments, which surfaces at shutdown as an
		// ErrorException, not as this class. Report the real one.
		//
		// This was not theoretical. RemoverFactory built a class name out of a
		// property type taken from customer-authored schema JSON; a schema
		// saying `"field": "upload"` reached UploadRemover's two-argument
		// constructor with four, and the resulting 500 was never reported.
		if ($exception instanceof \ArgumentCountError) {
			return $event;
		}

		foreach ($userErrorExceptions as $exceptionClass) {
			if ($exception instanceof $exceptionClass) {
				// Check if the message matches any user error patterns
				$message = $exception->getMessage();
				foreach ($userErrorMessages as $pattern) {
					if (stripos($message, (string)$pattern) !== false) {
						// This is a user error - don't send to Sentry
						return null;
					}
				}
			}
		}

		return $event;
	}

	/**
	 * True when the exception is an extension's to fix, not T3's.
	 */
	private static function raisedByAnExtension(Event $event, \Throwable $exception, string $file): bool
	{
		// Third-party extensions live at `tcms-data/extensions/{vendor}/{name}/`
		// and are owned by their authors; T3 can't fix bugs in their code.
		// Match the canonical Unix path segment plus the Windows variant.
		if (str_contains($file, '/tcms-data/extensions/') || str_contains($file, '\\tcms-data\\extensions\\')) {
			return true;
		}

		// Site-specific extensions live at `<projectRoot>/extensions/` (see
		// ExtensionDiscovery) and are the site's own code, same as the above.
		// Bundled extensions under resources/extensions/ are ours and still report.
		$projectExtensions = PathResolver::projectRoot() . DIRECTORY_SEPARATOR . 'extensions' . DIRECTORY_SEPARATOR;
		if ($projectExtensions !== DIRECTORY_SEPARATOR . 'extensions' . DIRECTORY_SEPARATOR && str_starts_with($file, $projectExtensions)) {
			return true;
		}

		// An extension installed by Composer is in vendor/, or wherever a path
		// repository points, so no folder name gives it away: Composer knows
		// where each one is (TOTAL-CMS-SM, -SN). A bundled extension is not a
		// Composer package, so it still reports. An extension developed as the
		// root package has Total CMS inside its own folder, in vendor/: that
		// folder says nothing about whose file it is, so it is skipped.
		$totalCms = PathResolver::packageRoot() . DIRECTORY_SEPARATOR;
		foreach (self::composerExtensionRoots() as $root) {
			if (str_starts_with($file, $root) && !str_starts_with($totalCms, $root)) {
				return true;
			}
		}

		// A fatal error (memory, time limit) while an extension's CLI command ran.
		// A fatal carries no trace, so the file rules above can't place it, but
		// the extension chose the workload (TOTAL-CMS-RW: a site command copying
		// its data into T3 ran out of 3 GB). CliApplication tags the command.
		return $exception instanceof \ErrorException && ($event->getTags()[self::COMMAND_SOURCE_TAG] ?? null) === 'extension';
	}

	/**
	 * The folder of every extension Composer installed, each ending in a
	 * separator so that `acme/thing` does not also match `acme/thing-tools`.
	 * Read once: a request can filter several events.
	 *
	 * @return list<string>
	 */
	private static function composerExtensionRoots(): array
	{
		return self::$composerExtensionRoots ??= array_values(array_map(
			static fn (array $installed): string => rtrim($installed['path'], '/\\') . DIRECTORY_SEPARATOR,
			ExtensionDiscovery::composerInstalledExtensions(),
		));
	}

	/**
	 * True when the exception says one of T3's own files could not be read at
	 * the moment it was needed: a half-copied install, an upload or Stacks
	 * export in flight, or a cron run landing while vendor/ is replaced.
	 */
	private static function caughtMidCopy(\Throwable $exception, string $file): bool
	{
		// DI failures survive to here on the CLI by design (see WEB_ONLY_IGNORE):
		// a wiring regression that hard-downs `jobs:process` is worth paging on.
		// But "No entry or class found" for one of OUR classes is never that.
		// PHP-DI only says it when the class could not be loaded at the moment
		// it resolved — a real wiring bug in a class that loads fails with a
		// different message (an unresolvable constructor parameter, say). So it
		// means the files were not readable: a half-copied install, or a cron
		// run (`automations:process`, `jobs:process`) landing while a Stacks
		// export or deploy is rewriting them. No change to T3 fixes either.
		//
		// This used to report when class_exists() succeeded here, reading that
		// as "the class exists, so the container is at fault". That is a race
		// on optimized installs: the Composer classmap hands back the path
		// without checking the file, a missed include is not cached as a miss,
		// and by the time this filter runs the copy has finished — so every
		// mid-copy cron run reported as a wiring bug.
		if (str_contains($exception->getMessage(), "No entry or class found for 'TotalCMS\\")) {
			return true;
		}

		// The serializer's form of the same thing. ObjectNormalizer supports
		// every class that exists, so "no supporting normalizer" for one of OUR
		// data classes means class_exists() came back false: the file was not
		// readable when the read ran (TOTAL-CMS-RR, a cron run on a Composer
		// install while vendor/ was being replaced).
		if ($exception instanceof NotNormalizableValueException
			&& str_starts_with($exception->getMessage(), 'Could not denormalize object of type "TotalCMS\\')
			&& str_ends_with($exception->getMessage(), 'no supporting normalizer found.')) {
			return true;
		}

		// The compiled container calling a constructor with the wrong number of
		// arguments. PHPStan checks every factory in config/container.php
		// against its constructor, so the compiled copy and the class were read
		// at different versions: a cron run mid-update compiled the old
		// container.php under the new version's name (TOTAL-CMS-RS, jobs:process).
		if ($exception instanceof \ArgumentCountError
			&& preg_match('~ passed in \S*CompiledContainer_[0-9a-f]+\.php on line \d+~', $exception->getMessage()) === 1) {
			return true;
		}

		// A route file that returned nothing: `(require 'x.php')($app)` calls
		// require's 1. Every route file returns a closure and every test loads
		// them all, so this is a file caught empty or half-written, mid upload
		// or mid Stacks export (TOTAL-CMS-RN, -RP: two requests a second apart).
		$routes = PathResolver::packageRoot() . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'routes';

		return $exception instanceof \Error && $exception->getMessage() === 'Value of type int is not callable' && str_starts_with($file, $routes);
	}

	/**
	 * True when neither the throw site nor any frame of the trace is T3's own
	 * code. Matched on src/, config/ and resources/ rather than the package
	 * root, because a zip install's package root is the project root, which
	 * also holds the site's vendor/, extensions/ and scripts.
	 */
	private static function raisedOutsideTotalCms(\Throwable $exception): bool
	{
		$root = PathResolver::packageRoot() . DIRECTORY_SEPARATOR;
		$dirs = [$root . 'src' . DIRECTORY_SEPARATOR, $root . 'config' . DIRECTORY_SEPARATOR, $root . 'resources' . DIRECTORY_SEPARATOR];

		foreach ([$exception->getFile(), ...array_column($exception->getTrace(), 'file')] as $file) {
			foreach ($dirs as $dir) {
				if (str_starts_with((string)$file, $dir)) {
					return false;
				}
			}
		}

		return true;
	}
}
