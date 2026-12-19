import { draftValues, restoreDraftValues } from './draft-values.mjs';
import { t } from '../i18n';

//-----------------------------------------------
// Form drafts
//
// A new object is the one form with nothing on disk behind it: reload the
// page, swipe back, follow a link by accident, and everything typed is gone.
// So a new-object form keeps what has been typed in sessionStorage and puts
// it back when the page comes back.
//
// sessionStorage, not localStorage: it belongs to one tab, so two tabs with
// the same form cannot overwrite each other, and it ends with the tab, so
// nothing is left behind on a shared computer and no draft goes stale.
//
// The draft is restored only when the page was reloaded or reached with
// Back/Forward. Opening the form fresh is "I want a new one": the old draft
// is dropped, so work abandoned on purpose never comes back as a surprise.
//
// What is kept is each field's own decision (TotalField.draftValue): uploads
// cannot be stored and passwords must not be. Edit forms keep no draft — the
// saved object is the truth there, and an older draft laid over it could undo
// a newer save.
//
// Off unless the page switches it on (FormDraft.enabled; admin.js does). A
// public form may sit on a shared computer and decides this for itself.
//-----------------------------------------------

// Every key a draft is stored under starts with this (see TotalCMS.clearCache).
export const DRAFT_PREFIX = 'tcms-draft:';

// Bump when the stored shape changes; an older draft is then ignored.
const VERSION = 1;

export default class FormDraft {

	static enabled = false;

	// One write after the author pauses. This waits on top of the 300ms a
	// field takes to tell the form it changed (TotalDispatcher).
	static delay = 250;

	// How this page was reached: "navigate", "reload", "back_forward" or "prerender".
	static navigationType() {
		try {
			return performance.getEntriesByType('navigation')[0]?.type ?? 'navigate';
		} catch {
			return 'navigate';
		}
	}

	static reload() {
		window.location.reload();
	}

	static eligible(totalform) {
		if (!FormDraft.enabled) return false;

		const form = totalform.form;
		if (form.classList.contains('no-draft')) return false;
		// An autosave form writes every change to the server already.
		if (form.classList.contains('autosave')) return false;
		if (form.dataset.ajax === 'false') return false;
		// A form inside an iframe is a tool of the page around it (the
		// ImageWorks builder in an image dialog), not the author's document.
		if (window !== window.top) return false;

		return totalform.isObjectForm() && !totalform.isEditMode();
	}

	/**
	 * Start keeping a draft for the form, if it is one that keeps drafts.
	 *
	 * @param {object} totalform
	 * @returns {FormDraft|null}
	 */
	static attach(totalform) {
		if (!FormDraft.eligible(totalform)) return null;

		let storage;
		try {
			storage = window.sessionStorage;
		} catch {
			return null; // storage is blocked in this browser
		}

		const draft = new FormDraft(totalform, storage);
		draft.start();
		return draft;
	}

	constructor(totalform, storage) {
		this.totalform = totalform;
		this.storage   = storage;
		this.key       = FormDraft.keyFor(totalform);
		this.timer     = null;
		this.done      = false; // saved or discarded: write nothing more
		this.restoring = false;
		this.notice    = null;
		this.ready     = Promise.resolve();
	}

	// One draft per collection per address. The query string is part of it:
	// a duplicate of another object is a different starting point. The form
	// element's id is not: the admin renders a new one on every load.
	static keyFor(totalform) {
		return `${DRAFT_PREFIX}${window.location.pathname}${window.location.search}#${totalform.collection || ''}`;
	}

	start() {
		const cameBack = ['reload', 'back_forward'].includes(FormDraft.navigationType());
		const kept     = cameBack ? this.read() : null;

		if (kept) {
			// Lazy field types (a public form's Tiptap) must be in before
			// they can take a value.
			this.ready = this.totalform.whenReady().then(() => this.restore(kept));
		} else {
			this.remove();
		}

		this.totalform.form.addEventListener('field-change', () => this.schedule());
		window.addEventListener('pagehide', () => this.flush());
	}

