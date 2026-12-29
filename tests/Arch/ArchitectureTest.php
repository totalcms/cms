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

// A feature domain is built on the generic ones, never the other way round:
// Schema, Object or Mailer naming Commerce means a question core has no
// place to ask. FeatureDomainBaseline.php lists the classes that do today,
// and why each is there; nothing new joins them.
//
// The rule is asked of every other domain by name: ignoring() would take the
// feature out of what is looked for as well as out of what is looked at.
$domains = array_map(
	static fn (string $folder): string => 'TotalCMS\\Domain\\' . basename($folder),
	glob(dirname(__DIR__, 2) . '/src/Domain/*', GLOB_ONLYDIR) ?: [],
);

foreach (require __DIR__ . '/FeatureDomainBaseline.php' as $feature => $known) {
	arch('no generic domain reaches into ' . substr($feature, strlen('TotalCMS\\Domain\\')))
		->expect(array_values(array_diff($domains, ['TotalCMS\\Domain\\Commerce', 'TotalCMS\\Domain\\Engagement'])))
		->not->toUse($feature)
		->ignoring($known);
}

// The two features are separate products: neither is built on the other.
arch('Commerce does not reach into Engagement')
	->expect('TotalCMS\Domain\Commerce')
	->not->toUse('TotalCMS\Domain\Engagement');

arch('Engagement does not reach into Commerce')
	->expect('TotalCMS\Domain\Engagement')
	->not->toUse('TotalCMS\Domain\Commerce');

// var_dump and print_r are what the Twig debug functions are for; anywhere
// else they are a debugging line left behind.
arch('no debugging calls are left in the code')
	->expect('TotalCMS')
	->not->toUse(['dd', 'dump', 'ray', 'var_dump', 'print_r'])
	->ignoring('TotalCMS\Domain\Twig\Extension\TotalCMSTwigFunctions');
