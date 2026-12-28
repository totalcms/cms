import TotalField from './totalfield';

//-----------------------------------------------
// Total CMS Engagement Fields (like, rating, reviews, comments)
//
// Cards to read. The site keeps a rating from the approved reviews and a
// comment count from the approved comments, and the server ignores whatever
// a form sends for a server-only property. So the browser's half hands back
// the value the page was given and lets nothing put another in: not a form
// draft, not a calc, not clearValue().
//-----------------------------------------------
class EngagementField extends TotalField {

	// The hidden input holds the stored value as JSON; '' when there is none.
	getValue() {
		const raw = this.input.value;
		if (raw === '') return '';

		try {
			return JSON.parse(raw);
		} catch {
			return raw;
		}
	}

	setValue() {}

	// Nothing of it belongs in a form draft: the numbers are the server's.
	draftValue() {
		return undefined;
	}
}

export class RatingField extends EngagementField {}

export class CommentsField extends EngagementField {}
