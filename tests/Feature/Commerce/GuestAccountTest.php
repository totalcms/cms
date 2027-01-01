<?php

declare(strict_types=1);

use TotalCMS\Domain\Auth\Account\Service\PasswordResetService;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Data\ActorKind;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Auth\Login\Service\LoginService;
use TotalCMS\Domain\Collection\Service\CollectionSaver;
use TotalCMS\Domain\Commerce\Checkout\Service\AccountLink;
use TotalCMS\Domain\Commerce\Checkout\Service\GuestAccounts;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEventType;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Commerce\Subscription\Repository\SubscriptionRepository;
use TotalCMS\Domain\Event\Data\CoreEvent;
use TotalCMS\Domain\Event\Service\EventDispatcher;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\JobQueue\Repository\JobRepository;
use TotalCMS\Domain\Money\Money;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Security\SignedToken;
use TotalCMS\Domain\Session\Service\PhpSession;
use TotalCMS\Domain\Session\SessionKeys;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\withHeader;

/*
 * A store can put a guest's paid order in an account (Settings → Commerce →
 * Create an Account for Guest Buyers), so the order, its receipt and what
 * it delivers are in one place the buyer can sign in to.
 *
 * The store's customers sign in to `customers`. Pat has an account there
 * and has confirmed it. Sam registered and never confirmed, so Sam's is not
 * active. The ebook is $9.00 and ships nothing.
 */

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	// The customers, the products and the plan are the same for every test
	// here: the first test in a worker makes them, the rest start from a copy.
	$stock          = bootCommerceScene('guest-accounts');
	$this->c        = $this->app->getContainer();
	$this->orders   = $this->c->get(OrderRepository::class);
	$this->asSystem = fn (callable $do): mixed => $this->c->get(ActorContext::class)->runAs(Actor::system(), $do);
	enableSubscriptions();

	$this->set = function (array $commerce): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = $commerce + $config->commerce;
	};
	($this->set)(['customerCollection' => 'customers', 'guestAccounts' => true, 'grantableGroups' => ['vip']]);

	if ($stock) {
		($this->asSystem)(function (): void {
			// `admin` is in the list to show it is never given.
			$this->c->get(CollectionSaver::class)->saveCollection(['id' => 'customers', 'name' => 'Customers', 'schema' => 'auth', 'registrationGroups' => ['buyers', 'admin']]);
			$save = fn (string $collection, array $object) => $this->c->get(ObjectSaver::class)->saveObject($collection, $object);
			$save('customers', ['id' => 'pat', 'name' => 'Pat', 'email' => 'pat@example.test', 'password' => quickPasswordHash(), 'active' => true, 'groups' => []]);
			$save('customers', ['id' => 'sam', 'name' => 'Sam', 'email' => 'sam@example.test', 'password' => quickPasswordHash(), 'active' => false, 'groups' => []]);
			$save('products', ['id' => 'ebook', 'title' => 'Ebook', 'status' => 'active', 'type' => 'digital', 'requiresShipping' => false, 'price' => 9]);
			$save('products', ['id' => 'sample', 'title' => 'Free Sample', 'status' => 'active', 'type' => 'digital', 'requiresShipping' => false, 'price' => 0]);
			$save('products', ['id' => 'course', 'title' => 'Course', 'status' => 'active', 'type' => 'digital', 'requiresShipping' => false, 'price' => 50, 'accessGroup' => 'vip']);
		});
		seedPlan('club', 1000);
		keepCommerceScene('guest-accounts');
	}

	$session = $this->c->get(PhpSession::class);
	$session->isStarted() || $session->start();
	$this->c->get(ActorContext::class)->set(Actor::anonymous());
	withHeader('X-CSRF-Token', $this->c->get(CSRFTokenManager::class)->getToken());

	$this->heard = [];
	$this->c->get(EventDispatcher::class)->listen(CoreEvent::ORDER_PAID, function (array $payload): void {
		$this->heard[] = $payload;
	});

	/** Somebody checks out with one product. The order that makes, or the refusal. */
	$this->checkout = function (string $email, string $productId = 'ebook', array $more = []): mixed {
		expect(postJson('/commerce/cart/add', ['productId' => $productId, 'variantId' => '', 'qty' => 1])->getStatusCode())->toBe(200);
		$known    = array_column($this->orders->index(), 'id');
		$response = post('/commerce/checkout', $more + ['provider' => 'fake', 'email' => $email], ['Accept' => 'application/json']);
		$new      = array_values(array_diff(array_column($this->orders->index(), 'id'), $known));

		return $new === [] ? $response : $this->orders->find((string)$new[0]);
	};
	/** The provider says the order was paid. */
	$this->pay = function (OrderData $order): OrderData {
		$this->c->get(PaymentEventProcessor::class)->process(new PaymentEvent(
			$order->provider(),
			'evt_' . $order->id(),
			PaymentEventType::Paid,
			$order->id(),
			Money::of($order->grandTotal(), 'USD'),
			'ref_' . $order->id(),
			'pi_' . $order->number(),
			[],
			$order->subscriptionId() === '' ? '' : 'sub_1',
			$order->subscriptionId() === '' ? '' : 'cus_1',
		));

		return $this->orders->find($order->id());
	};
	/** @return array<string,array<string,mixed>> every customer account as stored, by id */
	$this->accounts = function (): array {
		$found = [];
		foreach ($this->c->get(IndexReader::class)->fetchIndex('customers')->objects as $row) {
			$found[(string)$row['id']] = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('customers', (string)$row['id'])->toArray();
		}

		return $found;
	};
	/** @return list<array<string,mixed>> the queued emails sent with one mailer */
	$this->mails = fn (string $mailer): array => array_values(array_filter(
		array_map(static fn ($job): array => $job->type === 'email' ? (array)json_decode($job->payload, true) : [], $this->c->get(JobRepository::class)->fetchPendingJobs()),
		static fn (array $mail): bool => ($mail['mailerId'] ?? '') === $mailer,
	));
	/** The account an order made, as stored. */
	$this->accountOf = fn (OrderData $order): array => $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('customers', $order->customerId())->toArray();
});

