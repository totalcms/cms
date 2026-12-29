import { vi } from 'vite-plus/test';

//-----------------------------------------------
// `parallelUploads` is a field setting: how many files an upload field sends
// at the same time. It was a fixed 3 in all three Dropzone setups. A site
// that wants its gallery to upload one image at a time sets it to 1.
//-----------------------------------------------

const captured = vi.hoisted(() => []);

vi.mock('@deltablot/dropzone', () => {
	class FakeDropzone {
		constructor(element, options) {
			captured.push(options);
			this.element = element;
			this.options = options;
		}
		on() {}
	}
	FakeDropzone.createElement = () => document.createElement('div');
	return { default: FakeDropzone };
});

const { parallelUploads, DEFAULT_PARALLEL_UPLOADS } = await import('../../javascript/totalform/parallel-uploads.js');
const Droplet      = (await import('../../javascript/totalform/droplet.js')).default;
const DropletArray = (await import('../../javascript/totalform/droplet-array.js')).default;
const DepotDroplet = (await import('../../javascript/totalform/droplet-depot.js')).default;
const DepotDrop    = (await import('../../javascript/totalform/depot-drop.js')).default;

// Markup each droplet variant expects inside its field container. The field's
// settings reach the droplet through data-settings, as the form builder
// writes them.
function container({ fileTemplate = false, settings = null } = {}) {
	const el = document.createElement('div');
	if (settings) el.dataset.settings = JSON.stringify(settings);
	el.innerHTML = `
		<div class="total-preview"></div>
		<template${fileTemplate ? ' class="file-template"' : ''}><div class="dz-preview"></div></template>
	`;
	document.body.appendChild(el);
	return el;
}

function depotDrop(settings) {
	const el = container({ fileTemplate: true });
	const field = Object.create(DepotDrop.prototype);
	field.container = el;
	field.settings = settings;
	field.property = 'files';
	field.preview = el.querySelector('.total-preview');
	field.previewTemplate = el.querySelector('template').innerHTML;
	field.form = { api: {} };
	field.apiUploadUrl = () => '/api/depot/demo';
	field.setupDropzone();
}

function lastOptions() {
	return captured[captured.length - 1];
}

beforeEach(() => {
	captured.length = 0;
	document.body.innerHTML = '';
});

describe('parallelUploads()', () => {
	test('defaults to 3', () => {
		expect(DEFAULT_PARALLEL_UPLOADS).toBe(3);
		expect(parallelUploads({})).toBe(3);
		expect(parallelUploads()).toBe(3);
		expect(parallelUploads(null)).toBe(3);
	});

	test('takes a whole number of 1 or more', () => {
		expect(parallelUploads({ parallelUploads: 1 })).toBe(1);
		expect(parallelUploads({ parallelUploads: 8 })).toBe(8);
	});

	test('takes a number written as a string', () => {
		expect(parallelUploads({ parallelUploads: '1' })).toBe(1);
		expect(parallelUploads({ parallelUploads: ' 5 ' })).toBe(5);
	});

	test.each([
		['zero', 0],
		['a negative number', -2],
		['a fraction', 1.5],
		['true', true],
		['false', false],
		['null', null],
		['an empty string', ''],
		['a blank string', '  '],
		['a word', 'one'],
		['a list', [2]],
		['NaN', Number.NaN],
		['Infinity', Number.POSITIVE_INFINITY],
	])('gives the default for %s', (_name, value) => {
		expect(parallelUploads({ parallelUploads: value })).toBe(3);
	});
});

describe('Droplet (image and file fields)', () => {
	test('uploads 3 files at a time by default', () => {
		new Droplet({ container: container() }, {});

		expect(lastOptions().parallelUploads).toBe(3);
	});

	test('reads parallelUploads from the field settings', () => {
		new Droplet({ container: container({ settings: { parallelUploads: 1 } }) }, {});

		expect(lastOptions().parallelUploads).toBe(1);
	});

	test('falls back to the default for a value it cannot use', () => {
		new Droplet({ container: container({ settings: { parallelUploads: 0 } }) }, {});

		expect(lastOptions().parallelUploads).toBe(3);
	});
});

describe('DropletArray (gallery fields)', () => {
	test('uploads 3 images at a time by default', () => {
		new DropletArray({ container: container() }, {});

		expect(lastOptions().parallelUploads).toBe(3);
	});

	test('uploads one image at a time when the field sets parallelUploads to 1', () => {
		new DropletArray({ container: container({ settings: { parallelUploads: 1 } }) }, {});

		expect(lastOptions().parallelUploads).toBe(1);
	});
});

describe('DepotDroplet (depot fields)', () => {
	test('uploads 3 files at a time by default', () => {
		new DepotDroplet({ container: container({ fileTemplate: true }) }, {});

		expect(lastOptions().parallelUploads).toBe(3);
	});

	test('reads parallelUploads from the field settings', () => {
		new DepotDroplet({ container: container({ fileTemplate: true, settings: { parallelUploads: 2 } }) }, {});

		expect(lastOptions().parallelUploads).toBe(2);
	});
});

describe('DepotDropField (depot drop fields)', () => {
	test('uploads 3 files at a time by default', () => {
		depotDrop({});

		expect(lastOptions().parallelUploads).toBe(3);
	});

	test('reads parallelUploads from the field settings', () => {
		depotDrop({ parallelUploads: 1 });

		expect(lastOptions().parallelUploads).toBe(1);
	});
});
