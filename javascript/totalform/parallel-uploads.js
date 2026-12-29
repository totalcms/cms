//-----------------------------------------------
// How many files an upload field sends at the same time.
//
// Image, file, gallery, depot and depot drop fields all read the same
// `parallelUploads` field setting. Set it to 1 to send one file at a time.
// Anything that is not a whole number of 1 or more gives the default.
//-----------------------------------------------
export const DEFAULT_PARALLEL_UPLOADS = 3;

export function parallelUploads(settings = {}) {
	const raw   = settings?.parallelUploads;
	const value = typeof raw === "string" && raw.trim() !== "" ? Number(raw) : raw;

	return Number.isInteger(value) && value >= 1 ? value : DEFAULT_PARALLEL_UPLOADS;
}
