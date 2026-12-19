import TotalField from "./totalfield";
import { regenerateIds } from "./regenerateIds.mjs";
import DeckItem, { missingIdPropertyMessage } from "./deckItem";
import TotalSortable from "./total-sortable";
import { t } from "../i18n";

//-----------------------------------------------
// Total CMS Deck Field
//-----------------------------------------------
export default class DeckField extends TotalField {

    constructor(container, settings) {
        super(container, settings);

        this.fieldClass = "deck-item";
        this.schemaref = container.dataset.schemaref || container.dataset.deckref || '';
        this.minItems = parseInt(this.settings.minItems) || 0;
        this.maxItems = parseInt(this.settings.maxItems) || -1;

		this.items = [];
		this.valid = true;
		this.sortable = null; // Store sortable instance

        // Initialize existing deck items
        const deckItems = this.container.getElementsByClassName(this.fieldClass);
        for (const item of deckItems) {
            this.newItem(item);
        }
        this.updateMoveButtons();
        this.initSortable();

        // Initialize oid counter based on existing items (never decreases)
        this.initOidCounter();

        // Get template for new items
        this.template = this.container.querySelector("template.deck-template");

        // Setup add button
        this.addButton = this.container.querySelector(".cms-add");
        this.addButton?.addEventListener("click", this.addItem.bind(this));

        this.updateAddButton();

        // Propagate sub-field edits to the deck's own changed handler.
        // Ignore events the deck itself dispatched: when the deck is nested
        // inside a card, deck.changed() → super.changed() emits subfield-change
        // from this.container, and this listener (also on this.container) would
        // catch it and recurse indefinitely, re-marking the deck as unsaved on
        // every cycle. Filter by event target.
        this.container.addEventListener("subfield-change", e => {
            if (e.target === this.container) return;
            this.changed();
        });
        // …and sub-field saves back down: a persisted delete, an autosaved
        // dialog or a featured star should not leave this composite dirty.
        this.listenForSubFieldSaves();
    }

    initOidCounter() {
        // Initialize the counter based on the number of existing items
        // This counter will only increase, never decrease (even when items are deleted)
        const existingCount = this.container.querySelectorAll('.deck-item').length;
        this.oidCounter = existingCount;
    }

    getNextOid() {
        // Increment and return the next oid
        this.oidCounter++;
        return this.oidCounter;
    }


    initSortable() {
        // Destroy existing sortable instance if it exists
        if (this.sortable) {
            this.sortable.destroy();
        }

        // Create sortable instance on the form-group div that contains deck items
        // The form-group is the direct parent of deck items
        const formGroup = this.container.querySelector('.form-group');
        if (!formGroup) return;

        // Create sortable instance once - it will automatically handle new items
        this.sortable = new TotalSortable(formGroup, {
			handle : '.sort-handle',
			onEnd  : () => {
				this.updateMoveButtons();
				this.changed();
			},
        });
    }

    /**
     * Regenerate unique IDs in a cloned element to prevent duplicate id/for collisions.
     * Replaces field-{uuid}, help-{uuid}, and datalist-{uuid} with fresh unique values.
     */
    regenerateIds(element) {
        return regenerateIds(element);
    }

    updateAddButton() {
        if (!this.addButton) return;
        const atMax = this.maxItems > -1 && this.items.length >= this.maxItems;
        this.addButton.disabled = atMax;
    }

    addItem() {
        const item = this.appendItem();
        if (!item) return;

        // Focus on the edit button to open the dialog
        const editButton = item.container.querySelector("button.edit");
        if (editButton) {
            // Small delay to allow DOM to settle
            setTimeout(() => {
                editButton.click();
                this.focusFirstInput(item.container);
            }, 100);
        }

		this.changed();
        this.updateAddButton();
    }

