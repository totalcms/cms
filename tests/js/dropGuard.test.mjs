import { afterEach, beforeEach, describe, expect, it } from 'vite-plus/test';
import { installDropGuard } from '../../javascript/drop-guard.js';
import TotalFormManager from '../../javascript/totalform/totalform-manager.js';

//-----------------------------------------------
// Drop guard (drop-guard.js). A file dropped beside a dropzone is the
// browser's to handle, and it handles it by leaving the page to show the
// file — taking a half-filled form with it. The guard refuses file drops
// nothing else claimed.
//-----------------------------------------------

function drag(type, target, types = ['Files']) {
	const event = new Event(type, { bubbles: true, cancelable: true });
	event.dataTransfer = { types, dropEffect: 'copy' };
	target.dispatchEvent(event);
	return event;
}

let page;

beforeEach(() => {
	page = new EventTarget();
	document.body.innerHTML = `
		<p id="text">Some text</p>
		<div id="dropzone"></div>
		<input id="picker" type="file">
	`;
});

afterEach(() => {
	document.body.innerHTML = '';
});

// The guard listens on `window` in the app. Here it is installed on a fresh
// target per test and fed the events that reach the document, so one test's
// guard never sees another's.
function guard() {
	installDropGuard(page);
	const forward = event => {
		const copy = new Event(event.type, { cancelable: true });
		copy.dataTransfer = event.dataTransfer;
		Object.defineProperty(copy, 'target', { value: event.target });
		if (event.defaultPrevented) copy.preventDefault();
		page.dispatchEvent(copy);
		if (copy.defaultPrevented) event.preventDefault();
	};
	document.addEventListener('dragover', forward);
	document.addEventListener('drop', forward);
	return () => {
		document.removeEventListener('dragover', forward);
		document.removeEventListener('drop', forward);
	};
}

describe('a file dragged outside every dropzone', () => {
	it('is refused while it hovers, so the cursor shows it cannot land', () => {
		const stop  = guard();
		const event = drag('dragover', document.getElementById('text'));
		stop();

		expect(event.defaultPrevented).toBe(true);
		expect(event.dataTransfer.dropEffect).toBe('none');
	});

	it('does not open in the browser when dropped', () => {
		const stop  = guard();
		const event = drag('drop', document.getElementById('text'));
		stop();

		expect(event.defaultPrevented).toBe(true);
	});
});

describe('drops the guard leaves alone', () => {
	it('a drop a dropzone already took keeps its own drop effect', () => {
		const stop = guard();
		const zone = document.getElementById('dropzone');
		zone.addEventListener('dragover', event => {
			event.preventDefault();
			event.dataTransfer.dropEffect = 'copy';
		});
		const event = drag('dragover', zone);
		stop();

		expect(event.dataTransfer.dropEffect).toBe('copy');
	});

	it('text dragged into a field', () => {
		const stop  = guard();
		const over  = drag('dragover', document.getElementById('text'), ['text/plain']);
		const drop  = drag('drop', document.getElementById('text'), ['text/plain']);
		stop();

		expect(over.defaultPrevented).toBe(false);
		expect(drop.defaultPrevented).toBe(false);
	});

	it('a file dropped on a plain file picker, which takes drops natively', () => {
		const stop  = guard();
		const over  = drag('dragover', document.getElementById('picker'));
		const drop  = drag('drop', document.getElementById('picker'));
		stop();

		expect(over.defaultPrevented).toBe(false);
		expect(drop.defaultPrevented).toBe(false);
	});
});

describe('installing', () => {
	it('twice on the same target listens once', () => {
		const target = new EventTarget();
		let calls = 0;
		const add = target.addEventListener.bind(target);
		target.addEventListener = (...args) => { calls++; add(...args); };

		installDropGuard(target);
		installDropGuard(target);

		expect(calls).toBe(2); // dragover + drop, once each
	});
});

describe('a page with Total CMS forms', () => {
	it('has the guard as soon as the form manager starts', () => {
		new TotalFormManager();

		const event = drag('dragover', document.getElementById('text'));

		expect(event.defaultPrevented).toBe(true);
	});
});
