import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import DeckField from '../../javascript/totalform/deck.js';

//-----------------------------------------------
// Moving a deck item one place with its ▲ / ▼ buttons. Dragging the label is
// the only other way to reorder, nothing on the page shows it, and it cannot
// be done from the keyboard.
//-----------------------------------------------

beforeEach(() => {
	document.body.innerHTML = '';
});

function deck(ids) {
	const group = document.createElement('div');
	group.className = 'form-group';
	const add = document.createElement('button');
	add.className = 'cms-add';
	group.appendChild(add);
	document.body.appendChild(group);

	const field = Object.create(DeckField.prototype);
	field.container       = group;
	field.fieldClass      = 'deck-item';
	field.items           = [];
	field.addButton       = add;
	field.changed         = vi.fn();
	field.updateAddButton = () => {};

	ids.forEach(id => {
		const el = document.createElement('div');
		el.className = 'deck-item';
		el.dataset.id = id;
		el.innerHTML = `
			<div class="deck-item-move">
				<button type="button" class="move-up"></button>
				<button type="button" class="move-down"></button>
			</div>
			<button type="button" class="deck-item-label">${id}</button>
			<button type="button" class="trash"></button>`;
		el.deckitem = { container: el, destroy: () => {} };
		group.insertBefore(el, add);
		field.items.push(el.deckitem);
		field.initActionbar(el);
	});
	field.updateMoveButtons();

	return field;
}

const order = field => Array.from(field.container.querySelectorAll('.deck-item')).map(el => el.dataset.id);
const item  = (field, id) => field.container.querySelector(`.deck-item[data-id="${id}"]`);
const up    = (field, id) => item(field, id).querySelector('.move-up');
const down  = (field, id) => item(field, id).querySelector('.move-down');

describe('the move buttons of a deck item', () => {
	it('▼ moves the item one place down', () => {
		const field = deck(['a', 'b', 'c']);

		down(field, 'a').click();

		expect(order(field)).toEqual(['b', 'a', 'c']);
	});

	it('▲ moves the item one place up', () => {
		const field = deck(['a', 'b', 'c']);

		up(field, 'c').click();

		expect(order(field)).toEqual(['a', 'c', 'b']);
	});

	it('marks the deck as changed, so the new order is saved', () => {
		const field = deck(['a', 'b']);

		down(field, 'a').click();

		expect(field.changed).toHaveBeenCalledTimes(1);
	});

	it('keeps the items before the add button', () => {
		const field = deck(['a', 'b']);

		down(field, 'a').click();

		expect(field.container.lastElementChild).toBe(field.addButton);
	});
});

describe('the ends of the deck', () => {
	it('the first item cannot move up and the last cannot move down', () => {
		const field = deck(['a', 'b', 'c']);

		expect(up(field, 'a').disabled).toBe(true);
		expect(down(field, 'a').disabled).toBe(false);
		expect(up(field, 'b').disabled).toBe(false);
		expect(down(field, 'b').disabled).toBe(false);
		expect(down(field, 'c').disabled).toBe(true);
	});

	it('a deck of one item has nowhere to move it', () => {
		const field = deck(['a']);

		expect(up(field, 'a').disabled).toBe(true);
		expect(down(field, 'a').disabled).toBe(true);
	});

	it('follow a move: the item that reached the top can no longer go up', () => {
		const field = deck(['a', 'b', 'c']);

		up(field, 'b').click();

		expect(up(field, 'b').disabled).toBe(true);
		expect(up(field, 'a').disabled).toBe(false);
	});

	it('follow a removed item', () => {
		const field = deck(['a', 'b', 'c']);

		field.removeItem(item(field, 'c'));

		expect(down(field, 'b').disabled).toBe(true);
	});

	it('does nothing when a move has nowhere to go', () => {
		const field = deck(['a', 'b']);

		field.moveItem(item(field, 'a'), -1);

		expect(order(field)).toEqual(['a', 'b']);
		expect(field.changed).not.toHaveBeenCalled();
	});
});

describe('focus after a move', () => {
	it('stays on the button, so pressing it again moves the same item again', () => {
		const field = deck(['a', 'b', 'c']);
		const button = down(field, 'a');

		button.focus();
		button.click();
		expect(document.activeElement).toBe(button);

		button.click();
		expect(order(field)).toEqual(['b', 'c', 'a']);
	});

	it('goes to the other arrow when the item reaches an end', () => {
		const field = deck(['a', 'b']);
		const button = down(field, 'a');

		button.focus();
		button.click();

		expect(document.activeElement).toBe(up(field, 'a'));
	});
});

describe('the moved item', () => {
	it('is marked for a moment, so the eye can follow it away from the pointer', () => {
		vi.useFakeTimers();
		const field = deck(['a', 'b']);

		down(field, 'a').click();
		expect(item(field, 'a').classList.contains('moved')).toBe(true);

		vi.advanceTimersByTime(1000);
		expect(item(field, 'a').classList.contains('moved')).toBe(false);
		vi.useRealTimers();
	});
});