    // Add a blank item from the template and return it, without opening its
    // dialog: addItem() opens it for the author, a draft restore does not.
    // Null when there is no template or the deck is full.
    appendItem() {
        if (!this.template) {
            console.error('No deck template found');
            return null;
        }

        if (this.maxItems > -1 && this.items.length >= this.maxItems) return null;

        // Clone the template
        const clone = this.template.content.cloneNode(true);
        this.regenerateIds(clone);

        // Insert before add button
        const parent = this.addButton.parentNode;
        parent.insertBefore(clone, this.addButton);

        // Get the newly added item (last deck-item before the add button)
        const deckItems = parent.querySelectorAll(`.${this.fieldClass}`);
        const itemElement = deckItems[deckItems.length - 1];

        // Mark as unsaved so nested image/file fields defer uploads until the
        // parent object has been saved with this deck item's shape.
        // DeckField.saved() clears `.unsaved` from descendants after save.
        itemElement.classList.add('unsaved');

        // Initialize the new item
        const item = this.newItem(itemElement);
        this.updateMoveButtons();

        return item;
    }



    newItem(itemElement) {
        const newItem = new DeckItem(itemElement, this.fieldClass, this);
		this.items.push(newItem);
        this.initActionbar(itemElement);
        this.form?.processFields();

		return newItem;
    }

    focusFirstInput(itemElement) {
        const dialog = itemElement.querySelector("dialog");
        if (!dialog) return;

        const selector = 'input:not([type="hidden"]):not([readonly]):not([disabled]), textarea:not([readonly]):not([disabled]), select:not([disabled]):not([data-locale-picker])';
        const firstInput = dialog.querySelector(selector);
        firstInput?.focus();
    }

    initActionbar(itemElement) {
        const trash = itemElement.querySelector("button.trash");
        const duplicate = itemElement.querySelector("button.duplicate");

        trash?.addEventListener("click", () => this.removeItem(itemElement));
        duplicate?.addEventListener("click", () => this.duplicateItem(itemElement));

        itemElement.querySelector(":scope > .deck-item-move > .move-up")
            ?.addEventListener("click", event => this.moveItem(itemElement, -1, event.currentTarget));
        itemElement.querySelector(":scope > .deck-item-move > .move-down")
            ?.addEventListener("click", event => this.moveItem(itemElement, 1, event.currentTarget));
    }

    // Move an item one place: -1 is up, 1 is down. Dragging the label is the
    // other way to reorder, and it cannot be done from the keyboard.
    moveItem(itemElement, direction, button = null) {
        const isItem  = element => element?.classList.contains(this.fieldClass);
        const sibling = direction < 0 ? itemElement.previousElementSibling : itemElement.nextElementSibling;
        if (!isItem(sibling)) return;

        if (direction < 0) {
            sibling.before(itemElement);
        } else {
            sibling.after(itemElement);
        }

        this.updateMoveButtons();
        this.flashMoved(itemElement);

        // Moving an element drops its focus. Put it back, so pressing again
        // moves the same item again; an item that reached an end has its
        // button switched off, so the other arrow takes the focus.
        if (button) {
            const next = button.disabled
                ? Array.from(button.parentElement.children).find(other => other !== button && !other.disabled)
                : button;
            next?.focus();
        }

        this.changed();
    }

    // The item moved away from under the pointer: show where it went. A
    // timer takes the class off, not animationend, which never fires where
    // the animation does not run (a hidden tab, reduced motion).
    flashMoved(itemElement) {
        clearTimeout(itemElement.movedTimer);
        itemElement.classList.remove("moved");
        void itemElement.offsetWidth; // restart the animation on a second move
        itemElement.classList.add("moved");
        itemElement.movedTimer = setTimeout(() => itemElement.classList.remove("moved"), 800);
    }

    // The first item cannot go up and the last cannot go down.
    updateMoveButtons() {
        const items = Array.from(this.container.getElementsByClassName(this.fieldClass));
        const last  = items.length - 1;

        items.forEach((itemElement, index) => {
            const up   = itemElement.querySelector(":scope > .deck-item-move > .move-up");
            const down = itemElement.querySelector(":scope > .deck-item-move > .move-down");
            if (up) up.disabled = index === 0;
            if (down) down.disabled = index === last;
        });
    }

    removeItem(itemElement) {
        // Call destroy method to clean up observers before removing
        if (itemElement.deckitem && typeof itemElement.deckitem.destroy === 'function') {
            itemElement.deckitem.destroy();
        }
        itemElement.remove();
		this.items = this.items.filter(item => item.container !== itemElement);
		this.updateMoveButtons();
		this.changed();
        this.updateAddButton();
    }

