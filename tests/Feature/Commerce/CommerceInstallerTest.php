<?php

declare(strict_types=1);

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use TotalCMS\CLI\Command\Commerce\CommerceInstallCommand;
use TotalCMS\Domain\Cache\CacheManager;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Store\Data\InstallReport;
use TotalCMS\Domain\Commerce\Store\Service\CommerceGate;
use TotalCMS\Domain\Commerce\Store\Service\CommerceInstaller;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Commerce\Store\Service\LicenseCommerceGate;
use TotalCMS\Domain\License\Service\EditionFeatureService;
use TotalCMS\Domain\License\Service\Entitlements;
use TotalCMS\Domain\License\Service\LicenseEntitlementSource;
use TotalCMS\Domain\License\Service\LicenseStatus;
use TotalCMS\Domain\Mailer\Service\EmailSender;
use TotalCMS\Domain\Mailer\Service\EmailService;
use TotalCMS\Domain\Mailer\Service\MailerFetcher;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Schema\Service\SchemaSaver;
use TotalCMS\Domain\Settings\Services\SettingsFetcher;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;
use TotalCMS\Support\HttpClientInterface;
use TotalCMS\Support\OperationResult;
use TotalCMS\TotalCMS;

/*
 * `tcms commerce:install` gives a site the collections Commerce stores its
 * records in and the two emails it sends. It can be run any number of times,
 * and it never changes something that is already there.
 */

const COMMERCE_COLLECTIONS = [
	'products'      => 'commerce-product',
	'orders'        => 'commerce-order',
	'transactions'  => 'commerce-transaction',
	'carts'         => 'commerce-cart',
	'subscriptions' => 'commerce-subscription',
	'discounts'     => 'commerce-discount',
];

const COMMERCE_MAILERS = ['mailer/commerce-receipt', 'mailer/commerce-payment-failed', 'mailer/commerce-account', 'mailer/commerce-refund'];

beforeEach(function (): void {
	recursiveDelete(cmsDataDir());
	restoreFixtures();
	$this->setUpApp(bootstrap());
	$this->c = $this->app->getContainer();
});

function commerceInstall(): InstallReport
{
	return test()->c->get(CommerceInstaller::class)->install();
}

test('a fresh install creates the six collections, each on its commerce schema', function (): void {
	$report = commerceInstall();

	expect($report->errors)->toBe([])
		->and($report->existing)->toBe([])
		->and($report->created)->toBe([...array_keys(COMMERCE_COLLECTIONS), ...COMMERCE_MAILERS])
		->and($report->ok())->toBeTrue();

	foreach (COMMERCE_COLLECTIONS as $id => $schema) {
		$collection = $this->c->get(CollectionFetcher::class)->fetchCollection($id);

		expect($collection)->not->toBeNull("{$id} was not created")
			->and($collection->schema)->toBe($schema)
			->and($collection->category)->toBe('Commerce');
	}
});

test('nothing the engine writes, and no discount code, is open to the public', function (string $id): void {
	commerceInstall();

	expect($this->c->get(CollectionFetcher::class)->fetchCollection($id)->publicOperations)->toBe([]);
})->with(['orders', 'transactions', 'carts', 'subscriptions', 'discounts']);

test('a product\'s files are closed to the public from the start: the products collection has a file access group', function (): void {
	commerceInstall();

	expect($this->c->get(CollectionFetcher::class)->fetchCollection('products')->groups)->toBe(['admin'])
		// The rest hold no files to protect.
		->and($this->c->get(CollectionFetcher::class)->fetchCollection('orders')->groups)->toBe([]);
});

test('the collections are labelled for the people who use them', function (): void {
	commerceInstall();
	$name = fn (string $id): string => $this->c->get(CollectionFetcher::class)->fetchCollection($id)->name;

	expect($name('products'))->toBe('Products')
		->and($name('orders'))->toBe('Orders')
		->and($name('transactions'))->toBe('Transactions')
		->and($name('carts'))->toBe('Carts')
		->and($name('subscriptions'))->toBe('Subscriptions')
		->and($name('discounts'))->toBe('Discount codes');
});

test('the store\'s record collections are created in the sqlite format', function (string $role): void {
	commerceInstall();

	$collection = $this->c->get(CollectionFetcher::class)->fetchCollection($role);

	expect($collection->format)->toBe('sqlite')->and($collection->isSqlite())->toBeTrue();
})->with(['orders', 'transactions', 'carts', 'subscriptions']);

test('products and discounts, which the merchant edits, are created as json', function (string $role): void {
	commerceInstall();

	expect($this->c->get(CollectionFetcher::class)->fetchCollection($role)->format)->toBe('json');
})->with(['products', 'discounts']);

test('a fresh install has nothing to say about formats', function (): void {
	expect(commerceInstall()->notes)->toBe([]);
});

test('an existing json orders collection is left as it is, with a note on how to convert it', function (): void {
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'orders', 'name' => 'Orders', 'schema' => 'commerce-order']);

	$report = commerceInstall();

	expect($report->errors)->toBe([])->and($report->existing)->toContain('orders');
	expect($this->c->get(CollectionFetcher::class)->fetchCollection('orders')->format)->toBe('json');
	expect($report->notes)->toBe(['Collection "orders" keeps its records as json files. To move them into SQLite: tcms collection:convert orders --to=sqlite']);
	expect($report->toArray()['notes'])->toBe($report->notes);
});

