<?php

declare(strict_types=1);

use Odan\Session\PhpSession;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderAccess;
use TotalCMS\Domain\Commerce\Order\Service\OrderLabels;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Translation\TranslationService;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\withHeader;

/*
 * The store's own words follow the reader's language, as the rest of Total
 * CMS's do: the site's Locale, the language a page set for itself, the
 * language a reload names (X-Locale, which the cart's script sends from the
 * page's <html lang>), and for staff the language of their own account.
 *
 * Every German text below is read from the catalog, so a better translation
 * does not break a test: what is tested is which catalog was read.
 */

/** $text as a template prints it with `|e`. */
function asPrinted(string $text): string
{
	return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** The day of $when as the admin writes it for a German reader. */
function germanDay(string $when): string
{
	if (!extension_loaded('intl')) {
		return date('M j, Y', (int)strtotime($when));
	}

	return (string)new IntlDateFormatter('de_DE', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE)->format(new DateTimeImmutable($when));
}

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	bootCommerceStore();
	$this->c          = $this->app->getContainer();
	$this->translator = $this->c->get(TranslationService::class);
	$this->c->get(ActorContext::class)->set(Actor::anonymous());
	withHeader('X-CSRF-Token', $this->c->get(CSRFTokenManager::class)->getToken());

	$this->english = commerceText();
	$this->german  = commerceText('de_DE');

	/** A paid order, and the address of the buyer's own page for it. */
	$this->order = function (): OrderData {
		$orders = $this->c->get(OrderRepository::class);
		$order  = $orders->create(commerceDraft(['mug' => 1]), 'fake');
		$this->c->get(PaymentEventProcessor::class)->process(commercePaidEvent($order->id(), $order->grandTotal(), 'evt_' . $order->number()));

		return $orders->find($order->id());
	};
	/** Sign in an admin whose own account is set to German, on a site in English. */
	$this->germanStaff = function (): void {
		$this->c->get(ActorContext::class)->set(Actor::system());
		$this->c->get(ObjectSaver::class)->saveObject('auth', [
			'id' => 'chefin', 'name' => 'Chefin', 'email' => 'chefin@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => ['admin'], 'locale' => 'de_DE',
		]);
		signInAs($this->app, 'chefin');
	};
	$this->page = fn (OrderData $order): string => "/commerce/return/{$order->id()}?t=" . rawurlencode($this->c->get(OrderAccess::class)->token($order));
});

afterEach(function (): void {
	// One translator serves the whole process: leave it as the next test expects it.
	$this->translator->setLocale('en_US');
});

describe('a page in another language', function (): void {
	it('writes the cart and the checkout form in the language the page set', function (): void {
		$html = renderTwig('{{ cms.locale.set("de") }}{{ cms.cart.page() }}{{ cms.cart.drawer() }}{{ cms.cart.toggle() }}{{ cms.cart.addButton("mug") }}');

		expect($html)->toContain(asPrinted($this->german->say('cart.empty')))
			->toContain(asPrinted($this->german->say('cart.title')))
			->toContain(asPrinted($this->german->say('cart.toggle')))
			->toContain(asPrinted($this->german->say('cart.add')))
			->toContain(asPrinted($this->german->say('cart.close')))
			->not->toContain($this->english->say('cart.empty'))
			->not->toContain('commerce.cart.');
	});

	it('prints a label the page passed as it was written, whatever the language', function (): void {
		$html = renderTwig('{{ cms.locale.set("de") }}{{ cms.cart.addButton("mug", {label: "Into the bag"}) }}{{ cms.cart.drawer({title: "Your bag"}) }}');

		expect($html)->toContain('Into the bag')
			->toContain('Your bag')
			->not->toContain('>' . asPrinted($this->german->say('cart.title')) . '<')
			->not->toContain('>' . asPrinted($this->german->say('cart.add')) . '<');
	});

	it('stays in English on a site whose language has no catalog', function (): void {
		$html = renderTwig('{{ cms.locale.set("fr") }}{{ cms.cart.page() }}');

		expect($html)->toContain($this->english->say('cart.empty'));
	});
});

