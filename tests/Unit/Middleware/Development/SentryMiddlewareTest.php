<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware\Development;

use DI\Definition\Exception\InvalidDefinition;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventHint;
use Slim\Exception\HttpNotFoundException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use TotalCMS\Infrastructure\Filesystem\UnsafePathException;
use TotalCMS\Middleware\Development\SentryMiddleware;
use TotalCMS\Support\PathResolver;

final class SentryMiddlewareTest extends TestCase
{
	public function testWebContextIgnoresContainerExceptions(): void
	{
		$ignored = SentryMiddleware::ignoredExceptions(cli: false);

		$this->assertContains(InvalidDefinition::class, $ignored);
		$this->assertContains(DependencyException::class, $ignored);
		$this->assertContains(NotFoundException::class, $ignored);
	}

	public function testCliContextSurfacesContainerExceptions(): void
	{
		// The jobs:process crash was a DI InvalidDefinition. On cron that's a
		// real, actionable bug we must see — not bot-during-upload web noise.
		$ignored = SentryMiddleware::ignoredExceptions(cli: true);

		$this->assertNotContains(InvalidDefinition::class, $ignored);
		$this->assertNotContains(DependencyException::class, $ignored);
		$this->assertNotContains(NotFoundException::class, $ignored);
	}

	public function testHttpExceptionsIgnoredInBothContexts(): void
	{
		// Always-noise HTTP exceptions stay ignored regardless of context.
		$this->assertContains(HttpNotFoundException::class, SentryMiddleware::ignoredExceptions(cli: false));
		$this->assertContains(HttpNotFoundException::class, SentryMiddleware::ignoredExceptions(cli: true));
	}

	/**
	 * Run the private before_send filter on one exception, with the shipped
	 * options. The exception is made to look thrown from T3's src/ unless
	 * $fromTotalCms is false: built here, it would otherwise come from a test
	 * file, which the filter drops as a site's own script.
	 */
	/** @param array<string,string> $tags the scope's tags, as Sentry applies them before before_send */
	private function filter(\Throwable $exception, bool $fromTotalCms = true, array $tags = []): ?Event
	{
		if ($fromTotalCms) {
			(new \ReflectionProperty($exception, 'file'))->setValue($exception, PathResolver::packageRoot() . '/src/Domain/Fake/Thrower.php');
		}

		// init() normally hands the options to the filter; tests never call it.
		$config = new \ReflectionProperty(SentryMiddleware::class, 'filterConfig');
		$config->setValue(null, (new \ReflectionClassConstant(SentryMiddleware::class, 'DEFAULT_OPTIONS'))->getValue());

		$method = new \ReflectionMethod(SentryMiddleware::class, 'filterEvent');

		$event = Event::createEvent();
		$event->setTags($tags);

		return $method->invoke(null, $event, EventHint::fromArray(['exception' => $exception]));
	}

	public function testDropsAMissingTotalCmsClassEvenWhenItLoadsByFilterTime(): void
	{
		// The cron-during-export race: the classmap include missed while the
		// file was being written, and the class loads fine a moment later.
		// TwigEngine is loadable here, which used to make this report.
		$exception = new DependencyException(
			"Error while injecting dependencies into TotalCMS\\Domain\\DataView\\Service\\DataViewBuilder: No entry or class found for 'TotalCMS\\Domain\\Twig\\Service\\TwigEngine'",
		);

		$this->assertTrue(class_exists('TotalCMS\\Domain\\Twig\\Service\\TwigEngine'));
		$this->assertNull($this->filter($exception));
	}

	public function testDropsADataClassTheSerializerCouldNotLoad(): void
	{
		// ObjectNormalizer supports every class that exists, so this message for
		// a T3 class means its file was unreadable mid-copy (TOTAL-CMS-RR).
		$exception = new NotNormalizableValueException('Could not denormalize object of type "TotalCMS\\Domain\\Index\\Data\\IndexData", no supporting normalizer found.');

		$this->assertNull($this->filter($exception));
	}

	public function testReportsOtherSerializerFailures(): void
	{
		$this->assertInstanceOf(Event::class, $this->filter(new NotNormalizableValueException('Could not denormalize object of type "Vendor\\Thing", no supporting normalizer found.')));
		$this->assertInstanceOf(Event::class, $this->filter(new NotNormalizableValueException('The type of the "objects" attribute for class "TotalCMS\\Domain\\Index\\Data\\IndexData" must be one of "array" ("string" given).')));
	}

