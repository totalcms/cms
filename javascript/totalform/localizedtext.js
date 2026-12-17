import TotalField from "./totalfield.js";
import { t } from "../i18n.js";

// Cross-instance locale-sync channel. When any localized field on the page
// switches locale (with sync enabled), every other sync-enabled instance follows.
const LOCALE_SYNC_EVENT = 'totalform:locale-sync';

// The language last picked, so a translator does not pick it again on every
// object. Kept per browser, and only for fields that take part in the sync.
const REMEMBERED_LOCALE = 'totalcms-locale';

function rememberedLocale() {
	try {
		return window.localStorage.getItem(REMEMBERED_LOCALE);
	} catch {
		return null; // Blocked storage: forms open in the default locale.
	}
}

function rememberLocale(locale) {
	try {
		window.localStorage.setItem(REMEMBERED_LOCALE, locale);
	} catch {
		// Blocked storage: nothing is remembered.
	}
}

//-----------------------------------------------
// Total CMS Localized Text Field (Pro)
//
// One pane per locale, picked from a tab strip or, when the tabs need more than
// one line, from a dropdown. Both are in the markup and both go through
// switchToLocale(). getValue() returns a locale-keyed dict
// of all inputs (hidden or not); setValue(dict) distributes values to each
// locale's input.
//-----------------------------------------------
export default class LocalizedTextField extends TotalField {

	constructor(container, settings) {
		super(container, settings);

		// All per-locale inputs in document order (hidden + visible).
		this.localeInputs = Array.from(
			this.container.querySelectorAll('input[data-locale], textarea[data-locale]')
		);

		// Surface changed() on EACH input — base class only listens on the
		// first one, but edits in any tab should mark the form unsaved.
		this.localeInputs.forEach(input => {
			input.addEventListener('input', () => this.changed());
			input.addEventListener('change', () => this.changed());
		});

		this.localeSelect = this.container.querySelector('.locale-select');

		this.bindTabSwitching();
		this.bindDropdown();
		this.trackTabsWidth();

		// Cross-field locale sync — default on, opt-out via `settings.localeSync: false`.
		// When enabled, clicking a tab on one localized field switches every other
		// sync-enabled localized field on the page to the same locale.
		if (this.settings.localeSync !== false) {
			this.bindLocaleSync();
			const remembered = rememberedLocale();
			if (remembered) this.switchToLocale(remembered, { broadcast: false });
		}

		// Refresh stored value now that getValue() can read all locales.
		const values = this.getValue();
		this.storedValue = JSON.stringify(values);
		this.updateLocaleStatus(values);
	}

	// Two things depend on how wide the locale tabs render, which only the
	// browser knows: whether they fit on one line or the dropdown takes over
	// (choosePicker), and where the help overlay has to stop. The overlay shares
	// the header row and is opaque, so the width of whichever control is showing
	// is published for the stylesheet to inset by. Both are kept current: fonts
	// load late, the window resizes, and a field in a closed dialog has no width
	// until it opens. When the header has wrapped the control onto a row of its
	// own there is nothing to avoid, and the overlay may use the full width.
	trackTabsWidth() {
		const tabs     = this.container.querySelector('.locale-tabs');
		const dropdown = this.container.querySelector('.locale-dropdown');
		const label    = this.container.querySelector('.localized-header > label');
		if (!tabs) return;

		const update = () => {
			const control = this.choosePicker(tabs) === 'select' ? dropdown : tabs;
			if (!label) return;

			// Centers, not tops: the dropdown is taller than the label beside it.
			const middle  = el => el.offsetTop + (el.offsetHeight || 0) / 2;
			const sameRow = Math.abs(middle(control) - middle(label)) < 4;
			const width   = sameRow ? Math.ceil(control.getBoundingClientRect().width) : 0;
			this.container.style.setProperty('--locale-tabs-width', `${width}px`);
		};

		update();

		if (typeof ResizeObserver !== 'undefined') {
			this.tabsObserver = new ResizeObserver(update);
			this.tabsObserver.observe(tabs);
			this.tabsObserver.observe(this.container);
			if (dropdown) this.tabsObserver.observe(dropdown);
		}
	}

	// Show the tabs or the dropdown, and return which. The tabs stay in the
	// layout while the dropdown shows (the stylesheet only hides them), so their
	// width can always be measured and the answer does not depend on the mode the
	// field is in now — it cannot flip back and forth.
	choosePicker(tabs) {
		const header = this.container.querySelector('.localized-header');
		if (!this.localeSelect || !header) return 'tabs';

		let picker = header.dataset.pickerMode;
		if (picker !== 'tabs' && picker !== 'select') {
			const available = header.clientWidth;
			if (!available) return header.dataset.picker ?? 'tabs';

			const items = Array.from(tabs.children);
			const gap   = parseFloat(getComputedStyle(tabs).columnGap) || 0;
			const width = items.reduce((sum, tab) => sum + tab.getBoundingClientRect().width, gap * (items.length - 1));
			picker = width > available ? 'select' : 'tabs';
		}

		if (header.dataset.picker !== picker) {
			header.dataset.picker = picker;
			// A tab panel belongs to a tab list, and there is none to see now.
			this.container.querySelectorAll('[data-locale-pane]').forEach(pane => {
				pane.setAttribute('role', picker === 'select' ? 'group' : 'tabpanel');
			});
		}
		return picker;
	}

