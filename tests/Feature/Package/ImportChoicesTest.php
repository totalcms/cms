<?php

declare(strict_types=1);

use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\JumpStart\Data\ImportTrust;
use TotalCMS\Domain\JumpStart\Service\JumpStartImporter;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Package\Exception\PackageException;
use TotalCMS\Domain\Package\Install\Data\PackagePreview;
use TotalCMS\Domain\Package\Install\Service\PackageInstaller;
use TotalCMS\Domain\Package\Plan\Data\ImportChoices;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Template\Service\TemplateFetcher;

// Somebody importing a JumpStart of their own can ask for more than a
// package gets (replace what is there, create its users) and for less (leave
// rows out). Each choice changes the preview, and the import does what the
// preview showed.

beforeAll(function (): void {
	recursiveDelete(cmsDataDir());
});

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	$this->setUpApp(bootstrap());
	$container         = $this->app->getContainer();
	$this->installer   = $container->get(PackageInstaller::class);
	$this->importer    = $container->get(JumpStartImporter::class);
	$this->schemas     = $container->get(SchemaFetcher::class);
	$this->collections = $container->get(CollectionFetcher::class);
});

afterEach(function (): void {
	cleanPackageFixtures();
});

/** @return array<string,array<string,mixed>> the rows that can be left out, by key */
function choiceRows(PackagePreview $preview): array
{
	$rows = [];
	foreach ($preview->items as $item) {
		if (isset($item['key'])) {
			$rows[$item['key']] = $item;
		}
	}

	return $rows;
}

it('holds the operator\'s own file to a package\'s rules until a choice is made', function (): void {
	$this->importer->importFromDefinition(['schemas' => [packageSchema('choice-plain', 'Mine')]]);
	$zip = jumpStartPackage(['schemas' => [packageSchema('choice-plain', 'Theirs'), packageSchema('choice-plain-new')]]);

	$package = $this->installer->preview($zip);
	$own     = $this->installer->preview($zip, new ImportChoices());

	// Held to the same rules either way: the choices are off until made.
	expect(array_column($package->items, 'state'))->toBe(['exists', 'new']);
	expect(array_column($own->items, 'state'))->toBe(['exists', 'new']);
	expect(array_keys(choiceRows($own)))->toBe(['schema:choice-plain-new']);
	expect($own->hasChoices())->toBeTrue();
});

it('replaces schemas, templates and a built-in collection\'s settings when asked, and nothing else', function (): void {
	$this->importer->importFromDefinition([
		'schemas'     => [packageSchema('choice-swap', 'Mine')],
		'collections' => [
			'custom'   => [['name' => 'Ours'] + packageCollection('choice-swap', 'choice-swap')],
			'reserved' => [['id' => 'blog', 'url' => '/our-blog']],
		],
		'objects'   => [['collection' => 'choice-swap', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'Ours']]],
		'templates' => [['id' => 'choice-card', 'template' => '<p>ours</p>']],
	]);
	$zip = jumpStartPackage([
		'schemas'     => [packageSchema('choice-swap', 'Theirs')],
		'collections' => [
			'custom'   => [['name' => 'Theirs'] + packageCollection('choice-swap', 'choice-swap')],
			'reserved' => [['id' => 'blog', 'url' => '/their-blog'], 'image'],
		],
		'objects'   => [['collection' => 'choice-swap', 'id' => 'one', 'data' => ['id' => 'one', 'title' => 'Theirs']]],
		'templates' => [['id' => 'choice-card', 'template' => '<p>theirs</p>']],
	]);
	$replace = new ImportChoices(replace: true);
	$rows    = choiceRows($this->installer->preview($zip, $replace));

	expect(array_map(static fn (array $row): string => $row['state'], $rows))->toMatchArray([
		'schema:choice-swap'   => 'update',
		'collection:blog'      => 'update',
		'template:choice-card' => 'update',
	]);
	// A custom collection and an object that are already there are kept, and have no tick box.
	expect($rows)->not->toHaveKey('collection:choice-swap')->not->toHaveKey('objects:choice-swap');

	$result    = $this->installer->install($zip, '', ImportTrust::Code, $replace);
	$container = $this->app->getContainer();

	expect($result->import->data['errors'])->toBe([]);
	expect($this->schemas->fetchSchema('choice-swap')->description)->toBe('Theirs');
	expect($this->collections->fetchCollection('blog')->url)->toBe('/their-blog');
	expect($container->get(TemplateFetcher::class)->fetchTemplate('choice-card')->contents)->toBe('<p>theirs</p>');
	expect($this->collections->fetchCollection('choice-swap')->name)->toBe('Ours');
	expect($container->get(ObjectFetcher::class)->fetchObject('choice-swap', 'one')->toArray()['title'])->toBe('Ours');
});

