import { RatingField, CommentsField } from '../../javascript/totalform/engagement.js';
import { allFieldTypes } from '../../javascript/totalform/field-types-all.js';
import { lazyFieldTypes } from '../../javascript/totalform/field-types-lazy.js';

//-----------------------------------------------
// The rating and comments fields are cards to read: the site keeps their
// values from the reviews and comments, and the server ignores what a form
// sends for them. So the browser's half only has to hand back the value it
// was given, and never let anything (a draft, a calc) put another in.
//-----------------------------------------------

const RATING   = { max: 5, total: 128, sum: 566, average: 4.42, counts: [2, 5, 14, 23, 84] };
const COMMENTS = { total: 42, latest: '2026-09-05T14:02:11+00:00' };

function mount(type, FieldClass, stored) {
	document.body.innerHTML = '';
	const container = document.createElement('div');
	container.className = `form-field ${type}-field`;
	container.dataset.type = type;
	container.innerHTML = '<div class="form-group"><input type="hidden" data-proxy="true"><div class="engagement-card"></div></div>';
	const input = container.querySelector('input');
	input.name = type;
	if (stored !== undefined) input.value = JSON.stringify(stored);
	document.body.appendChild(container);
	return new FieldClass(container, {});
}

describe('RatingField', () => {
	test('getValue returns the stored value', () => {
		expect(mount('rating', RatingField, RATING).getValue()).toEqual(RATING);
	});

	test('a field with nothing stored sends an empty string', () => {
		expect(mount('rating', RatingField).getValue()).toBe('');
	});

	test('setValue leaves the stored value alone and does not mark the field unsaved', () => {
		const field = mount('rating', RatingField, RATING);
		field.setValue({ max: 5, total: 999, sum: 4995, average: 5 });
		field.clearValue();

		expect(field.getValue()).toEqual(RATING);
		expect(field.container.classList.contains('unsaved')).toBe(false);
	});

	test('a form draft keeps nothing for it, and restoring one changes nothing', () => {
		const field = mount('rating', RatingField, RATING);

		expect(field.draftValue()).toBeUndefined();
		field.restoreDraft({ max: 5, total: 1, sum: 5, average: 5 });
		expect(field.getValue()).toEqual(RATING);
	});

	test('a value that is not JSON is handed back as it is', () => {
		const field = mount('rating', RatingField);
		field.input.value = 'not json';

		expect(field.getValue()).toBe('not json');
	});
});

describe('CommentsField', () => {
	test('getValue returns the stored value', () => {
		expect(mount('comments', CommentsField, COMMENTS).getValue()).toEqual(COMMENTS);
	});

	test('setValue leaves the stored value alone', () => {
		const field = mount('comments', CommentsField, COMMENTS);
		field.setValue({ total: 0, latest: '' });

		expect(field.getValue()).toEqual(COMMENTS);
	});
});

describe('engagement field registration', () => {
	test('the admin builds both types from their own classes', () => {
		expect(allFieldTypes.rating).toBe(RatingField);
		expect(allFieldTypes.comments).toBe(CommentsField);
	});

	// A like and a review are a rating under another name: the same card.
	test('a like and a reviews field are the rating card', async () => {
		for (const type of ['like', 'reviews']) {
			expect(allFieldTypes[type], type).toBe(RatingField);
			expect((await lazyFieldTypes[type].lazy()).default, type).toBe(RatingField);
		}
	});

	test('a public form loads each class on demand', async () => {
		expect((await lazyFieldTypes.rating.lazy()).default).toBe(RatingField);
		expect((await lazyFieldTypes.comments.lazy()).default).toBe(CommentsField);
	});
});