	bindDropdown() {
		if (!this.localeSelect) return;
		this.localeSelect.setAttribute('aria-label', t('localized.language', {}, 'Language'));

		// Picking a language is not an edit, so neither event may reach the
		// change listeners on this field, the field around it or the form.
		this.localeSelect.addEventListener('input', e => e.stopPropagation());
		this.localeSelect.addEventListener('change', e => {
			e.stopPropagation();
			this.switchToLocale(this.localeSelect.value);
		});
	}

	// Mark the languages that have no text yet, and count the ones that do. Runs
	// on every edit, so it only touches what changed.
	updateLocaleStatus(values) {
		if (!this.localeSelect) return;

		const options = Array.from(this.localeSelect.options);
		let filled = 0;
		options.forEach(option => {
			option.dataset.label ??= option.textContent;
			const label = option.dataset.label;
			const empty = String(values[option.value] ?? '').trim() === '';
			const text  = empty ? t('localized.empty', { language: label }, '{language} (empty)') : label;
			if (!empty) filled++;
			if (option.textContent !== text) option.textContent = text;
		});

		const count = this.container.querySelector('.locale-count');
		const text  = `${filled}/${options.length}`;
		if (!count || count.textContent === text) return;
		count.textContent = text;
		count.title = t('localized.count', { filled, total: options.length }, '{filled} of {total} languages have text');
	}

	bindLocaleSync() {
		this.localeSyncHandler = (e) => {
			if (!e.detail || e.detail.source === this) return;
			// Skip the broadcast on the receiver to avoid loops; the originating
			// field already handled the announcement.
			this.switchToLocale(e.detail.locale, { broadcast: false });
		};
		document.addEventListener(LOCALE_SYNC_EVENT, this.localeSyncHandler);
	}

	bindTabSwitching() {
		this.container.addEventListener('click', e => {
			const tab = e.target.closest('[data-locale-tab]');
			if (!tab || !this.container.contains(tab)) return;
			e.preventDefault();
			this.switchToLocale(tab.dataset.localeTab);
		});

		// Arrow-key navigation between tabs (Left/Right). Per WAI-ARIA
		// tablist pattern. Keeps the field usable without a mouse.
		this.container.addEventListener('keydown', e => {
			const tab = e.target.closest('[data-locale-tab]');
			if (!tab || !this.container.contains(tab)) return;
			if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
			e.preventDefault();

			const tabs = Array.from(this.container.querySelectorAll('[data-locale-tab]'));
			const idx  = tabs.indexOf(tab);
			const next = e.key === 'ArrowRight'
				? tabs[(idx + 1) % tabs.length]
				: tabs[(idx - 1 + tabs.length) % tabs.length];
			this.switchToLocale(next.dataset.localeTab);
			next.focus();
		});
	}

	switchToLocale(locale, options = {}) {
		// Bail if this field has no pane for the requested locale — fields can
		// disagree (e.g. an extension renders one with a custom locale set), and
		// the remembered locale may have left the site's list since.
		const panes  = Array.from(this.container.querySelectorAll('[data-locale-pane]'));
		const active = panes.find(p => p.dataset.localePane === locale);
		if (!active) return;

		this.container.querySelectorAll('[data-locale-tab]').forEach(tab => {
			const isActive = tab.dataset.localeTab === locale;
			tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
			tab.tabIndex = isActive ? 0 : -1;
			tab.classList.toggle('active', isActive);
		});
		if (this.localeSelect) this.localeSelect.value = locale;
		panes.forEach(p => {
			p.hidden = p !== active;
		});

		// A click on the field's label goes to the input that is on screen.
		const label = this.container.querySelector('.localized-header > label');
		const input = active.querySelector('[data-locale]');
		if (label && input?.id) label.htmlFor = input.id;

		// Subclass hook — LocalizedStyledTextField uses this to nudge the
		// matching Tiptap instance so its layout settles.
		this.onLocaleSwitched?.(locale);

		// Broadcast to peer fields unless we're the receiver of a sync event.
		if (options.broadcast !== false && this.settings.localeSync !== false) {
			rememberLocale(locale);
			document.dispatchEvent(new CustomEvent(LOCALE_SYNC_EVENT, {
				detail: { locale, source: this },
			}));
		}
	}

	/** Return the locale-keyed dict of values. */
	getValue() {
		const out = {};
		this.localeInputs.forEach(input => {
			const code = input.dataset.locale;
			if (code) out[code] = input.value ?? '';
		});
		return out;
	}

	/** Accept a dict and distribute values; missing locales become empty strings. */
	setValue(value) {
		const dict = (value && typeof value === 'object') ? value : {};
		this.localeInputs.forEach(input => {
			const code = input.dataset.locale;
			if (code) input.value = dict[code] ?? '';
		});
		this.changed();
	}

	// Override changed() to compare stringified dicts since getValue() returns an object.
	changed() {
		if (this.input) this.input.setCustomValidity("");
		this.container.classList.remove("error");

		const values  = this.getValue();
		const current = JSON.stringify(values);
		if (this.storedValue === current) return;
		this.updateLocaleStatus(values);

		this.storedValue = current;
		this.container.classList.add("unsaved");

		if (this.isSubField()) {
			this.dispatcher.dispatchEvent("subfield-change", { field: this });
			return;
		}
		this.dispatcher.dispatchEvent("field-change", { field: this });
	}

	schema() {
		return {
			"type"  : "localizedtext",
			"field" : "localizedtext"
		};
	}
}
