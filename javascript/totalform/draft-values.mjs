//-----------------------------------------------
// Draft values: the two loops a form draft (form-draft.js) runs over a set
// of fields, shared by everything that holds fields — the form itself, a
// card, a deck item, a deck-table row.
//
// The field decides what it keeps (TotalField.draftValue) and how it takes
// it back (TotalField.restoreDraft); these only walk the list. Authored as
// `.mjs` with no dependencies, like fieldCollection.mjs.
//-----------------------------------------------

/**
 * Collect what each field keeps, keyed by property. A field that keeps
 * nothing (draftValue() is undefined) or cannot be read right now (JSON that
 * is still being typed) is left out.
 *
 * @param {Iterable<object>} fields
 * @returns {Object<string,*>}
 */
export function draftValues(fields) {
	const data = {};
	for (const field of fields) {
		if (!field?.property || typeof field.draftValue !== 'function') continue;

		let value;
		try {
			value = field.draftValue();
		} catch {
			continue;
		}
		if (value !== undefined) data[field.property] = value;
	}
	return data;
}

/**
 * Give each field the value the draft holds for it. Fields the draft does
 * not name are left as they are. One field failing does not stop the rest.
 *
 * Generated fields (an id built from the title) go last: restoring the title
 * regenerates them, and the kept value — which may have been typed by hand —
 * has to be the one that stays.
 *
 * @param {Iterable<object>} fields
 * @param {Object<string,*>} data
 */
export function restoreDraftValues(fields, data) {
	if (!data || typeof data !== 'object') return;

	const named     = Array.from(fields).filter(field => field?.property && Object.hasOwn(data, field.property));
	const generated = field => Boolean(field.autogen);
	const ordered   = [...named.filter(field => !generated(field)), ...named.filter(generated)];

	for (const field of ordered) {
		const value = data[field.property];
		try {
			// JSON has no NaN, so a blank number field arrives as null.
			if (value === null) {
				field.clearValue();
			} else {
				field.restoreDraft(value);
			}
		} catch (error) {
			console.warn(`Draft: could not restore "${field.property}"`, error);
		}
	}
}
