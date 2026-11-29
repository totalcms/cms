<?php

declare(strict_types=1);

/*
 * Rules about how the code is put together. Each fails the moment new code
 * breaks it, where a review might not notice.
 */

arch('every class declares strict types')
	->expect('TotalCMS')
	->toUseStrictTypes()
	->ignoring(require __DIR__ . '/StrictTypesBaseline.php');

arch('the domain layer does not reach into the CLI')
	->expect('TotalCMS\Domain')
	->not->toUse('TotalCMS\CLI');

// Business logic sits below the HTTP layer: an action or a middleware calls
// a domain service, never the other way round. Three classes predate the
// rule; each would need its constant or check moved into the domain to come
// off this list.
arch('the domain layer does not reach into actions or middleware')
	->expect('TotalCMS\Domain')
	->not->toUse(['TotalCMS\Action', 'TotalCMS\Middleware'])
	->ignoring([
		'TotalCMS\Domain\Twig\Adapter\TotalCMSTwigAdapter',  // XmlRpcDiscoveryAction's discovery link
		'TotalCMS\Domain\Twig\Adapter\AuthTwigAdapter',      // DemoModeMiddleware's demo check
		'TotalCMS\Domain\Security\RateLimit\PublicRateLimiter', // PublicRateLimitMiddleware's limits
	]);

// var_dump and print_r are what the Twig debug functions are for; anywhere
// else they are a debugging line left behind.
arch('no debugging calls are left in the code')
	->expect('TotalCMS')
	->not->toUse(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
	->ignoring('TotalCMS\Domain\Twig\Extension\TotalCMSTwigFunctions');