test('an existing json products collection gets no such note: products stay json', function (): void {
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'products', 'name' => 'Products', 'schema' => 'commerce-product']);

	expect(commerceInstall()->notes)->toBe([]);
});

test('a second run creates nothing and reports everything as already there', function (): void {
	commerceInstall();
	$report = commerceInstall();

	expect($report->created)->toBe([])
		->and($report->errors)->toBe([])
		->and($report->existing)->toBe([...array_keys(COMMERCE_COLLECTIONS), ...COMMERCE_MAILERS]);
});

test('a collection of that name on another schema is refused and left alone', function (): void {
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'orders', 'name' => 'Work Orders', 'schema' => 'blog']);

	$report = commerceInstall();
	$orders = $this->c->get(CollectionFetcher::class)->fetchCollection('orders');

	expect($report->errors)->toBe(['Collection "orders" exists with schema "blog"; set commerce.collections.orders to another id.'])
		->and($report->ok())->toBeFalse()
		->and($report->created)->not->toContain('orders')
		->and($orders->schema)->toBe('blog')
		->and($orders->name)->toBe('Work Orders')
		// The rest of the install still happens: one clash does not strand the others.
		->and($report->created)->toContain('products', 'transactions', 'carts', 'subscriptions', 'discounts');
});

test('a products collection on a store\'s own product schema is accepted and left as it is', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'          => 'book',
		'type'        => 'object',
		'inheritFrom' => ['commerce-product-base', 'commerce-product-digital'],
		'properties'  => ['author' => ['type' => 'string', 'field' => 'text', 'label' => 'Author', 'help' => 'Who wrote it.']],
	]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'books', 'name' => 'Books', 'schema' => 'book', 'groups' => ['staff']]);
	$config           = $this->c->get(Config::class);
	$config->commerce = ['collections' => ['products' => 'books'] + $config->commerce['collections']] + $config->commerce;

	$report = commerceInstall();
	$books  = $this->c->get(CollectionFetcher::class)->fetchCollection('books');

	expect($report->errors)->toBe([])
		->and($report->existing)->toContain('books')
		->and($report->created)->not->toContain('books', 'products')
		->and($books->schema)->toBe('book')
		->and($books->name)->toBe('Books')
		// An existing collection's File Access Groups are the owner's.
		->and($books->groups)->toBe(['staff']);
});

test('a products collection on an unrelated schema is still refused', function (): void {
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'books', 'name' => 'Books', 'schema' => 'blog']);
	$config           = $this->c->get(Config::class);
	$config->commerce = ['collections' => ['products' => 'books'] + $config->commerce['collections']] + $config->commerce;

	expect(commerceInstall()->errors)->toBe(['Collection "books" exists with schema "blog"; set commerce.collections.products to another id.']);
});

test('only products accepts a schema that inherits: other roles want their own schema exactly', function (): void {
	$this->c->get(SchemaSaver::class)->saveSchema([
		'id'          => 'my-orders',
		'type'        => 'object',
		'inheritFrom' => ['commerce-order'],
		'properties'  => [],
	]);
	$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'orders', 'name' => 'Orders', 'schema' => 'my-orders']);

	expect(commerceInstall()->errors)->toBe(['Collection "orders" exists with schema "my-orders"; set commerce.collections.orders to another id.']);
});

test('collection ids come from the settings', function (): void {
	$config           = $this->c->get(Config::class);
	$config->commerce = ['collections' => ['orders' => 'shop-orders'] + $config->commerce['collections']] + $config->commerce;

	$report = commerceInstall();

	expect($report->created)->toContain('shop-orders')
		->and($report->created)->not->toContain('orders')
		->and($this->c->get(CollectionFetcher::class)->fetchCollection('shop-orders')->schema)->toBe('commerce-order')
		->and($this->c->get(CollectionFetcher::class)->collectionExists('orders'))->toBeFalse();
});

test('the receipt email is installed, addressed to the buyer', function (): void {
	commerceInstall();
	$mailer = $this->c->get(MailerFetcher::class)->fetchMailer('commerce-receipt')->toArray();

	// The words are Total CMS's own text, so the buyer reads them in the language of the order.
	expect($mailer['subject'])->toBe("{{ t('commerce.mail.receipt.subject', {number: data.number, store: cms.commerce.storeName()}) }}")
		->and($mailer['fromName'])->toBe('{{ cms.commerce.storeName() }}')
		// Left empty for the owner to fill in under Mailer, as on any other email.
		->and($mailer['replyTo'] ?? '')->toBe('')
		->and($mailer['to'])->toBe('{{ data.email }}')
		->and($mailer['bodyHtml'])->toContain('|money(data.currency)', 'cms.commerce.downloads(data)', "data.kind == 'renewal'", 'data.discountCode')
		->and($mailer['bodyText'])->toContain('|money(data.currency)');

	// Each body is a fragment: it goes in the site's email layout. A mailer
	// template with no layout stored is sent as written, so the file says it.
	foreach (['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund'] as $id) {
		expect($this->c->get(MailerFetcher::class)->fetchMailer($id)->layout)->toBe('default', $id);
	}
});

