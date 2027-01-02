import DateField from '../../javascript/totalform/date.js';

// formatDate normalises an ISO value: trim to the minute, and for type=date drop the time.
const dateField = (type) => { const f = Object.create(DateField.prototype); f.type = type; return f; };

describe('DateField.formatDate', () => {
	test('datetime keeps the value to the minute', () => {
		expect(dateField('datetime').formatDate('2026-05-04T10:41:30.000Z')).toBe('2026-05-04T10:41');
	});
	test('date strips the time portion', () => {
		expect(dateField('date').formatDate('2026-05-04T10:41:30')).toBe('2026-05-04');
	});
	test('empty input returns empty', () => {
		expect(dateField('date').formatDate('')).toBe('');
	});
});

// A field with an input, as the constructor leaves it.
const fieldWith = (type, shown, stored) => {
	const f = dateField(type);
	f.input = { value: shown, dataset: { stored } };
	f.container = { classList: { toggle() {} } };
	f.changed = () => {};
	f.keep(stored);
	return f;
};

describe('DateField sends an unchanged date back as it is stored', () => {
	test('a datetime nobody touched keeps its seconds and its offset', () => {
		// The server shows 07:43 UTC on the clock of a site seven hours behind.
		const field = fieldWith('datetime', '2026-12-18T00:43', '2026-12-18T07:43:14+00:00');
		expect(field.getValue()).toBe('2026-12-18T07:43:14+00:00');
	});
	test('a date nobody touched keeps its time and offset', () => {
		const field = fieldWith('date', '2026-12-18', '2026-12-18T00:00:00-08:00');
		expect(field.getValue()).toBe('2026-12-18T00:00:00-08:00');
	});
	test('a changed datetime sends what the input holds', () => {
		const field = fieldWith('datetime', '2026-12-18T00:43', '2026-12-18T07:43:14+00:00');
		field.input.value = '2026-12-19T09:00';
		expect(field.getValue()).toBe('2026-12-19T09:00');
	});
	test('a cleared date sends nothing', () => {
		const field = fieldWith('datetime', '2026-12-18T00:43', '2026-12-18T07:43:14+00:00');
		field.clearValue();
		expect(field.getValue()).toBe('');
	});
	test('a full date set from a script (a deck item) is kept the same way', () => {
		const field = fieldWith('datetime', '', '');
		field.setValue('2026-05-04T10:41:30+02:00', false);
		expect(field.input.value).toBe('2026-05-04T10:41');
		expect(field.getValue()).toBe('2026-05-04T10:41:30+02:00');
	});
	test('a value set to the minute has nothing more to keep', () => {
		const field = fieldWith('datetime', '2026-12-18T00:43', '2026-12-18T07:43:14+00:00');
		field.setValue('2026-05-04T10:41', false);
		expect(field.getValue()).toBe('2026-05-04T10:41');
	});
	test('a field with no stored date sends the input, as before', () => {
		const field = fieldWith('datetime', '2026-05-04T10:41', undefined);
		expect(field.getValue()).toBe('2026-05-04T10:41');
	});
});
