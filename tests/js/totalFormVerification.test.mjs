import TotalForm from '../../javascript/totalform/totalform.js';

//-----------------------------------------------
// A public sign-up that needs email verification answers with
// `meta.requiresVerification`: the account exists, nobody is signed in. The
// form has to finish (leave the processing state), show the author's
// "check your email" element, and send nothing more: an upload from a visitor
// who is not signed in gets a 401.
//
// The real after-save methods run against stub fields; the page is the markup
// the form builder emits, a container <div> around the <form>, with the
// author's message after `{{ form.build() }}` as the docs show it.
//-----------------------------------------------

const VERIFY = { data: { id: '7', active: false }, meta: { requiresVerification: true } };

function page(message = '<div data-verification-message hidden>Check your email</div>') {
	document.body.innerHTML = `
		<main>
			<div id="form-1-container"><form id="form-1" class="totalform processing"><input name="email"></form></div>
			${message}
		</main>`;
	return document.querySelector('form');
}

function photoField() {
	return {
		property     : 'image',
		saved        : vi.fn(),
		isUnsaved    : vi.fn(() => true),
		updateAPIUrl : vi.fn(),
		droplet      : {
			isComplete       : vi.fn(() => false),
			onQueueComplete  : vi.fn(),
			autoProcessQueue : vi.fn(),
			processQueue     : vi.fn(),
		},
	};
}

function registerForm(element, droplets = []) {
	const form = Object.create(TotalForm.prototype);
	form.form     = element;
	form.states   = ['unsaved', 'success', 'error', 'processing'];
	form.state    = 'processing';
	form.id       = '';
	form.fields   = [{ property: 'email', saved: vi.fn(), isUnsaved: () => false }, ...droplets];
	form.droplets = droplets;
	form.setId    = vi.fn(function (id) { this.id = id; });
	form.isEditMode         = vi.fn(() => false);
	form.isTemplateEditMode = vi.fn(() => false);
	form.setupEditMode      = vi.fn();
	form.runActions         = vi.fn(() => Promise.resolve());
	return form;
}

describe('a sign-up that needs email verification', () => {
	test('leaves the processing state and tells the page it succeeded', () => {
		const form = registerForm(page());
		const succeeded = vi.fn();
		form.form.addEventListener('success', succeeded);

		form.afterSave(VERIFY);

		expect(form.form.classList.contains('processing')).toBe(false);
		expect(form.state).toBe('success');
		expect(succeeded).toHaveBeenCalledTimes(1);
	});

	test('shows a message placed after the built form', () => {
		const form = registerForm(page());

		form.afterSave(VERIFY);

		expect(document.querySelector('[data-verification-message]').hidden).toBe(false);
	});

	test('shows the message nearest the form when the page has more than one', () => {
		document.body.innerHTML = `
			<section><div data-verification-message hidden id="other">Other</div></section>
			<section>
				<div id="form-1-container"><form id="form-1" class="totalform processing"></form></div>
				<div data-verification-message hidden id="mine">Mine</div>
			</section>`;
		const form = registerForm(document.querySelector('form'));

		form.afterSave(VERIFY);

		expect(document.getElementById('mine').hidden).toBe(false);
		expect(document.getElementById('other').hidden).toBe(true);
	});

	test('does not turn into an edit form or run the after-save actions', () => {
		const form = registerForm(page());

		form.afterSave(VERIFY);

		expect(form.setupEditMode).not.toHaveBeenCalled();
		expect(form.runActions).not.toHaveBeenCalled();
	});

	test('does not send a queued photo, which the server would refuse', () => {
		const photo = photoField();
		const form  = registerForm(page(), [photo]);

		form.afterSave(VERIFY);

		expect(photo.droplet.processQueue).not.toHaveBeenCalled();
		expect(photo.droplet.autoProcessQueue).not.toHaveBeenCalled();
		expect(form.state).toBe('success');
		expect(document.querySelector('[data-verification-message]').hidden).toBe(false);
	});

	test('still announces itself to custom scripts', () => {
		const form = registerForm(page());
		const heard = vi.fn();
		document.addEventListener('cms:form:verification-required', heard, { once: true });

		form.afterSave(VERIFY);

		expect(heard).toHaveBeenCalledTimes(1);
		expect(heard.mock.calls[0][0].detail.response).toBe(VERIFY);
	});
});

describe('a sign-up with no verification', () => {
	test('still sends a queued photo before finishing', () => {
		const photo = photoField();
		const form  = registerForm(page(), [photo]);

		form.afterSave({ data: { id: '7' } });

		expect(photo.droplet.processQueue).toHaveBeenCalledTimes(1);
	});
});