// The mailer hands a template its record as `data`. A receipt that looked for
// the order under any other name was addressed to nobody, and failed to send.
test('a receipt sent through the mailer is addressed to the buyer and shows the order', function (): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);
	$config           = $this->c->get(Config::class);
	$config->siteName = 'Larkspur & Co';

	$result = $this->c->get(EmailService::class)->sendEmail('commerce-receipt', [
		'id'            => 'order-1',
		'number'        => 1001,
		'kind'          => 'checkout',
		'email'         => 'buyer@example.com',
		'currency'      => 'USD',
		'lines'         => ['l1' => ['title' => 'Kiambu <AA>', 'qty' => 2, 'lineTotal' => 4400]],
		'subtotal'      => 4400,
		'discountCode'  => 'WELCOME10',
		'discountTotal' => 440,
		'shippingTotal' => 500,
		'taxTotal'      => 0,
		'grandTotal'    => 4460,
		'paidAt'        => '2026-11-23T11:51:27-08:00',
	]);

	expect($result->success)->toBeTrue()
		->and($sent)->toHaveCount(1)
		->and($sent[0]['to'])->toBe('buyer@example.com')
		->and($sent[0]['subject'])->toBe('Your order 1001 from Larkspur & Co')
		// The receipt comes from the site's name. Who a reply goes to is the
		// template's own Reply-To, empty until the owner sets it.
		->and($sent[0]['fromName'])->toBe('Larkspur & Co')
		->and($sent[0]['replyTo'])->toBe('')
		->and($sent[0]['bodyHtml'])->toContain('Larkspur &amp; Co has received your payment', 'dated November 23, 2026', 'reply to this email')
		->not->toContain('mailto:')
		->and($sent[0]['bodyText'])->toContain('Larkspur & Co has received your payment', 'dated November 23, 2026', 'reply to this email')
		->and($sent[0]['bodyHtml'])->toContain('Thank you for your order', '$44.00', 'Discount (WELCOME10)', '-$4.40', '$5.00', '$44.60')
		// The mailer writes the HTML back out through libxml, and which way the
		// multiplication sign comes out depends on its version: `&times;` from
		// 2.9, the character itself from newer ones. A mail reader shows the same.
		->toMatch('/Kiambu &lt;AA&gt; (?:&times;|×) 2/u')
		->not->toContain('{{', '{%', 'Tax', 'Your downloads')
		->and($sent[0]['bodyText'])->toContain('Kiambu <AA> x 2: $44.00', 'Total: $44.60')
		->not->toContain('{{', '{%');
});

// The emails take their words from Total CMS's own text, so a buyer reads
// them in the language of the order: the job that sends one names it
// (BulkEmailJob), which is what inLocale() stands for here.
test('each email is written in the language it is sent in', function (string $id, array $data, string $locale): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);
	$this->c->get(Config::class)->siteName = 'Larkspur & Co';
	$translator = $this->c->get(TranslationService::class);
	$send       = fn (): OperationResult => $this->c->get(EmailService::class)->sendEmail($id, ['id' => 'order-1', 'number' => 1001, 'email' => 'buyer@example.com', 'currency' => 'USD'] + $data);

	expect($send()->success)->toBeTrue()
		->and($translator->inLocale($locale, $send)->success)->toBeTrue()
		// The language is put back once the mail has gone.
		->and($translator->getLocale())->toBe('en_US');

	[$english, $theirs] = $sent;
	// The layout has put the preheader in the HTML body by now.
	foreach (['subject', 'bodyHtml', 'bodyText'] as $part) {
		// A text the catalog lacks comes back as its own name, and a place nothing filled as {name}.
		expect($theirs[$part])->not->toContain('commerce.mail.', 'commerce.label.', 'commerce.order.', '{{', '{%')
			->not->toMatch('/\{[a-z]+\}/')
			->not->toBe($english[$part], "{$id} {$part}");
	}
	expect($theirs['bodyHtml'])->toContain('Larkspur &amp; Co')->not->toContain('<AA>')
		->and($theirs['to'])->toBe('buyer@example.com');
})->with([
	'the receipt' => ['commerce-receipt', [
		'kind' => 'checkout', 'lines' => ['l1' => ['title' => 'Kiambu <AA>', 'qty' => 2, 'lineTotal' => 4400]], 'subtotal' => 4400, 'discountCode' => 'WELCOME10',
		'discountTotal' => 440, 'shippingTotal' => 500, 'taxTotal' => 300, 'grandTotal' => 4760, 'paidAt' => '2026-11-23T11:51:27-08:00',
	]],
	'a renewal\'s receipt' => ['commerce-receipt', ['kind' => 'renewal', 'lines' => ['l1' => ['title' => 'Club <AA>', 'qty' => 1, 'lineTotal' => 900]], 'subtotal' => 900, 'grandTotal' => 900]],
	'a refund in part'     => ['commerce-refund', ['grandTotal' => 4460, 'refundedTotal' => 1000, 'paymentStatus' => 'partially_refunded']],
	'a refund in full'     => ['commerce-refund', ['grandTotal' => 4460, 'refundedTotal' => 4460, 'paymentStatus' => 'refunded']],
	'the new account'      => ['commerce-account', []],
	'the failed payment'   => ['commerce-payment-failed', ['lines' => ['l1' => ['title' => 'Club <AA>', 'qty' => 1]], 'recurringTotal' => 900]],
])->with(['de_DE', 'es_ES', 'it_IT', 'nl_NL', 'pl_PL']);