it('keeps a replaced row out when its tick is taken off', function (): void {
	$this->importer->importFromDefinition(['schemas' => [packageSchema('choice-keep', 'Mine'), packageSchema('choice-take', 'Mine')]]);
	$zip     = jumpStartPackage(['schemas' => [packageSchema('choice-keep', 'Theirs'), packageSchema('choice-take', 'Theirs')]]);
	$choices = new ImportChoices(replace: true, skip: ['schema:choice-keep']);

	expect(choiceRows($this->installer->preview($zip, $choices))['schema:choice-keep'])->toMatchArray(['state' => 'update', 'selected' => false]);

	$this->installer->install($zip, '', ImportTrust::None, $choices);

	expect($this->schemas->fetchSchema('choice-keep')->description)->toBe('Mine');
	expect($this->schemas->fetchSchema('choice-take')->description)->toBe('Theirs');
});

it('leaves out what needs a schema that is left out, whatever order the file lists them in', function (): void {
	$child                = packageSchema('choice-child');
	$child['inheritFrom'] = ['choice-parent'];
	$menu                 = packageSchema('choice-menu');
	$menu['properties']  += ['badge' => ['$ref' => 'https://www.totalcms.co/schemas/properties/card.json', 'field' => 'card', 'schemaref' => 'https://www.totalcms.co/schemas/choice-child.json']];

	// The schema with the card comes first, then the child, then the parent they both rest on.
	$zip = jumpStartPackage([
		'schemas'     => [$menu, $child, packageSchema('choice-parent'), packageSchema('choice-apart')],
		'collections' => ['custom' => [packageCollection('choice-menu', 'choice-menu'), packageCollection('choice-apart', 'choice-apart')]],
		'objects'     => [['collection' => 'choice-menu', 'id' => 'latte', 'data' => ['id' => 'latte', 'title' => 'Latte']]],
		'factory'     => [['collection' => 'choice-menu', 'count' => 3, 'data' => ['title' => 'name']]],
	]);
	$choices = new ImportChoices(skip: ['schema:choice-parent']);
	$rows    = choiceRows($this->installer->preview($zip, $choices));

	expect(array_map(static fn (array $row): bool => $row['selected'], $rows))->toBe([
		'schema:choice-menu'     => false,
		'schema:choice-child'    => false,
		'schema:choice-parent'   => false,
		'schema:choice-apart'    => true,
		'collection:choice-menu' => false,
		'collection:choice-apart' => true,
		'objects:choice-menu'    => false,
		'sample:choice-menu'     => false,
	]);
	expect($rows['schema:choice-child'])->toMatchArray(['needs' => ['schema:choice-parent'], 'blocked' => 'schema:choice-parent']);
	expect($rows['schema:choice-menu']['blocked'])->toBe('schema:choice-child');
	expect($rows['objects:choice-menu']['blocked'])->toBe('collection:choice-menu');
	// The row that was unticked is not blocked by anything: the operator left it out.
	expect($rows['schema:choice-parent'])->not->toHaveKey('blocked');

	$result = $this->installer->install($zip, '', ImportTrust::None, $choices);

	expect($result->import->data['errors'])->toBe([]);
	expect($this->schemas->schemaExists('choice-menu'))->toBeFalse();
	expect($this->collections->collectionExists('choice-menu'))->toBeFalse();
	expect($this->collections->collectionExists('choice-apart'))->toBeTrue();
});

