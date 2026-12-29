<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ServerRequestInterface;
use TotalCMS\Support\SameOriginRedirect;

// The one open-redirect rule every externally supplied redirect goes through:
// the post-login `redirect` and the registration form's `verifyRedirect`.

describe('SameOriginRedirect::resolve', function (): void {
	test('a relative path passes through', function (): void {
		expect(SameOriginRedirect::resolve('/welcome?ref=signup', 'totalcms.co', '/fallback'))->toBe('/welcome?ref=signup');
	});

	test('a protocol-relative URL is off-site and falls back', function (): void {
		expect(SameOriginRedirect::resolve('//evil.example/phish', 'totalcms.co', '/fallback'))->toBe('/fallback');
	});

	test('another host falls back', function (): void {
		expect(SameOriginRedirect::resolve('https://evil.example/phish', 'totalcms.co', '/fallback'))->toBe('/fallback');
	});

	test('the same host over https passes through', function (): void {
		expect(SameOriginRedirect::resolve('https://totalcms.co/members', 'totalcms.co', '/fallback'))->toBe('https://totalcms.co/members');
	});

	test('the host comparison ignores case', function (): void {
		expect(SameOriginRedirect::resolve('http://TotalCMS.co/members', 'totalcms.co', '/fallback'))->toBe('http://TotalCMS.co/members');
	});

	test('a non-http scheme falls back', function (): void {
		expect(SameOriginRedirect::resolve('javascript:alert(1)', 'totalcms.co', '/fallback'))->toBe('/fallback');
	});

	test('an empty candidate returns the fallback', function (): void {
		expect(SameOriginRedirect::resolve('', 'totalcms.co', '/fallback'))->toBe('/fallback')
			->and(SameOriginRedirect::resolve('', 'totalcms.co', ''))->toBe('');
	});

	test('backslash and control-character shapes fall back', function (string $candidate): void {
		expect(SameOriginRedirect::resolve($candidate, 'example.com', '/fallback'))->toBe('/fallback');
	})->with([
		'backslash after slash'     => ['/\evil.com'],
		'tab inside'                => ["/\t/evil.com"],
		'backslash before userinfo' => ['https://evil.com\@example.com'],
		'CRLF header injection'     => ["/foo\r\nX: y"],
		'NUL byte'                  => ["/foo\x00bar"],
	]);

	test('other off-site shapes stay rejected', function (string $candidate): void {
		expect(SameOriginRedirect::resolve($candidate, 'example.com', '/fallback'))->toBe('/fallback');
	})->with([
		'scheme without slashes' => ['https:evil.com'],
		'encoded double slash'   => ['%2F%2Fevil.com'],
		'triple slash'           => ['///evil.com'],
		'userinfo trick'         => ['https://example.com@evil.com'],
		'javascript scheme'      => ['javascript:alert(1)'],
	]);

	test('surrounding whitespace is trimmed', function (): void {
		expect(SameOriginRedirect::resolve(' /login ', 'example.com', '/fallback'))->toBe('/login');
	});

	test('a path with query and fragment passes through', function (): void {
		expect(SameOriginRedirect::resolve('/login?x=1#y', 'example.com', '/fallback'))->toBe('/login?x=1#y');
	});

	test('a relative reference stays on the site', function (string $candidate): void {
		expect(SameOriginRedirect::resolve($candidate, 'example.com', '/fallback'))->toBe($candidate);
	})->with(['admin', 'members.php?tab=1', '../account', 'evil.example/phish']);

	test('a scheme without a host is refused', function (string $candidate): void {
		expect(SameOriginRedirect::resolve($candidate, 'example.com', '/fallback'))->toBe('/fallback');
	})->with(['javascript:alert(1)', 'JavaScript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'http:evil.example', 'https:/evil.example']);
});

// Where a storefront or review form sends its visitor back to: the Referer,
// held to the same rule, with the site's own domain trusted beside the host
// the request came to.
describe('SameOriginRedirect::referer', function (): void {
	$from = static function (string $referer): ServerRequestInterface {
		$request = new Psr17Factory()->createServerRequest('POST', 'https://shop.example/cart/add');

		return $referer === '' ? $request : $request->withHeader('Referer', $referer);
	};

	test('a page on the host the request came to', function () use ($from): void {
		expect(SameOriginRedirect::referer($from('https://shop.example/coffee/latte?size=l'), 'www.example.com'))->toBe('https://shop.example/coffee/latte?size=l');
	});

	test('a page on the site\'s own domain, when the request came to another name', function () use ($from): void {
		expect(SameOriginRedirect::referer($from('https://WWW.example.com/coffee'), 'www.example.com:8443'))->toBe('https://WWW.example.com/coffee');
	});

	test('anything else goes to the fallback', function (string $referer) use ($from): void {
		expect(SameOriginRedirect::referer($from($referer), 'www.example.com'))->toBe('/')
			->and(SameOriginRedirect::referer($from($referer), 'www.example.com', '/shop'))->toBe('/shop');
	})->with([
		'no referer'            => '',
		'another site'          => 'https://evil.example/phish',
		'a look-alike host'     => 'https://shop.example.evil.example/',
		'scheme-relative'       => '//shop.example/coffee',
		'not a whole address'   => '/coffee',
		'a relative reference'  => 'evil.example/phish',
		'not http'              => 'javascript://shop.example/%0aalert(1)',
		'a backslash'           => 'https://shop.example\\@evil.example/',
		// A line break cannot arrive in a header; a tab can, and browsers drop it from an address.
		'a control character'   => "https://shop.example/cof\tfee",
	]);

	test('a site with no domain set trusts only the host the request came to', function () use ($from): void {
		expect(SameOriginRedirect::referer($from('https://shop.example/coffee'), ''))->toBe('https://shop.example/coffee')
			->and(SameOriginRedirect::referer($from('https://www.example.com/coffee'), ''))->toBe('/');
	});
});
