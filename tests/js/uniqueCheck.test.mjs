import {
	UNIQUE_CHECK_DELAY,
	attachUniqueCheck,
	checkUnique,
	keepTaken,
	uniqueCheckUrl,
} from '../../javascript/totalform/unique-check.mjs';

//-----------------------------------------------
// The live "already in use" check of a unique property: what it asks, how it
// marks the field, and which answers it throws away.
//-----------------------------------------------

function field({ value = '', id = '', editMode = false, settings = { uniqueCheck: true } } = {}) {
	document.body.innerHTML = '<div class="form-field"><input name="handle"></div>';
	const container = document.querySelector('.form-field');
	const input     = container.querySelector('input');
	input.value     = value;

	return {
		container,
		input,
		settings,
		property : 'handle',
		form     : { collection: 'people', id, isEditMode: () => editMode },
		api      : {
			options       : {},
			buildApiQuery : (api, params) => `${api}?${new URLSearchParams(params)}`,
		},
	};
}

// A fetch that answers `taken` and remembers what it was asked.
function answering(taken, ok = true) {
	const asked = [];
	const fetcher = url => {
		asked.push(url);
		return Promise.resolve({ ok, json: () => Promise.resolve({ taken }) });
	};
	fetcher.asked = asked;
	return fetcher;
}

