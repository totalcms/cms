//-----------------------------------------------
// Shared field-collection helpers for composite/container fields
//-----------------------------------------------
// A composite field (image, file, card, gallery, …) renders its own sub-fields
// as nested `.form-field` elements. When a container (deck item, deck-table row,
// autogen scope) collects "its own" fields, those nested sub-fields must be
// skipped — otherwise they leak to the container's top level and collide with
// its real properties. The canonical bug: an image field's readonly `name`
// ("Filename") sub-field overwriting a deck item's own `name` property, which
// also poisons `${name}` autogen.
//
// This mirrors the scoping fix already applied to PropertyField.getValue()
// (property.js / commit d00dfc01) and generalizes it so deck items, deck-table
// rows, and autogen all agree on what "this container's own fields" means.
//
// Authored as `.mjs` (no dependencies) so it can be imported natively by Node
// for unit tests while the package stays CommonJS; esbuild bundles it into the
// admin assets via the explicit-extension import in the call sites.

/**
 * True when `container` is a sub-field rendered inside another `.form-field`
 * that lives within `scopeEl` — i.e. it belongs to a composite field's own
 * getValue(), not to `scopeEl`'s top level.
 *
 * @param {Element} container
 * @param {Element} scopeEl
 * @returns {boolean}
 */
export function isNestedField(container, scopeEl) {
	const parentField = container?.parentElement?.closest('.form-field');
	return !!(parentField && scopeEl.contains(parentField));
}

/**
 * The TotalField instances of a scope's own top-level fields, in page order,
 * skipping composite sub-fields.
 *
 * @param {Element} scopeEl
 * @returns {object[]}
 */
export function scopedFields(scopeEl) {
	const fields = [];
	for (const container of scopeEl.querySelectorAll('.form-field')) {
		if (isNestedField(container, scopeEl)) continue;
		if (container.totalfield) fields.push(container.totalfield);
	}
	return fields;
}

/**
 * Collect a scope's own top-level field values via their TotalField instances,
 * skipping composite sub-fields. Falls back to raw input values for any
 * top-level input that has no TotalField instance yet.
 *
 * @param {Element} scopeEl
 * @returns {Object<string,*>}
 */
export function collectScopedFieldValues(scopeEl) {
	const data = {};

	// Primary pass: fields with a TotalField instance.
	for (const container of scopeEl.querySelectorAll('.form-field')) {
		if (isNestedField(container, scopeEl)) continue;

		const field = container.totalfield;
		if (!field || !field.input || !field.input.name) continue;

		const name = field.input.name;
		try {
			data[name] = field.getValue();
		} catch (error) {
			// If getValue fails (e.g. field not fully initialized), fall back to the raw input value.
			console.warn(`Failed to get value for field ${name}:`, error);
			data[name] = field.input.value || '';
		}
	}

	// Fallback pass: top-level inputs without a TotalField instance.
	for (const input of scopeEl.querySelectorAll('input, textarea, select')) {
		if (!input.name || Object.prototype.hasOwnProperty.call(data, input.name)) continue;

		const container = input.closest('.form-field');
		if (container && isNestedField(container, scopeEl)) continue;

		if (input.type === 'checkbox') {
			data[input.name] = input.checked;
		} else if (input.type === 'radio') {
			if (input.checked) data[input.name] = input.value;
		} else if (input.tagName === 'SELECT' && input.multiple) {
			data[input.name] = Array.from(input.selectedOptions).map(option => option.value);
		} else {
			data[input.name] = input.value;
		}
	}

	return data;
}

/**
 * Collect raw input values keyed by name for autogen pattern interpolation,
 * skipping composite sub-fields so e.g. `${name}` reads the container's own
 * `name` field, not an image/file field's `name` sub-field.
 *
 * @param {Element} scopeEl
 * @returns {Object<string,string>}
 */
export function collectScopedInputValues(scopeEl) {
	const data = {};

	for (const input of scopeEl.querySelectorAll('input, textarea, select')) {
		if (!input.name) continue;

		const container = input.closest('.form-field');
		if (container && isNestedField(container, scopeEl)) continue;

		data[input.name] = input.value;
	}

	return data;
}

/**
 * The scope's own top-level `.form-field` containers for a property name:
 * every container whose first input is named `name` (how TotalField derives
 * `property`), skipping composite sub-fields. Found by DOM rather than via
 * `container.totalfield` because callers attach listeners from a field's own
 * constructor, before later fields have an instance.
 *
 * @param {Element} scopeEl
 * @param {string} name
 * @returns {Element[]}
 */
export function findScopedFieldContainers(scopeEl, name) {
	const containers = [];
	for (const container of scopeEl.querySelectorAll('.form-field')) {
		if (isNestedField(container, scopeEl)) continue;
		const input = container.querySelector('input, textarea, select');
		if (input && input.name === name) containers.push(container);
	}
	return containers;
}

/**
 * Run `callback` whenever one of the scope's own fields named `name` changes.
 * Listens for the TotalField events (`field-change`, or `subfield-change` for
 * a field inside a deck item) on the field's container rather than for a
 * native `change` on its input: most field types (Tiptap, date, color, list,
 * card, …) set their value in code and call `changed()`, and never fire a
 * native event on the input at all.
 *
 * @param {Element} scopeEl
 * @param {string} name
 * @param {Function} callback
 */
export function listenToScopedField(scopeEl, name, callback) {
	for (const container of findScopedFieldContainers(scopeEl, name)) {
		container.addEventListener('field-change', () => callback());
		container.addEventListener('subfield-change', () => callback());
	}
}
