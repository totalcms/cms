import TotalField from './totalfield';

//-----------------------------------------------
// Total CMS Date Field
//-----------------------------------------------
export default class DateField extends TotalField {

    constructor(container, settings) {
        super(container, settings);

		// Set the value and do not mark as changed
        this.setValue(this.input.getAttribute('value'), false);

		// The server shows a time on the site's clock and puts the date as
		// it is stored beside it (DateField.php)
		this.keep(this.input.dataset.stored);

		// Optional dates carry a clear button (DateField.php); it shows only
		// while the container is not marked date-empty
		this.container.querySelector('.date-clear')?.addEventListener('click', () => {
			this.clearValue();
			this.input.focus();
		});
		this.input.addEventListener('input', () => this.markEmpty());
    }

	markEmpty() {
		this.container.classList.toggle('date-empty', this.input.value === '');
	}

	/**
	 * Remember the date as it is stored, to the second and with its offset.
	 * The input holds less (a day, or a minute with no offset), so sending
	 * its value back rewrote every date on every save: the seconds went, and
	 * a date stored with another offset moved by the difference. A date
	 * nobody changed is sent back as it was stored.
	 */
	keep(stored) {
		this.stored = stored || "";
		this.shown  = this.input.value;
	}

	getValue() {
		if (this.stored && this.input.value === this.shown) {
			return this.stored;
		}
		if (this.input.value) {
			return this.formatDate(this.input.value);
		}
		return "";
	}

	setValue(value = "", markAsChanged = true) {
		const given = value;
		if (value) {
			value = this.formatDate(value);
		}
		this.input.value = value;
		this.keep(given && given.length > value.length ? given : "");
		this.markEmpty();
		if (markAsChanged) this.changed();
	}

	formatDate(date) {
		if (date) {
			// Convert to ISO format and remove milliseconds
			date = date.slice(0, 16);
			if (this.type === 'date') {
				date = date.split('T')[0];
			}
		}
		return date;
	}

	clearValue() {
		this.input.value = "";
		this.markEmpty();
		this.changed();
	}

    schema() {
        return {
            "type"  : this.type,
            "field" : "date"
        };
    }
}