describe('a guest whose email has no account', function (): void {
	it('gets an account when the order is paid, and the order is in it', function (): void {
		$pending = ($this->checkout)('New.Buyer@example.test', 'mug', ['shippingAddress' => ['name' => 'Nell Buyer', 'country' => 'US']]);

		// Nothing is made for a checkout nobody has paid for.
		expect($pending->customerId())->toBe('')
			->and(array_keys(($this->accounts)()))->toEqualCanonicalizing(['pat', 'sam']);

		$order   = ($this->pay)($pending);
		$account = ($this->accountOf)($order);

		expect($order->paymentStatus())->toBe('paid')
			->and($order->customerCollection())->toBe('customers')
			->and($order->customerId())->not->toBe('')
			// An email is stored in lowercase, however the buyer typed it.
			->and($account['email'])->toBe('new.buyer@example.test')
			->and($account['name'])->toBe('Nell Buyer')
			->and($account['active'])->toBeTrue()
			// What a public registration to the collection gives, and never the admin group.
			->and($account['groups'])->toBe(['buyers'])
			// So it is on the buyer's own orders page once they sign in.
			->and(array_map(static fn (OrderData $mine): string => $mine->id(), $this->orders->forCustomer('customers', $order->customerId())))->toBe([$order->id()]);
	});

	it('cannot be signed in to until the buyer sets a password', function (): void {
		$order   = ($this->pay)(($this->checkout)('new@example.test'));
		$account = ($this->accountOf)($order);

		expect(password_get_info($account['password'])['algo'])->not->toBeNull()
			->and(password_verify('', $account['password']))->toBeFalse()
			->and(fn () => $this->c->get(LoginService::class)->authenticate('new@example.test', '', 'customers'))->toThrow(Exception::class)
			// Paying signs nobody in.
			->and($this->c->get(PhpSession::class)->get(SessionKeys::AUTH_USER))->toBeNull();
	});

	it('tells the order.paid listeners whose order it is, and queues one email about the account', function (): void {
		$order = ($this->pay)(($this->checkout)('new@example.test'));

		expect($this->heard)->toHaveCount(1)
			->and($this->heard[0]['customer'])->toBe(['collection' => 'customers', 'id' => $order->customerId()])
			->and(($this->mails)('commerce-account'))->toHaveCount(1)
			->and(($this->mails)('commerce-account')[0])->toMatchArray(['collection' => 'orders', 'objectId' => $order->id()])
			->and(($this->mails)('commerce-receipt'))->toHaveCount(1);
	});

	it('gets the account at once for an order that costs nothing', function (): void {
		$order = ($this->checkout)('free@example.test', 'sample');

		expect($order->paymentStatus())->toBe('paid')
			->and(($this->accountOf)($order)['email'])->toBe('free@example.test');
	});

	it('makes one account for two orders, and sends the email about it once', function (): void {
		$first  = ($this->pay)(($this->checkout)('new@example.test'));
		$second = ($this->pay)(($this->checkout)(' NEW@example.test '));

		expect($second->customerId())->toBe($first->customerId())
			->and(($this->accounts)())->toHaveCount(3)
			->and(($this->mails)('commerce-account'))->toHaveCount(1);
	});

	it('gives the account the subscription a guest bought, too', function (): void {
		$order = ($this->pay)(($this->checkout)('new@example.test', 'club', ['provider' => 'fake-sub']));
		$sub   = $this->c->get(SubscriptionRepository::class)->find($order->subscriptionId());

		expect($order->customerId())->not->toBe('')
			->and($sub->customerCollection())->toBe('customers')
			->and($sub->customerId())->toBe($order->customerId());
	});
});