test('a German buyer reads the receipt in German, with the date written the German way', function (): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);
	$this->c->get(Config::class)->siteName = 'Larkspur';

	$this->c->get(TranslationService::class)->inLocale('de_DE', fn (): OperationResult => $this->c->get(EmailService::class)->sendEmail('commerce-receipt', [
		'id' => 'order-1', 'number' => 1001, 'kind' => 'checkout', 'email' => 'kaeufer@example.com', 'currency' => 'EUR', 'lines' => ['l1' => ['title' => 'Becher', 'qty' => 1, 'lineTotal' => 1200]],
		'subtotal' => 1200, 'shippingTotal' => 500, 'grandTotal' => 1700, 'paidAt' => '2026-11-23T11:51:27-08:00',
	]));

	expect($sent[0]['subject'])->toBe('Ihre Bestellung 1001 bei Larkspur')
		->and($sent[0]['bodyHtml'])->toContain('Vielen Dank für Ihre Bestellung. Hier ist Ihr Beleg.', 'Vielen Dank für Ihre Bestellung</h1>', 'Larkspur hat Ihre Zahlung erhalten.', 'Bestellung <strong>1001</strong> vom 23. November 2026.', 'Zwischensumme', 'Versand', 'Gesamt')
		->and($sent[0]['bodyText'])->toContain('Dies ist Ihr Beleg für die Bestellung 1001 vom 23. November 2026.', 'Zwischensumme: ', 'Gesamt: ');
});

test('the refund email says how much has gone back, and whether that is all of it', function (int $refunded, string $status, array $says, string $not): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);
	$this->c->get(Config::class)->siteName = 'Larkspur & Co';

	$result = $this->c->get(EmailService::class)->sendEmail('commerce-refund', [
		'id'            => 'order-1',
		'number'        => 1001,
		'email'         => 'buyer@example.com',
		'currency'      => 'USD',
		'grandTotal'    => 4460,
		'refundedTotal' => $refunded,
		'paymentStatus' => $status,
	]);

	expect($result->success)->toBeTrue()
		->and($sent[0]['to'])->toBe('buyer@example.com')
		->and($sent[0]['subject'])->toBe('Your refund for order 1001 from Larkspur & Co')
		->and($sent[0]['bodyHtml'])->toContain('Your refund</h1>', 'Larkspur &amp; Co has refunded', '$44.60', ...$says)
		->not->toContain('{{', '{%', $not)
		->and($sent[0]['bodyText'])->toContain('Larkspur & Co has refunded', 'Order total: $44.60', $says[0])
		->not->toContain('{{', '{%');
})->with([
	'in part' => [1000, 'partially_refunded', ['Refunded so far', '$10.00', 'part of your order'], 'in full'],
	'in full' => [4460, 'refunded', ['Refunded', 'in full'], 'so far'],
]);

test('the failed payment email is installed, with the link to fix the payment', function (): void {
	commerceInstall();
	$mailer = $this->c->get(MailerFetcher::class)->fetchMailer('commerce-payment-failed')->toArray();

	expect($mailer['subject'])->toBe("{{ t('commerce.mail.payment_failed.subject', {title: (data.lines|first).title}) }}")
		->and($mailer['to'])->toBe('{{ data.email }}')
		->and($mailer['bodyHtml'])->toContain('cms.commerce.subscriptionUrl(data)')
		->and($mailer['bodyText'])->toContain('cms.commerce.subscriptionUrl(data)');
});

// The seller block at the foot of the receipt: the business name and the
// address when they are set. The tax ID is kept out of mail: a store that
// has to print it adds the line to its own copy of the template.
test('a receipt prints the business name and address, and never the tax ID', function (): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);
	$config           = $this->c->get(Config::class);
	$config->siteName = 'Larkspur';
	$order            = ['number' => 1003, 'email' => 'buyer@example.com', 'currency' => 'USD', 'lines' => [], 'grandTotal' => 0];

	// Nothing set: the footer under the receipt is the site's name. The
	// email layout prints it, so the HTML body has no sign-off of its own.
	$this->c->get(EmailService::class)->sendEmail('commerce-receipt', $order);

	expect($sent[0]['bodyHtml'])->toMatch('~<p class="small"[^>]*>\s*Larkspur<br>\s*</p>~')
		->and(rtrim($sent[0]['bodyText']))->toEndWith("reply to this email.\n\nLarkspur");

	$config->commerce = ['businessName' => 'Larkspur <Roastery> LLC', 'businessAddress' => "12 Mill Lane\nPortland, OR 97201\nUSA", 'businessTaxId' => 'VAT DE123456789'] + $config->commerce;
	$this->c->get(EmailService::class)->sendEmail('commerce-receipt', $order);

	expect($sent[1]['bodyHtml'])->toContain('Larkspur &lt;Roastery&gt; LLC · 12 Mill Lane · Portland, OR 97201 · USA')
		->not->toContain('DE123456789', '{{', '{%')
		// The store still goes by the site's name: in the subject, the sender and the opening line.
		->toContain('Larkspur has received your payment')
		->and($sent[1]['subject'])->toBe('Your order 1003 from Larkspur')
		->and($sent[1]['fromName'])->toBe('Larkspur')
		->and(rtrim($sent[1]['bodyText']))->toEndWith("Larkspur <Roastery> LLC\n12 Mill Lane\nPortland, OR 97201\nUSA")
		->and($sent[1]['bodyText'])->not->toContain('DE123456789', '{{', '{%');
});

