<?php

declare(strict_types=1);

use Monolog\Level;
use TotalCMS\Domain\Session\Service\PhpSession;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Fakes\FakeSubscriptionProvider;
use TotalCMS\Domain\Auth\Actor\Data\Actor;
use TotalCMS\Domain\Auth\Actor\Service\ActorContext;
use TotalCMS\Domain\Builder\Service\BuilderInstaller;
use TotalCMS\Domain\Collection\Service\CollectionFetcher;
use TotalCMS\Domain\Commerce\Order\Data\OrderData;
use TotalCMS\Domain\Commerce\Order\Repository\OrderRepository;
use TotalCMS\Domain\Commerce\Order\Service\OrderAccess;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEvent;
use TotalCMS\Domain\Commerce\Payment\Data\PaymentEventType;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentEventProcessor;
use TotalCMS\Domain\Commerce\Payment\Service\PaymentProviderRegistry;
use TotalCMS\Domain\Commerce\Store\Service\BuiltInPage;
use TotalCMS\Domain\Commerce\Store\Data\PageSurface;
use TotalCMS\Domain\Commerce\Store\Service\BusinessDetails;
use TotalCMS\Domain\Commerce\Store\Service\CommerceSettings;
use TotalCMS\Domain\Index\Service\IndexReader;
use TotalCMS\Domain\Object\Service\ObjectFetcher;
use TotalCMS\Domain\Object\Service\ObjectSaver;
use TotalCMS\Domain\Object\Service\ObjectUpdater;
use TotalCMS\Domain\Security\CSRF\CSRFTokenManager;
use TotalCMS\Domain\Seo\Service\SeoSettingsLoader;
use TotalCMS\Domain\Translation\TranslationService;
use TotalCMS\Factory\LogChannel;
use TotalCMS\Factory\LoggerFactory;
use TotalCMS\Support\Config;

use function TotalCMS\Slim\Pest\get;
use function TotalCMS\Slim\Pest\post;
use function TotalCMS\Slim\Pest\postJson;
use function TotalCMS\Slim\Pest\withHeader;

/*
 * On-page checkout: the buyer pays inside the store's own page. Everything
 * behind it is the hosted checkout: the same order, the same session at the
 * provider, the same webhook. Only where the payment form shows is different.
 */

beforeEach(function (): void {
	if (session_status() === PHP_SESSION_ACTIVE) {
		session_destroy();
	}
	bootCommerceStore();
	$this->c      = $this->app->getContainer();
	$this->orders = $this->c->get(OrderRepository::class);
	$this->c->get(ActorContext::class)->set(Actor::anonymous());
	withHeader('X-CSRF-Token', $this->c->get(CSRFTokenManager::class)->getToken());

	// A provider that can mount its form in the page, beside the plain one.
	$this->embeds = new FakeSubscriptionProvider(embedded: true, id: 'embeds');
	$this->c->get(PaymentProviderRegistry::class)->register($this->embeds);
	$this->mode = function (string $mode): void {
		$config           = $this->c->get(Config::class);
		$config->commerce = ['providers' => ['embeds', 'fake'], 'checkoutMode' => $mode] + $config->commerce;
	};
	($this->mode)('embedded');

	postJson('/commerce/cart/add', ['productId' => 'mug']);
	$this->buy  = fn (string $provider = 'embeds', array $headers = []) => post('/commerce/checkout', ['provider' => $provider, 'email' => 'a@example.com', 'shippingAddress' => ['country' => 'US']], $headers);
	$this->only = function (): OrderData {
		$rows = array_values($this->c->get(IndexReader::class)->fetchIndex('orders')->objects->all());
		expect($rows)->toHaveCount(1);

		return $this->orders->find((string)$rows[0]['id']);
	};
	$this->pay = fn (OrderData $order): string => "/commerce/pay/{$order->id()}?t=" . rawurlencode($this->c->get(OrderAccess::class)->token($order));
});

