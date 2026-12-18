<?php

declare(strict_types=1);

use TotalCMS\Domain\RewriteRules\Service\HtaccessFile;

// The text handling behind Utilities → Rewrite Rules. The file belongs to the
// site owner: everything outside the two markers must come back byte for byte.

const TCMS_BLOCK = "# BEGIN Total CMS\nRewriteEngine On\n# END Total CMS";

it('finds no block in a file without one', function (string $contents): void {
	expect(HtaccessFile::block($contents))->toBeNull()
		->and(HtaccessFile::isDamaged($contents))->toBeFalse();
})->with([
	'an empty file'       => [''],
	'another tool\'s'     => ["# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n"],
	'a longer marker'     => ["# BEGIN Total CMS Extra\n# END Total CMS Extra\n"],
]);

it('writes the block as the whole of an empty file', function (): void {
	expect(HtaccessFile::replace('', TCMS_BLOCK))->toBe(TCMS_BLOCK . "\n");
});

it('appends the block after what is there, one empty line between', function (string $existing): void {
	$written = HtaccessFile::replace($existing, TCMS_BLOCK);

	expect($written)->toBe("Options -Indexes\n\n" . TCMS_BLOCK . "\n")
		->and(HtaccessFile::block($written))->toBe(TCMS_BLOCK);
})->with([
	'ending in a newline' => ["Options -Indexes\n"],
	'ending without one'  => ['Options -Indexes'],
	'ending in several'   => ["Options -Indexes\n\n\n"],
]);

it('replaces only its own block and leaves the lines around it alone', function (): void {
	$before = "# mine\nOptions -Indexes\n\n";
	$after  = "\n# also mine\nErrorDocument 404 /404.html\n";
	$new    = "# BEGIN Total CMS\nRewriteEngine On\nRewriteRule ^ /index.php [L]\n# END Total CMS";

	expect(HtaccessFile::replace($before . TCMS_BLOCK . $after, $new))->toBe($before . $new . $after);
});

it('gives the file back as it was when the block is taken out again', function (string $original): void {
	$with = HtaccessFile::replace($original, TCMS_BLOCK);

	expect(HtaccessFile::replace($with, ''))->toBe($original);
})->with([
	'a file with rules' => ["Options -Indexes\nErrorDocument 404 /404.html\n"],
	'an empty file'     => [''],
]);

it('keeps Windows line endings in a file that has them', function (): void {
	$written = HtaccessFile::replace("Options -Indexes\r\n", TCMS_BLOCK);

	expect($written)->toBe("Options -Indexes\r\n\r\n# BEGIN Total CMS\r\nRewriteEngine On\r\n# END Total CMS\r\n")
		->and(HtaccessFile::block($written))->toBe(TCMS_BLOCK);
});

it('calls a block with one marker missing damaged', function (string $contents): void {
	expect(HtaccessFile::isDamaged($contents))->toBeTrue()
		->and(HtaccessFile::block($contents))->toBeNull();
})->with([
	'no end'            => ["# BEGIN Total CMS\nRewriteEngine On\n"],
	'no beginning'      => ["RewriteEngine On\n# END Total CMS\n"],
	'end before begin'  => ["# END Total CMS\n# BEGIN Total CMS\n"],
	'two blocks'        => [TCMS_BLOCK . "\n" . TCMS_BLOCK . "\n"],
]);

describe('a rule that already takes every request', function (): void {
	it('is found above the block', function (string $rule, string $target): void {
		expect(HtaccessFile::catchAllBefore("RewriteEngine On\n{$rule}\n\n" . TCMS_BLOCK . "\n"))->toBe($target);
	})->with([
		'WordPress'           => ['RewriteRule . /index.php [L]', '/index.php'],
		'a front controller'  => ['RewriteRule ^(.*)$ app/index.php [QSA,L]', 'app/index.php'],
		'the shipped file'    => ['RewriteRule ^ %{ENV:TCMS_BASE}index.php [QSA,L]', '%{ENV:TCMS_BASE}index.php'],
		'indented, any case'  => ["\trewriterule .* /front.php", '/front.php'],
	]);

	it('is not a redirect, a rule that changes nothing, a comment or a narrower rule', function (string $rule): void {
		expect(HtaccessFile::catchAllBefore("RewriteEngine On\n{$rule}\n"))->toBeNull();
	})->with([
		'force https'      => ['RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]'],
		'a redirect flag'  => ['RewriteRule ^ /moved [R]'],
		'sets a variable'  => ['RewriteRule ^(.*)$ - [E=TCMS_BASE:%1]'],
		'commented out'    => ['# RewriteRule . /index.php [L]'],
		'one folder only'  => ['RewriteRule ^blog/(.*)$ /blog.php?p=$1 [L]'],
	]);

	it('does not count when it comes after the block, or is the block\'s own', function (): void {
		$own = "# BEGIN Total CMS\nRewriteRule ^ /tcms/public/index.php [QSA,L]\n# END Total CMS\n";

		expect(HtaccessFile::catchAllBefore($own . "RewriteRule . /index.php [L]\n"))->toBeNull();
	});
});