// The body the refund email shipped with while its words were English sentences in the template.
const EARLIER_REFUND_BODY = <<<'TWIG'
	{#- Inky's components where Inky 2 builds the mail, and plain HTML where it does not. -#}
	{% set inky = inky|default(false) %}
	{% set store = cms.commerce.storeName() %}
	{% set full = data.paymentStatus == 'refunded' %}
	<h1>Your refund</h1>
	<p>{{ store|e }} has refunded {% if full %}your order <strong>{{ data.number|e }}</strong> in full{% else %}part of your order <strong>{{ data.number|e }}</strong>{% endif %}.</p>

	{% if inky %}<data-table>{% else %}<table class="details" width="100%" cellpadding="6" cellspacing="0">{% endif %}
		<tr>
			<td>Order total</td>
			<td align="right" class="text-right">{{ data.grandTotal|money(data.currency) }}</td>
		</tr>
		<tr class="total">
			<td><strong>{% if full %}Refunded{% else %}Refunded so far{% endif %}</strong></td>
			<td align="right" class="text-right"><strong>{{ data.refundedTotal|money(data.currency) }}</strong></td>
		</tr>
	{% if inky %}</data-table>{% else %}</table>{% endif %}

	<p class="small">The money goes back to the payment method you paid with. Your bank can take a few days to show it.</p>
	{% set orderUrl = cms.commerce.orderUrl(data) %}
	{% if orderUrl %}
	{% if inky %}
	<button href="{{ orderUrl|e('html_attr') }}">View your order</button>
	{% else %}
	<p><a class="button" href="{{ orderUrl|e('html_attr') }}">View your order</a></p>
	{% endif %}
	{% endif %}
	TWIG;

// The body the failed payment email shipped with before it was written for the email layout.
const EARLIER_FAILED_PAYMENT_BODY = "<h1>Your payment did not go through</h1>\n<p>We could not take the payment of {{ data.recurringTotal|money(data.currency) }} for {{ (data.lines|first).title|e }}.</p>\n<p>Please update your payment method to keep your subscription.</p>\n<p><a href=\"{{ cms.commerce.subscriptionUrl(data)|e('html_attr') }}\">Update your payment method</a></p>\n";

test('an email nobody edited gets the body this version ships', function (): void {
	commerceInstall();
	$earlier = EARLIER_FAILED_PAYMENT_BODY;
	$updater = $this->c->get(ObjectUpdater::class);
	$stored  = $this->c->get(ObjectFetcher::class)->fetchObject('mailer', 'commerce-payment-failed')->toArray();
	// Saved from a Windows browser, with a subject the operator changed: still the shipped body.
	$updater->updateObject('mailer', 'commerce-payment-failed', ['bodyHtml' => str_replace("\n", "\r\n", $earlier), 'subject' => 'Payment problem'] + $stored);

	$report = commerceInstall();
	$mailer = $this->c->get(MailerFetcher::class)->fetchMailer('commerce-payment-failed');

	expect($mailer->bodyHtml)->toContain('<a class="button"')
		->and($mailer->subject)->toBe('Payment problem')
		->and(implode(' ', $report->notes))->toContain('commerce-payment-failed', 'as this version ships it')
		->and($report->errors)->toBe([]);

	// Up to date now: a second run has nothing to say about it.
	expect(implode(' ', commerceInstall()->notes))->not->toContain('commerce-payment-failed');
});

// The body this version ships is a fragment written for the email layout. An
// email seeded before a template had a Layout has none stored, which is None.
test('an email nobody edited gets the layout with the body, and keeps one its owner chose', function (?string $had, string $has): void {
	commerceInstall();
	$file   = cmsDataDir() . 'mailer/commerce-payment-failed.json';
	$stored = json_decode((string)file_get_contents($file), true);
	$stored['bodyHtml'] = EARLIER_FAILED_PAYMENT_BODY;
	if ($had === null) {
		unset($stored['layout']);
	} else {
		$stored['layout'] = $had;
	}
	file_put_contents($file, json_encode($stored));
	$this->c->get(ObjectFetcher::class)->clearCollectionCache('mailer');

	commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer('commerce-payment-failed')->layout)->toBe($has);
})->with([
	'none stored'        => [null, 'default'],
	'the owner said None' => ['none', 'none'],
	'a named template'   => ['email/shop', 'email/shop'],
]);

// The preheader came after the emails did: an email nobody edited gets the
// one this version ships, and one its owner wrote is kept. The one an earlier
// version shipped was an English sentence, and gives way too.
test('an email nobody edited gets the preheader this version ships, where it has none or an earlier one', function (?string $had, string $has): void {
	commerceInstall();
	$file   = cmsDataDir() . 'mailer/commerce-receipt.json';
	$stored = json_decode((string)file_get_contents($file), true);
	if ($had === null) {
		unset($stored['preheader']);
	} else {
		$stored['preheader'] = $had;
	}
	file_put_contents($file, json_encode($stored));
	$this->c->get(ObjectFetcher::class)->clearCollectionCache('mailer');

	commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer('commerce-receipt')->preheader)->toBe($has);
})->with([
	'none stored'           => [null, "{{ t('commerce.mail.receipt.preheader') }}"],
	'an earlier version\'s' => ['Thank you for your order. Here is your receipt.', "{{ t('commerce.mail.receipt.preheader') }}"],
	'the owner\'s'          => ['Your coffee is on its way.', 'Your coffee is on its way.'],
]);

