<?php

declare(strict_types=1);

use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Cache\FragmentCache;
use TotalCMS\Domain\Event\Listener\FragmentCacheInvalidationListener;
use TotalCMS\Domain\Event\Payload\ObjectEventPayload;
use TotalCMS\Domain\Session\Contract\SessionInterface;

test('listener bumps the affected collection tag version on a content change', function (): void {
	$stored = [];

	$cache = test()->createStub(CacheManager::class);
	$cache->method('getOperationalData')->willReturnCallback(function (string $k) use (&$stored) {
		return $stored[$k] ?? null;
	});
	$cache->method('storeData')->willReturnCallback(function (string $k, $v) use (&$stored): bool {
		$stored[$k] = $v;

		return true;
	});

	$fragmentCache = new FragmentCache($cache, test()->createStub(SessionInterface::class));
	$listener      = new FragmentCacheInvalidationListener($fragmentCache);

	$listener->onObjectChanged((new ObjectEventPayload('blog', 'post-1'))->toArray());
	expect($stored['fragver:blog'] ?? null)->toBe(1);

	$listener->onObjectChanged((new ObjectEventPayload('blog', 'post-2'))->toArray());
	expect($stored['fragver:blog'] ?? null)->toBe(2);
});
