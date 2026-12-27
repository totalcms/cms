<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Builder\Service\PageRouter;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Collection\Service\ObjectUrlBuilder;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Schema\Service\SchemaValidator;

use function TotalCMS\Slim\Pest\get;

/*
 * A slug property that is not the object's id: a member's `handle`.
 *
 * It is the id field type on another property: optional, unique, and the
 * key of the collection URL (`/@{handle}`). What is typed is slugged the
 * same way wherever it goes: into the object, into the "is it taken" answer,
 * and so into the address.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();

	$slug = ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id'];
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'fan', 'type' => 'object', 'properties' => [
		'id'     => $slug,
		'name'   => ['type' => 'string', 'field' => 'text'],
		'handle' => $slug + ['unique' => true],
	], 'required' => ['id', 'name'], 'index' => ['id', 'name', 'handle']]);
	$this->c->get(CollectionSaver::class)->saveCollection([
		'id' => 'fans', 'name' => 'Fans', 'schema' => 'fan', 'url' => '/@{handle}', 'prettyUrl' => true,
	]);

	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'loose', 'type' => 'object', 'properties' => ['id' => $slug, 'name' => ['type' => 'string', 'field' => 'text']]]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'loose', 'name' => 'Loose', 'schema' => 'loose']);

	$this->save      = fn (array $fan) => $this->c->get(ObjectSaver::class)->saveObject('fans', $fan);
	$this->saveLoose = fn (array $object) => $this->c->get(ObjectSaver::class)->saveObject('loose', $object);
	$this->handle = fn (string $id) => $this->c->get(ObjectFetcher::class)->fetchObject('fans', $id)->toArray()['handle'] ?? null;
	$this->taken  = fn (string $value, string $except = '') => json_decode((string)get(
		'/api/collections/fans/unique/handle?' . http_build_query(['value' => $value] + ($except === '' ? [] : ['except' => $except])),
	)->getBody(), true)['taken'] ?? null;

	signInAs($this->app, 'admin-user-test-com', 'auth');
});

it('saves the slug of what was sent', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'Joe Smith']);

	expect(($this->handle)('f1'))->toBe('joe-smith');
});

it('may be left empty, by any number of objects', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => '']);
	($this->save)(['id' => 'f2', 'name' => 'Ann']);

	expect(($this->handle)('f1'))->toBe('')
		->and(($this->handle)('f2'))->toBe('');
});

it('can be changed and emptied on an object that exists', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'joe']);
	$update = $this->c->get(ObjectUpdater::class);

	$update->updateObject('fans', 'f1', ['id' => 'f1', 'name' => 'Joe', 'handle' => 'Joe W']);
	expect(($this->handle)('f1'))->toBe('joe-w');

	$update->updateObject('fans', 'f1', ['id' => 'f1', 'name' => 'Joe', 'handle' => '']);
	expect(($this->handle)('f1'))->toBe('');
});

it('still refuses an object, a collection and a schema with no id', function (): void {
	// The slug type now allows an empty value, as every other text type
	// does. An id is not optional anywhere.
	expect(fn () => ($this->save)(['id' => '', 'name' => 'Nobody']))->toThrow(Exception::class)
		// An id with nothing in it that a slug keeps, on a schema that does not list `id` as required.
		->and(fn () => ($this->saveLoose)(['id' => '!!!', 'name' => 'Nobody']))->toThrow(UnexpectedValueException::class, 'no characters an ID can hold')
		->and(fn () => $this->c->get(CollectionSaver::class)->saveCollection(['id' => '', 'name' => 'None', 'schema' => 'fan']))->toThrow(Exception::class)
		->and(fn () => $this->c->get(SchemaSaver::class)->saveSchema(['id' => '', 'type' => 'object', 'properties' => ['id' => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id']]]))->toThrow(Exception::class);
});

it('still refuses a slug with a space in it that reaches validation', function (): void {
	// Saved values are slugged first, so this is the type's own rule.
	$validator = $this->c->get(SchemaValidator::class);

	expect(fn () => $validator->validateSchema(['id' => 'f9', 'name' => 'X', 'handle' => 'a b'], 'fan'))->toThrow(DomainException::class)
		->and($validator->validateSchema(['id' => 'f9', 'name' => 'X', 'handle' => ''], 'fan'))->toBeTrue();
});

it('is unique by its slug', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'joe-smith']);

	expect(fn () => ($this->save)(['id' => 'f2', 'name' => 'Other Joe', 'handle' => 'Joe Smith']))->toThrow(Exception::class);
});

it('answers "is it taken" for the slug of what was typed', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'joe-smith']);

	expect(($this->taken)('joe-smith'))->toBeTrue()
		->and(($this->taken)('Joe Smith'))->toBeTrue()
		->and(($this->taken)('JOE  SMITH!'))->toBeTrue()
		->and(($this->taken)('joe'))->toBeFalse()
		->and(($this->taken)(''))->toBeFalse()
		->and(($this->taken)('Joe Smith', 'f1'))->toBeFalse();
});

it('is the key of the collection address, as it was slugged', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'Joe Smith']);
	($this->save)(['id' => 'f2', 'name' => 'Guest']);
	$fans   = $this->c->get(CollectionFetcher::class)->fetchCollection('fans');
	$urls   = $this->c->get(ObjectUrlBuilder::class);
	$object = fn (string $id) => $this->c->get(ObjectFetcher::class)->fetchObject('fans', $id)->toArray();

	expect($urls->keyOf($fans))->toBe('handle')
		->and($urls->buildUrl($fans, $object('f1')))->toBe('/@joe-smith')
		->and($urls->buildUrl($fans, $object('f2')))->toBe('')
		->and($this->c->get(PageRouter::class)->match('/@joe-smith')?->pageData['id'] ?? null)->toBe('f1')
		->and($this->c->get(PageRouter::class)->match('/@Joe%20Smith'))->toBeNull();
});

it('gets the live check in its form, and stays editable on an object that exists', function (): void {
	($this->save)(['id' => 'f1', 'name' => 'Joe', 'handle' => 'joe']);

	$form = $this->c->get(TotalFormFactory::class)->builder('fans', ['id' => 'f1']);
	$form->addField('handle');
	$html = html_entity_decode($form->build());

	expect($html)->toContain('"uniqueCheck":true')
		->and($html)->toContain('value="joe"');
	// Not required: the form may be saved with it empty.
	expect(preg_match('/<input[^>]*name="handle"[^>]*>/', $html, $input))->toBe(1)
		->and($input[0])->not->toContain('required')
		->and($input[0])->not->toContain('disabled')
		->and($input[0])->not->toContain('readonly');
});
