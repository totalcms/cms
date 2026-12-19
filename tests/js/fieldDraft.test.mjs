import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import TotalField from '../../javascript/totalform/totalfield.js';
import PasswordField from '../../javascript/totalform/password.js';
import SecretField from '../../javascript/totalform/secret.js';
import CardField from '../../javascript/totalform/card.js';
import VideoField from '../../javascript/totalform/video.js';
import { draftValues, restoreDraftValues } from '../../javascript/totalform/draft-values.mjs';

//-----------------------------------------------
// What each field keeps in a form draft (form-draft.js) and how it takes the
// value back. draftValue() returning undefined means "keep nothing": files
// cannot be stored, passwords must not be.
//-----------------------------------------------

const form = { form: document.body };

function fieldElement(type, name, value = '') {
	const el = document.createElement('div');
	el.className = 'form-field';
	el.dataset.type = type;
	const input = document.createElement('input');
	input.name  = name;
	input.value = value;
	el.appendChild(input);
	document.body.appendChild(el);
	return el;
}

const stub = (property, draft, extra = {}) => ({
	property,
	draftValue   : () => draft,
	restoreDraft : vi.fn(),
	clearValue   : vi.fn(),
	changed      : vi.fn(),
	...extra,
});

beforeEach(() => {
	document.body.innerHTML = '';
});

describe('collecting draft values', () => {
	it('keys each field\'s draft by its property', () => {
		expect(draftValues([stub('title', 'Hello'), stub('tags', ['a'])]))
			.toEqual({ title: 'Hello', tags: ['a'] });
	});

	it('leaves out a field that keeps nothing', () => {
		expect(draftValues([stub('title', 'Hello'), stub('photo', undefined)]))
			.toEqual({ title: 'Hello' });
	});

	it('leaves out a field whose value cannot be read, and keeps the rest', () => {
		const broken = stub('data', null, { draftValue: () => { throw new SyntaxError('half-typed JSON'); } });

		expect(draftValues([broken, stub('title', 'Hello')])).toEqual({ title: 'Hello' });
	});
});

describe('putting draft values back', () => {
	it('gives each field its own value and leaves a field the draft does not name alone', () => {
		const title = stub('title'), body = stub('body');

		restoreDraftValues([title, body], { title: 'Hello' });

		expect(title.restoreDraft).toHaveBeenCalledWith('Hello');
		expect(body.restoreDraft).not.toHaveBeenCalled();
	});

	it('clears a field whose kept value was empty (a blank number is stored as null)', () => {
		const price = stub('price');

		restoreDraftValues([price], { price: null });

		expect(price.clearValue).toHaveBeenCalled();
		expect(price.restoreDraft).not.toHaveBeenCalled();
	});

	it('carries on past a field that cannot take its value back', () => {
		const broken = stub('data', null, { restoreDraft: () => { throw new Error('no such option'); } });
		const title  = stub('title');
		const warn   = vi.spyOn(console, 'warn').mockImplementation(() => {});

		restoreDraftValues([broken, title], { data: 'x', title: 'Hello' });
		warn.mockRestore();

		expect(title.restoreDraft).toHaveBeenCalledWith('Hello');
	});

	it('restores a generated field last, so the fields it is built from cannot overwrite it', () => {
		const order = [];
		const id    = stub('id', null, { autogen: {}, restoreDraft: () => order.push('id') });
		const title = stub('title', null, { restoreDraft: () => order.push('title') });

		restoreDraftValues([id, title], { id: 'my-own-id', title: 'Hello' });

		expect(order).toEqual(['title', 'id']);
	});
});

describe('a plain field', () => {
	it('keeps its value', () => {
		const field = new TotalField(fieldElement('text', 'title', 'Hello'), { form });

		expect(field.draftValue()).toBe('Hello');
	});

	it('takes the value back as an edit, so the form knows it is unsaved', () => {
		const field = new TotalField(fieldElement('text', 'title'), { form });

		field.restoreDraft('Hello');

		expect(field.getValue()).toBe('Hello');
		expect(field.isUnsaved()).toBe(true);
	});

	it('that holds uploads keeps nothing: a file cannot be stored', () => {
		const field = new TotalField(fieldElement('image', 'photo'), { form });
		field.droplet = {};

		expect(field.draftValue()).toBeUndefined();
	});
});

describe('password and secret fields', () => {
	it('never keep what was typed', () => {
		const password = new PasswordField(fieldElement('password', 'password', 'hunter2'), { form });
		const secret   = new SecretField(fieldElement('secret', 'apiKey', 'sk_live_1'), { form });

		expect(password.draftValue()).toBeUndefined();
		expect(secret.draftValue()).toBeUndefined();
	});
});

describe('a card', () => {
	function buildCard(subs) {
		const card = fieldElement('card', 'address');
		const cardFields = document.createElement('div');
		cardFields.className = 'card-fields';
		card.appendChild(cardFields);

		for (const sub of subs) {
			const el = fieldElement('text', sub.property);
			el.totalfield = sub;
			cardFields.appendChild(el);
		}
		return new CardField(card, { form });
	}

	it('keeps its sub-fields\' drafts and drops the ones that keep nothing', () => {
		const card = buildCard([
			stub('street', '1 Main St', { getValue: () => '1 Main St' }),
			stub('photo', undefined, { getValue: () => ({ name: 'pic.jpg' }) }),
		]);

		expect(card.draftValue()).toEqual({ street: '1 Main St' });
	});

	it('hands each sub-field its part back', () => {
		const street = stub('street', '', { getValue: () => '' });
		const city   = stub('city', '', { getValue: () => '' });
		const card   = buildCard([street, city]);

		card.restoreDraft({ street: '1 Main St' });

		expect(street.restoreDraft).toHaveBeenCalledWith('1 Main St');
		expect(city.restoreDraft).not.toHaveBeenCalled();
	});
});

describe('a video', () => {
	const value = () => ({ url: 'https://youtu.be/abc', provider: 'youtube', poster: { name: 'poster.jpg' } });

	it('keeps its URL and details, not its poster upload', () => {
		const video = Object.create(VideoField.prototype);
		video.getValue = value;

		expect(video.draftValue()).toEqual({ url: 'https://youtu.be/abc', provider: 'youtube' });
	});

	it('takes them back as one value, not sub-field by sub-field', () => {
		const video = Object.create(VideoField.prototype);
		video.setValue = vi.fn();

		video.restoreDraft({ url: 'https://youtu.be/abc' });

		expect(video.setValue).toHaveBeenCalledWith({ url: 'https://youtu.be/abc' });
	});
});
