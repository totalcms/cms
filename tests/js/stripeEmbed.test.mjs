import { mount } from '../../resources/extensions/totalcms/stripe/assets/embed.js';

//-----------------------------------------------
// The Stripe extension's module for on-page checkout. commerce.js imports
// it and calls mount(el, config). It loads Stripe's own script (which may
// only come from js.stripe.com), then asks Stripe for its checkout form,
// in the look the store chose, and mounts it in the element. Stripe is a
// stub here: jsdom loads no scripts, so each test says when the script
// "arrives".
//-----------------------------------------------

const CONFIG = { publishableKey: 'pk_test_123', clientSecret: 'cs_test_secret', scriptUrl: 'https://js.stripe.com/endive/stripe.js' };

let form;
let actions;
let loaded;
let checkout;
let stripe;

/** Stripe's script has loaded: the tag says so, and `Stripe` exists. */
function arrive() {
	window.Stripe = vi.fn(() => stripe);
	document.querySelector('script[src^="https://js.stripe.com/"]').dispatchEvent(new Event('load'));
}

beforeEach(() => {
	document.head.innerHTML = '';
	document.body.innerHTML = '<div id="commerce-checkout"></div>';
	delete window.Stripe;
	form     = { mount: vi.fn(), on: vi.fn(), destroy: vi.fn() };
	actions  = { confirm: vi.fn() };
	loaded   = { type: 'success', actions };
	checkout = { createForm: vi.fn(() => form), loadActions: vi.fn(async () => loaded) };
	stripe   = { initCheckoutFormSdk: vi.fn(() => checkout) };
});

describe('stripe embed', () => {
	test('asks Stripe for its checkout form with the client secret, and mounts it on the element', async () => {
		const el      = document.getElementById('commerce-checkout');
		const mounted = mount(el, CONFIG);
		arrive();
		await mounted;

		expect(window.Stripe).toHaveBeenCalledWith('pk_test_123');
		expect(stripe.initCheckoutFormSdk).toHaveBeenCalledTimes(1);
		expect(stripe.initCheckoutFormSdk).toHaveBeenCalledWith({ clientSecret: 'cs_test_secret' });
		expect(form.mount).toHaveBeenCalledWith(el);
	});

	test('gives the form the look the store chose', async () => {
		const appearance = { theme: 'night', variables: { colorBackground: '#161616', colorPrimary: '#e0733a' } };
		const mounted    = mount(document.getElementById('commerce-checkout'), { ...CONFIG, appearance });
		arrive();
		await mounted;

		expect(stripe.initCheckoutFormSdk).toHaveBeenCalledWith({ clientSecret: 'cs_test_secret', appearance });
	});

	// Stripe's form has the Pay button, and the page confirms the payment when it is pressed.
	test('confirms the payment when the buyer presses the form\'s button', async () => {
		const mounted = mount(document.getElementById('commerce-checkout'), CONFIG);
		arrive();
		await mounted;

		expect(form.on).toHaveBeenCalledWith('confirm', expect.any(Function));
		const pressed = { paymentMethod: 'card' };
		form.on.mock.calls[0][1](pressed);
		expect(actions.confirm).toHaveBeenCalledWith({ formConfirmEvent: pressed });
	});

	test('fails, and takes the form away, when Stripe cannot open the checkout', async () => {
		loaded        = { type: 'error', error: { message: 'This checkout has expired.' } };
		const mounted = mount(document.getElementById('commerce-checkout'), CONFIG);
		arrive();

		await expect(mounted).rejects.toThrow('This checkout has expired.');
		expect(form.destroy).toHaveBeenCalledTimes(1);
		expect(form.on).not.toHaveBeenCalled();
	});

	test('adds the script tag once across two calls', async () => {
		const el     = document.getElementById('commerce-checkout');
		const first  = mount(el, CONFIG);
		const second = mount(el, CONFIG);
		arrive();
		await Promise.all([first, second]);
		await mount(el, CONFIG);

		expect(document.querySelectorAll('script[src="https://js.stripe.com/endive/stripe.js"]')).toHaveLength(1);
	});

	test('loads Stripe only from js.stripe.com', async () => {
		const el = document.getElementById('commerce-checkout');

		await expect(mount(el, { ...CONFIG, scriptUrl: 'https://js.stripe.com.elsewhere.example/stripe.js' })).rejects.toThrow('js.stripe.com');
		expect(document.querySelectorAll('script')).toHaveLength(0);
	});

	test('fails when the script cannot be loaded, and can be tried again', async () => {
		const el      = document.getElementById('commerce-checkout');
		const mounted = mount(el, CONFIG);
		document.querySelector('script').dispatchEvent(new Event('error'));

		await expect(mounted).rejects.toThrow('could not be loaded');
		expect(document.querySelectorAll('script')).toHaveLength(0);

		const again = mount(el, CONFIG);
		arrive();
		await again;
		expect(form.mount).toHaveBeenCalledWith(el);
	});
});