it('asks the provider for an embedded session', function (): void {
	$res   = ($this->buy)();
	$order = ($this->only)();

	expect($this->embeds->checkouts)->toHaveCount(1)
		->and($this->embeds->checkouts[0]->uiMode)->toBe('embedded')
		->and($this->embeds->checkouts[0]->returnUrl)->toContain("/commerce/return/{$order->id()}?t=")
		->and($this->embeds->checkouts[0]->total->amount())->toBe(1250)
		->and($res->getStatusCode())->toBe(303)
		->and($res->getHeaderLine('Location'))->toContain("/commerce/pay/{$order->id()}?t=")
		->and($order->providerClientSecret())->toBe('secret_' . $order->id())
		->and($order->providerSessionRef())->toBe('cs_fake_' . $order->id())
		->and($order->paymentStatus())->toBe('pending');
});

it('writes the pay page in the language the order was bought in, on a site in another', function (): void {
	($this->buy)('embeds', ['X-Locale' => 'de-DE']);
	$order = ($this->only)();

	$html = (string)get(($this->pay)($order))->getBody();

	expect($order->locale())->toBe('de_DE')
		->and($html)->toContain('<html lang="de-DE">')
		->toContain(htmlspecialchars(commerceText('de_DE')->say('label.total'), ENT_QUOTES))
		->and($this->c->get(TranslationService::class)->getLocale())->toBe('en_US');
});

it('swaps in the mount fragment for HTMX with no redirect header', function (): void {
	$res   = ($this->buy)('embeds', ['HX-Request' => 'true']);
	$order = ($this->only)();
	$html  = (string)$res->getBody();

	expect($res->getStatusCode())->toBe(200)
		->and($res->hasHeader('HX-Redirect'))->toBeFalse()
		->and($res->getHeaderLine('HX-Retarget'))->toBe('#commerce-checkout-form')
		->and($res->getHeaderLine('HX-Reswap'))->toBe('outerHTML')
		->and($html)->toContain('id="commerce-checkout"', 'data-commerce-embed', 'data-module="/fake/embed.js"')
		->and(html_entity_decode($html))->toContain('"clientSecret":"secret_' . $order->id() . '"')
		// The provider named no color for its form, so the element names none.
		->and($html)->not->toContain('data-background', '--commerce-checkout-bg');
});

// The page the form is swapped into was rendered before the provider was
// asked, so the element itself says the color the form is drawn on.
it('says the color the provider draws its form on, on the element swapped into the page', function (): void {
	$this->embeds->background = '#0b1d3a';
	$html                     = (string)($this->buy)('embeds', ['HX-Request' => 'true'])->getBody();

	expect($html)->toContain('data-background="#0b1d3a"', 'style="--commerce-checkout-bg: #0b1d3a"');
});

it('gives a script what it needs to mount the form itself', function (): void {
	$res   = ($this->buy)('embeds', ['Accept' => 'application/json']);
	$order = ($this->only)();
	$json  = json_decode((string)$res->getBody(), true);

	expect($json['embed'])->toBe(['moduleUrl' => '/fake/embed.js', 'config' => ['clientSecret' => 'secret_' . $order->id()], 'background' => ''])
		->and($json['payUrl'])->toContain("/commerce/pay/{$order->id()}?t=")
		->and($json)->not->toHaveKey('redirectUrl');
});

it('tells the buyer on the pay page that tax comes at payment, when it is left to the provider', function (): void {
	$config              = $this->c->get(Config::class);
	$config->commerce    = ['taxMode' => 'exclusive', 'taxBy' => 'provider'] + $config->commerce;
	$this->embeds->tax   = true;
	($this->buy)();

	expect((string)get(($this->pay)(($this->only)()))->getBody())->toContain('Tax is worked out when you pay');
});

