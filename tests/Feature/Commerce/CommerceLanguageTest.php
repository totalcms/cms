<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Commerce\Exception\CommerceException;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderAccess;
use TotalCMS\Domain\Commerce\Order\Service\OrderLabels;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEventType;
use TotalCMS\Domain\Commerce\Payment\Data\SubscriptionEvent;
use TotalCMS\Domain\Commerce\Payment\Data\SubscriptionEventType;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Commerce\Payment\Service\ProviderEventRouter;
use TotalCMS\Domain\Commerce\Subscription\Repository\SubscriptionRepository;
use TotalCMS\Domain\Commerce\Subscription\Service\RenewalOrderFactory;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Session\Service\PhpSession;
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
	it('is in the language of the site the order was bought on, and says so to the browser', function (): void {
		$this->translator->setLocale('de_DE');
		$order = ($this->order)();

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
		$this->translator->setLocale('de_DE');
		$order = ($this->order)();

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

describe('an order keeps the language it was bought in', function (): void {
	beforeEach(function (): void {
		$session = $this->c->get(PhpSession::class);
		$session->isStarted() || $session->start();
		$this->orders = $this->c->get(OrderRepository::class);

		/** Buy a mug, the checkout sent as $body with $headers, and give the order it made. */
		$this->buy = function (array $body = [], array $headers = []): OrderData {
			post('/commerce/cart/clear');
			postJson('/commerce/cart/add', ['productId' => 'mug', 'variantId' => '', 'qty' => 1]);
			$to       = ['name' => 'K. Aeufer', 'line1' => 'Hauptstr. 1', 'city' => 'Berlin', 'postal' => '10115', 'country' => 'DE'];
			$response = post('/commerce/checkout', $body + ['provider' => 'fake', 'email' => 'kaeufer@example.test', 'shippingAddress' => $to], $headers + ['Accept' => 'application/json']);
			$said     = (array)json_decode((string)$response->getBody(), true);
			expect($said)->toHaveKey('orderId');
			$order    = $this->orders->find((string)$said['orderId']);
			$this->c->get(PaymentEventProcessor::class)->process(commercePaidEvent($order->id(), $order->grandTotal(), 'evt_' . $order->number()));

			return $this->orders->find($order->id());
		};
		$this->emailJobs = fn (string $orderId): array => array_values(array_filter(
			array_map(static fn ($job): array => ['type' => $job->type] + (array)json_decode($job->payload, true), $this->c->get(JobRepository::class)->fetchPendingJobs()),
			static fn (array $job): bool => $job['type'] === 'email' && ($job['objectId'] ?? '') === $orderId,
		));
	});

	it('records the language the checkout\'s page says it is in', function (): void {
		expect(($this->buy)([], ['X-Locale' => 'de-DE'])->locale())->toBe('de_DE');
	});

	it('reads the language from the form when the request names none', function (): void {
		expect(($this->buy)(['locale' => 'de_DE'])->locale())->toBe('de_DE');
	});

	it('puts that field in the checkout form, as the page\'s language', function (): void {
		postJson('/commerce/cart/add', ['productId' => 'mug', 'variantId' => '', 'qty' => 1]);
		$english = renderTwig('{{ cms.cart.checkoutForm() }}');
		$german  = renderTwig('{{ cms.locale.set("de_DE") }}{{ cms.cart.checkoutForm() }}');

		expect($english)->toContain('<input type="hidden" name="locale" value="en_US">')
			->and($german)->toContain('<input type="hidden" name="locale" value="de_DE">');
	});

	it('records the site\'s language when the page names none', function (): void {
		expect(($this->buy)()->locale())->toBe('en_US');
	});

	it('records a language the store has no words for, and falls back to the site\'s for anything else', function (): void {
		expect(($this->buy)([], ['X-Locale' => 'fr-FR'])->locale())->toBe('fr_FR')
			->and(($this->buy)(['locale' => '<script>'])->locale())->toBe('en_US');
	});

	it('writes the buyer\'s page for it in that language, on a site in another', function (): void {
		$order = ($this->buy)([], ['X-Locale' => 'de-DE']);

		$html = (string)get(($this->page)($order))->getBody();

		expect($html)->toContain('<html lang="de-DE">')
			->toContain(asPrinted($this->german->say('order.received_lead')))
			->toContain(asPrinted($this->german->say('label.total')))
			->not->toContain($this->english->say('order.received_lead'))
			// The page was one buyer's: the site is still in its own language.
			->and($this->translator->getLocale())->toBe('en_US');
	});

	it('writes the part of that page that reloads itself in that language too', function (): void {
		$order = ($this->buy)([], ['X-Locale' => 'de-DE']);
		$token = rawurlencode($this->c->get(OrderAccess::class)->token($order));

		$html = (string)get("/commerce/order/{$order->id()}/status?t={$token}", ['HX-Request' => 'true'])->getBody();

		expect($html)->toContain(asPrinted($this->german->say('order.received_lead')))
			->not->toContain($this->english->say('order.received_lead'));
	});

	it('keeps an English order in English when the site later speaks German', function (): void {
		$order = ($this->buy)();
		$this->translator->setLocale('de_DE');

		$html = (string)get(($this->page)($order))->getBody();

		expect($html)->toContain('<html lang="en-US">')
			->toContain($this->english->say('order.received_lead'))
			->and($this->translator->getLocale())->toBe('de_DE');
	});

	it('writes an order from before orders kept a language in the site\'s', function (): void {
		$order = $this->orders->save(($this->buy)([], ['X-Locale' => 'de-DE'])->with(['locale' => '']));
		$fr    = $this->orders->save(($this->buy)([], ['X-Locale' => 'fr-FR']));

		expect((string)get(($this->page)($order))->getBody())->toContain('<html lang="en-US">')
			->and((string)get(($this->page)($fr))->getBody())->toContain('<html lang="en-US">')
			->toContain($this->english->say('order.received_lead'));
	});

	it('names that language in the receipt\'s job, so the email is written in it', function (): void {
		$german  = ($this->buy)([], ['X-Locale' => 'de-DE']);
		$english = ($this->buy)();

		expect(($this->emailJobs)($german->id()))->not->toBeEmpty()
			->and(array_unique(array_column(($this->emailJobs)($german->id()), 'locale')))->toBe(['de_DE'])
			->and(array_unique(array_column(($this->emailJobs)($english->id()), 'locale')))->toBe(['en_US']);
	});

	it('hands it on to a subscription, and to every order the subscription renews with', function (): void {
		enableSubscriptions();
		seedPlan('club', 1000);
		$subs = $this->c->get(SubscriptionRepository::class);

		post('/commerce/cart/clear');
		postJson('/commerce/cart/add', ['productId' => 'club', 'variantId' => '', 'qty' => 1]);
		post('/commerce/checkout', ['provider' => 'fake-sub', 'email' => 'kaeufer@example.test'], ['Accept' => 'application/json', 'X-Locale' => 'de-DE']);
		$kept   = $subs->find($subs->search('', false, '', 1, 0)['ids'][0]);
		$origin = $this->orders->find($kept->originOrderId());
		$router = $this->c->get(ProviderEventRouter::class);
		$router->route(new PaymentEvent('fake-sub', 'evt_first', PaymentEventType::Paid, $origin->id(), Money::of(1000, 'USD'), 'pi_first', 'pi_first', [], 'sub_1', 'cus_1'));
		$router->route(new SubscriptionEvent(provider: 'fake-sub', eventId: 'evt_renewed', type: SubscriptionEventType::Renewed, subscriptionId: $kept->id(), providerSubscriptionRef: 'sub_1', amount: Money::of(1000, 'USD'), providerInvoiceRef: 'in_2', providerPaymentRef: 'pi_2'));
		$renewal = $this->orders->find(RenewalOrderFactory::orderId('fake-sub', 'in_2'));

		expect($origin->locale())->toBe('de_DE')
			->and($kept->locale())->toBe('de_DE')
			->and($renewal)->not->toBeNull()
			->and($renewal->locale())->toBe('de_DE')
			->and(array_unique(array_column(($this->emailJobs)($renewal->id()), 'locale')))->toBe(['de_DE']);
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
