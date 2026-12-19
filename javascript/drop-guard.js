//-----------------------------------------------
// Drop guard
//
// A file dropped on a page lands on whatever is under the cursor. A dropzone
// takes it; anything else leaves it to the browser, which opens the file in
// place of the page. On a form that means one near miss beside an image field
// throws away everything typed so far.
//
// The guard listens on the window, after every element has had its turn, and
// refuses file drops nothing claimed. A dropzone claims a drag by cancelling
// `dragover` (Dropzone, ProseMirror and CodeMirror all do), so theirs never
// reach the refusal. Only files are refused: dragging text into a field is
// the browser's own editing and stays as it is.
//-----------------------------------------------

const hasFiles = transfer => Array.from(transfer?.types ?? []).includes('Files');

// A plain file picker takes a dropped file without any script, so cancelling
// there would break it.
const onFilePicker = target => Boolean(target?.closest?.('input[type="file"]'));

function isStrayFile(event) {
	if (event.defaultPrevented) return false;
	if (!hasFiles(event.dataTransfer)) return false;
	return !onFilePicker(event.target);
}

function refuseHover(event) {
	if (!isStrayFile(event)) return;
	event.preventDefault();
	// "none" shows the not-allowed cursor and stops the drop from happening.
	event.dataTransfer.dropEffect = 'none';
}

// Second line: a browser that delivers the drop anyway still must not
// navigate to the file.
function refuseDrop(event) {
	if (!isStrayFile(event)) return;
	event.preventDefault();
}

/**
 * Refuse file drops that no dropzone took. Safe to call more than once.
 *
 * @param {EventTarget} target - the window; a parameter so tests can pass their own
 */
export function installDropGuard(target = window) {
	if (target.__tcmsDropGuard) return;
	target.__tcmsDropGuard = true;

	target.addEventListener('dragover', refuseHover);
	target.addEventListener('drop', refuseDrop);
}
