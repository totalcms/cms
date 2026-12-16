<?php

declare(strict_types=1);

use TotalCMS\Domain\OAuth\Data\OAuthGrantData;

function grantThatExpires(string $expiresAt): OAuthGrantData
{
	return new OAuthGrantData('g', 'c', 'u', [], 'hash', '2026-01-01T00:00:00Z', $expiresAt);
}

it('is active until it expires', function (string $expiresAt, bool $active): void {
	$now = new DateTimeImmutable('2026-06-01T12:00:00Z');

	expect(grantThatExpires($expiresAt)->isActive($now))->toBe($active);
})->with([
	'later'               => ['2026-06-01T12:00:01Z', true],
	'now'                 => ['2026-06-01T12:00:00Z', false],
	'earlier'             => ['2026-06-01T11:59:59Z', false],
	'no zone means UTC'   => ['2026-06-01 12:00:01', true],
	'missing'             => ['', false],
	'not a date'          => ['soon-ish', false],
]);

it('gives the moment it expires, or null when there is none', function (): void {
	expect(grantThatExpires('2026-06-01T12:00:00Z')->expiry()?->format('c'))->toBe('2026-06-01T12:00:00+00:00')
		->and(grantThatExpires('')->expiry())->toBeNull()
		->and(grantThatExpires('soon-ish')->expiry())->toBeNull();
});
