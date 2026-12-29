<?php

declare(strict_types=1);

use TotalCMS\Domain\Admin\TotalFormFactory;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Locale\PostalAddress;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Schema\Service\SchemaFetcher;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Twig\Service\TwigEngine;

/*
 * `postal-address` is the address core ships for any schema to use: as a
 * card (a field with its schemaref) or through inheritFrom. Site SEO keeps
 * the organization's address in one, and `addressLines` prints one.
 */

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
});

const PORTLAND = ['line1' => '12 Mill Lane', 'line2' => 'Suite 4', 'city' => 'Portland', 'region' => 'OR', 'postalCode' => '97201', 'country' => 'US'];

it('ships with the postal parts and nothing that names a person', function (): void {
	$properties = $this->c->get(SchemaFetcher::class)->fetchSchema('postal-address')->properties;

	expect(array_keys($properties))->toBe(['id', ...PostalAddress::PARTS])
		->and($properties['country']['settings']['propertyOptions'])->toBe('countries');
});

it('writes an address as the lines of a letter', function (): void {
	expect(PostalAddress::lines(PORTLAND))->toBe(['12 Mill Lane', 'Suite 4', 'Portland, OR 97201', 'United States'])
		->and(PostalAddress::lines(PORTLAND, 'de'))->toBe(['12 Mill Lane', 'Suite 4', 'Portland, OR 97201', 'Vereinigte Staaten'])
		// The comma stands between a city and its region only.
		->and(PostalAddress::lines(['city' => 'Lisbon', 'postalCode' => '1100-148', 'country' => 'pt']))->toBe(['Lisbon 1100-148', 'Portugal'])
		// A country that was typed, not chosen, prints as typed.
		->and(PostalAddress::lines(['line1' => " 1  Main St\n", 'country' => 'Deutschland']))->toBe(['1 Main St', 'Deutschland'])
		// The fields of a card that are not part of an address are ignored: an order's address has a name and a phone.
		->and(PostalAddress::lines(['id' => 'address', 'name' => 'Ada', 'phone' => '555', 'line1' => '1 Main St']))->toBe(['1 Main St'])
		->and(PostalAddress::lines([]))->toBe([])
		->and(PostalAddress::lines(null))->toBe([])
		->and(PostalAddress::lines('12 Mill Lane'))->toBe([]);
});

it('prints an address in a template with the addressLines filter', function (): void {
	$twig = $this->c->get(TwigEngine::class);

	expect($twig->renderString('{% for line in address|addressLines %}{{ line|e }}<br>{% endfor %}', ['address' => ['line1' => '5 <b>Oak</b> St', 'city' => 'Bend', 'country' => 'US']]))
		->toBe('5 &lt;b&gt;Oak&lt;/b&gt; St<br>Bend<br>United States<br>')
		->and($twig->renderString('{{ address|addressLines("fr")|join(" / ") }}', ['address' => PORTLAND]))->toBe('12 Mill Lane / Suite 4 / Portland, OR 97201 / États-Unis')
		->and($twig->renderString('[{{ nothing|addressLines|join(",") }}]', ['nothing' => null]))->toBe('[]');
});

it('is a card on any schema that points at it', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'venue', 'type' => 'object', 'properties' => [
		'id'       => ['$ref' => 'https://www.totalcms.co/schemas/properties/slug.json', 'field' => 'id', 'label' => 'ID', 'help' => 'The id.'],
		'location' => ['$ref' => 'https://www.totalcms.co/schemas/properties/card.json', 'field' => 'card', 'label' => 'Location', 'help' => 'Where it is.', 'schemaref' => 'https://www.totalcms.co/schemas/postal-address.json'],
		'billing'  => ['$ref' => 'https://www.totalcms.co/schemas/properties/card.json', 'field' => 'card', 'label' => 'Billing', 'help' => 'Where the bill goes.', 'schemaref' => 'https://www.totalcms.co/schemas/postal-address.json'],
	]]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'venues', 'name' => 'Venues', 'schema' => 'venue']);
	$this->c->get(ObjectSaver::class)->saveObject('venues', ['id' => 'hall', 'location' => PORTLAND, 'billing' => ['city' => 'Bend']]);

	$venue = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('venues', 'hall')->toArray();

	// Two addresses on one object, each under its own key.
	expect(PostalAddress::lines($venue['location']))->toBe(['12 Mill Lane', 'Suite 4', 'Portland, OR 97201', 'United States'])
		->and(PostalAddress::lines($venue['billing']))->toBe(['Bend']);
});

it('puts its six fields on a schema that inherits it', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema(['id' => 'office', 'type' => 'object', 'inheritFrom' => ['postal-address'], 'properties' => [
		'title' => ['type' => 'string', 'field' => 'text', 'label' => 'Title', 'help' => 'The name of the office.'],
	]]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'offices', 'name' => 'Offices', 'schema' => 'office']);
	$this->c->get(ObjectSaver::class)->saveObject('offices', ['id' => 'pdx', 'title' => 'Portland Office'] + PORTLAND);

	$office = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('offices', 'pdx')->toArray();

	expect(array_keys($this->c->get(SchemaFetcher::class)->fetchSchema('office')->properties))->toContain('title', ...PostalAddress::PARTS)
		// The whole object goes to the filter: its other fields are not part of the address.
		->and(PostalAddress::lines($office))->toBe(['12 Mill Lane', 'Suite 4', 'Portland, OR 97201', 'United States']);
});

it('holds the organization address of Site SEO, with a country to pick', function (): void {
	$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('seo-site');
	$this->c->get(ObjectSaver::class)->saveObject('seo-site', ['id' => 'seo-site', 'siteName' => 'Larkspur', 'address' => PORTLAND]);

	expect($this->c->get(SeoSettingsLoader::class)->load()->address)->toBe(PORTLAND);

	$html = $this->c->get(TotalFormFactory::class)->builder('seo-site', ['id' => 'seo-site'])->field('address');

	expect($html)->toContain('value="12 Mill Lane"', 'value="Suite 4"', 'Address Line 2', 'State or Region', 'Postal Code')
		->and($html)->toMatch('~<option value="US"[^>]*selected[^>]*>United States</option>~')
		->and(substr_count($html, '<option value="'))->toBeGreaterThan(240);
});