it('sees a card or deck schema however the property names it, as the export does', function (string $form): void {
	$ref  = 'https://www.totalcms.co/schemas/choice-part.json';
	$deck = ['$ref' => 'https://www.totalcms.co/schemas/properties/deck.json', 'field' => 'deck'];
	$menu = packageSchema('choice-menu');
	$menu['properties'] += ['parts' => match ($form) {
		'schemaref'          => $deck + ['schemaref' => $ref],
		'deckref'            => $deck + ['deckref' => $ref],
		'settings.schemaref' => $deck + ['settings' => ['schemaref' => $ref]],
		'settings.deckref'   => $deck + ['settings' => ['deckref' => $ref]],
	}];

	$zip  = jumpStartPackage(['schemas' => [$menu, packageSchema('choice-part')]]);
	$rows = choiceRows($this->installer->preview($zip, new ImportChoices(skip: ['schema:choice-part'])));

	// Left out with the schema its deck is made of, not installed without it.
	expect($rows['schema:choice-menu'])->toMatchArray(['needs' => ['schema:choice-part'], 'blocked' => 'schema:choice-part', 'selected' => false]);
})->with(['schemaref', 'deckref', 'settings.schemaref', 'settings.deckref']);

it('needs no yes for code that is left out', function (): void {
	$zip = jumpStartPackage([
		'schemas'      => [packageSchema('choice-safe')],
		'accessGroups' => [['id' => 'choice-dealers', 'name' => 'Dealers']],
		'templates'    => [['id' => 'choice-code', 'template' => '<p>hi</p>']],
	]);

	expect($this->installer->preview($zip, new ImportChoices())->needsTrust())->toBeTrue();

	$choices = new ImportChoices(skip: ['group:choice-dealers', 'template:choice-code']);
	expect($this->installer->preview($zip, $choices)->needsTrust())->toBeFalse();

	$result = $this->installer->install($zip, '', ImportTrust::None, $choices);

	expect($result->succeeded())->toBeTrue();
	expect($this->schemas->schemaExists('choice-safe'))->toBeTrue();
	expect($this->app->getContainer()->get(TemplateFetcher::class)->templateExists('choice-code'))->toBeFalse();
});

it('reads the review form: what was offered, less what stayed ticked', function (): void {
	$choices = ImportChoices::fromForm(['replace' => '1', 'rows' => ['schema:a', 'schema:b', 7], 'keep' => ['schema:b']]);

	expect([$choices->replace, $choices->users, $choices->skip])->toBe([true, false, ['schema:a']]);
	expect(ImportChoices::fromForm([])->skip)->toBe([]);
	// A form with no rows offered leaves nothing out, whatever it says was kept.
	expect(ImportChoices::fromForm(['keep' => ['schema:x'], 'users' => 'yes'])->users)->toBeFalse();
});

it('asks for the yes before generating user accounts, as it does for the accounts a file spells out', function (): void {
	$this->collections->fetchOrCreateReserved('auth');
	$zip = jumpStartPackage(['factory' => [['collection' => 'auth', 'count' => 2, 'data' => ['groups' => ['admin']]]]]);

	// Without the choice the accounts are left out, and nothing needs a yes.
	expect($this->installer->preview($zip, new ImportChoices())->needsTrust())->toBeFalse();

	$preview = $this->installer->preview($zip, new ImportChoices(users: true));
	expect($preview->needsTrust())->toBeTrue()
		->and(implode("\n", $preview->trust))->toContain('2 user accounts are generated in "auth"');

	// And without that yes nothing is generated.
	expect(fn () => $this->installer->install($zip, '', ImportTrust::None, new ImportChoices(users: true)))->toThrow(PackageException::class);
});
