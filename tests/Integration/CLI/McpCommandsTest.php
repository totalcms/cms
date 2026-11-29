<?php

declare(strict_types=1);

use TotalCMS\CLI\Command\Mcp\McpStatusCommand;
use TotalCMS\CLI\Command\Mcp\McpTestCommand;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Support\Config;
use TotalCMS\TotalCMS;

// mcp:status and mcp:test are what an operator runs when an AI client says a
// tool is missing or wrong. Both have to see the tool surface the live server
// serves, saved-query tools included, and mcp:test has to apply the persona's
// filters the way a real call does.

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
	// The commands run on the TotalCMS facade's own container, as `tcms` does,
	// so settings are changed there; the app's Config is another instance.
	$this->config = $this->c->get(TotalCMS::class)->container()->get(Config::class);
	$this->c->get(CollectionSaver::class)->saveCollection([
		'id'     => 'blog',
		'name'   => 'Blog',
		'schema' => 'blog',
		'mcp'    => [
			'access' => 'public',
			'tools'  => [['id' => 'find_featured', 'description' => 'Featured posts.', 'filters' => ['featured' => ['value' => true]]]],
		],
	]);
});

describe('mcp:status', function (): void {
	it('reports the gates and both personas\' tools', function (): void {
		$this->config->mcp = array_merge($this->config->mcp, ['publicAccess' => true, 'toolPrefix' => '']);
		$tester            = siteCommandTester($this->app, McpStatusCommand::class);

		$tester->execute(['--json' => true]);
		$data = json_decode($tester->getDisplay(), true);

		expect($data)->toHaveKeys(['enabled', 'public_access', 'edition_ok', 'edition', 'domain', 'domain_resolved', 'tool_prefix', 'tools', 'schema_tools'])
			->and($data['public_access'])->toBeTrue()
			->and($data['tools']['admin'])->toContain('delete_object')->toContain('list_collections')
			->and($data['tools']['public'])->toContain('list_collections')->not->toContain('delete_object')
			->and($data['schema_tools'])->toContain('find_featured')
			->and($data['tools']['admin'])->toContain('find_featured');
	});

	it('marks saved-query tools and the public gate in its own words', function (): void {
		$this->config->mcp = array_merge($this->config->mcp, ['publicAccess' => false]);
		$tester            = siteCommandTester($this->app, McpStatusCommand::class);

		$tester->execute([]);

		expect($tester->getDisplay())->toContain('MCP Server Status')
			->toContain('public access: no')
			->toContain('find_featured (saved query)')
			->toMatch('/Admin persona \(\d+ tools\)/');
	});

	it('warns that the edition is a guess when the CLI could not learn the domain', function (string $domain, string $shown): void {
		$this->config->domain = $domain;
		$tester               = siteCommandTester($this->app, McpStatusCommand::class);

		$tester->execute([]);

		expect($tester->getDisplay())->toContain("Note: the licensing domain resolved to '{$shown}'")
			->toContain('set `domain` in config/tcms.php');
	})->with([
		'unknown'     => ['unknown', 'unknown'],
		'empty'       => ['', '(empty)'],
		'a local one' => ['localhost', 'localhost'],
	]);

	it('says nothing about the domain when it is a real one', function (): void {
		$this->config->domain = 'example.com';
		$tester               = siteCommandTester($this->app, McpStatusCommand::class);

		$tester->execute(['--json' => true]);

		expect(json_decode($tester->getDisplay(), true)['domain_resolved'])->toBeTrue();
	});
});

describe('mcp:test', function (): void {
	beforeEach(function (): void {
		$saver = $this->c->get(ObjectSaver::class);
		$saver->saveObject('blog', ['id' => 'live', 'title' => 'Live', 'featured' => true]);
		$saver->saveObject('blog', ['id' => 'hidden', 'title' => 'Hidden', 'featured' => true, 'draft' => true]);
		$this->tester = siteCommandTester($this->app, McpTestCommand::class);
	});

	it('runs a tool with the params it is given', function (): void {
		$exit = $this->tester->execute(['tool' => 'get_object', '--params' => '{"collection":"blog","id":"live"}', '--json' => true]);

		expect($exit)->toBe(0)
			->and($this->tester->getDisplay())->toContain('"title": "Live"');
	});

	it('runs a saved-query tool, as the live server does', function (): void {
		$exit = $this->tester->execute(['tool' => 'find_featured', '--json' => true]);

		expect($exit)->toBe(0)->and($this->tester->getDisplay())->toContain('live');
	});

	it('hides drafts from the public persona', function (): void {
		$this->tester->execute(['tool' => 'find_featured', '--persona' => 'public', '--json' => true]);

		expect($this->tester->getDisplay())->toContain('live')->not->toContain('hidden');
	});

	it('refuses', function (array $args, string $message): void {
		$exit = $this->tester->execute($args);

		expect($exit)->toBe(1)->and($this->tester->getDisplay())->toContain($message);
	})->with([
		'params that are not a JSON object' => [['tool' => 'list_collections', '--params' => 'blog'], 'Invalid --params: expected a JSON object, got: blog'],
		'a persona it does not know'        => [['tool' => 'list_collections', '--persona' => 'root'], "Unknown --persona 'root'. Use 'admin' or 'public'."],
		'a tool that does not exist'        => [['tool' => 'drop_tables'], "Tool 'drop_tables' not found. Available: "],
		'an admin tool for the public'      => [['tool' => 'delete_object', '--persona' => 'public'], "Tool 'delete_object' is not visible to persona 'public'."],
		'a tool that throws'                => [['tool' => 'get_object', '--params' => '{"collection":"nope","id":"x"}'], 'nope'],
	]);
});
