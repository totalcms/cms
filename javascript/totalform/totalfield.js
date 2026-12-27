import TotalDispatcher from "./dispatcher";
import Autogen from "./autogen";
import Calc from "./calc";
import { attachUniqueCheck, keepTaken } from "./unique-check.mjs";

//-----------------------------------------------
// Total CMS Generic Field
//-----------------------------------------------
export default class TotalField {

    constructor(container, settings) {
		this.container = container;
		this.input     = this.container.querySelector("input,textarea,select");

		if (!this.input) {
			throw new Error(`TotalField: no input element found in .form-field[data-type="${container.dataset.type}"]`);
		}

		// Check if we're inside a deck-item or deck-table-row
		this.deckItem = container.closest('.deck-item') || container.closest('.deck-table-row');
		this.isInDeck = !!this.deckItem;

		container.totalfield = this;

		this.type = container.dataset.type;
		this.property = this.input.name;

		// Extract label text from the label element
		const labelElement = this.container.querySelector('label');
		this.label = labelElement ? labelElement.textContent.trim() : this.property;

        // Define option defaults
        const defaults = {
			form        : null,
			sortOptions : false,
        };
        this.settings = Object.assign({}, defaults, settings);
        this.form = this.settings.form;

		if (this.container.dataset.settings) {
			this.settings = Object.assign(this.settings, JSON.parse(this.container.dataset.settings));
		}

        // Delele the form from the settings in case its used in JSON
        delete this.settings.form;

        if (this.form) {
            this.api = this.form.api;
        }

		this.dispatcher = new TotalDispatcher(this.container);
		// Subclasses (image, gallery, file, depot) override getValue() to read from
		// properties they set up after super(). Fall back to input.value here; the
		// subclass's first changed() event will overwrite storedValue with the real value.
		try {
			this.storedValue = this.getValue();
		} catch {
			this.storedValue = this.input.value;
		}

		this.changeListener();
		this.initAutogen();
		this.initCalc();
		// A unique property says so when its value is already in use.
		attachUniqueCheck(this);
		if (this.settings.sortOptions) {
			this.sortOptions();
		} else {
			this.cleanupDuplicateOptions();
		}
    }

	changeListener() {
		if (this.container.classList.contains("no-change-listener")) {
			// If the field has the no-change-listener class, don't add change listeners
			return;
		}

		// the change event happens more than once so the ID field can be updated for every change
		this.container.addEventListener("change", () => this.changed());
		// the input event happens once since the point is to mark the form as unsaved ASAP
		this.input.addEventListener("input", () => this.changed());
	}

	/**
	 * Initialize generic autogen support for non-ID fields.
	 * ID fields handle their own autogen via Identifier class.
	 */
	initAutogen() {
		if (!this.settings.autogen) return;
		if (this.type === 'id' || this.type === 'slug') return; // Handled by Identifier

		this.autogen = new Autogen(this);

		// Defer initial generation until the form is fully initialized
		// so that generateData() can read values from all fields
		this.form.form.addEventListener('totalform:ready', () => {
			if (this.getValue() === "") {
				this.input.value = this.autogen.generate();
			}
		}, { once: true });

		// Listen for changes to referenced fields
		this.autogen.attachListeners(() => {
			this.input.value = this.autogen.generate();
			this.changed();
		});
	}

	/**
	 * Initialize calc support for computed number fields.
	 * Evaluates a math expression referencing other fields.
	 */
	initCalc() {
		if (!this.settings.calc) return;

		this.calc = new Calc(this);

		// Make field readonly since it's computed
		this.input.readOnly = true;
		this.container.classList.add('calc-field');

		// Calculate initial value
		const result = this.calc.evaluate();
		if (result !== null) {
			this.input.value = result;
		}

		// Recalculate when referenced fields change. Write through setValue()
		// rather than input.value: a field that formats its display (price masks
		// the input) has to re-render the number, or the recomputed total shows
		// up raw — "1100" where every other price reads "$1,100.00". The base
		// setValue() is input.value + changed(), so plain fields are unaffected.
		this.calc.attachListeners(() => {
			const val = this.calc.evaluate();
			if (val !== null) {
				this.setValue(val);
			}
		});
	}

