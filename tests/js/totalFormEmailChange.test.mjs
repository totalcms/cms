import TotalForm from '../../javascript/totalform/totalform.js';

//-----------------------------------------------
// On a collection that requires email verification, a member's change of
// their own email is not saved: the record keeps its address and the answer
// carries `meta.emailChangePending` with the address that waits. Everything
// else on the form did save, so the form finishes as usual. It also has to
// show the author's "check your inbox" element, put the stored address back
// in the email field (the form would otherwise show an address the account
// does not have), and tell custom scripts.
//-----------------------------------------------

const HELD = {
	data : { id: 'sam', email: 'old@example.test' },
	meta : { emailChangePending: true, pendingEmail: 'new@example.test' },
};

function page(message = '<p data-email-change-message hidden>Confirm at <span data-pending-email></span></p>') {
	document.body.innerHTML = `
		<main>
			<div id="form-1-container"><form id="form-1" class="totalform processing"><input name="email"></form></div>
			${message}
		</main>`;
	return document.querySelector('form');
}

function profileForm(element) {
	const form = Object.create(TotalForm.prototype);
	form.form     = element;
	form.states   = ['unsaved', 'success', 'error', 'processing'];
	form.state    = 'processing';
	form.id       = 'sam';
	form.settings = { actions: { new: [], edit: [{ action: 'message' }] } };
	form.fields   = [
		{ property: 'name', saved: vi.fn(), setSavedValue: vi.fn(), isUnsaved: () => false },
		{ property: 'email', saved: vi.fn(), setSavedValue: vi.fn(), isUnsaved: () => false },
	];
	form.droplets = [];
	form.isEditMode         = vi.fn(() => true);
	form.isTemplateEditMode = vi.fn(() => false);
	form.setupEditMode      = vi.fn();
	form.success            = vi.fn();
	form.runActions         = vi.fn(() => Promise.resolve());
	return form;
}

describe('a profile save whose email change waits for confirmation', () => {
	test('shows the message placed after the built form, with the address that waits', () => {
		const form = profileForm(page());

		form.afterSave(HELD);

		expect(document.querySelector('[data-email-change-message]').hidden).toBe(false);
		expect(document.querySelector('[data-pending-email]').textContent).toBe('new@example.test');
	});

	test('puts the stored address back in the email field without making it dirty', () => {
		const form = profileForm(page());

		form.afterSave(HELD);

		expect(form.fields[1].setSavedValue).toHaveBeenCalledWith('old@example.test');
		expect(form.fields[0].setSavedValue).not.toHaveBeenCalled();
	});

	test('still runs the form\'s after-save actions: the rest of the save went through', () => {
		const form = profileForm(page());

		form.afterSave(HELD);

		expect(form.runActions).toHaveBeenCalledWith([{ action: 'message' }]);
	});

	test('announces itself to custom scripts', () => {
		const form  = profileForm(page());
		const heard = vi.fn();
		document.addEventListener('cms:form:email-change-pending', heard, { once: true });

		form.afterSave(HELD);

		expect(heard).toHaveBeenCalledTimes(1);
		expect(heard.mock.calls[0][0].detail).toEqual({ response: HELD, pendingEmail: 'new@example.test' });
	});

	test('works on a page with no message element', () => {
		const form = profileForm(page(''));

		expect(() => form.afterSave(HELD)).not.toThrow();
		expect(form.runActions).toHaveBeenCalled();
	});
});

describe('a profile save with no held email change', () => {
	test('leaves the message hidden and the email field alone', () => {
		const form = profileForm(page());

		form.afterSave({ data: { id: 'sam', email: 'old@example.test' } });

		expect(document.querySelector('[data-email-change-message]').hidden).toBe(true);
		expect(form.fields[1].setSavedValue).not.toHaveBeenCalled();
	});
});
