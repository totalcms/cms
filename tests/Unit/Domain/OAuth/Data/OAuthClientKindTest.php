<?php

declare(strict_types=1);

use TotalCMS\Domain\OAuth\Data\OAuthClientData;
use TotalCMS\Domain\OAuth\Data\OAuthClientKind;

function clientOfKind(string $id, bool $isDynamic, bool $isConfidential = true, string $secret = 'right'): OAuthClientData
{
	return new OAuthClientData(
		id: $id,
		name: 'App',
		secretHash: $isConfidential ? quickPasswordHash($secret) : '',
		redirectUris: [],
		scopes: [],
		isDynamic: $isDynamic,
		isConfidential: $isConfidential,
		createdAt: '',
		createdBy: '',
	);
}

it('knows how a client got here', function (): void {
	expect(clientOfKind('0d0c', false)->kind())->toBe(OAuthClientKind::Admin)
		->and(clientOfKind('0d0c', true)->kind())->toBe(OAuthClientKind::Registered)
		->and(clientOfKind('https://claude.ai/client', true, false)->kind())->toBe(OAuthClientKind::Document);
});

it('checks the secret of a client that has one', function (): void {
	$client = clientOfKind('0d0c', true);

	expect($client->acceptsSecret('right'))->toBeTrue()
		->and($client->acceptsSecret('wrong'))->toBeFalse()
		->and($client->acceptsSecret(''))->toBeFalse()
		->and($client->acceptsSecret(null))->toBeFalse();
});

it('asks no secret of a client that has none', function (?string $secret): void {
	expect(clientOfKind('https://claude.ai/client', true, false)->acceptsSecret($secret))->toBeTrue();
})->with(['none' => [null], 'empty' => [''], 'one it made up' => ['x']]);

it('still reads a client stored with an icon', function (): void {
	$stored = clientOfKind('0d0c', true)->toArray();

	expect(OAuthClientData::fromArray([...$stored, 'icon_path' => '/icon.png'])->toArray())->toBe($stored)
		->and($stored)->not->toHaveKey('icon_path');
});