describe('a guest whose email has an account', function (): void {
	it('has the order put in an active account, whatever the case of the address', function (): void {
		$order = ($this->pay)(($this->checkout)('  PAT@Example.Test '));

		expect($order->customerId())->toBe('pat')
			->and($this->heard[0]['customer'])->toBe(['collection' => 'customers', 'id' => 'pat'])
			->and(($this->accounts)())->toHaveCount(2)
			// The account was Pat's already: there is no password to set.
			->and(($this->mails)('commerce-account'))->toBe([])
			->and($this->c->get(AccountLink::class)->url($order))->toBe('')
			->and($this->c->get(PhpSession::class)->get(SessionKeys::AUTH_USER))->toBeNull();
	});

	it('keeps the order a guest order when the account was never confirmed', function (): void {
		$order = ($this->pay)(($this->checkout)('sam@example.test'));

		expect($order->paymentStatus())->toBe('paid')
			->and($order->customerId())->toBe('')
			->and($this->heard[0]['customer'])->toBeNull()
			->and(($this->accounts)())->toHaveCount(2)
			->and(($this->mails)('commerce-account'))->toBe([])
			->and(($this->mails)('commerce-receipt'))->toHaveCount(1);
	});
});

describe('what the setting leaves alone', function (): void {
	it('does nothing while it is off', function (): void {
		($this->set)(['guestAccounts' => false]);
		$order = ($this->pay)(($this->checkout)('new@example.test'));

		expect($order->customerId())->toBe('')
			->and(($this->accounts)())->toHaveCount(2);
	});

	it('does nothing on a store with no customer accounts collection', function (): void {
		($this->set)(['customerCollection' => '']);
		$order = ($this->pay)(($this->checkout)('new@example.test'));

		expect($order->customerId())->toBe('')
			->and(($this->accounts)())->toHaveCount(2);
	});

	it('leaves the order of a signed-in customer theirs', function (): void {
		signInAs($this->app, 'pat', 'customers');
		$this->c->get(ActorContext::class)->set(new Actor(ActorKind::Member, 'pat', 'customers'));
		$order = ($this->pay)(($this->checkout)('somebody.else@example.test'));

		expect($order->customerId())->toBe('pat')
			->and(($this->accounts)())->toHaveCount(2)
			->and(($this->mails)('commerce-account'))->toBe([]);
	});

	it('never gives a renewal an account', function (): void {
		$renewal = commerceOrder(1000, 'paid', ['kind' => 'renewal', 'email' => 'new@example.test']);

		expect($this->c->get(GuestAccounts::class)->claim($renewal))->toBeNull()
			->and(($this->accounts)())->toHaveCount(2);
	});

	it('still asks a guest to sign in before buying a membership', function (): void {
		$response = ($this->checkout)('new@example.test', 'course');

		expect((string)(json_decode((string)$response->getBody(), true)['error']['code'] ?? ''))->toBe('account_required')
			->and(($this->accounts)())->toHaveCount(2);
	});

	it('pays and fulfils the order as a guest order when the account cannot be made', function (): void {
		($this->set)(['customerCollection' => 'nowhere']);
		$order = ($this->pay)(($this->checkout)('new@example.test'));

		expect($order->paymentStatus())->toBe('paid')
			->and($order->customerId())->toBe('')
			->and($order->hasFlag('guestAccount'))->toBeTrue()
			->and($this->heard)->toHaveCount(1)
			->and(($this->mails)('commerce-receipt'))->toHaveCount(1);
	});
});