	cleanupDuplicateOptions() {
		const container = this.container.querySelector("select,datalist");
		if (!container) return;
		const options = Array.from(container.querySelectorAll("option"));
		const values = [];
		options.forEach((option) => {
			if (values.includes(option.value)) {
				return option.remove();
			}
			values.push(option.value);
		});
	}

	sortOptions() {
		const container = this.container.querySelector("select,datalist");
		if (!container) return;
		if (container.querySelector("optgroup")) {
			const optgroups = Array.from(container.querySelectorAll("optgroup"));
			optgroups.forEach((optgroup) => {
				const options = Array.from(optgroup.querySelectorAll("option"));
				options.sort((a, b) => a.text.localeCompare(b.text));
				options.forEach((option) => optgroup.appendChild(option));
			});
			this.cleanupDuplicateOptions();
			return;
		}
		const options = Array.from(container.querySelectorAll("option"));
		options.sort((a, b) => a.text.localeCompare(b.text));
		options.forEach((option) => container.appendChild(option));

		this.cleanupDuplicateOptions();

		const placeholder = container.querySelector(".placeholder");
		if (placeholder) container.insertBefore(placeholder, container.firstChild);
	}

	// The .form-field element this field is nested inside, or null when it is
	// top-level. Need to look at parentNode since closest also looks at self.
	// parentNode is null if the container was detached from the DOM (e.g. a
	// caller mutated DOM and hasn't called refreshFields() yet); a detached
	// node can't be nested in anything.
	parentFieldElement() {
		const parent = this.container.parentNode;
		if (!parent) return null;
		return parent.closest(".form-field");
	}

	// Run the callback once every field on the form has its object. On a
	// forms.js page heavy field classes load on demand (TotalForm.loadField),
	// so a sub-field that was just added to the page may not be built yet.
	// With nothing loading — always the case under admin.js — it runs now.
	whenSubFieldsBuilt(callback) {
		if (!this.form?.pending?.size) return callback();
		this.form.whenReady().then(callback);
	}

	isSubField() {
		// Filter for determining if a field is a subproperty of another field.
		// Deliberately element-based rather than delegating to getParent(): the
		// enclosing .form-field may exist without a TotalField instance (
		// generateFieldObject() can return null or throw). Nesting is a DOM fact
		// either way, and if this reported false the child would be promoted
		// into TotalForm.fields and leak its value into the root object on save.
		// Need to also look for cms-modal since droplets modify the DOM
		// and looking for .form-field is not enough.
		if (this.parentFieldElement()) return true;
		const parent = this.container.parentNode;
		if (!parent) return false;
		return parent.closest(".cms-modal") ? true : false;
	}

	// The TotalField instance this field is nested inside, or null when it is
	// top-level (or the enclosing element has no instance yet).
	getParent() {
		return this.parentFieldElement()?.totalfield ?? null;
	}

	// Walk up to the field that TotalForm actually tracks in `fields` — the
	// ancestor a user can see and click. A sub-field (a card's street, an
	// image's alt) is never in that list, so anything reporting on a sub-field
	// has to resolve it to its root first. Falls back to the field itself when
	// the chain breaks.
	rootField() {
		let field = this, parent;
		while ((parent = field.getParent())) field = parent;
		return field;
	}

	isDroplet() {
		return (this.droplet && typeof this.droplet === "object");
	}

	/**
	 * Whether this field's parent has been persisted server-side. Used by
	 * upload-capable fields to decide whether to auto-process the dropzone
	 * queue or defer until the parent object (and any unsaved deck item) is
	 * saved by the form. Mirrors the new-object two-phase save: queue first,
	 * flush in saveDroplets().
	 */
	parentIsSaved() {
		if (!this.form?.isEditMode()) return false;
		if (this.deckItem && this.deckItem.classList.contains('unsaved')) return false;
		return true;
	}

	isTiptap() {
		return (this.tiptap && typeof this.tiptap === "object");
	}

    getValue() {
        return this.input.value;
    }

