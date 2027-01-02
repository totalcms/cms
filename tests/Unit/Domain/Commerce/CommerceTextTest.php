<?php

declare(strict_types=1);

use TotalCMS\Domain\Commerce\Exception\CommerceException;

/*
 * The store's own words come from the translation catalogs, under
 * `commerce.`. Three things can leave a reader looking at a raw key or at
 * English in a German store, and none of them shows in a test that renders
 * one page in English:
 *
 *   - a template or a class names a key the catalog does not have;
 *   - a refusal's English, which stays in CommerceException for the logs,
 *     drifts from the catalog's English a buyer reads;
 *   - a refusal gains a `{place}` its exception does not fill.
 */

/**
 * Every refusal CommerceException can make, as [text key => [exception, …]].
 * Each factory is called with each mix of its arguments, since a bool or a
 * zero picks another wording.
 *
 * @return array<string,list<CommerceException>>
 */
function commerceRefusals(): array
{
	$found = [];
	foreach (new ReflectionClass(CommerceException::class)->getMethods(ReflectionMethod::IS_STATIC) as $factory) {
		if (!$factory->isPublic()) {
			continue;
		}
		$calls = [[]];
		foreach ($factory->getParameters() as $at => $parameter) {
			$values = match ((string)$parameter->getType()) {
				'int'   => [0, 1, 918270 + $at],
				'bool'  => [true, false],
				default => ['ZZ' . $parameter->getName()],
			};
			$next = [];
			foreach ($calls as $call) {
				foreach ($values as $value) {
					$next[] = [...$call, $value];
				}
			}
			$calls = $next;
		}
		foreach ($calls as $arguments) {
			$refusal = $factory->invoke(null, ...$arguments);
			if ($refusal instanceof CommerceException && $refusal->textKey !== '') {
				$found[$refusal->textKey][] = $refusal;
			}
		}
	}

	return $found;
}

/** @return array<string,string> the admin catalog of $locale */
function commerceCatalog(string $locale): array
{
	return require dirname(__DIR__, 4) . '/resources/translations/admin.' . $locale . '.php';
}

it('fills the places of a text and reads it in the language asked for', function (): void {
	expect(commerceText()->say('label.order_number', ['number' => 'A-1042']))->toBe('Order A-1042')
		->and(commerceText()->say('admin.downloaded', ['count' => 2, 'max' => 5]))->toBe('Downloaded 2 of 5 times')
		->and(commerceText('de_DE')->say('label.total'))->not->toBe('Total')
		->and(commerceText('de_DE')->say('cart.empty'))->not->toBe(commerceText()->say('cart.empty'));
});

it('gives null for a text no catalog has, so a status added later is shown as stored', function (): void {
	expect(commerceText()->find('payment_status.paid'))->toBe('Paid')
		->and(commerceText()->find('payment_status.on_the_moon'))->toBeNull();
});

it('reads every refusal a buyer can meet from the catalog, word for word what the exception says in English', function (): void {
	$text     = commerceText();
	$refusals = commerceRefusals();

	expect(count($refusals))->toBeGreaterThan(40);

	foreach ($refusals as $key => $made) {
		expect($text->find('refusal.' . $key))->not->toBeNull('no catalog text for the refusal ' . $key);
		foreach ($made as $refusal) {
			expect($text->refusal($refusal))->toBe($refusal->getMessage(), 'the refusal ' . $key);
		}
	}
});

it('has no refusal text without the refusal that says it', function (): void {
	$known = array_keys(commerceRefusals());
	$keys  = array_filter(array_keys(commerceCatalog('en_US')), static fn (string $key): bool => str_starts_with($key, 'commerce.refusal.'));

	expect(array_values(array_diff(array_map(static fn (string $key): string => substr($key, 17), $keys), $known)))->toBe([]);
});

it('gives a refusal that carries its own words as written', function (): void {
	$own = CommerceException::checkoutInvalid('We do not ship to that island.');

	expect($own->textKey)->toBe('')
		->and(commerceText('de_DE')->refusal($own))->toBe('We do not ship to that island.');
});

it('tells a German buyer why in German, with the same numbers', function (): void {
	$refusal = CommerceException::qtyInvalid(99);
	$german  = commerceText('de_DE')->refusal($refusal);

	expect($german)->not->toBe($refusal->getMessage())
		->and($german)->toContain('99')
		->and($german)->not->toContain('{');
});

