<?php

declare(strict_types=1);

use TotalCMS\Domain\OAuth\Data\ClientMetadata;

// What an app says about itself, whether it registers or has a document.

it('makes a name one printable line of at most 100 characters', function (mixed $given, string $name): void {
	expect(ClientMetadata::name($given))->toBe($name);
})->with([
	'plain'              => ['Claude', 'Claude'],
	'spaces around it'   => ['  Claude  ', 'Claude'],
	'line breaks'        => ["Claude\r\nverified", 'Claudeverified'],
	'hidden characters'  => ["Cla\u{202E}ude\u{200B}", 'Claude'],
	'too long'           => [str_repeat('é', 101), str_repeat('é', 100)],
	'missing'            => [null, ''],
	'a list'             => [['Claude'], ''],
	'only hidden ones'   => ["\u{200B}\n", ''],
]);

it('takes a list of redirect URIs', function (): void {
	expect(ClientMetadata::redirectUris(['https://app.example/cb', 'cursor://cb', 'http://localhost:3000/cb', 'http://[::1]:3000/cb']))
		->toBe(['https://app.example/cb', 'cursor://cb', 'http://localhost:3000/cb', 'http://[::1]:3000/cb'])
		->and(ClientMetadata::redirectUris(['a' => 'https://app.example/cb']))->toBe(['https://app.example/cb']);
});

it('refuses redirect URIs that are missing or not allowed', function (mixed $uris): void {
	ClientMetadata::redirectUris($uris);
})->with([
	'missing'         => [null],
	'empty'           => [[]],
	'not a list'      => ['https://app.example/cb'],
	'plain http'      => [['https://app.example/cb', 'http://app.example/cb']],
	'not an address'  => [['callback']],
	'a list in it'    => [[['https://app.example/cb']]],
	'a number in it'  => [[5]],
])->throws(InvalidArgumentException::class);

it('reads the scope only when it is text', function (): void {
	expect(ClientMetadata::scope('cms:read mcp:tools'))->toBe('cms:read mcp:tools')
		->and(ClientMetadata::scope(['cms:read']))->toBe('')
		->and(ClientMetadata::scope(null))->toBe('');
});