// Until 3.7's emails took their words from Total CMS's own text, the subject
// and the text body were English sentences. On a site that never edited the
// email they follow the HTML body; what its owner rewrote stays.
test('a subject and a text body still as an earlier version shipped them follow the HTML body', function (): void {
	commerceInstall();
	$file    = cmsDataDir() . 'mailer/commerce-refund.json';
	$shipped = json_decode((string)file_get_contents($file), true);
	$earlier = [
		'subject'  => 'Your refund for order {{ data.number }} from {{ cms.commerce.storeName() }}',
		'bodyHtml' => EARLIER_REFUND_BODY,
	];
	file_put_contents($file, json_encode($earlier + ['bodyText' => 'Our own words about your refund.'] + $shipped));
	$this->c->get(ObjectFetcher::class)->clearCollectionCache('mailer');

	commerceInstall();
	$mailer = $this->c->get(MailerFetcher::class)->fetchMailer('commerce-refund');

	expect($mailer->subject)->toBe($shipped['subject'])
		->and($mailer->bodyHtml)->toBe($shipped['bodyHtml'])
		->and($mailer->bodyText)->toBe('Our own words about your refund.');
});

test('a subject is left alone when the HTML body is the site\'s own', function (): void {
	commerceInstall();
	$file    = cmsDataDir() . 'mailer/commerce-refund.json';
	$shipped = json_decode((string)file_get_contents($file), true);
	$earlier = 'Your refund for order {{ data.number }} from {{ cms.commerce.storeName() }}';
	file_put_contents($file, json_encode(['subject' => $earlier, 'bodyHtml' => '<p>We sent your money back.</p>'] + $shipped));
	$this->c->get(ObjectFetcher::class)->clearCollectionCache('mailer');

	commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer('commerce-refund')->subject)->toBe($earlier);
});

test('every subject, preheader and text body an earlier version shipped is known', function (string $id): void {
	// As for the HTML body below: the value in the last commit, when the
	// shipped file differs from it, has to be in SHIPPED_WORDS.
	$shipped   = json_decode((string)file_get_contents(dirname(__DIR__, 3) . "/resources/commerce/mailers/{$id}.json"), true);
	$committed = shell_exec('git -C ' . escapeshellarg(dirname(__DIR__, 3)) . ' show ' . escapeshellarg("HEAD:resources/commerce/mailers/{$id}.json") . ' 2>/dev/null');
	$before    = is_string($committed) ? (array)json_decode($committed, true) : [];
	$known     = (new ReflectionClassConstant(CommerceInstaller::class, 'SHIPPED_WORDS'))->getValue()[$id];

	expect(array_keys($known))->toBe(['subject', 'preheader', 'bodyText']);
	foreach ($known as $field => $hashes) {
		expect($hashes)->not->toContain(CommerceInstaller::bodyHash($shipped[$field]));
		if (is_string($before[$field] ?? null) && CommerceInstaller::bodyHash($before[$field]) !== CommerceInstaller::bodyHash($shipped[$field])) {
			expect($hashes)->toContain(CommerceInstaller::bodyHash($before[$field]));
		}
	}
})->with(['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund']);

test('every shipped email has a preheader', function (string $id): void {
	commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer($id)->preheader)->not->toBe('');
})->with(['commerce-receipt', 'commerce-refund', 'commerce-account', 'commerce-payment-failed']);

test('an email the site rewrote is left alone', function (): void {
	commerceInstall();
	$stored = $this->c->get(ObjectFetcher::class)->fetchObject('mailer', 'commerce-receipt')->toArray();
	$this->c->get(ObjectUpdater::class)->updateObject('mailer', 'commerce-receipt', ['bodyHtml' => '<p>Thanks! Order {{ data.number|e }}</p>'] + $stored);

	$report = commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer('commerce-receipt')->bodyHtml)->toBe('<p>Thanks! Order {{ data.number|e }}</p>')
		->and(implode(' ', $report->notes))->not->toContain('commerce-receipt');
});

test('every body an earlier version shipped is known, so its sites are brought up to date', function (string $id): void {
	// The body in the last commit: when the shipped file differs from it, the
	// one it replaces has to be in SHIPPED_BODIES, or sites that never
	// edited the email keep the old one for good.
	$shipped   = json_decode((string)file_get_contents(dirname(__DIR__, 3) . "/resources/commerce/mailers/{$id}.json"), true)['bodyHtml'];
	$committed = shell_exec('git -C ' . escapeshellarg(dirname(__DIR__, 3)) . ' show ' . escapeshellarg("HEAD:resources/commerce/mailers/{$id}.json") . ' 2>/dev/null');
	$before    = is_string($committed) ? (json_decode($committed, true)['bodyHtml'] ?? null) : null;
	$known     = (new ReflectionClassConstant(CommerceInstaller::class, 'SHIPPED_BODIES'))->getValue()[$id];

	// The body shipped now is never listed: a site that has it is up to date.
	expect($known)->not->toContain(CommerceInstaller::bodyHash($shipped));
	if (is_string($before) && CommerceInstaller::bodyHash($before) !== CommerceInstaller::bodyHash($shipped)) {
		expect($known)->toContain(CommerceInstaller::bodyHash($before));
	}
})->with(['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund']);

