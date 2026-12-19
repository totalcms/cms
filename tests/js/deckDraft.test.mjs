import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import DeckField from '../../javascript/totalform/deck.js';
import DeckItem from '../../javascript/totalform/deckItem.js';
import DeckTableField from '../../javascript/totalform/deckTable.js';

//-----------------------------------------------
// Decks in a form draft (form-draft.js). A deck keeps a list of its items'
// drafts, in page order. Restoring matches each draft to the item with the
// same id, adds an item for a draft that has none, and removes an item the
// draft no longer lists — a duplicated object opens with items already in
// place, so a restore must not double them.
//-----------------------------------------------

beforeEach(() => {
	document.body.innerHTML = '';
});

const fieldStub = (property, value) => {
	const el = document.createElement('div');
	el.className = 'form-field';
	const input = document.createElement('input');
	input.name = property;
	el.appendChild(input);
	el.totalfield = {
		property,
		input,
		value,
		getValue     : () => el.totalfield.value,
		draftValue   : () => el.totalfield.value,
		restoreDraft : draft => { el.totalfield.value = draft; },
		clearValue   : () => { el.totalfield.value = ''; },
	};
	return el;
};

// --- the dialog deck (deck.js) ---
function deck(ids) {
	const group = document.createElement('div');
	const add   = document.createElement('button');
	group.appendChild(add);
	document.body.appendChild(group);

	const field = Object.create(DeckField.prototype);
	field.container       = group;
	field.fieldClass      = 'deck-item';
	field.items           = [];
	field.addButton       = add;
	field.changed         = vi.fn();
	field.updateAddButton = () => {};

	const make = id => {
		const el = document.createElement('div');
		el.className = 'deck-item';
		const item = {
			container    : el,
			id,
			restored     : null,
			getItemId    : () => item.id,
			draftValue   : () => ({ id: item.id, name: `name of ${item.id}` }),
			restoreDraft : draft => { item.restored = draft; item.id = draft.id; },
			destroy      : () => {},
		};
		el.deckitem = item;
		group.insertBefore(el, add);
		field.items.push(item);
		return item;
	};
	ids.forEach(make);
	field.appendItem = () => make('');

	return field;
}

const pageOrder = field => Array.from(field.container.querySelectorAll('.deck-item')).map(el => el.deckitem.id);

describe('a deck', () => {
	it('keeps each item\'s draft, in page order', () => {
		expect(deck(['a', 'b']).draftValue()).toEqual([
			{ id: 'a', name: 'name of a' },
			{ id: 'b', name: 'name of b' },
		]);
	});

	it('puts a draft back into the item with the same id', () => {
		const field = deck(['a']);

		field.restoreDraft([{ id: 'a', name: 'Edited' }]);

		expect(field.items).toHaveLength(1);
		expect(field.items[0].restored).toEqual({ id: 'a', name: 'Edited' });
	});

	it('adds an item for a draft that matches none', () => {
		const field = deck([]);

		field.restoreDraft([{ id: 'new', name: 'Added before the reload' }]);

		expect(pageOrder(field)).toEqual(['new']);
	});

	it('removes an item the draft no longer lists', () => {
		const field = deck(['a', 'b']);

		field.restoreDraft([{ id: 'b', name: 'B' }]);

		expect(pageOrder(field)).toEqual(['b']);
	});

	it('ends in the draft\'s order and tells the form it changed', () => {
		const field = deck(['a', 'b']);

		field.restoreDraft([{ id: 'b', name: 'B' }, { id: 'c', name: 'C' }, { id: 'a', name: 'A' }]);

		expect(pageOrder(field)).toEqual(['b', 'c', 'a']);
		expect(field.changed).toHaveBeenCalled();
	});

	it('ignores a draft that is not a list', () => {
		const field = deck(['a']);

		field.restoreDraft({ a: { name: 'old object shape' } });

		expect(pageOrder(field)).toEqual(['a']);
	});
});

describe('a deck item', () => {
	function item() {
		const dialog = document.createElement('dialog');
		dialog.appendChild(fieldStub('id', 'faq-1'));
		dialog.appendChild(fieldStub('question', 'Why?'));

		// A composite's internals are its own business, not the item's.
		const image = fieldStub('photo', undefined);
		image.appendChild(fieldStub('alt', 'leaks if collected'));
		dialog.appendChild(image);

		const deckItem = Object.create(DeckItem.prototype);
		deckItem.dialog      = { dialog };
		deckItem.updateLabel = vi.fn();
		return deckItem;
	}

	it('keeps its own fields\' drafts, without a composite\'s internals', () => {
		expect(item().draftValue()).toEqual({ id: 'faq-1', question: 'Why?' });
	});

	it('takes them back and redraws its label', () => {
		const deckItem = item();

		deckItem.restoreDraft({ question: 'Why not?' });

		expect(deckItem.draftValue()).toEqual({ id: 'faq-1', question: 'Why not?' });
		expect(deckItem.updateLabel).toHaveBeenCalled();
	});
});

// --- the table deck (deckTable.js) ---
function tableDeck(rows) {
	const tableBody = document.createElement('div');
	tableBody.className = 'deck-table-body';
	document.body.appendChild(tableBody);

	const field = Object.create(DeckTableField.prototype);
	field.tableBody       = tableBody;
	field.changed         = vi.fn();
	field.updateAddButton = () => {};

	const make = ({ id = '', name = '' } = {}) => {
		const row = document.createElement('div');
		row.className = 'deck-table-row';
		row.appendChild(fieldStub('id', id));
		row.appendChild(fieldStub('name', name));
		tableBody.appendChild(row);
		return row;
	};
	rows.forEach(make);
	field.appendRow = () => make();

	return field;
}

const tableRows = field => Array.from(field.tableBody.querySelectorAll('.deck-table-row'))
	.map(row => Object.fromEntries(Array.from(row.children).map(el => [el.totalfield.property, el.totalfield.value])));

describe('a table deck', () => {
	it('keeps each row\'s draft, in page order', () => {
		const field = tableDeck([{ id: 'r1', name: 'One' }, { id: 'r2', name: 'Two' }]);

		expect(field.draftValue()).toEqual([{ id: 'r1', name: 'One' }, { id: 'r2', name: 'Two' }]);
	});

	it('keeps a row whose id is still blank', () => {
		const field = tableDeck([{ id: '', name: 'Half typed' }]);

		expect(field.draftValue()).toEqual([{ id: '', name: 'Half typed' }]);
	});

	it('restores into matching rows, adds missing ones and drops the rest, in the draft\'s order', () => {
		const field = tableDeck([{ id: 'r1', name: 'One' }, { id: 'r2', name: 'Two' }]);

		field.restoreDraft([{ id: 'r2', name: 'Two, edited' }, { id: 'r3', name: 'Three' }]);

		expect(tableRows(field)).toEqual([{ id: 'r2', name: 'Two, edited' }, { id: 'r3', name: 'Three' }]);
		expect(field.changed).toHaveBeenCalled();
	});
});