describe('the pay page', function (): void {
	beforeEach(function (): void {
		($this->buy)();
		$this->order = ($this->only)();
	});

	it('mounts the provider\'s form for the order', function (): void {
		$res  = get(($this->pay)($this->order));
		$html = (string)$res->getBody();

		expect($res->getStatusCode())->toBe(200)
			->and($html)->toContain('data-commerce-embed', 'data-module="/fake/embed.js"', 'Order 1001', '$12.50', '/assets/commerce.js', "/commerce/cancel/{$this->order->id()}?t=")
			->and($html)->not->toContain('htmx')
			->and(html_entity_decode($html))->toContain('"clientSecret":"secret_' . $this->order->id() . '"');
	});

	it('is a light page whatever the browser\'s dark mode, for a provider whose form names no color', function (): void {
		$html = (string)get(($this->pay)($this->order))->getBody();

		// The provider's form is a frame the page cannot style, and it is white.
		expect($html)->toContain('color-scheme: light;', '--commerce-card: #ffffff;', '--commerce-behind: #f5f5f5;', '--commerce-text: #1c1c1c;')
			->and($html)->not->toContain('prefers-color-scheme');
	});

	it('takes the color the provider draws its form on, with text that reads on it', function (): void {
		$this->embeds->background = '#0B1D3A';
		$html                     = (string)get(($this->pay)($this->order))->getBody();

		expect($html)->toContain('color-scheme: dark;', '--commerce-card: #0b1d3a;', '--commerce-text: #ececec;')
			->and($html)->not->toContain('#ffffff', 'prefers-color-scheme');
	});

	it('lists the order above the form', function (): void {
		$html = (string)get(($this->pay)($this->order))->getBody();

		expect($html)->toContain('class="commerce-order-lines"', 'Mug', '<div class="commerce-page">')
			// One of a thing is not counted out.
			->and($html)->not->toContain('&times;');
	});

	it('says whose store it is, and leads back to the cart from the top of the page', function (): void {
		$html = (string)get(($this->pay)($this->order))->getBody();
		$name = $this->c->get(BusinessDetails::class)->name();

		expect($name)->not->toBe('')
			->and($html)->toContain('class="commerce-page-store"', htmlspecialchars($name), 'class="commerce-page-aside commerce-pay-back"', 'Loading the payment form');
	});

	it('draws the order page a buyer comes back to in the same color', function (): void {
		$this->embeds->background = '#0B1D3A';
		$return                   = "/commerce/return/{$this->order->id()}?t=" . rawurlencode($this->c->get(OrderAccess::class)->token($this->order));
		$html                     = (string)get($return)->getBody();

		expect($html)->toContain('color-scheme: dark;', '--commerce-card: #0b1d3a;', 'Order 1001')
			->and($html)->not->toContain('prefers-color-scheme');
	});

	it('leads a buyer whose payment failed back to their cart', function (): void {
		$this->c->get(PaymentEventProcessor::class)->process(new PaymentEvent('embeds', 'evt_1', PaymentEventType::Failed, $this->order->id(), $this->order->grandTotalMoney(), 'ref', 'pi_1'));
		$return = "/commerce/return/{$this->order->id()}?t=" . rawurlencode($this->c->get(OrderAccess::class)->token($this->order));
		$html   = (string)get($return)->getBody();

		expect($html)->toContain('commerce-order-failed', 'commerce-page-bad', 'did not go through', "/commerce/cancel/{$this->order->id()}?t=", 'Go back to your cart')
			->and($html)->not->toContain('hx-get');
	});

	it('says nothing of tax when the store works out its own', function (): void {
		expect((string)get(($this->pay)($this->order))->getBody())->not->toContain('Tax is worked out when you pay');
	});

	it('reuses the stored session on reload', function (): void {
		$first  = (string)get(($this->pay)($this->order))->getBody();
		$second = (string)get(($this->pay)($this->order))->getBody();

		expect($this->embeds->checkouts)->toHaveCount(1)
			->and(($this->only)()->id())->toBe($this->order->id())
			->and(html_entity_decode($second))->toContain('"clientSecret":"secret_' . $this->order->id() . '"')
			->and(substr_count($first, 'data-commerce-embed'))->toBe(1);
	});

	it('requires a valid token on the pay page', function (string $query): void {
		expect(get("/commerce/pay/{$this->order->id()}{$query}")->getStatusCode())->toBe(404);
	})->with(['', '?t=forged']);

	describe('with a page of the store\'s own chosen in Settings', function (): void {
		beforeEach(function (): void {
			// A page record as the admin's template select saves it: the
			// template's short name, which the page router makes into
			// pages/{name}.twig.
			$this->ownPage = function (string $setting, string $id, string $template, ?string $twig): void {
				if ($twig !== null) {
					$file = cmsDataDir() . "/builder/pages/{$template}.twig";
					is_dir(dirname($file)) || mkdir(dirname($file), 0755, true);
					file_put_contents($file, $twig);
				}
				$this->c->get(BuilderInstaller::class)->ensurePagesCollection();
				$this->c->get(ObjectSaver::class)->saveObject('builder-pages', ['id' => $id, 'title' => 'Our ' . $id, 'route' => '/' . $id, 'template' => $template]);
				$config           = $this->c->get(Config::class);
				$config->commerce = [$setting => $id] + $config->commerce;
			};
		});

		it('shows the page chosen as Payment Page', function (): void {
			($this->ownPage)('payPage', 'pay', 'pay', '<main id="own-pay">{{ page.title }} for order {{ order.number }}: {{ embed.moduleUrl }}</main>');

			$html = (string)get(($this->pay)($this->order))->getBody();

			expect($html)->toContain('<main id="own-pay">Our pay for order 1001: /fake/embed.js</main>')
				->and($html)->not->toContain('data-commerce-embed');
		});

		it('tells the store\'s own page the color of the provider\'s form, to match it or not', function (): void {
			$this->embeds->background = '#0b1d3a';
			// A template name of its own: the compiled copy of another test's page is not re-read.
			($this->ownPage)('payPage', 'pay', 'pay-colors', '<main style="background: {{ embed.background }}">{{ surface is defined ? "core colors" : "own colors" }}</main>');

			expect((string)get(($this->pay)($this->order))->getBody())->toContain('<main style="background: #0b1d3a">own colors</main>');
		});

		it('shows the page chosen as Order Page, also from a template in a folder', function (): void {
			($this->ownPage)('returnPage', 'order-status', 'account/order', '<main id="own-order">{{ page.title }}: order {{ order.number }}</main>');

			$token = rawurlencode($this->c->get(OrderAccess::class)->token($this->order));
			$html  = (string)get("/commerce/return/{$this->order->id()}?t={$token}")->getBody();

			expect($html)->toContain('<main id="own-order">Our order-status: order 1001</main>');
		});

		it('shows the built-in page, and says why in the Commerce log, when the chosen page has no template file', function (): void {
			($this->ownPage)('payPage', 'pay', 'gone', null);
			$logged = new ArrayObject();
			$logger = new class ($logged) extends AbstractLogger {
				/** @param ArrayObject<int,string> $logged */
				public function __construct(private readonly ArrayObject $logged)
				{
				}

				public function log($level, string|Stringable $message, array $context = []): void
				{
					$this->logged->append($level . ': ' . $message . ' ' . json_encode($context));
				}
			};
			$this->c->set(LoggerFactory::class, new class ($logger) extends LoggerFactory {
				public function __construct(private readonly LoggerInterface $recording)
				{
				}

				public function channelLogger(LogChannel $channel, ?Level $level = null): LoggerInterface
				{
					return $channel === LogChannel::Commerce ? $this->recording : new NullLogger();
				}
			});

			$html = (string)get(($this->pay)($this->order))->getBody();

			expect($html)->toContain('data-commerce-embed')
				->and($logged->getArrayCopy())->toHaveCount(1)
				->and($logged[0])->toStartWith('warning: ')->toContain('"page":"pay"', 'pages\\/gone.twig');
		});
	});

	it('leaves the pay page once the order is paid', function (): void {
		$this->c->get(PaymentEventProcessor::class)->process(new PaymentEvent('embeds', 'evt_1', PaymentEventType::Paid, $this->order->id(), $this->order->grandTotalMoney(), 'ref', 'pi_1'));
		$res = get(($this->pay)($this->order));

		expect($res->getStatusCode())->toBe(303)->and($res->getHeaderLine('Location'))->toContain("/commerce/return/{$this->order->id()}?t=");
	});

	it('clears the client secret when the order leaves pending', function (PaymentEventType $type): void {
		$this->c->get(PaymentEventProcessor::class)->process(new PaymentEvent('embeds', 'evt_1', $type, $this->order->id(), $this->order->grandTotalMoney(), 'ref', 'pi_1'));

		expect($this->orders->find($this->order->id())->providerClientSecret())->toBe('');
	})->with([PaymentEventType::Paid, PaymentEventType::Expired, PaymentEventType::Failed]);

	it('clears the client secret of an order a newer checkout replaced', function (): void {
		($this->buy)();
		$stale = $this->orders->find($this->order->id());

		expect($stale->status())->toBe('canceled')->and($stale->providerClientSecret())->toBe('');
	});

	it('never shows the client secret through the order a template is given', function (): void {
		$token = $this->c->get(OrderAccess::class)->token($this->order);
		$this->c->get(PhpSession::class)->isStarted() || $this->c->get(PhpSession::class)->start();

		expect(renderTwig('{{ cms.commerce.order(id, token)|json_encode }}', ['id' => $this->order->id(), 'token' => $token]))->not->toContain('secret_');
	});

	it('gives a custom pay page the same mount', function (): void {
		$vars = ['order' => $this->order->forBuyer(), 'token' => $this->c->get(OrderAccess::class)->token($this->order)];

		expect(renderTwig('{{ cms.commerce.embed(order, token) }}', $vars))->toContain('data-commerce-embed', 'data-module="/fake/embed.js"');
	});

	it('gives a template nothing to mount without the order\'s signed link', function (): void {
		$vars = ['order' => $this->order->forBuyer(), 'token' => $this->c->get(OrderAccess::class)->token($this->order)];

		expect(renderTwig('[{{ cms.commerce.embed(order) }}][{{ cms.commerce.embed(order, "forged") }}][{{ cms.commerce.embed({id: "no-such-order"}, token) }}][{{ cms.commerce.embed({}, token) }}]', $vars))->toBe('[][][][]');
	});
});