    duplicateItem(itemElement) {
        if (this.maxItems > -1 && this.items.length >= this.maxItems) return;

        // Clone the item element
        const clone = itemElement.cloneNode(true);
        this.regenerateIds(clone);

        // Same lifecycle as addItem — defer nested uploads until parent saves.
        clone.classList.add('unsaved');

        // Clear the dialog ID field
        const dialogIdInput = clone.querySelector("dialog input[name='id']");
        if (dialogIdInput) {
            dialogIdInput.value = '';
            dialogIdInput.removeAttribute('readonly');
            dialogIdInput.removeAttribute('disabled');

            // Remove any locked/disabled state from the field container
            const dialogIdContainer = dialogIdInput.closest('.form-field');
            if (dialogIdContainer) {
                dialogIdContainer.classList.remove('locked');
            }
        }

		// Remove cloned Tiptap editor containers so they reinitialize fresh
		const clonedEditors = clone.querySelectorAll('.ste-editor-container');
		clonedEditors.forEach(editor => editor.remove());
		// Clear initialization flags so fields re-init
		clone.querySelectorAll('[data-ste-initialized]').forEach(el => {
			delete el.dataset.steInitialized;
		});

		// Unwrap Choices.js-initialized selects so the new ListField can re-init
		// cleanly. Without this, Choices detects the .choices__input class on the
		// cloned select, bails with "already initialised", and leaves a broken
		// instance that crashes on the first setValue/clearValue call.
		clone.querySelectorAll('.choices').forEach(wrapper => {
			const select = wrapper.querySelector('select.choices__input');
			if (!select) return;
			select.classList.remove('choices__input');
			select.removeAttribute('data-choice');
			select.removeAttribute('hidden');
			select.removeAttribute('aria-hidden');
			wrapper.parentNode.replaceChild(select, wrapper);
		});

		// Insert after the original item
        const parent = itemElement.parentNode;
        parent.insertBefore(clone, itemElement.nextSibling);

        // Initialize the duplicated item (this will properly initialize all form fields)
        this.newItem(clone);
        this.updateMoveButtons();

        // Reset image and file fields — the clone shouldn't carry the original's
        // uploaded media. Mirrors the delete-button pattern: clear subfield values
        // and drop the preview element. Dropzone will rebuild a fresh preview from
        // its template on the next upload.
        const uploadFields = clone.querySelectorAll('.form-field[data-type="image"], .form-field[data-type="file"]');
        uploadFields.forEach(field => {
            field.totalfield?.clearValue?.();
            field.totalfield?.preview?.container?.remove();
        });

        // Open the dialog to edit the duplicated item
        const editButton = clone.querySelector("button.edit");
        if (editButton) {
            setTimeout(() => {
                editButton.click();
                this.focusFirstInput(clone);
            }, 100);
        }

		this.changed();
        this.updateAddButton();
    }

    getValue() {
        const deckData = {};

		// not using this.items so we can maintain the order of items in the DOM
		const deckItems = this.container.getElementsByClassName(this.fieldClass);
        for (const item of deckItems) {
			if (!item.deckitem) continue;
			// Ensure deck IDs are always strings, even if they're numeric
			const itemId = String(item.deckitem.getItemId());
			deckData[itemId] = item.deckitem.getValue();
        }

        // Ensure we always return an object, never an empty array
        // This prevents PHP JSON decoding from converting {} to []
        return Object.keys(deckData).length === 0 ? {} : deckData;
    }

    setValue(value) {
		console.warn("DeckField.setValue() is not implemented", value);
    }

    // The deck's items, in page order (this.items is in creation order).
    itemsInOrder() {
        return Array.from(this.container.getElementsByClassName(this.fieldClass))
            .map(element => element.deckitem)
            .filter(Boolean);
    }

    // A form draft keeps a list, not the id-keyed object getValue() returns:
    // an item whose id is still blank must not be lost, and order is kept.
    draftValue() {
        return this.itemsInOrder().map(item => item.draftValue());
    }