	//-------------------------
	// Writing
	//-------------------------

	schedule() {
		if (this.done || this.restoring) return;
		clearTimeout(this.timer);
		this.timer = setTimeout(() => this.write(), FormDraft.delay);
	}

	// The page is going away. A field tells the form about a change 300ms
	// after it happens (TotalDispatcher), so the last keystrokes may not have
	// scheduled a write yet: ask the form whether anything is unsaved instead.
	flush() {
		if (this.done || !this.totalform.isUnsaved()) return;
		this.write();
	}

	write() {
		clearTimeout(this.timer);
		this.timer = null;
		if (this.done) return;

		const fields = this.totalform.fields.filter(field => !field.isSubField());
		try {
			this.storage.setItem(this.key, JSON.stringify({ v: VERSION, data: draftValues(fields) }));
		} catch {
			// Storage is full (the quota is about 5 MB). The draft is a safety
			// net, not a save: the form carries on and the last draft stays.
		}
	}

	//-------------------------
	// Reading
	//-------------------------

	read() {
		let kept;
		try {
			kept = JSON.parse(this.storage.getItem(this.key));
		} catch {
			return null;
		}
		if (!kept || kept.v !== VERSION || !kept.data || typeof kept.data !== 'object') return null;
		return kept.data;
	}

	restore(data) {
		const fields = this.totalform.fields.filter(field => !field.isSubField());

		// Restoring is a run of edits; without this each would schedule a
		// write, and a field that failed to restore would be written out of
		// the draft it is still in.
		this.restoring = true;
		try {
			restoreDraftValues(fields, data);
		} finally {
			this.restoring = false;
		}

		if (!this.totalform.isUnsaved()) return;

		this.showNotice();
		this.totalform.form.dispatchEvent(new CustomEvent('totalform:draft-restored', { detail: { data } }));
	}

	//-------------------------
	// Ending
	//-------------------------

	remove() {
		try {
			this.storage.removeItem(this.key);
		} catch {
			// nothing to remove from blocked storage
		}
	}

	// The object was saved: what the draft protected is on disk.
	clear() {
		this.done = true;
		clearTimeout(this.timer);
		this.timer = null;
		this.remove();
		this.notice?.remove();
		this.notice = null;
	}

	// "Start over": drop the draft and load the blank form. The reload would
	// otherwise ask about unsaved changes the author just chose to lose.
	discard() {
		this.clear();
		window.onbeforeunload = null;
		FormDraft.reload();
	}

	//-------------------------
	// Notice
	//-------------------------

	showNotice() {
		const notice = document.createElement('div');
		notice.className = 'info-box form-draft-notice';
		notice.setAttribute('role', 'status');

		// .info-box is a two-column grid (icon, content): one content child.
		const content = document.createElement('div');

		// The lead has a line of its own; what follows reads as its detail.
		const message = document.createElement('p');
		const lead    = document.createElement('strong');
		lead.textContent = t('draft.restored', {}, 'Your unsaved work is back.');
		message.append(lead, ' ', t('draft.restored_detail', {}, 'The form is as you left it.'));

		// Only a form that takes uploads has anything that could be missing.
		if (this.totalform.droplets.length > 0) {
			const files = document.createElement('span');
			files.className   = 'form-draft-files';
			files.textContent = t('draft.files_not_kept', {}, 'Files and images could not be kept, so add them again before you save.');
			message.append(' ', files);
		}

		const startOver = document.createElement('button');
		startOver.type        = 'button';
		startOver.className   = 'dash-button transparent small form-draft-discard';
		startOver.textContent = t('draft.start_over', {}, 'Start over');
		startOver.addEventListener('click', () => this.discard());

		content.append(message, startOver);
		notice.append(content);

		this.totalform.form.before(notice);
		this.notice = notice;
	}
}