	public function testDropsARouteFileCaughtHalfWritten(): void
	{
		// `(require 'emergency.php')($api)` with an empty file calls int 1
		// (TOTAL-CMS-RN, -RP).
		$exception = new \Error('Value of type int is not callable');
		(new \ReflectionProperty($exception, 'file'))->setValue($exception, PathResolver::packageRoot() . '/config/routes.php');

		$this->assertNull($this->filter($exception, fromTotalCms: false));
	}

	public function testReportsAnUncallableIntelsewhere(): void
	{
		$this->assertInstanceOf(Event::class, $this->filter(new \Error('Value of type int is not callable')));
	}

	public function testReportsAMissingClassOutsideTotalCms(): void
	{
		// A vendor class T3 depends on is not ours to explain away.
		$exception = new NotFoundException("No entry or class found for 'Vendor\\Package\\Thing'");

		$this->assertInstanceOf(Event::class, $this->filter($exception));
	}

	public function testReportsOtherContainerFailuresOnTotalCmsClasses(): void
	{
		// A real wiring bug in a class that loads fails with a different
		// message, and still reports on the CLI.
		$exception = new DependencyException(
			'Error while injecting dependencies into TotalCMS\\Domain\\Foo: Parameter $bar of __construct() has no value defined or guessable',
		);

		$this->assertInstanceOf(Event::class, $this->filter($exception));
	}

	public function testDropsAMiddlewareClassASiteAddedThatDoesNotExist(): void
	{
		// Slim's CallableResolver wording for `$app->add(Missing::class)` in a
		// site's own public/index.php (TOTAL-CMS-MZ, 260 events).
		$exception = new \RuntimeException('Callable Coune\\Portal\\Middleware\\GalerieBildMiddleware does not exist');

		$this->assertNull($this->filter($exception));
	}

	public function testDropsALogWriteThatHitTheDiskQuota(): void
	{
		// Monolog's wording when the hosting account is over quota (TOTAL-CMS-QZ).
		$exception = new \UnexpectedValueException('Writing to the log file failed: Write of 4326 bytes failed with errno=122 Disk quota exceeded');

		$this->assertNull($this->filter($exception));
	}

	public function testDropsAJobQueueWriteThatHitAFullDisk(): void
	{
		$error = new \PDOException('SQLSTATE[HY000]: General error: 13 database or disk is full');

		$this->assertNull($this->filter($error));
	}

	public function testIgnoresARefusedPathInBothContexts(): void
	{
		$this->assertContains(UnsafePathException::class, SentryMiddleware::ignoredExceptions(cli: false));
		$this->assertContains(UnsafePathException::class, SentryMiddleware::ignoredExceptions(cli: true));
	}

	public function testReportsOtherRuntimeExceptions(): void
	{
		$exception = new \RuntimeException('Callable things are not the problem here, the disk is full');

		$this->assertInstanceOf(Event::class, $this->filter($exception));
	}

	public function testDropsAnExceptionFromASitesOwnScript(): void
	{
		// A customer's tests/keep_opcache_test.php and a scratch `php -S`
		// router reached T3's Sentry (TOTAL-CMS-QN, -R2, -R3): no T3 frame at all.
		$exception = new \RuntimeException('a fault in the code');
		(new \ReflectionProperty($exception, 'file'))->setValue($exception, PathResolver::projectRoot() . '/tests/keep_opcache_test.php');

		$this->assertNull($this->filter($exception, fromTotalCms: false));
	}

	public function testReportsAFatalErrorOutsideTotalCms(): void
	{
		// Fatals carry no trace: one raised inside a library during a T3
		// request has no T3 frame either, and is still ours to see.
		$exception = new \ErrorException('Allowed memory size of 134217728 bytes exhausted', 0, E_ERROR, PathResolver::packageRoot() . '/vendor/twig/twig/src/Environment.php', 10);

		$this->assertInstanceOf(Event::class, $this->filter($exception, fromTotalCms: false));
	}

