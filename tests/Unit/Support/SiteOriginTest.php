<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use TotalCMS\Support\SiteOrigin;

beforeEach(function (): void {
	$this->file = sys_get_temp_dir() . '/tcms-siteorigin-' . uniqid() . '/.siteurl';
	mkdir(dirname($this->file));
});

afterEach(function (): void {
	is_file($this->file) && unlink($this->file);
	rmdir(dirname($this->file));
});

it('recalls the domain and scheme a web request remembered', function (): void {
	SiteOrigin::remember($this->file, 'totalcms.co', true);

	expect(SiteOrigin::recall($this->file))->toBe(['domain' => 'totalcms.co', 'https' => true]);
});

it('keeps the port with the domain', function (): void {
	SiteOrigin::remember($this->file, 'totalcms.test:8080', false);

	expect(SiteOrigin::recall($this->file))->toBe(['domain' => 'totalcms.test:8080', 'https' => false]);
});

it('does not remember an unknown host, or an address that is not a development domain', function (): void {
	SiteOrigin::remember($this->file, 'unknown', true);
	SiteOrigin::remember($this->file, '', true);
	SiteOrigin::remember($this->file, '172.17.0.2:8080', false);
	SiteOrigin::remember($this->file, '192.168.1.20', false);
	SiteOrigin::remember($this->file, '[::1]:8080', false);

	expect(file_exists($this->file))->toBeFalse();
	expect(SiteOrigin::recall($this->file))->toBeNull();
});

// A site under development is licensed as its local domain, so the CLI has to
// run as that domain too. None of these used to be remembered, and every
// license check on the command line was made for the domain 'unknown'.
it('remembers a development domain while no real domain is on record', function (string $domain, bool $https): void {
	SiteOrigin::remember($this->file, $domain, $https);

	expect(SiteOrigin::recall($this->file))->toBe(['domain' => $domain, 'https' => $https]);
})->with([
	'a .localhost name'      => ['totalcms.localhost', false],
	'a .localhost name, TLS' => ['shop.totalcms.localhost', true],
	'localhost with a port'  => ['localhost:8080', false],
	'the loopback address'   => ['127.0.0.1:8000', false],
]);

it('follows a development site from one local domain to another', function (): void {
	SiteOrigin::remember($this->file, 'localhost:8080', false);
	SiteOrigin::remember($this->file, 'mysite.localhost', false);

	expect(SiteOrigin::recall($this->file)['domain'])->toBe('mysite.localhost');
});

// Behind Docker or a proxy that does not forward Host, a live site's own
// requests can arrive as localhost. They must not turn the CLI into a
// development site.
it('never replaces a real domain with a local one', function (): void {
	SiteOrigin::remember($this->file, 'example.com', true);
	SiteOrigin::remember($this->file, 'localhost', false);
	SiteOrigin::remember($this->file, '127.0.0.1:8080', false);
	SiteOrigin::remember($this->file, 'example.localhost', false);

	expect(SiteOrigin::recall($this->file))->toBe(['domain' => 'example.com', 'https' => true]);
});

it('replaces a local domain once a real one is seen', function (): void {
	SiteOrigin::remember($this->file, 'localhost', false);
	SiteOrigin::remember($this->file, 'example.com', true);

	expect(SiteOrigin::recall($this->file))->toBe(['domain' => 'example.com', 'https' => true]);
});

it('follows the site to a new domain', function (): void {
	SiteOrigin::remember($this->file, 'staging.example.com', true);
	SiteOrigin::remember($this->file, 'example.com', true);

	expect(SiteOrigin::recall($this->file)['domain'])->toBe('example.com');
});

// What the command line runs as. `HTTP_HOST=example.com tcms …` names a host
// and no scheme, so links went out as http:// on a site that answers on https.
it('gives the command line the remembered site when it has no host', function (): void {
	SiteOrigin::remember($this->file, 'totalcms.co', true);

	expect(SiteOrigin::forCommandLine($this->file, 'unknown', false))->toBe(['domain' => 'totalcms.co', 'https' => true]);
});

it('gives the command line the remembered scheme when it names the site\'s own host', function (): void {
	SiteOrigin::remember($this->file, 'totalcms.co', true);

	expect(SiteOrigin::forCommandLine($this->file, 'totalcms.co', false))->toBe(['domain' => 'totalcms.co', 'https' => true])
		->and(SiteOrigin::forCommandLine($this->file, 'TotalCMS.co', false))->toBe(['domain' => 'totalcms.co', 'https' => true]);
});

it('leaves the command line alone for another host, an https one, or a site remembered on http', function (): void {
	SiteOrigin::remember($this->file, 'totalcms.co', true);

	expect(SiteOrigin::forCommandLine($this->file, 'staging.totalcms.co', false))->toBeNull()
		->and(SiteOrigin::forCommandLine($this->file, 'totalcms.co', true))->toBeNull();

	SiteOrigin::remember($this->file, 'plain.example', false);

	expect(SiteOrigin::forCommandLine($this->file, 'plain.example', false))->toBeNull();
});

it('leaves the command line alone when no site is remembered', function (): void {
	expect(SiteOrigin::forCommandLine($this->file, 'unknown', false))->toBeNull()
		->and(SiteOrigin::forCommandLine($this->file, 'totalcms.co', false))->toBeNull();
});

it('ignores a file it cannot parse', function (): void {
	file_put_contents($this->file, 'not a url');

	expect(SiteOrigin::recall($this->file))->toBeNull();
});

it('ignores quick tunnel hosts, which change on every start', function (): void {
	SiteOrigin::remember($this->file, 'quiet-river-1234.trycloudflare.com', true);
	expect(file_exists($this->file))->toBeFalse();

	SiteOrigin::remember($this->file, 'real.example.org', true);
	SiteOrigin::remember($this->file, 'quiet-river-1234.trycloudflare.com', true);
	SiteOrigin::remember($this->file, 'Other-Name.TryCloudflare.com:443', true);

	expect(SiteOrigin::recall($this->file)['domain'])->toBe('real.example.org');
});

it('still remembers a custom tunnel domain, which is a real domain', function (): void {
	SiteOrigin::remember($this->file, 'demo.myagency.com', true);

	expect(SiteOrigin::recall($this->file)['domain'])->toBe('demo.myagency.com');
});