    // Match each draft to the item with its id, add an item for a draft with
    // none, and remove the items the draft no longer lists. A duplicated
    // object opens with its items in place, so they are reused, not doubled.
    restoreDraft(drafts) {
        if (!Array.isArray(drafts)) return;

        const draftId = draft => String(draft?.id ?? '');
        const wanted  = new Set(drafts.map(draftId));
        const spare   = new Map();

        // Removed first, so a full deck has room for the items to add.
        for (const item of this.itemsInOrder()) {
            const id = String(item.getItemId());
            if (wanted.has(id) && !spare.has(id)) {
                spare.set(id, item);
            } else {
                this.removeItem(item.container);
            }
        }

        const restored = [];
        for (const draft of drafts) {
            const id   = draftId(draft);
            const item = spare.get(id) ?? this.appendItem();
            spare.delete(id);
            if (!item) continue;

            item.restoreDraft(draft);
            restored.push(item);
        }

        if (this.addButton) {
            restored.forEach(item => this.addButton.parentNode.insertBefore(item.container, this.addButton));
        }

        this.updateMoveButtons();
        this.changed();
        this.updateAddButton();
    }

    clearValue() {
        this.items.forEach(item => item.destroy());
    }

    isUnsaved() {
        const unsavedChildren = this.container.querySelectorAll(".unsaved");
        return this.container.classList.contains("unsaved") || unsavedChildren.length > 0;
    }

    saved() {
        super.saved();
        const unsavedChildren = this.container.querySelectorAll(".unsaved");
        unsavedChildren.forEach(unsavedChild => unsavedChild.classList.remove("unsaved"));
    }

	error(message) {
		this.input.setCustomValidity(message);
		super.error(message);
	}

	changed() {
		// Clear custom validity when deck content changes
		this.input.setCustomValidity("");
		super.changed();
	}

    validate() {
		this.input.setCustomValidity(""); // Clear previous custom validity message

		if (!this.isVisible()) return true;

		let isValid = true;

        // Check if deck is required and empty
        if (this.input.required) {
            const deckItems = this.container.getElementsByClassName(this.fieldClass);
            if (deckItems.length === 0) {
                const errorMessage = t("form.deck_required", {}, "Please add at least one.");
                this.input.setCustomValidity(errorMessage);
                this.input.reportValidity();
                this.error(errorMessage);
                isValid = false;
                this.valid = isValid;
                return this.valid;
            }
        }

        // Check minimum item count
        if (this.minItems > 0 && this.items.length < this.minItems) {
            const errorMessage = t('form.min_items', {count: this.minItems}, 'Please add at least {count} items');
            this.input.setCustomValidity(errorMessage);
            this.input.reportValidity();
            this.error(errorMessage);
            this.valid = false;
            return this.valid;
        }

        // Check maximum item count
        if (this.maxItems > -1 && this.items.length > this.maxItems) {
            const errorMessage = t('form.max_items', {count: this.maxItems}, 'Maximum {count} items allowed');
            this.input.setCustomValidity(errorMessage);
            this.input.reportValidity();
            this.error(errorMessage);
            this.valid = false;
            return this.valid;
        }

        const itemIds = [];

        // Count occurrences of each ID and track items
        this.items.forEach(item => {
            const itemId = item.getItemId();

			if (itemId.length == 0) {
				const errorMessage = item.hasIdInput() ? t("form.item_id_empty", {}, "Item ID cannot be empty") : missingIdPropertyMessage(this.schemaref);
				this.error(errorMessage);
				isValid = false;
				return; // Skip this item for duplicate checking
			}

			if (itemIds.includes(itemId)) {
				const errorMessage = t('form.duplicate_id', {id: itemId}, 'Duplicate ID found: {id}');
				this.error(errorMessage);
				item.error(errorMessage);
				isValid = false;
				return; // Skip this item for duplicate checking
			}

            itemIds.push(itemId);

			// Validate fields inside this deck item
			if (!item.validate()) {
				isValid = false;
			}
        });

		this.valid = isValid;

        return this.valid;
    }

    schema() {
        return {
            type: "deck",
            fieldset: this.type,
            schemaref: this.schemaref
        };
    }
}