it('falls back to hosted for a provider that cannot embed', function (): void {
	$res = ($this->buy)('fake');

	expect($this->fakeProvider->checkouts[0]->uiMode)->toBe('hosted')
		->and($this->fakeProvider->checkouts[0]->returnUrl)->toBe('')
		->and($res->getStatusCode())->toBe(303)
		->and($res->getHeaderLine('Location'))->toStartWith('https://pay.example/')
		->and(($this->only)()->providerClientSecret())->toBe('');
});

it('stays hosted when checkoutMode is hosted', function (): void {
	($this->mode)('hosted');
	$res = ($this->buy)('embeds');

	expect($this->embeds->checkouts[0]->uiMode)->toBe('hosted')
		->and($res->getStatusCode())->toBe(303)
		->and($res->getHeaderLine('Location'))->toStartWith('https://pay.example/');
});

it('gives the checkout form an id the mount can take the place of', function (): void {
	$this->c->get(PhpSession::class)->isStarted() || $this->c->get(PhpSession::class)->start();

	expect(renderTwig('{{ cms.cart.checkoutForm() }}'))->toContain('id="commerce-checkout-form"');
});

describe('what the built-in pages are drawn with', function (): void {
	it('are light for a store whose providers name no color', function (): void {
		$vars = $this->c->get(BuiltInPage::class)->vars('embeds');

		expect($vars['surface']->background)->toBe('#ffffff')
			->and($vars['surface']->dark)->toBeFalse()
			->and($vars['store']['name'])->toBe($this->c->get(BusinessDetails::class)->name())
			->and($vars['store']['url'])->toEndWith('/')
			->and($vars['store']['logo'])->toBe('');
	});

	it('are the color the page\'s own provider draws its checkout on', function (): void {
		$this->embeds->background = '#0b1d3a';

		expect($this->c->get(BuiltInPage::class)->vars('embeds')['surface']->background)->toBe('#0b1d3a');
	});

	it('are the store\'s color for a page with no provider of its own: a free order, a dead download link', function (string $provider): void {
		$this->embeds->background = '#0b1d3a';

		expect($this->c->get(BuiltInPage::class)->vars($provider)['surface']->background)->toBe('#0b1d3a');
	})->with(['free', 'fake', '', 'no-such-provider']);

	it('do not take the color of a provider the store has switched off', function (): void {
		$this->embeds->background = '#0b1d3a';
		$config                   = $this->c->get(Config::class);
		$config->commerce         = ['providers' => ['fake']] + $config->commerce;

		expect($this->c->get(BuiltInPage::class)->vars('fake')['surface']->background)->toBe('#ffffff');
	});

	it('shows the Logo of the Site SEO settings, and the site\'s Icon when it has none', function (array $images, string $logo): void {
		$seo = $this->createStub(SeoSettingsLoader::class);
		$seo->method('imageSrc')->willReturnCallback(static fn (string $property): string => $images[$property] ?? '');

		expect((new BusinessDetails($this->c->get(CommerceSettings::class), $seo))->logo())->toBe($logo);
	})->with([
		'a logo and an icon' => [['organizationLogo' => '/imageworks/logo.png', 'icon' => '/imageworks/icon.png'], '/imageworks/logo.png'],
		'an icon alone'      => [['icon' => '/imageworks/icon.png'], '/imageworks/icon.png'],
		'neither'            => [[], ''],
	]);

	// The page is the site's own. A copy of the site on another host, or a
	// Base URL that is not the site's yet, must not send the logo elsewhere.
	it('loads the logo from the site the page is on, not from the Base URL of the SEO settings', function (): void {
		$seo = [
			'id'               => 'seo-site',
			'baseUrl'          => 'https://somewhere-else.example',
			'organizationLogo' => ['name' => 'logo.png', 'size' => 10, 'width' => 600, 'height' => 200, 'mime' => 'image/png'],
		];
		$this->c->get(ActorContext::class)->runAs(Actor::system(), function () use ($seo): void {
			$this->c->get(CollectionFetcher::class)->fetchOrCreateReserved('seo-site');
			$this->c->get(ObjectFetcher::class)->existsObject('seo-site', 'seo-site')
				? $this->c->get(ObjectUpdater::class)->updateObject('seo-site', 'seo-site', $seo)
				: $this->c->get(ObjectSaver::class)->saveObject('seo-site', $seo);
		});

		$logo = $this->c->get(BuiltInPage::class)->vars()['store']['logo'];

		expect($logo)->toStartWith('/imageworks/seo-site/seo-site/organizationLogo.png?h=96')
			->not->toContain('somewhere-else.example')
			->and($this->c->get(SeoSettingsLoader::class)->imageUrl('organizationLogo', ['h' => 96]))->toStartWith('https://somewhere-else.example/');
	});

	it('prints the store\'s name when the SEO record cannot be read', function (): void {
		$seo = $this->createStub(SeoSettingsLoader::class);
		$seo->method('imageSrc')->willThrowException(new RuntimeException('no record'));

		expect((new BusinessDetails($this->c->get(CommerceSettings::class), $seo))->logo())->toBe('');
	});

	it('draws the logo in place of the name, with the name as its text', function (): void {
		$vars = ['store' => ['name' => 'Larkspur & Co', 'logo' => 'https://site.test/logo.png?h=96&fit=max', 'url' => 'https://site.test/'], 'surface' => PageSurface::on('')];
		$html = renderTwig("{% include 'commerce/download-problem.twig' %}", $vars + ['reason' => 'invalid', 'number' => null]);

		expect($html)->toContain('<a class="commerce-page-store" href="https://site.test/"><img src="https://site.test/logo.png?h=96&amp;fit=max" alt="Larkspur &amp; Co"></a>', '<title>Download · Larkspur &amp; Co</title>')
			->and($html)->not->toContain('prefers-color-scheme');
	});
});
