<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Diagnostics;

use TotalCMS\Domain\Bundle\Service\BundleChecker;
use TotalCMS\Domain\Cache\Service\OPcacheService;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\License\Service\LicenseValidator;
use TotalCMS\Domain\Mailer\Service\Inky2;
use TotalCMS\Domain\Mailer\Service\InkyRenderer;
use TotalCMS\Domain\Mailer\Service\InkyStatus;
use TotalCMS\Domain\Mcp\Server\Service\McpConnectionChecker;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Security\Request\ClientIpResolver;
use TotalCMS\Infrastructure\Diagnostics\ServerChecker;
use TotalCMS\Support\Config;

beforeEach(function (): void {
	$this->root = sys_get_temp_dir() . '/tcms-perms-' . uniqid();
	foreach (['tcms-data', 'cache', 'logs', 'tmp'] as $dir) {
		mkdir("{$this->root}/{$dir}", 0755, true);
	}

	$config           = (new \ReflectionClass(Config::class))->newInstanceWithoutConstructor();
	$config->datadir  = "{$this->root}/tcms-data";
	$config->cachedir = "{$this->root}/cache";
	$config->tmpdir   = "{$this->root}/tmp";
	$config->logger   = ['path' => "{$this->root}/logs"];
	$this->config     = $config;

	$this->checker = new ServerChecker(
		$this->createStub(BundleChecker::class),
		$config,
		$this->createStub(LicenseValidator::class),
		$this->createStub(OPcacheService::class),
		$this->createStub(McpConnectionChecker::class),
		$this->createStub(ClientIpResolver::class),
		new InkyStatus(
			new InkyRenderer(new Inky2(), testNullLoggerFactory()),
			$this->createStub(CollectionFetcher::class),
			$this->createStub(IndexReader::class),
			$this->createStub(ObjectFetcher::class),
		),
	);
});

afterEach(function (): void {
	foreach (['tcms-data', 'cache', 'logs', 'tmp'] as $dir) {
		@chmod("{$this->root}/{$dir}", 0755);
		@rmdir("{$this->root}/{$dir}");
	}
	@rmdir($this->root);
});

it('reports every directory as writable', function (): void {
	expect($this->checker->checkPermissions())->toBe([
		'tcms-data' => true,
		'cache'     => true,
		'logs'      => true,
		'tmp'       => true,
	]);
});

it('reports a directory that is not writable instead of leaving it out', function (): void {
	chmod("{$this->root}/logs", 0555);

	expect($this->checker->checkPermissions()['logs'])->toBeFalse();
})->skip(posix_geteuid() === 0, 'root can write anywhere');

it('leaves the cache row out when the cache directory is disabled', function (): void {
	$this->config->cachedir = '';

	expect($this->checker->checkPermissions())->not->toHaveKey('cache');
});

it('redacts sensitive config values, and everything under a sensitive key', function (): void {
	$this->config->smtp        = ['host' => 'mail.example.com', 'password' => 'hunter2'];
	$this->config->automations = ['runHistoryLimit' => 50, 'secrets' => ['stripe' => ['sk' => 'sk_live_x', 'url' => 'https://api.example.com']]];

	$config = $this->checker->getConfig();

	expect($config['smtp'])->toBe(['host' => 'mail.example.com', 'password' => '********']);
	expect($config['automations'])->toBe(['runHistoryLimit' => 50, 'secrets' => ['stripe' => ['sk' => '********', 'url' => '********']]]);
});
