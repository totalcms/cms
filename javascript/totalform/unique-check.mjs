import { t } from "../i18n";

//-----------------------------------------------
// The live "already in use" check of a unique property.
//
// A field whose property is `unique: true` asks the server, while its
// visitor types, whether another object holds the value, and marks the field
// the way the ID field marks a taken id: custom validity, the `error` class,
// a translated message. The server switches this on (`uniqueCheck` in the
// field's settings) only for a viewer it will answer; the save checks again
// whatever this says.
//
// Every answer is also announced on the field's container as a
// `unique-check` event ({ field, value, taken }), so a page can show its own
// "available" or "taken" text.
//-----------------------------------------------

// How long typing must pause before the server is asked.
export const UNIQUE_CHECK_DELAY = 400;

export function uniqueCheckUrl(field) {
	const params = { value: field.input.value };
	// The object being edited keeps its own value.
	const id = field.form.isEditMode?.() ? field.form.id : "";
	if (id) params.except = id;

	return field.api.buildApiQuery(
		`/collections/${encodeURIComponent(field.form.collection)}/unique/${encodeURIComponent(field.property)}`,
		params,
	);
}

export function markTaken(field) {
	field.takenValue = field.input.value;
	field.container.classList.add("error");
	field.input.setCustomValidity(t("form.value_taken", {}, "Already in use"));
}

// The check takes back the mark it made, and no other error. TotalField's
// changed() clears a field's error by itself; the ID field's does not, and a
// slug is cleaned in place (Joe → joe) with no input event at all.
export function clearTaken(field) {
	if (field.takenValue === undefined) return;
	field.takenValue = undefined;
	field.container.classList.remove("error");
	field.input.setCustomValidity("");
}

// changed() clears every field's error on any change event, also the one a
// browser fires when the field is left with its value as it was. A value
// already known to be taken stays marked.
export function keepTaken(field) {
	if (field.takenValue !== undefined && field.takenValue === field.input.value) {
		markTaken(field);
	}
}

export function checkUnique(field, fetcher = fetch) {
	const value = field.input.value;
	const asked = field.uniqueAsked = (field.uniqueAsked || 0) + 1;

	if (value === "") {
		clearTaken(field);
		return Promise.resolve(null);
	}

	return fetcher(uniqueCheckUrl(field), {
		method  : "GET",
		mode    : field.api.options?.cors ? "cors" : "same-origin",
		headers : new Headers({ Accept: "application/json" }),
	})
		.then(response => (response && response.ok ? response.json() : null))
		.catch(() => null)
		.then(answer => {
			// No answer (signed out, too many requests, offline): say nothing.
			// An answer to a value that has since changed is of no use either.
			if (!answer || typeof answer.taken !== "boolean") return null;
			if (asked !== field.uniqueAsked || field.input.value !== value) return null;

			if (answer.taken) {
				markTaken(field);
			} else {
				clearTaken(field);
			}
			field.container.dispatchEvent(new CustomEvent("unique-check", {
				bubbles : true,
				detail  : { field, value, taken: answer.taken },
			}));

			return answer.taken;
		});
}

export function attachUniqueCheck(field, fetcher = fetch) {
	if (!field.settings?.uniqueCheck || !field.form || !field.api || field.isInDeck) return false;

	let timer = null;
	const ask = () => {
		clearTimeout(timer);
		checkUnique(field, fetcher);
	};

	// While typing, wait for a pause; on leaving the field, ask at once.
	field.input.addEventListener("input", () => {
		if (field.input.value !== field.takenValue) clearTaken(field);
		clearTimeout(timer);
		timer = setTimeout(ask, UNIQUE_CHECK_DELAY);
	});
	field.input.addEventListener("change", ask);

	return true;
}
