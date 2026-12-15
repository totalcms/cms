<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware\Development;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Sentry\Event;
use Sentry\Integration\AbstractErrorListenerIntegration;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\Integration\RequestIntegration;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use TotalCMS\Middleware\Development\SentryMiddleware;
use TotalCMS\Support\PathResolver;

use function Sentry\captureException;
use function Sentry\init;

/**
 * What an error report holds, read from the payload as it would leave the
 * server. The docs promise (operations/security#error-monitoring) that no
 * body, cookie, session data, IP address, credential or user information is
 * sent. An option the SDK renames is ignored without an error, so only a real
 * report shows that the promise still holds after an update of sentry/sentry.
 */
final class SentryPrivacyTest extends TestCase
{
	/**
	 * Values no report may hold. They are kept here, away from the calls
	 * below: a report quotes the source around each call in the trace, and
	 * the arguments of the call, so a literal there would look like a leak.
	 */
	private const array PRIVATE = [
		'a cookie'                  => 'cookie-value',
		"the visitor's IP address"  => '203.0.113.7',
		'the IP a proxy passes on'  => '198.51.100.9',
		'a form field'              => 'body-value',
		'a login header'            => 'bearer-value',
		'an API key header'         => 'api-key-value',
		'a form token header'       => 'csrf-value',
		'any other header'          => 'header-value',
		'a token in the URL'        => 'url-token-value',
		'an argument of a function' => 'argument-value',
	];

	private string|false $ignoreArgs = false;

	protected function setUp(): void
	{
		// PHP's development setting, under which a trace carries the arguments.
		$this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
	}

	protected function tearDown(): void
	{
		ini_set('zend.exception_ignore_args', (string)$this->ignoreArgs);
		SentrySdk::init();
	}

	public function testAReportHoldsTheErrorAndWhereItHappened(): void
	{
		$report = $this->report();

		$this->assertStringContainsString('Something broke', $report);
		$this->assertStringContainsString('Thrower.php', $report);
		$this->assertStringContainsString('https://example.test/admin/save', $report);
		$this->assertStringContainsString('"method":"POST"', $report);
		$this->assertStringContainsString('size=large', $report);
	}

	public function testAReportHoldsNothingPrivate(): void
	{
		$report = $this->report();

		$leaks = array_keys(array_filter(self::PRIVATE, static fn (string $value): bool => str_contains($report, $value)));

		$this->assertSame([], $leaks);
	}

	/** Send one error through the shipped options and return the payload. */
	private function report(): string
	{
		$transport = new class implements TransportInterface {
			public ?Event $event = null;

			public function send(Event $event): Result
			{
				$this->event = $event;

				return new Result(ResultStatus::success(), $event);
			}

			public function close(?int $timeout = null): Result
			{
				return new Result(ResultStatus::success());
			}
		};

		init([
			'transport'    => $transport,
			// Every default but PHP's error handlers, which would outlive the test.
			'integrations' => static fn (array $defaults): array => array_values(array_filter(
				$defaults,
				static fn (IntegrationInterface $integration): bool => !$integration instanceof AbstractErrorListenerIntegration,
			)),
		] + SentryMiddleware::clientOptions());

		// The SDK reads no request on the command line, so hand it one.
		(new RequestIntegration($this->requestFetcher()))->setupOnce();

		captureException($this->thrownWith(self::PRIVATE['an argument of a function']));

		$this->assertInstanceOf(Event::class, $transport->event, 'No report was sent.');

		return str_replace('\/', '/', (new PayloadSerializer(new Options()))->serialize($transport->event));
	}

	private function requestFetcher(): RequestFetcherInterface
	{
		$request = (new ServerRequest(
			'POST',
			'https://example.test/admin/save?size=large&token=' . self::PRIVATE['a token in the URL'],
			[
				'Authorization'    => 'Bearer ' . self::PRIVATE['a login header'],
				'Content-Type'     => 'application/x-www-form-urlencoded',
				'Content-Length'   => '16',
				'Cookie'           => 'visitor=' . self::PRIVATE['a cookie'],
				'X-API-Key'        => self::PRIVATE['an API key header'],
				'X-CSRF-Token'     => self::PRIVATE['a form token header'],
				'X-Forwarded-For'  => self::PRIVATE['the IP a proxy passes on'],
				'CF-Connecting-IP' => self::PRIVATE['the IP a proxy passes on'],
				'X-Visitor'        => self::PRIVATE['any other header'],
			],
			'title=' . self::PRIVATE['a form field'],
			'1.1',
			['REMOTE_ADDR' => self::PRIVATE["the visitor's IP address"]],
		))
			->withCookieParams(['visitor' => self::PRIVATE['a cookie']])
			->withParsedBody(['title' => self::PRIVATE['a form field']]);

		return new readonly class($request) implements RequestFetcherInterface {
			public function __construct(private ServerRequestInterface $request)
			{
			}

			public function fetchRequest(): ServerRequestInterface
			{
				return $this->request;
			}
		};
	}

	/** An exception that looks thrown from T3, with the argument in its trace. */
	private function thrownWith(string $argument): \Throwable
	{
		$exception = (static fn (string $title): \RuntimeException => new \RuntimeException('Something broke'))($argument);
		(new \ReflectionProperty($exception, 'file'))->setValue($exception, PathResolver::packageRoot() . '/src/Domain/Fake/Thrower.php');

		return $exception;
	}
}
