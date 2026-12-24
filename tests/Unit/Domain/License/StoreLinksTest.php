<?php

declare(strict_types=1);

use TotalCMS\Domain\License\Service\StoreLinks;
use TotalCMS\Support\Config;

// The License screen sends the operator to totalcms.co to buy, renew and
// manage. Each link carries this site's domain and nothing else, and the
// paths are the license manager's own.

function storeLinksFor(string $domain): StoreLinks
{
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->domain = $domain;

	return new StoreLinks($config);
}

it('builds each store link with the domain', function (string $method, string $url): void {
	expect(storeLinksFor('example.com')->{$method}())->toBe($url);
})->with([
	'pricing'     => ['pricing', 'https://totalcms.co/pricing?domain=example.com'],
	'upgrade'     => ['upgrade', 'https://totalcms.co/buy/tcms-upgrade?domain=example.com'],
	'renew'       => ['renew', 'https://totalcms.co/buy/renew?domain=example.com'],
	'marketplace' => ['marketplace', 'https://totalcms.co/marketplace?domain=example.com'],
	'manage'      => ['manage', 'https://totalcms.co/account/licenses?domain=example.com'],
]);

it('lists every link by its button name', function (): void {
	expect(storeLinksFor('example.com')->all())->toBe([
		'buy'         => 'https://totalcms.co/pricing?domain=example.com',
		'upgrade'     => 'https://totalcms.co/buy/tcms-upgrade?domain=example.com',
		'renew'       => 'https://totalcms.co/buy/renew?domain=example.com',
		'marketplace' => 'https://totalcms.co/marketplace?domain=example.com',
		'manage'      => 'https://totalcms.co/account/licenses?domain=example.com',
	]);
});

// The license is on the domain as the license manager writes it, so that is
// the domain a link must name: no port, no `www.`, lower case.
it('names the domain as the license manager writes it', function (string $configured, string $sent): void {
	expect(storeLinksFor($configured)->renew())->toBe('https://totalcms.co/buy/renew?domain=' . $sent);
})->with([
	'port and www'  => ['www.Example.com:8443', 'example.com'],
	'trailing dot'  => ['example.com.', 'example.com'],
	'a subdomain'   => ['staging.example.com', 'staging.example.com'],
	'an IDN'        => ['bücher.example', 'xn--bcher-kva.example'],
	'needs encoding' => ['exa mple.com', 'exa%20mple.com'],
]);

it('leaves the domain out when the site does not know its own', function (string $domain): void {
	expect(storeLinksFor($domain)->pricing())->toBe('https://totalcms.co/pricing')
		->and(storeLinksFor($domain)->product('https://totalcms.co/p/acme/x'))->toBe('https://totalcms.co/p/acme/x');
})->with(['', 'unknown']);

it('adds the domain to a product page on the store', function (string $url, string $expected): void {
	expect(storeLinksFor('example.com')->product($url))->toBe($expected);
})->with([
	'a plain page'       => ['https://totalcms.co/p/acme/x', 'https://totalcms.co/p/acme/x?domain=example.com'],
	'one with a query'   => ['https://totalcms.co/p/acme/x?ref=1', 'https://totalcms.co/p/acme/x?ref=1&domain=example.com'],
	'one with an anchor' => ['https://totalcms.co/p/acme/x#releases', 'https://totalcms.co/p/acme/x?domain=example.com#releases'],
]);

it('does not link a product address that is not an https page of the store', function (string $url): void {
	expect(storeLinksFor('example.com')->product($url))->toBe('#');
})->with([
	'javascript'         => ['javascript:alert(1)'],
	'http'               => ['http://totalcms.co/p/acme/x'],
	'another host'       => ['https://evil.example/p/acme/x'],
	'a lookalike host'   => ['https://totalcms.co.evil.example/p'],
	'userinfo'           => ['https://totalcms.co@evil.example/p'],
	'the bare host'      => ['https://totalcms.co'],
	'markup in the path' => ['https://totalcms.co/p/"><script>'],
	'a protocol-relative' => ['//totalcms.co/p/acme/x'],
	'empty'              => [''],
]);

// The host is a constant, as the license server's is: a site that could set
// it could send its operator somewhere else to pay.
it('carries only the domain, and no setting of the site moves the host', function (): void {
	$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->domain = 'example.com';
	$before         = (new StoreLinks($config))->all();
	$config->url    = 'https://m.test';
	$config->api    = '/cms';
	$after          = (new StoreLinks($config))->all();

	expect($after)->toBe($before)
		->and(Config::STORE_URL)->toBe('https://totalcms.co');
	foreach ($after as $url) {
		expect($url)->toStartWith('https://totalcms.co/')
			->and(parse_url($url, PHP_URL_QUERY))->toBe('domain=example.com');
	}
});