	/**
	 * Returns the upload-target context for this field as
	 * { collection, id, property, subpath }.
	 *
	 * For a top-level field, property is the field's own name and subpath is ''.
	 * For a field inside a card, property is the card's name and subpath is the
	 * field's own name. For a field inside a deck item, property is the deck's
	 * name and subpath is `${itemId}/${this.property}`.
	 *
	 * Single-level nesting only — card-in-deck (or deeper) returns the outermost
	 * container's context and is not yet supported.
	 */
	getUploadContext() {
		if (!this.form) return null;

		const collection = this.form.collection;
		const id         = this.form.getId() ?? '';

		// Parent object must have an ID before any upload can be addressed correctly.
		if (!id) return null;

		// Video ancestry — the poster sub-field (see VideoField::buildMedia())
		// extends the VIDEO's own context by one segment, so a video at the top
		// level gives `promo/poster`, a video inside a card `card/promo/poster`,
		// and a video inside a deck item `deck/item/promo/poster`. Checked before
		// the deck-item and card rules below so those resolve for the video
		// itself, not for its poster.
		const videoEl = this.container.parentElement?.closest('.form-field[data-type="video"], .form-field[data-type="card"], .deck-item, .deck-table-row');
		if (videoEl?.matches?.('.form-field[data-type="video"]') && videoEl.totalfield) {
			const ctx = videoEl.totalfield.getUploadContext();
			if (!ctx) return null;
			return {
				...ctx,
				subpath : ctx.subpath ? `${ctx.subpath}/${this.property}` : this.property,
			};
		}

		// Deck item ancestry — wins over card detection because deck items can host cards.
		// A deck TABLE row is a deck item too (same storage, same API): its parent is
		// data-type="deckTable" and its id input sits in a cell, not a dialog.
		if (this.deckItem) {
			const deckEl    = this.deckItem.parentElement?.closest('.form-field[data-type="deck"], .form-field[data-type="deckTable"]');
			const deckField = deckEl?.totalfield;
			// Read the item ID directly from the dialog's id input — this is more
			// robust than going through `this.deckItem.deckitem.getItemId()` because
			// the DeckItem JS instance may not have been constructed yet when sibling
			// deck-items recursively trigger field processing during their setup.
			const itemIdInput = this.deckItem.querySelector('dialog input[name="id"]')
				?? this.deckItem.querySelector('input[name="id"]');
			const itemId      = itemIdInput?.value ?? '';
			if (!deckField?.property || !itemId) {
				// Deck item has no ID typed yet. Returning null prevents the URL from
				// being built — caller treats it as "not ready to upload."
				return null;
			}
			return {
				collection,
				id,
				property : deckField.property,
				subpath  : `${itemId}/${this.property}`,
			};
		}

		// Card ancestry — child's parent .form-field is the card.
		const cardEl = this.container.parentElement?.closest('.form-field[data-type="card"]');
		if (cardEl?.totalfield?.property) {
			return {
				collection,
				id,
				property : cardEl.totalfield.property,
				subpath  : this.property,
			};
		}

		// Top-level
		return { collection, id, property: this.property, subpath: '' };
	}

	/**
	 * Whether this field has enough context to perform an upload right now.
	 */
	isUploadReady() {
		return this.getUploadContext() !== null;
	}

	/**
	 * Build a URL path scoped to this field's resolved upload context:
	 *   `${prefix}/${collection}/${id}/${property}[/${subpath}]${suffix}`
	 *
	 * Used by the image/file fields and their previews to keep top-level and
	 * card-nested URLs consistent — for nested fields the subpath segment is
	 * inserted between property and suffix; for top-level it isn't.
	 *
	 * Falls back to form-level data when getUploadContext() returns null (e.g.
	 * a brand-new top-level field before the parent ID is set).
	 */
	buildPropertyApi(prefix, suffix = '') {
		const ctx        = this.getUploadContext();
		const collection = ctx?.collection ?? this.form?.collection ?? '';
		const id         = ctx?.id ?? this.form?.id ?? '';
		const property   = ctx?.property ?? this.property;
		const sub        = ctx?.subpath ? `/${ctx.subpath}` : '';
		return `${prefix}/${collection}/${id}/${property}${sub}${suffix}`;
	}

    setValue(value) {
        this.input.value = value;
		this.changed();
    }

	/**
	 * Set a value that is ALREADY on disk — after an action that persisted it
	 * by its own request (the featured star's PATCH, say) — so the field shows
	 * it without becoming dirty. setValue() is the user-edit path: it marks the
	 * field unsaved and dispatches a change that a parent composite field turns
	 * into its own changed(). Here the value lands, the baseline moves with it,
	 * and nothing is dispatched.
	 */
	setSavedValue(value) {
		this.silent = true;
		try {
			this.setValue(value);
		} finally {
			this.silent = false;
		}
		this.saved();
	}