describe('a piece of the cart that reloads itself', function (): void {
	it('comes back in the language the request names', function (): void {
		$german  = (string)get('/commerce/cart?part=page', ['HX-Request' => 'true', 'X-Locale' => 'de'])->getBody();
		$english = (string)get('/commerce/cart?part=page', ['HX-Request' => 'true'])->getBody();

		expect($german)->toContain(asPrinted($this->german->say('cart.empty')))
			->and($english)->toContain($this->english->say('cart.empty'));
	});

	it('writes the lines of a cart with something in it in that language', function (): void {
		expect(postJson('/commerce/cart/add', ['productId' => 'mug', 'variantId' => '', 'qty' => 2])->getStatusCode())->toBe(200);
		$session = $this->c->get(PhpSession::class);
		$session->isStarted() || $session->start();

		$html = (string)get('/commerce/cart?part=page', ['HX-Request' => 'true', 'X-Locale' => 'de-DE'])->getBody();

		expect($html)->toContain(asPrinted($this->german->say('label.item')))
			->toContain(asPrinted($this->german->say('label.subtotal')))
			->toContain(asPrinted($this->german->say('cart.note')))
			->toContain(asPrinted($this->german->say('label.remove')))
			->not->toContain('commerce.');
	});

	it('tells the buyer why it refused in that language, under the same code', function (): void {
		$refusal = CommerceException::productUnavailable();
		$german  = postJson('/commerce/cart/add', ['productId' => 'no-such-thing', 'variantId' => '', 'qty' => 1], ['X-Locale' => 'de']);
		$english = postJson('/commerce/cart/add', ['productId' => 'no-such-thing', 'variantId' => '', 'qty' => 1]);

		$said = static fn ($response): array => json_decode((string)$response->getBody(), true)['error'];

		expect($said($german)['code'])->toBe($refusal->errorCode)
			->and($said($german)['message'])->toBe($this->german->refusal($refusal))
			->and($said($english)['code'])->toBe($refusal->errorCode)
			->and($said($english)['message'])->toBe($refusal->getMessage())
			->and($said($german)['message'])->not->toBe($said($english)['message']);
	});
});

describe('the built-in order page', function (): void {
	it('is in the site\'s language, and says so to the browser', function (): void {
		$order = ($this->order)();
		$this->translator->setLocale('de_DE');

		$html = (string)get(($this->page)($order))->getBody();

		expect($html)->toContain('<html lang="de-DE">')
			->toContain(asPrinted($this->german->say('label.order_number', ['number' => (string)$order->number()])))
			->toContain(asPrinted($this->german->say('order.received_lead')))
			->toContain(asPrinted($this->german->say('label.total')))
			->not->toContain($this->english->say('order.received_lead'))
			->not->toContain('commerce.order.')
			->not->toContain('commerce.label.');
	});

	it('writes the date of the order in that language', function (): void {
		$order = ($this->order)();
		$this->translator->setLocale('de_DE');

		$html  = (string)get(($this->page)($order))->getBody();
		$month = new IntlDateFormatter('de_DE', IntlDateFormatter::LONG, IntlDateFormatter::NONE, null, null, 'MMMM')->format(new DateTimeImmutable($order->created()));

		expect($html)->toContain((string)$month);
	})->skip(!extension_loaded('intl'), 'month names in other languages need the intl extension');

	it('stays as it was in English', function (): void {
		$order = ($this->order)();
		$html  = (string)get(($this->page)($order))->getBody();

		expect($html)->toContain('<html lang="en-US">')
			->toContain('Order ' . $order->number())
			->toContain('Payment received.')
			->toContain(date('F j, Y', (int)strtotime($order->created())));
	});
});

describe('the admin', function (): void {
	it('names a status in the language of whoever is reading', function (): void {
		$labels = $this->c->get(OrderLabels::class);

		expect($labels->payment('paid')['label'])->toBe('Paid')
			->and($labels->attention('oversold'))->toBe($this->english->say('attention.oversold'));

		$this->translator->setLocale('de_DE');

		expect($labels->payment('paid')['label'])->toBe($this->german->say('payment_status.paid'))
			->and($labels->payment('paid')['tone'])->toBe($this->c->get(OrderLabels::class)->payment('paid')['tone'])
			->and($labels->attentionHelp('oversold'))->toBe($this->german->say('attention_help.oversold'))
			->and($labels->payment('held_by_wizards')['label'])->toBe('Held by wizards');
	});

	it('shows a staff member the orders page in the language of their own account', function (): void {
		$order = ($this->order)();
		($this->germanStaff)();

		$list = (string)get('/admin/commerce/orders')->getBody();
		$one  = (string)get('/admin/commerce/orders/' . $order->id())->getBody();

		expect($list)->toContain(asPrinted($this->german->say('admin.any_payment')))
			->toContain(asPrinted($this->german->say('payment_status.paid')))
			->not->toContain('commerce.admin.')
			->and($list)->toContain(germanDay($order->created()))
			->and($one)->toContain(germanDay($order->created()))
			->and($one)->toContain(asPrinted($this->german->say('admin.items')))
			->toContain(asPrinted($this->german->say('admin.receipt_again')))
			->not->toContain('commerce.admin.')
			->not->toContain('commerce.label.');
	});

	it('tells staff what an action did in their language', function (): void {
		$order = ($this->order)();
		($this->germanStaff)();

		$html = (string)post("/admin/commerce/orders/{$order->id()}/note", ['notes' => 'Ring before delivery'], ['HX-Request' => 'true'])->getBody();

		expect($html)->toContain(asPrinted($this->german->say('notice.note_saved')));
	});
});