	public function testDropsACompiledContainerReadAtAnotherVersion(): void
	{
		// A cron run mid-update compiled the old container.php under the new
		// version's name, then built a class from the new code (TOTAL-CMS-RS).
		$exception = new \ArgumentCountError('Too few arguments to function TotalCMS\\Domain\\Twig\\Adapter\\SeoTwigAdapter::__construct(), 4 passed in /home/site/tcms/cache/container/CompiledContainer_dbcc39a5f5e6.php on line 504 and exactly 5 expected');

		$this->assertNull($this->filter($exception));
	}

	public function testReportsAnArgumentCountErrorFromOurOwnCall(): void
	{
		$exception = new \ArgumentCountError('Too few arguments to function TotalCMS\\Domain\\Remover\\UploadRemover::__construct(), 4 passed in /home/site/tcms/src/Domain/Remover/RemoverFactory.php on line 40 and exactly 2 expected');

		$this->assertInstanceOf(Event::class, $this->filter($exception));
	}

	public function testDropsAFatalErrorDuringAnExtensionCommand(): void
	{
		// A site's own command ran out of memory copying its data into T3
		// (TOTAL-CMS-RW). The fatal has no trace; the tag says whose command it was.
		$exception = new \ErrorException('Allowed memory size of 3221225472 bytes exhausted', 0, E_ERROR, PathResolver::packageRoot() . '/src/Domain/Property/Data/CodeData.php', 37);

		$this->assertNull($this->filter($exception, tags: [SentryMiddleware::COMMAND_SOURCE_TAG => 'extension']));
		$this->assertInstanceOf(Event::class, $this->filter($exception, tags: [SentryMiddleware::COMMAND_SOURCE_TAG => 'core']));
	}

	public function testReportsAnExceptionDuringAnExtensionCommand(): void
	{
		// Only fatals: a thrown exception has a trace, and the file rules decide.
		$this->assertInstanceOf(Event::class, $this->filter(new \LogicException('a fault in the code'), tags: [SentryMiddleware::COMMAND_SOURCE_TAG => 'extension']));
	}

	public function testDropsAnExceptionThrownInAComposerExtension(): void
	{
		// An extension installed by Composer is in vendor/, or wherever a path
		// repository points: neither folder the other rules know (TOTAL-CMS-SM, -SN).
		$this->composerExtensionRoots(['/Users/dev/Repos/Extensions/acme/dispatch/']);

		$exception = new \RuntimeException('Another request is changing this record.');
		(new \ReflectionProperty($exception, 'file'))->setValue($exception, '/Users/dev/Repos/Extensions/acme/dispatch/src/Store/ObjectLock.php');

		$this->assertNull($this->filter($exception, fromTotalCms: false));
	}

	public function testReportsAnExceptionThrownBesideAComposerExtension(): void
	{
		// A folder whose name only starts the same is not the extension's.
		$this->composerExtensionRoots(['/Users/dev/Repos/Extensions/acme/dispatch/']);

		$exception = new \RuntimeException('a fault in the code');
		(new \ReflectionProperty($exception, 'file'))->setValue($exception, '/Users/dev/Repos/Extensions/acme/dispatch-tools/src/Thing.php');
		(new \ReflectionProperty(\Exception::class, 'trace'))->setValue($exception, [['file' => PathResolver::packageRoot() . '/src/CLI/CliApplication.php', 'line' => 1]]);

		$this->assertInstanceOf(Event::class, $this->filter($exception, fromTotalCms: false));
	}

	public function testReportsTotalCmsWhenTheProjectItselfIsTheExtensionPackage(): void
	{
		// An extension developed as the root package, with Total CMS in its
		// vendor/: its folder holds Total CMS too, and must not hide it.
		$this->composerExtensionRoots([PathResolver::packageRoot() . DIRECTORY_SEPARATOR]);

		$this->assertInstanceOf(Event::class, $this->filter(new \RuntimeException('a fault in the code')));
	}

	/** @param list<string> $roots what Composer would report, each ending in a separator */
	private function composerExtensionRoots(array $roots): void
	{
		(new \ReflectionProperty(SentryMiddleware::class, 'composerExtensionRoots'))->setValue(null, $roots);
	}

	#[\Override]
	protected function tearDown(): void
	{
		// Read once and kept: put back, so the next test asks Composer again.
		(new \ReflectionProperty(SentryMiddleware::class, 'composerExtensionRoots'))->setValue(null, null);
	}
}