	clearValue() {
		this.setValue("");
	}

	/**
	 * What a form draft keeps for this field (form-draft.js): by default its
	 * value. `undefined` means keep nothing — an upload field does that,
	 * because a queued file cannot be put in storage. A field type whose value
	 * must never sit in the browser (password, secret) overrides this.
	 */
	draftValue() {
		if (this.isDroplet()) return undefined;
		return this.getValue();
	}

	/**
	 * Take a kept value back. It is an edit like any other — nothing is on
	 * disk yet — so it goes through setValue() and leaves the field unsaved.
	 */
	restoreDraft(value) {
		this.setValue(value);
	}

	isUnsaved() {
		// Hidden fields don't count as unsaved — the visibility cascade
		// dispatches a synthetic `change` event on a dependent field's
		// container when visibility flips, which legitimately triggers
		// `changed()` and adds `.unsaved`. Without this guard, opening a
		// page form whose visibility rules hide a list/checklist field
		// would mark the form dirty on first render and trigger the
		// beforeunload prompt with no real edits.
		if (this.isHidden()) return false;
		return this.container.classList.contains("unsaved");
	}

    changed() {
		this.input.setCustomValidity("");
		this.container.classList.remove("error");
		keepTaken(this);

		// Check if value actually changed first - if not, return early.
		// Compare by value: composite fields (card/image/file/deck/gallery) return
		// a fresh object/array from getValue() every call, so a reference check is
		// always false and would re-mark them unsaved on any stray change event
		// (e.g. a field's native `change` firing on blur after a successful save).
		let current;
		try {
			current = this.getValue();
		} catch {
			// The value can't be read yet, such as JSON that's still being typed.
			// It's still an edit, and save() reports the problem by field name.
			this.markUnsaved();
			return;
		}
		if (this.valuesEqual(this.storedValue, current)) return;

		// A setSavedValue() in progress: the value is already persisted, so
		// it becomes the baseline and nobody is told — see setSavedValue().
		if (this.silent) {
			this.storedValue = current;
			return;
		}

		// Value changed - update stored value and dispatch event
		this.storedValue = current;
		this.markUnsaved();
    }

	markUnsaved() {
		this.container.classList.add("unsaved");

		// Always dispatch field-change when value changes
		// This ensures form state is updated (e.g., from "error" to "unsaved")
		if (this.isSubField()) {
			this.dispatcher.dispatchEvent("subfield-change", { field: this });
			return;
		}
		this.dispatcher.dispatchEvent("field-change", { field: this });
	}

	// Value-equality for dirty tracking. Primitives use a fast strict compare;
	// objects/arrays (composite field values) compare structurally so a freshly
	// built-but-identical value isn't treated as a change.
	valuesEqual(a, b) {
		if (a === b) return true;
		if (a && b && typeof a === "object" && typeof b === "object") {
			try {
				return JSON.stringify(a) === JSON.stringify(b);
			} catch {
				return false;
			}
		}
		return false;
	}

	validate() {
		if (!this.isVisible()) return true;
		if (this.input.checkValidity()) return true;
		this.input.reportValidity();
		this.error(this.input.validationMessage);
		return false;
	}

	// The input that carries this field's error — its own, or the first invalid
	// descendant. A composite field can't report on itself: a card's own input
	// is a hidden marker (CardField::buildFormField) holding the property name
	// for routing, and hidden inputs are barred from constraint validation, so
	// checkValidity() on it is unconditionally true and validationMessage is
	// always empty. Callers that want to show or focus the real problem ask for
	// this rather than reaching for `input` directly.
	reportableInput() {
		if (!this.input.checkValidity()) return this.input;
		for (const el of this.container.querySelectorAll("input,textarea,select")) {
			if (!el.checkValidity()) return el;
		}
		return this.input;
	}