// A body is rendered with `inky`: whether Inky 2 builds the mail. Each
// shipped body has Inky's components for where it does and plain HTML for
// where it does not, and no class of the old plain HTML only bodies.
test('every shipped email is written for Inky 2 and for plain HTML', function (string $id): void {
	$body = json_decode((string)file_get_contents(dirname(__DIR__, 3) . "/resources/commerce/mailers/{$id}.json"), true)['bodyHtml'];

	expect($body)->toContain('{% set inky = inky|default(false) %}', '<button href="', '<a class="button" href="')->not->toContain('class="note"')
		->and(substr_count($body, '<data-table>'))->toBe(substr_count($body, '<table class="details"'))
		->and(substr_count($body, '</data-table>'))->toBe(substr_count($body, '<data-table>'));
})->with(['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund']);

test('a receipt with no date to show still reads properly', function (): void {
	commerceInstall();
	$sent   = [];
	$sender = $this->createStub(EmailSender::class);
	$sender->method('send')->willReturnCallback(function (array $email) use (&$sent): OperationResult {
		$sent[] = $email;

		return OperationResult::success('sent');
	});
	$this->c->set(EmailSender::class, $sender);

	$this->c->get(EmailService::class)->sendEmail('commerce-receipt', ['number' => 1002, 'email' => 'buyer@example.com', 'currency' => 'USD', 'lines' => [], 'grandTotal' => 0]);

	expect($sent[0]['fromName'])->not->toBe('')
		->and($sent[0]['bodyHtml'])->toContain('reply to this email')->not->toContain('dated', '{{');
});

test('the failed payment email comes from the store too', function (): void {
	commerceInstall();
	$mailer = $this->c->get(MailerFetcher::class)->fetchMailer('commerce-payment-failed')->toArray();

	expect($mailer['fromName'])->toBe('{{ cms.commerce.storeName() }}')
		->and($mailer['replyTo'] ?? '')->toBe('');
});

test('everything a template prints from an order is escaped', function (string $id): void {
	// Twig does not escape for us here, and a product title or a buyer's
	// address is whatever someone typed.
	commerceInstall();
	$html = $this->c->get(MailerFetcher::class)->fetchMailer($id)->toArray()['bodyHtml'];

	// A sentence is Total CMS's own text, `t('key', {name: value})`: what
	// is checked there is each value it is given.
	preg_match_all('/\{\{(.*?)\}\}/s', $html, $prints);
	foreach ($prints[1] as $expression) {
		$values = [$expression];
		if (preg_match('/^\s*(?:\w+ \? )?t\(/', $expression) === 1) {
			preg_match_all('/\{([^{}]*)\}/', $expression, $given);
			$values = array_merge(...array_map(static fn (string $hash): array => explode(',', $hash), $given[1]), ...[[]]);
		}
		foreach ($values as $value) {
			$safe = str_contains($value, '|e') || str_contains($value, '|money(') || str_contains($value, '|url_encode');
			expect($safe)->toBeTrue("unescaped in {$id}: {$value} of {{{$expression}}}");
		}
	}
})->with(['commerce-receipt', 'commerce-payment-failed', 'commerce-account', 'commerce-refund']);

test('an email the operator has edited is never overwritten', function (): void {
	commerceInstall();
	foreach (['commerce-receipt' => 'Thanks from the shop', 'commerce-payment-failed' => 'Card trouble'] as $id => $subject) {
		$mailer = $this->c->get(ObjectFetcher::class)->fetchObject('mailer', $id)->toArray();
		$this->c->get(ObjectUpdater::class)->updateObject('mailer', $id, ['subject' => $subject] + $mailer);
	}

	commerceInstall();

	expect($this->c->get(MailerFetcher::class)->fetchMailer('commerce-receipt')->toArray()['subject'])->toBe('Thanks from the shop')
		->and($this->c->get(MailerFetcher::class)->fetchMailer('commerce-payment-failed')->toArray()['subject'])->toBe('Card trouble');
});

// Settings → Commerce, saved before the install, used to store the first
// mailer template on the site for both emails. Such a site is told; the
// setting may also be its own choice, so it is not changed.
describe('the email settings', function (): void {
	beforeEach(function (): void {
		$this->choose = function (array $emails): void {
			$config           = $this->c->get(Config::class);
			$config->commerce = $emails + $config->commerce;
		};
	});

	test('the report says when a setting names a template other than the one installed', function (): void {
		($this->choose)(['receiptMailer' => 'welcome', 'paymentFailedMailer' => 'welcome']);

		$report = commerceInstall();

		expect($report->ok())->toBeTrue()
			->and($report->notes)->toBe([
				'Receipt Email is set to the mailer template "welcome", not to "commerce-receipt". If nobody chose that, change it in Settings → Commerce.',
				'Failed Payment Email is set to the mailer template "welcome", not to "commerce-payment-failed". If nobody chose that, change it in Settings → Commerce.',
			])
			// A warning only: what the site saved is what it still has.
			->and($this->c->get(Config::class)->commerce['receiptMailer'])->toBe('welcome')
			->and($this->c->get(Config::class)->commerce['paymentFailedMailer'])->toBe('welcome');
	});

	test('it names only the setting that differs', function (): void {
		($this->choose)(['receiptMailer' => 'my-receipt']);

		expect(commerceInstall()->notes)->toBe([
			'Receipt Email is set to the mailer template "my-receipt", not to "commerce-receipt". If nobody chose that, change it in Settings → Commerce.',
		]);
	});

	test('it says nothing when the settings are the installed templates, by name or left empty', function (array $emails): void {
		($this->choose)($emails);

		expect(commerceInstall()->notes)->toBe([]);
	})->with([
		'by name'    => [['receiptMailer' => 'commerce-receipt', 'paymentFailedMailer' => 'commerce-payment-failed']],
		'left empty' => [['receiptMailer' => '', 'paymentFailedMailer' => '']],
	]);
});