describe('unique check', () => {
	afterEach(() => vi.useRealTimers());

	test('asks about the collection, the property and the value', () => {
		expect(uniqueCheckUrl(field({ value: 'a b&c' })))
			.toBe('/collections/people/unique/handle?value=a+b%26c');
	});

	test('leaves out the object being edited, and nothing on a new one', () => {
		expect(uniqueCheckUrl(field({ value: 'joe', id: 'p1', editMode: true })))
			.toBe('/collections/people/unique/handle?value=joe&except=p1');
		// A new object's form holds the id being typed: no object has it yet.
		expect(uniqueCheckUrl(field({ value: 'joe', id: 'p1', editMode: false })))
			.toBe('/collections/people/unique/handle?value=joe');
	});

	test('marks a taken value the way the ID field marks a taken id', async () => {
		const f = field({ value: 'joe' });

		expect(await checkUnique(f, answering(true))).toBe(true);
		expect(f.container.classList.contains('error')).toBe(true);
		expect(f.input.validationMessage).toBe('Already in use');
		expect(f.input.checkValidity()).toBe(false);
	});

	test('uses the translated message when the page has one', async () => {
		window.TCMS_TRANSLATIONS = { 'form.value_taken': 'Wird bereits verwendet' };
		const f = field({ value: 'joe' });
		await checkUnique(f, answering(true));
		delete window.TCMS_TRANSLATIONS;

		expect(f.input.validationMessage).toBe('Wird bereits verwendet');
	});

	test('leaves a free value alone', async () => {
		const f = field({ value: 'bob' });

		expect(await checkUnique(f, answering(false))).toBe(false);
		expect(f.container.classList.contains('error')).toBe(false);
		expect(f.input.checkValidity()).toBe(true);
	});

	test('tells the page every answer', async () => {
		const f = field({ value: 'joe' });
		const heard = [];
		document.body.addEventListener('unique-check', e => heard.push([e.detail.value, e.detail.taken]));

		await checkUnique(f, answering(true));
		f.input.value = 'bob';
		await checkUnique(f, answering(false));

		expect(heard).toEqual([['joe', true], ['bob', false]]);
	});

	test('does not ask about an empty value', async () => {
		const f = field({ value: '' });
		const fetcher = answering(true);

		expect(await checkUnique(f, fetcher)).toBeNull();
		expect(fetcher.asked).toEqual([]);
	});

	test('says nothing when the server does not answer', async () => {
		const f = field({ value: 'joe' });

		// Signed out or over the limit: a status that is not 200.
		expect(await checkUnique(f, answering(true, false))).toBeNull();
		// Offline.
		expect(await checkUnique(f, () => Promise.reject(new Error('offline')))).toBeNull();
		// Not the answer's shape.
		expect(await checkUnique(f, () => Promise.resolve({ ok: true, json: () => Promise.resolve({}) }))).toBeNull();
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('throws away the answer to a value that has changed since', async () => {
		const f = field({ value: 'joe' });
		const pending = checkUnique(f, answering(true));
		f.input.value = 'joex';

		expect(await pending).toBeNull();
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('throws away an answer overtaken by a later question', async () => {
		const f = field({ value: 'joe' });
		let release;
		const slow = () => new Promise(resolve => { release = () => resolve({ ok: true, json: () => Promise.resolve({ taken: true }) }); });

		const first = checkUnique(f, slow);
		const second = checkUnique(f, answering(false));
		release();

		expect(await second).toBe(false);
		expect(await first).toBeNull();
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('keeps a taken value marked when the field is left as it was', async () => {
		const f = field({ value: 'joe' });
		await checkUnique(f, answering(true));

		// What changed() does on every change event, then asks to keep.
		f.input.setCustomValidity('');
		f.container.classList.remove('error');
		keepTaken(f);
		expect(f.container.classList.contains('error')).toBe(true);
		expect(f.input.checkValidity()).toBe(false);

		// A different value is not marked until it is asked about.
		f.input.value = 'joex';
		f.input.setCustomValidity('');
		f.container.classList.remove('error');
		keepTaken(f);
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('waits for a pause in typing, and asks at once on change', () => {
		vi.useFakeTimers();
		const f = field({ value: 'j' });
		const fetcher = answering(false);
		expect(attachUniqueCheck(f, fetcher)).toBe(true);

		f.input.dispatchEvent(new Event('input'));
		f.input.value = 'jo';
		f.input.dispatchEvent(new Event('input'));
		vi.advanceTimersByTime(UNIQUE_CHECK_DELAY - 1);
		expect(fetcher.asked).toEqual([]);

		vi.advanceTimersByTime(1);
		expect(fetcher.asked).toEqual(['/collections/people/unique/handle?value=jo']);

		f.input.value = 'joe';
		f.input.dispatchEvent(new Event('input'));
		f.input.dispatchEvent(new Event('change'));
		expect(fetcher.asked).toHaveLength(2);

		// The change already asked: the pause that follows does not ask again.
		vi.advanceTimersByTime(UNIQUE_CHECK_DELAY);
		expect(fetcher.asked).toHaveLength(2);
	});

	test('is off unless the server switched it on, and inside a deck item', () => {
		const fetcher = answering(false);

		expect(attachUniqueCheck(field({ settings: {} }), fetcher)).toBe(false);
		expect(attachUniqueCheck({ ...field(), isInDeck: true }, fetcher)).toBe(false);
		expect(attachUniqueCheck({ ...field(), form: null }, fetcher)).toBe(false);
	});
});

//-----------------------------------------------
// The ID field type does not clear its own error when its value changes
// (TotalField.changed() does), so the check takes back its own mark.
//-----------------------------------------------
describe('unique check on a field that keeps its errors', () => {
	afterEach(() => vi.useRealTimers());

	test('typing another value takes the mark off at once', async () => {
		const f = field({ value: 'joe' });
		attachUniqueCheck(f, answering(true));
		await checkUnique(f, answering(true));
		expect(f.input.validationMessage).toBe('Already in use');

		f.input.value = 'joey';
		f.input.dispatchEvent(new Event('input'));

		expect(f.input.validationMessage).toBe('');
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('a free answer takes the mark off', async () => {
		const f = field({ value: 'joe' });
		await checkUnique(f, answering(true));
		// The value is slugged in place, with no input event: Joe → joe.
		await checkUnique(f, answering(false));

		expect(f.input.validationMessage).toBe('');
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('emptying the field takes the mark off', async () => {
		const f = field({ value: 'joe' });
		await checkUnique(f, answering(true));
		f.input.value = '';
		await checkUnique(f, answering(true));

		expect(f.input.validationMessage).toBe('');
		expect(f.container.classList.contains('error')).toBe(false);
	});

	test('an error the check did not make is left alone', async () => {
		const f = field({ value: 'joe' });
		f.container.classList.add('error');
		f.input.setCustomValidity('ID already exists');
		await checkUnique(f, answering(false));

		expect(f.input.validationMessage).toBe('ID already exists');
		expect(f.container.classList.contains('error')).toBe(true);
	});
});
