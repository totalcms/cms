<?php

declare(strict_types=1);

use DI\CompiledContainer;
use DI\DependencyException;
use TotalCMS\Support\LazyCompiledContainer;

// The production container is compiled, and a compiled container takes no
// definition at runtime. LazyCompiledContainer is its parent class, so a
// service an extension registers is still built on first use.

function lazyCompiled(): LazyCompiledContainer
{
	return compiledTestContainer(['app.name' => 'Total CMS', ArrayObject::class => DI\create(ArrayObject::class)]);
}

/** Autowired by PHP-DI, with a deferred service as its dependency. */
final class LazyTestConsumer
{
	public function __construct(public LazyTestDependency $dependency)
	{
	}
}

final class LazyTestDependency
{
	public function __construct(public string $builtBy)
	{
	}
}

it('is a compiled container, which refuses a factory through set()', function (): void {
	$container = lazyCompiled();

	expect($container)->toBeInstanceOf(CompiledContainer::class)
		->and($container->get('app.name'))->toBe('Total CMS')
		->and(fn () => $container->set('acme.service', fn (): stdClass => new stdClass()))->toThrow(LogicException::class);
});

it('runs a deferred factory on the first get, once, with the container', function (): void {
	$container = lazyCompiled();
	$calls     = 0;
	$given     = null;

	$container->defer('acme.service', function ($c) use (&$calls, &$given): stdClass {
		$calls++;
		$given = $c;

		return new stdClass();
	});

	expect($calls)->toBe(0)
		->and($container->has('acme.service'))->toBeTrue();

	$first = $container->get('acme.service');

	expect($container->get('acme.service'))->toBe($first)
		->and($calls)->toBe(1)
		->and($given)->toBe($container);
});

it('lets one deferred service ask for another, and for a compiled one', function (): void {
	$container = lazyCompiled();
	$container->defer('acme.inner', fn (): stdClass => (object)['name' => 'inner']);
	$container->defer('acme.outer', fn ($c): stdClass => (object)['inner' => $c->get('acme.inner'), 'list' => $c->get(ArrayObject::class)]);

	$outer = $container->get('acme.outer');

	expect($outer->inner->name)->toBe('inner')
		->and($outer->list)->toBeInstanceOf(ArrayObject::class);
});

it('lists a deferred service among the known entries before it is built', function (): void {
	$container = lazyCompiled();
	$container->defer('acme.service', fn (): stdClass => new stdClass());

	expect($container->getKnownEntryNames())->toContain('acme.service', 'app.name');
});

it('keeps a factory that throws, so the next get tries again', function (): void {
	$container = lazyCompiled();
	$ready     = false;
	$container->defer('acme.service', function () use (&$ready): stdClass {
		if (!$ready) {
			throw new RuntimeException('not yet');
		}

		return new stdClass();
	});

	expect(fn () => $container->get('acme.service'))->toThrow(RuntimeException::class, 'not yet');

	$ready = true;

	expect($container->get('acme.service'))->toBeInstanceOf(stdClass::class);
});

it('names the loop when two deferred services need each other', function (): void {
	$container = lazyCompiled();
	$container->defer('acme.a', fn ($c): mixed => $c->get('acme.b'));
	$container->defer('acme.b', fn ($c): mixed => $c->get('acme.a'));

	expect(fn () => $container->get('acme.a'))->toThrow(DependencyException::class, 'acme.a -> acme.b -> acme.a');
});

it('takes a finished value over a deferred factory, and the other way round', function (): void {
	$container = lazyCompiled();
	$container->defer('acme.service', fn (): string => 'deferred');
	$container->set('acme.service', 'set');

	expect($container->get('acme.service'))->toBe('set');

	$container->defer('acme.service', fn (): string => 'deferred again');

	expect($container->get('acme.service'))->toBe('deferred again');
});

it('hands a deferred service to a class PHP-DI autowires', function (): void {
	$container = lazyCompiled();
	$container->defer(LazyTestDependency::class, fn (): LazyTestDependency => new LazyTestDependency('the factory'));

	expect($container->get(LazyTestConsumer::class)->dependency->builtBy)->toBe('the factory');
});