describe('the link in the new account email', function (): void {
	beforeEach(function (): void {
		$this->order = ($this->pay)(($this->checkout)('new@example.test'));
		$this->link  = $this->c->get(AccountLink::class)->url($this->order);
		$this->path  = (string)parse_url($this->link, PHP_URL_PATH);
		/** Open the link: where it sends the visitor. */
		$this->open = fn (?string $path = null): string => get($path ?? $this->path)->getHeaderLine('Location');
	});

	it('leads to the reset password page, where the buyer chooses a password and can then sign in', function (): void {
		$location = ($this->open)();
		expect($this->path)->toStartWith('/commerce/account/')
			->and($location)->toContain('/reset-password/');

		$reset  = basename((string)parse_url($location, PHP_URL_PATH));
		$result = $this->c->get(PasswordResetService::class)->resetPassword($reset, 'my-own-Password-9');
		$user   = $this->c->get(LoginService::class)->authenticate('new@example.test', 'my-own-Password-9', 'customers');

		expect($result->success)->toBeTrue()
			->and($user['id'])->toBe($this->order->customerId());
	});

	it('is dead once the account has a password of its owner\'s choosing', function (): void {
		$reset = basename((string)parse_url(($this->open)(), PHP_URL_PATH));
		$this->c->get(PasswordResetService::class)->resetPassword($reset, 'my-own-Password-9');

		expect(($this->open)())->toContain('forgot-password')->toContain('customers')
			->and($this->c->get(AccountLink::class)->url($this->orders->find($this->order->id())))->toBe('');
	});

	it('is not the only way in: Forgot password works for the new account', function (): void {
		$resets = $this->c->get(PasswordResetService::class);
		$token  = $resets->createResetToken('new@example.test', 'customers')->data['token'] ?? '';

		expect($token)->not->toBe('')
			->and($resets->resetPassword($token, 'another-Password-9')->success)->toBeTrue()
			->and($this->c->get(LoginService::class)->authenticate('new@example.test', 'another-Password-9', 'customers')['id'])->toBe($this->order->customerId())
			// And the mailed link ends with it.
			->and(($this->open)())->toContain('forgot-password');
	});

	it('opens nothing when it is not this site\'s, was changed, or has run out', function (string $token): void {
		expect(($this->open)('/commerce/account/' . $token))->toContain('forgot-password');
	})->with([
		'made up' => ['nonsense'],
		'changed' => [fn (): string => substr(basename($this->path), 0, -4) . 'AAAA'],
		'run out' => [fn (): string => $this->c->get(SignedToken::class)->sign('commerce-account', ['c' => 'customers', 'id' => $this->order->customerId(), 'h' => $this->order->flags()['accountMade']], time() - 60)],
		'another purpose' => [fn (): string => $this->c->get(SignedToken::class)->sign('commerce-order', ['c' => 'customers', 'id' => $this->order->customerId(), 'h' => $this->order->flags()['accountMade']], time() + 600)],
	]);

	it('opens nothing for an account that staff have switched off', function (): void {
		($this->asSystem)(fn () => $this->c->get(ObjectUpdater::class)->updateObject('customers', $this->order->customerId(), ['active' => false] + ($this->accountOf)($this->order)));

		expect(($this->open)())->toContain('forgot-password');
	});

	it('is given to a mailer only for the whole order that made the account', function (): void {
		$whole = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('orders', $this->order->id())->toArray();

		expect(renderTwig('{{ cms.commerce.accountUrl(data) }}', ['data' => $whole]))->toContain('/commerce/account/')
			// A page that names an order, or an account, gets nothing.
			->and(renderTwig('{{ cms.commerce.accountUrl(data) }}', ['data' => ['id' => $this->order->id()]]))->toBe('')
			->and(renderTwig('{{ cms.commerce.accountUrl(data) }}', ['data' => ['id' => 'pat']]))->toBe('')
			->and(renderTwig('{{ cms.commerce.accountUrl("pat") }}'))->toBe('');
	});

	it('is in the email the store ships, which the installer puts on the site', function (): void {
		$whole  = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('orders', $this->order->id())->toArray();
		$mailer = $this->c->get(ObjectFetcher::class)->fetchObjectFromDisk('mailer', 'commerce-account')->toArray();

		expect(renderTwig($mailer['to'], ['data' => $whole]))->toBe('new@example.test')
			->and(html_entity_decode(renderTwig($mailer['bodyHtml'], ['data' => $whole])))->toContain('Set your password', '/commerce/account/', 'new@example.test')
			->and(renderTwig($mailer['bodyText'], ['data' => $whole]))->toContain('Set your password:', '/commerce/account/');
	});
});