describe('tcms commerce:install', function (): void {
	beforeEach(function (): void {
		// The command asks the gate when it runs; the test license has no add-on.
		enableCommerce($this->app);

		$totalcms = $this->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->c);

		$app = new Application();
		$app->addCommand(new CommerceInstallCommand($totalcms));
		$this->command = new CommandTester($app->find('commerce:install'));
	});

	test('prints the report as JSON', function (): void {
		$code = $this->command->execute(['--json' => true]);

		expect($code)->toBe(0)
			->and(json_decode($this->command->getDisplay(), true))->toBe([
				'created'  => [...array_keys(COMMERCE_COLLECTIONS), ...COMMERCE_MAILERS],
				'existing' => [],
				'errors'   => [],
				'notes'    => [],
			]);
	});

	test('says in plain words what it created and what was already there', function (): void {
		$this->command->execute([]);
		expect($this->command->getDisplay())->toContain('Created', 'products', 'mailer/commerce-receipt');

		$this->command->execute([]);
		expect($this->command->getDisplay())->toContain('Already there', 'products')
			->and($this->command->getDisplay())->not->toContain('Created');
	});

	test('prints a note about a record collection that is still json', function (): void {
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'carts', 'name' => 'Carts', 'schema' => 'commerce-cart']);

		$code = $this->command->execute([]);

		expect($code)->toBe(0)
			->and($this->command->getDisplay())->toContain('tcms collection:convert carts --to=sqlite');
	});

	test('prints a note about an email setting that names another template', function (): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['receiptMailer' => 'welcome'] + $config->commerce;

		$code = $this->command->execute([]);

		expect($code)->toBe(0)
			->and($this->command->getDisplay())->toContain('Receipt Email is set to the mailer template "welcome", not to "commerce-receipt".');
	});

	test('fails, and says why, when a collection is in the way', function (): void {
		$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'carts', 'name' => 'Go-karts', 'schema' => 'blog']);

		$code = $this->command->execute([]);

		expect($code)->toBe(1)
			->and($this->command->getDisplay())->toContain('Collection "carts" exists with schema "blog"; set commerce.collections.carts to another id.');
	});

	test('creates nothing on a site without the Commerce add-on, and says how to get it', function (): void {
		$this->c->set(CommerceGate::class, $this->c->get(LicenseCommerceGate::class));

		$code = $this->command->execute([]);

		expect($code)->toBe(1)
			->and($this->command->getDisplay())->toContain('Commerce requires Total CMS Pro and the Commerce add-on.', 'https://totalcms.co/commerce')
			->and($this->c->get(CollectionFetcher::class)->fetchCollection('products'))->toBeNull()
			->and($this->c->get(CollectionFetcher::class)->fetchCollection('orders'))->toBeNull();
	});

	// The command line has no Host header. On a site with no `domain` in
	// tcms.php that no page request has recorded an address for, the license
	// is never looked up, and the gate reads that as a site below Pro.
	test('says the domain is not known, and not what to buy, when the license was never looked up', function (): void {
		$config         = (new ReflectionClass(Config::class))->newInstanceWithoutConstructor();
		$config->env    = 'prod';
		$config->domain = 'unknown';
		$server         = $this->createMock(HttpClientInterface::class);
		$server->expects($this->never())->method('request');
		$license = licenseValidatorWith($config, $this->createStub(CacheManager::class), $server);

		$source = new LicenseEntitlementSource($license);
		$this->c->set(CommerceGate::class, new LicenseCommerceGate(
			new EditionFeatureService($license, $this->c->get(SettingsFetcher::class)),
			new Entitlements([$source], $source, new LicenseStatus($license, $this->c->get(LoggerFactory::class))),
			$this->c->get(CommerceSettings::class),
		));

		$totalcms = $this->createStub(TotalCMS::class);
		$totalcms->method('container')->willReturn($this->c);
		$totalcms->method('licenseValidator')->willReturn($license);
		$command = new CommandTester(new CommerceInstallCommand($totalcms));

		$code = $command->execute([]);

		expect($code)->toBe(1)
			->and($command->getDisplay())->toContain("The site's domain is not known on the command line", "Set 'domain' in config/tcms.php", 'load a page of the site in a browser')
			->and($command->getDisplay())->not->toContain('Commerce requires', 'totalcms.co/commerce')
			->and($this->c->get(CollectionFetcher::class)->fetchCollection('products'))->toBeNull();
	});

	test('the refusal is JSON when JSON is asked for', function (): void {
		$this->c->set(CommerceGate::class, $this->c->get(LicenseCommerceGate::class));

		$code = $this->command->execute(['--json' => true]);

		expect($code)->toBe(1)
			->and(json_decode($this->command->getDisplay(), true)['error'] ?? '')->toContain('Commerce requires Total CMS Pro');
	});

	test('is registered with the tcms command line', function (): void {
		expect(file_get_contents(dirname(__DIR__, 3) . '/src/CLI/CliApplication.php'))->toContain('Command\Commerce\CommerceInstallCommand($totalcms)');
	});
});
