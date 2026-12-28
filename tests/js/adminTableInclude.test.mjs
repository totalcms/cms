import { afterEach, describe, expect, it, vi } from 'vitest';
import AdminTable from '../../javascript/totalform/admin-table.js';

// refreshTable() reads only these fields, so the test gives it a stand-in for
// the table: the request it sends is what matters.
const tableWith = (fields) => ({
	api             : '/api',
	collection      : 'product-reviews',
	limit           : 50,
	sort            : 'created:desc',
	include         : '',
	showingSelected : false,
	selected        : new Set(),
	searchInput     : { value: '' },
	updateSearchSort() {},
	...fields,
});

const requested = (table) => {
	globalThis.htmx = { ajax: vi.fn() };
	AdminTable.prototype.refreshTable.call(table);

	return new URL(globalThis.htmx.ajax.mock.calls[0][1], 'http://site.test').searchParams;
};

afterEach(() => {
	delete globalThis.htmx;
});

describe('AdminTable.refreshTable', () => {
	it('keeps to what the page named while a word is typed in the filter box', () => {
		const params = requested(tableWith({ include: 'targetCollection:products,targetId:p1', searchInput: { value: ' great ' } }));

		expect(params.get('include')).toBe('targetCollection:products,targetId:p1');
		expect(params.get('filter')).toBe('great');
	});

	it('keeps to it when the rows are sorted with nothing typed', () => {
		const params = requested(tableWith({ include: 'status:pending' }));

		expect(params.get('include')).toBe('status:pending');
		expect(params.has('filter')).toBe(false);
	});

	it('sends no include when the page named none', () => {
		expect(requested(tableWith({})).has('include')).toBe(false);
	});
});