it('has, in the English catalog, every text a template or a class asks for by name', function (): void {
	$root    = dirname(__DIR__, 4);
	$catalog = commerceCatalog('en_US');
	$missing = [];

	$templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/resources/templates', FilesystemIterator::SKIP_DOTS));
	foreach ($templates as $file) {
		if ($file->getExtension() !== 'twig') {
			continue;
		}
		// A key that ends in a dot is the start of one built from a value: checked below.
		preg_match_all("/'(commerce\\.[a-z_.]+[a-z_])'(?!\\s*~)/", (string)file_get_contents($file->getPathname()), $names);
		foreach ($names[1] as $name) {
			if (!isset($catalog[$name])) {
				$missing[] = $name . ' in ' . $file->getFilename();
			}
		}
	}

	// The emails the store ships ask for their words the same way.
	$mailers = glob($root . '/resources/commerce/mailers/*.json') ?: [];
	expect(count($mailers))->toBeGreaterThan(3);
	foreach ($mailers as $file) {
		preg_match_all("/'(commerce\\.[a-z_.]+[a-z_])'(?!\\s*~)/", (string)file_get_contents($file), $names);
		expect(count($names[1]))->toBeGreaterThan(5, basename($file) . ' takes its words from the catalog');
		foreach ($names[1] as $name) {
			if (!isset($catalog[$name])) {
				$missing[] = $name . ' in ' . basename($file);
			}
		}
	}

	$classes = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
	foreach ($classes as $file) {
		$source = (string)file_get_contents($file->getPathname());
		if (!str_contains($source, 'CommerceText')) {
			continue;
		}
		preg_match_all("/(?:->say|->find)\\(\\s*'([a-z_.]+[a-z_])'\\s*[,)]/", $source, $names);
		preg_match_all("/'((?:notice|cart|checkout|label|ledger)\\.[a-z_]+)'/", $source, $returned);
		foreach (array_unique([...$names[1], ...$returned[1]]) as $name) {
			if (!isset($catalog['commerce.' . $name])) {
				$missing[] = $name . ' in ' . $file->getFilename();
			}
		}
	}

	expect($missing)->toBe([]);
});

it('has a text for every status, reason and billing interval the store knows', function (): void {
	$catalog = commerceCatalog('en_US');
	$wanted  = [];
	foreach (['day', 'week', 'month', 'year'] as $unit) {
		$wanted[] = 'interval.' . $unit;
		$wanted[] = 'interval.' . $unit . '_many';
	}
	foreach (['pending', 'trialing', 'active', 'past_due', 'paused', 'canceled'] as $status) {
		$wanted[] = 'subscription_status.' . $status;
	}
	foreach (['total', 'total_before_tax', 'due_today', 'due_today_before_tax'] as $row) {
		$wanted[] = 'checkout.' . $row;
	}
	foreach (['handled', 'handled_by', 'handled_on', 'handled_by_on'] as $line) {
		$wanted[] = 'admin.' . $line;
	}
	foreach (['low', 'low_one', 'low_none', 'low_none_one'] as $note) {
		$wanted[] = 'dashboard.' . $note;
	}

	expect(array_values(array_filter($wanted, static fn (string $key): bool => !isset($catalog['commerce.' . $key]))))->toBe([]);
});

it('keeps every place and every tag of a text in each language', function (string $locale): void {
	$english = commerceCatalog('en_US');
	$theirs  = commerceCatalog($locale);
	$parts   = static function (string $text): array {
		preg_match_all('/\{\/?[a-z]+\}|<\/?[a-z]+>/', $text, $found);
		sort($found[0]);

		return $found[0];
	};

	$wrong = [];
	foreach ($english as $key => $text) {
		if (str_starts_with($key, 'commerce.') && $parts($theirs[$key] ?? '') !== $parts($text)) {
			$wrong[] = $key;
		}
	}

	expect($wrong)->toBe([]);
})->with(['en_GB', 'de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL']);

it('leaves no store text in English in another language, bar the words both share', function (string $locale): void {
	$english = commerceCatalog('en_US');
	$theirs  = commerceCatalog($locale);
	$same    = 0;
	$all     = 0;
	foreach ($english as $key => $text) {
		if (!str_starts_with($key, 'commerce.')) {
			continue;
		}
		++$all;
		if (($theirs[$key] ?? $text) === $text) {
			++$same;
		}
	}

	// "Total", "Status", "SKU {sku}", "{list} …": a handful are the same word.
	expect($all)->toBeGreaterThan(400)
		->and($same)->toBeLessThan(25);
})->with(['de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL']);
