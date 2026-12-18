<?php

declare(strict_types=1);

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use TotalCMS\Domain\Object\Data\ObjectData;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\DataTwigAdapter;
use TotalCMS\Domain\Twig\Adapter\TotalCMSTwigAdapter;
use TotalCMS\Factory\LoggerFactory;

// The names from before 3.2 (cms.isAdmin(), cms.imagePath(), cms.data(...))
// stay for good. They used to log a warning on every call, which nobody read
// and which filled a customer's logs to 12 GB: stacks and templates a site
// owner did not write call them on every page.

beforeEach(function (): void {
	$this->handler = new TestHandler();
	$this->logger  = new Logger('test', [$this->handler]);
});

it('answers an old cms name with the new method, and logs nothing', function (): void {
	$auth = $this->createStub(AuthTwigAdapter::class);
	$auth->method('isAdmin')->willReturn(true);

	$class = new ReflectionClass(TotalCMSTwigAdapter::class);
	$cms   = $class->newInstanceWithoutConstructor();
	$class->getProperty('logger')->setValue($cms, $this->logger);
	$class->getProperty('auth')->setValue($cms, $auth);

	expect($cms->isAdmin())->toBeTrue()
		->and($this->handler->getRecords())->toBe([]);
});

it('answers cms.data(...) as cms.data.raw(...), and logs nothing', function (): void {
	$object = $this->createStub(ObjectData::class);
	$object->method('toArrayWithoutPasswords')->willReturn(['title' => 'Hello']);
	$fetcher = $this->createStub(ObjectFetcher::class);
	$fetcher->method('fetchObject')->willReturn($object);
	$factory = $this->createStub(LoggerFactory::class);
	$factory->method('channelLogger')->willReturn($this->logger);

	$data = new DataTwigAdapter($fetcher, $factory);

	expect($data('blog', 'hello', 'title'))->toBe('Hello')
		->and($this->handler->getRecords())->toBe([]);
});

it('still refuses a name that was never a cms method', function (): void {
	$class = new ReflectionClass(TotalCMSTwigAdapter::class);
	$cms   = $class->newInstanceWithoutConstructor();

	expect(fn () => $cms->noSuchThing())->toThrow(BadMethodCallException::class);
});
