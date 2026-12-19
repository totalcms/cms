import { afterEach, beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import TotalForm from '../../javascript/totalform/totalform.js';
import TotalCMS from '../../javascript/totalcms.js';
import FormDraft, { DRAFT_PREFIX } from '../../javascript/totalform/form-draft.js';
import { coreFieldTypes } from '../../javascript/totalform/field-types-core.js';

//-----------------------------------------------
// Form drafts (form-draft.js). A new-object form in the admin keeps what has
// been typed in sessionStorage, so a reload or a trip away and back does not
// cost the author their work. The draft comes back only when the page was
// reloaded or reached with Back/Forward; opening the form fresh starts clean.
//-----------------------------------------------

function buildForm({ formClass = '', attrs = '', title = '', fields = '' } = {}) {
	document.body.innerHTML = `<form class="totalform ${formClass}" data-api="/api" data-route="/collections/things" data-method="POST" data-form="object" data-collection="things" ${attrs}>
		<div class="form-field text-field" data-type="text"><input name="title" value="${title}"></div>
		<div class="form-field text-field" data-type="text"><input name="summary" value=""></div>
		${fields}
	</form>`;
	const form = document.body.querySelector('form');
	new TotalForm(form);
	built.push(form);
	return form;
}

// A draft listens on the window for the page going away, and a test's window
// outlives its forms. Ending each draft the way a save does keeps one test's
// form from writing during the next.
const built = [];

function type(form, name, value) {
	const input = form.querySelector(`input[name=${name}]`);
	input.value = value;
	input.dispatchEvent(new Event('input', { bubbles: true }));
}

const stored = () => {
	const keys = Object.keys(sessionStorage).filter(key => key.startsWith(DRAFT_PREFIX));
	return keys.length ? JSON.parse(sessionStorage.getItem(keys[0])).data : null;
};

// Type into a form, let the draft be written, then load the page again the given way.
async function typeThenLoadAgain(how, values = { title: 'Hello' }) {
	const first = buildForm();
	Object.entries(values).forEach(([name, value]) => type(first, name, value));
	vi.runAllTimers();

	// That page is gone now; in a browser its listeners went with it.
	first.totalform.draft.done = true;

	FormDraft.navigationType = () => how;
	const form = buildForm();
	await form.totalform.draft?.ready;
	return form;
}

beforeEach(() => {
	vi.useFakeTimers();
	sessionStorage.clear();
	window.onbeforeunload = null;
	TotalForm.registerBuiltInFieldTypes(coreFieldTypes);
	FormDraft.enabled        = true;
	FormDraft.navigationType = () => 'navigate';
	FormDraft.reload         = vi.fn();
});

afterEach(() => {
	built.splice(0).forEach(form => form.totalform.draft?.clear());
	vi.useRealTimers();
	FormDraft.enabled = false;
});

describe('keeping a draft', () => {
	it('writes what was typed, a moment after the last change', () => {
		const form = buildForm();

		type(form, 'title', 'Hello');
		expect(stored()).toBeNull();

		vi.runAllTimers();
		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});

	it('writes at once when the page is going away', () => {
		const form = buildForm();

		type(form, 'title', 'Hello');
		window.dispatchEvent(new Event('pagehide'));

		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});

	it('writes nothing for a form nobody touched', () => {
		buildForm();

		vi.runAllTimers();
		window.dispatchEvent(new Event('pagehide'));

		expect(stored()).toBeNull();
	});

	it('is keyed by the page and the collection, not by the form element\'s id', () => {
		// The admin gives each rendered form a fresh id ("form-22d1…"), so a
		// key built from it would never be found again after a reload. And a
		// field named "id" shadows form.id with the input element in browsers.
		const form = buildForm({
			attrs  : 'id="form-22d114051db5e60b"',
			fields : '<div class="form-field text-field" data-type="text"><input name="id" value=""></div>',
		});

		type(form, 'title', 'Hello');
		vi.runAllTimers();

		expect(Object.keys(sessionStorage)).toEqual([`${DRAFT_PREFIX}${location.pathname}${location.search}#things`]);
	});

	it('never stores a password', () => {
		const form = buildForm({ fields: '<div class="form-field password-field" data-type="password"><input type="password" name="password" value=""></div>' });

		type(form, 'password', 'hunter2');
		type(form, 'title', 'Hello');
		vi.runAllTimers();

		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});
});

describe('forms that keep no draft', () => {
	const typed = options => {
		const form = buildForm(options);
		type(form, 'title', 'Hello');
		vi.runAllTimers();
		return form;
	};

	it('an edit form: the saved object is the source of truth', () => {
		typed({ formClass: 'edit-mode', attrs: 'data-id="one"' });
		expect(stored()).toBeNull();
	});

	it('a form marked no-draft', () => {
		typed({ formClass: 'no-draft' });
		expect(stored()).toBeNull();
	});

	it('a form that saves itself as you type', () => {
		const form = buildForm({ formClass: 'autosave' });
		expect(form.totalform.draft).toBeNull();
	});

	it('any form outside the admin, where drafts are not switched on', () => {
		FormDraft.enabled = false;
		typed();
		expect(stored()).toBeNull();
	});
});

describe('coming back to the form', () => {
	it('after a reload, has the typed values back and knows they are unsaved', async () => {
		const form = await typeThenLoadAgain('reload', { title: 'Hello', summary: 'World' });

		expect(form.querySelector('input[name=title]').value).toBe('Hello');
		expect(form.querySelector('input[name=summary]').value).toBe('World');
		expect(form.totalform.isUnsaved()).toBe(true);
	});

	it('with Back or Forward, has them back too', async () => {
		const form = await typeThenLoadAgain('back_forward');

		expect(form.querySelector('input[name=title]').value).toBe('Hello');
	});

	it('by opening it fresh, starts clean and drops the old draft', async () => {
		const form = await typeThenLoadAgain('navigate');

		expect(form.querySelector('input[name=title]').value).toBe('');
		expect(stored()).toBeNull();
	});

	it('keeps the draft after restoring it, so a second reload works as well', async () => {
		await typeThenLoadAgain('reload');
		vi.runAllTimers();

		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});

	it('ignores a stored draft it cannot read', async () => {
		const first = buildForm();
		type(first, 'title', 'Hello');
		vi.runAllTimers();
		const key = Object.keys(sessionStorage).find(k => k.startsWith(DRAFT_PREFIX));
		sessionStorage.setItem(key, '{not json');

		FormDraft.navigationType = () => 'reload';
		const form = buildForm();
		await form.totalform.draft.ready;

		expect(form.querySelector('input[name=title]').value).toBe('');
		expect(document.querySelector('.form-draft-notice')).toBeNull();
	});
});

describe('the restored notice', () => {
	it('says the work is back', async () => {
		await typeThenLoadAgain('reload');

		const notice = document.querySelector('.form-draft-notice');
		expect(notice).not.toBeNull();
		expect(notice.getAttribute('role')).toBe('status');
	});

	it('is not shown when there was nothing to restore', async () => {
		FormDraft.navigationType = () => 'reload';
		const form = buildForm();
		await form.totalform.draft.ready;

		expect(document.querySelector('.form-draft-notice')).toBeNull();
	});

	it('does not mention files on a form with no upload fields', async () => {
		await typeThenLoadAgain('reload');

		expect(document.querySelector('.form-draft-notice .form-draft-files')).toBeNull();
	});

	it('offers Start over: the draft is dropped and the page reloads without the leave warning', async () => {
		await typeThenLoadAgain('reload');

		document.querySelector('.form-draft-notice button').click();

		expect(stored()).toBeNull();
		expect(window.onbeforeunload).toBeNull();
		expect(FormDraft.reload).toHaveBeenCalled();
	});

	it('does not write the draft again once Start over was chosen', async () => {
		const form = await typeThenLoadAgain('reload');

		document.querySelector('.form-draft-notice button').click();
		type(form, 'title', 'typed during the reload');
		vi.runAllTimers();
		window.dispatchEvent(new Event('pagehide'));

		expect(stored()).toBeNull();
	});
});

describe('saving the object', () => {
	it('drops the draft and the notice: the work is on disk now', async () => {
		const form = await typeThenLoadAgain('reload');
		expect(stored()).not.toBeNull();

		form.totalform.afterSave({ data: { id: 'hello' } });

		expect(stored()).toBeNull();
		expect(document.querySelector('.form-draft-notice')).toBeNull();
	});

	it('keeps the draft when the save failed', () => {
		const form = buildForm();
		type(form, 'title', 'Hello');
		vi.runAllTimers();

		form.totalform.error('The server said no');

		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});
});

describe('clearing the API cache', () => {
	it('removes cached API responses and leaves drafts alone', () => {
		const form = buildForm();
		type(form, 'title', 'Hello');
		vi.runAllTimers();
		sessionStorage.setItem('/collections/things', '{"cached":true}');

		new TotalCMS({ url: '/api' }).clearCache();

		expect(sessionStorage.getItem('/collections/things')).toBeNull();
		expect(stored()).toEqual({ title: 'Hello', summary: '' });
	});
});