	saved() {
		this.container.classList.remove("unsaved");
		// What is on disk is what is here now: without moving the baseline, a
		// stray change event after a save compares against the pre-save value
		// and re-marks the field dirty for an edit nobody made.
		this.storedValue = this.getValue();

		// Tell the composite this field sits in (a deck-table row, a deck item,
		// a card). An image deleted, its info autosaved on dialog close, or a
		// featured star all persist by their own request and end here — but
		// the edits that led there had already marked the parent unsaved, and
		// only the parent can decide whether anything below it still is.
		if (this.isSubField()) {
			this.dispatcher.dispatchEvent("subfield-saved", { field: this });
		}
	}

	/**
	 * For composite fields: react to a descendant announcing it is saved
	 * (see saved()). Once nothing below is still unsaved, the composite is
	 * clean too — drop the flag and move the baseline so the next edit is
	 * compared against what is now on disk. A sibling with real edits keeps
	 * its `.unsaved` class, which keeps the composite dirty. Bubbling runs
	 * inner to outer, so a card holding a deck table sees the table clear
	 * itself before deciding for itself.
	 */
	listenForSubFieldSaves() {
		this.container.addEventListener("subfield-saved", e => {
			if (e.target === this.container) return;
			this.onSubFieldSaved();
		});
	}

	onSubFieldSaved() {
		if (this.container.querySelector(".unsaved")) return;
		this.container.classList.remove("unsaved");
		this.storedValue = this.getValue();
	}

	error(message) {
		this.container.classList.add("error");
		this.dispatcher.dispatchEvent("field-error", { field: this, message: message });
		console.warn(`Field Error: ${this.property} - ${message}`);
    }

	//-------------------------
	// Visibility Methods
	//-------------------------
	hide() {
		this.container.style.display = 'none';
		this.container.classList.remove('field-visible');
		this.container.classList.add('field-hidden');
		this.input.setCustomValidity("");
		this.container.classList.remove("error");
		this.disableValidation();
	}

	show() {
		this.container.style.display = '';
		this.container.classList.remove('field-hidden');
		this.container.classList.add('field-visible');
		this.enableValidation();
	}

	disable() {
		this.container.classList.remove('field-hidden');
		this.container.classList.add('field-disabled');
		this.container.querySelectorAll('input, select, textarea, button').forEach(el => {
			el.disabled = true;
			el.setAttribute('aria-disabled', 'true');
		});
		this.input.setCustomValidity("");
		this.container.classList.remove("error");
		this.disableValidation();
	}

	enable() {
		this.container.classList.remove('field-disabled');
		this.container.querySelectorAll('input, select, textarea, button').forEach(el => {
			el.disabled = false;
			el.removeAttribute('aria-disabled');
		});
		this.enableValidation();
	}

	isVisible() {
		return !this.container.classList.contains('field-hidden');
	}

	// Rebuild anything that had to read or measure rendered DOM when this field
	// was constructed. processFields() builds every field up front, including
	// fields inside a collapsed container that is not rendered yet — Choices.js,
	// for one, derives an empty label in that state. Containers that reveal
	// fields later (an accordion panel, a dialog, a deck item) call this once,
	// the first time the field actually becomes visible. A no-op for field types
	// that do not care, which is most of them.
	reinit() {
	}

	isHidden() {
		return this.container.classList.contains('field-hidden');
	}

	enableValidation() {
		const inputs = this.container.querySelectorAll('input, select, textarea');
		inputs.forEach(input => {
			// Restore original required state
			if (input.dataset.originalRequired !== undefined) {
				if (input.dataset.originalRequired === 'true') {
					input.required = true;
				}
				delete input.dataset.originalRequired;
			}
		});
	}

	disableValidation() {
		const inputs = this.container.querySelectorAll('input, select, textarea');
		inputs.forEach(input => {
			// Save original required state
			if (input.required) {
				input.dataset.originalRequired = 'true';
				input.required = false;
			} else {
				input.dataset.originalRequired = 'false';
			}
		});
	}

    schema() {
        return {
            "type"  : this.type,
            "field" : "text"
        };
    }
}

// Radio Logic
// if (field.nodeName === "INPUT" && field.type === "radio" ) {
//     if (field.checked) {
//         return this.data[key] = field.value;
//     }
// }

// Checkboxes are a special case. We have to grab each checked values and put them into an array.
// else if (field.nodeName === "INPUT" && field.type === "checkbox") {
//     if (field.checked){
//         if (!this.data[key]){
//             this.data[key] = [];
//         }
//         return this.data[key].push(field.value);
//     }
// }
