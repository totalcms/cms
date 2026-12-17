import LocalizedTextField from '../../javascript/totalform/localizedtext.js';
import DeckField from '../../javascript/totalform/deck.js';

//-----------------------------------------------
// A localized field offers its languages as tabs while they fit on one line
// and as a dropdown when they do not (19 languages, or five on a phone).
// Settings → Internationalization can force either. The language last picked
// is remembered, so the next form opens in it.
//-----------------------------------------------

const LOCALES = [
	['en_US', 'English (US)'],
	['de', 'Deutsch'],
	['pl_PL', 'Polski'],
];

let uuid = 0;

// The markup LocalizedtextField.php renders. jsdom lays nothing out, so the
// widths the field measures are stubbed: each tab's, and the header's.
function build({ picker = 'auto', values = {}, tabWidth = 50, headerWidth = 1000, settings = {}, parent = document.body } = {}) {
	const id = ++uuid;
	const container = document.createElement('div');
	container.className = 'form-field localizedtext-field';
	container.dataset.type = 'localizedtext';

	const tabs = LOCALES.map(([code, label], i) =>
		`<button type="button" id="tab-${id}-${code}" class="locale-tab${i ? '' : ' active'}" role="tab" data-locale-tab="${code}" aria-selected="${!i}" tabindex="${i ? -1 : 0}">${label}</button>`).join('');
	const options = LOCALES.map(([code, label], i) =>
		`<option value="${code}"${i ? '' : ' selected'}>${label}</option>`).join('');
	const panes = LOCALES.map(([code], i) =>
		`<div class="locale-pane" role="tabpanel" data-locale-pane="${code}"${i ? ' hidden' : ''}><input type="text" id="field-${id}-${code}" data-locale="${code}" value="${values[code] ?? ''}"></div>`).join('');

	container.innerHTML = `<div class="localized-stack"><input type="hidden" name="title">
		<div class="localized-header" data-picker-mode="${picker}">
			<label for="field-${id}-en_US">Title</label>
			<div class="locale-tabs" role="tablist">${tabs}</div>
			<div class="locale-dropdown"><span class="locale-count"></span><select class="locale-select" data-locale-picker autocomplete="off">${options}</select></div>
		</div>${panes}</div>`;

	const header = container.querySelector('.localized-header');
	Object.defineProperty(header, 'clientWidth', { configurable: true, get: () => container.headerWidth });
	container.headerWidth = headerWidth;
	container.querySelectorAll('.locale-tab').forEach(tab => {
		tab.getBoundingClientRect = () => ({ width: tabWidth });
	});

	parent.appendChild(container);
	const field = new LocalizedTextField(container, { ...settings });

	return { field, container, header, select: container.querySelector('.locale-select') };
}

const visible = container => container.querySelector('.locale-pane:not([hidden])').dataset.localePane;
const choose  = (select, code) => {
	select.value = code;
	select.dispatchEvent(new Event('input', { bubbles: true }));
	select.dispatchEvent(new Event('change', { bubbles: true }));
};
const optionText = (select, code) => select.querySelector(`option[value="${code}"]`).textContent;

beforeEach(() => {
	localStorage.clear();
	document.body.innerHTML = '';
});

describe('tabs or dropdown', () => {
	test('keeps the tabs while they fit on one line', () => {
		expect(build({ headerWidth: 400 }).header.dataset.picker).toBe('tabs');
	});

	test('uses the dropdown when they do not', () => {
		expect(build({ headerWidth: 120 }).header.dataset.picker).toBe('select');
	});

	test('follows the width when the field is resized', () => {
		const observers = [];
		const original = globalThis.ResizeObserver;
		globalThis.ResizeObserver = class {
			constructor(cb) { observers.push(cb); }
			observe() {}
		};
		try {
			const { container, header } = build({ headerWidth: 400 });
			container.headerWidth = 120;
			observers.forEach(cb => cb());
			expect(header.dataset.picker).toBe('select');
			container.headerWidth = 400;
			observers.forEach(cb => cb());
			expect(header.dataset.picker).toBe('tabs');
		} finally {
			globalThis.ResizeObserver = original;
		}
	});

	test('waits to decide while the field has no width, as in a closed dialog', () => {
		expect(build({ headerWidth: 0 }).header.dataset.picker).toBeUndefined();
	});

	test('a forced setting wins over the width', () => {
		expect(build({ picker: 'select', headerWidth: 1000 }).header.dataset.picker).toBe('select');
		expect(build({ picker: 'tabs', headerWidth: 10 }).header.dataset.picker).toBe('tabs');
	});

	test('the panes are tab panels only while there are tabs', () => {
		const roles = c => [...c.querySelectorAll('.locale-pane')].map(p => p.getAttribute('role'));
		expect(roles(build({ picker: 'tabs' }).container)).toEqual(['tabpanel', 'tabpanel', 'tabpanel']);
		expect(roles(build({ picker: 'select' }).container)).toEqual(['group', 'group', 'group']);
	});
});