describe('the checkout form', function (): void {
	beforeEach(function (): void {
		postJson('/commerce/cart/add', ['productId' => 'ebook', 'variantId' => '', 'qty' => 1]);
	});

	it('tells a guest that an account will be made for their email', function (): void {
		expect(renderTwig('{{ cms.cart.checkoutForm() }}'))
			->toContain('id="commerce-checkout-account-note"', 'An account will be created for this email address', 'aria-describedby="commerce-checkout-account-note"');
	});

	it('says it in the store\'s own words when the page gives them', function (): void {
		expect(renderTwig('{{ cms.cart.checkoutForm({accountNote: "Wir legen ein Konto für <Sie> an."}) }}'))
			->toContain('Wir legen ein Konto für &lt;Sie&gt; an.')
			->not->toContain('An account will be created');
	});

	it('says nothing when no account will be made', function (array $commerce, bool $signedIn): void {
		($this->set)($commerce);
		if ($signedIn) {
			$this->c->get(ActorContext::class)->set(new Actor(ActorKind::Member, 'pat', 'customers'));
		}

		expect(renderTwig('{{ cms.cart.checkoutForm() }}'))->toContain('name="email"')->not->toContain('commerce-checkout-account-note');
	})->with([
		'the setting is off'      => [['guestAccounts' => false], false],
		'no customer collection'  => [['customerCollection' => ''], false],
		'the buyer is signed in'  => [[], true],
	]);
});