describe('switching with the dropdown', () => {
	test('shows the chosen language, and the tabs agree', () => {
		const { container, select } = build({ picker: 'select' });
		choose(select, 'pl_PL');
		expect(visible(container)).toBe('pl_PL');
		expect(container.querySelector('.locale-tab.active').dataset.localeTab).toBe('pl_PL');
	});

	test('a tab click moves the dropdown too', () => {
		const { container, select } = build({ picker: 'tabs' });
		container.querySelector('[data-locale-tab="de"]').click();
		expect(select.value).toBe('de');
	});

	test('switches every other synced field on the page', () => {
		const a = build({ picker: 'select' });
		const b = build({ picker: 'select' });
		choose(a.select, 'de');
		expect(visible(b.container)).toBe('de');
		expect(b.select.value).toBe('de');
	});

	test('is not an edit: nothing is marked unsaved and no event reaches the form', () => {
		const heard = [];
		const form = document.createElement('div');
		document.body.appendChild(form);
		['input', 'change'].forEach(type => form.addEventListener(type, () => heard.push(type)));
		const { container, select } = build({ picker: 'select', parent: form });
		choose(select, 'de');
		expect(heard).toEqual([]);
		expect(container.classList.contains('unsaved')).toBe(false);
	});

	test('the field label points at the language on screen', () => {
		const { container, select } = build({ picker: 'select' });
		choose(select, 'de');
		const label = container.querySelector('label');
		expect(label.htmlFor).toBe(container.querySelector('[data-locale="de"]').id);
	});
});

describe('which languages are filled in', () => {
	test('marks the empty ones and counts the rest', () => {
		const { container, select } = build({ values: { en_US: 'Hello', de: '  ' } });
		expect(optionText(select, 'en_US')).toBe('English (US)');
		expect(optionText(select, 'de')).toBe('Deutsch (empty)');
		expect(optionText(select, 'pl_PL')).toBe('Polski (empty)');
		expect(container.querySelector('.locale-count').textContent).toBe('1/3');
	});

	test('keeps up with typing', () => {
		const { container, select } = build({ values: { en_US: 'Hello' } });
		const input = container.querySelector('[data-locale="de"]');
		input.value = 'Hallo';
		input.dispatchEvent(new Event('input', { bubbles: true }));
		expect(optionText(select, 'de')).toBe('Deutsch');
		expect(container.querySelector('.locale-count').textContent).toBe('2/3');
		input.value = '';
		input.dispatchEvent(new Event('input', { bubbles: true }));
		expect(optionText(select, 'de')).toBe('Deutsch (empty)');
	});
});

describe('the remembered language', () => {
	test('a new form opens in the language last picked', () => {
		choose(build({ picker: 'select' }).select, 'pl_PL');
		document.body.innerHTML = '';
		const { container, select } = build({ picker: 'select' });
		expect(visible(container)).toBe('pl_PL');
		expect(select.value).toBe('pl_PL');
		expect(container.classList.contains('unsaved')).toBe(false);
	});

	test('a language the site no longer has is ignored', () => {
		localStorage.setItem('totalcms-locale', 'xx');
		expect(visible(build().container)).toBe('en_US');
	});

	test('a field that opted out of sync neither follows nor sets it', () => {
		const own = build({ picker: 'select', settings: { localeSync: false } });
		choose(own.select, 'de');
		expect(localStorage.getItem('totalcms-locale')).toBeNull();
		localStorage.setItem('totalcms-locale', 'pl_PL');
		expect(visible(build({ settings: { localeSync: false } }).container)).toBe('en_US');
	});

	test('blocked storage does not break the field', () => {
		const spy = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked'); });
		const set = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked'); });
		try {
			const { container, select } = build({ picker: 'select' });
			choose(select, 'de');
			expect(visible(container)).toBe('de');
		} finally {
			spy.mockRestore();
			set.mockRestore();
		}
	});
});

test('a deck item that leads with a localized field opens with the cursor in the text', () => {
	const item = document.createElement('div');
	item.innerHTML = '<dialog open></dialog>';
	document.body.appendChild(item);
	const { container } = build({ picker: 'select', parent: item.firstChild });
	Object.create(DeckField.prototype).focusFirstInput(item);
	expect(document.activeElement).toBe(container.querySelector('[data-locale="en_US"]'));
});
