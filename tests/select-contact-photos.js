#!/usr/bin/env node
/*
 * Copyright (c) 2026 The Recognize contributors.
 * This file is licensed under the Affero General Public License version 3 or later. See the COPYING file.
 *
 * Picks one photo per identity of the IMDb-Face set to become the photo of a contact,
 * and moves it out of the dataset, so that the contact photos are pictures the face
 * clusters have never seen. Used by cluster-faces-test.yml together with
 * contact-linking-e2e.sh.
 *
 *   select-contact-photos.js <IMDb-Face.csv> <dataset dir> <output dir>
 *
 * <dataset dir> holds one directory per identity. The chosen photo of <Identity> ends up
 * as <output dir>/<Identity>.jpg. A good contact photo shows one face, and shows it large,
 * so the candidates are the JPEGs that carry exactly one annotation in the whole CSV, and
 * of those the one whose face covers the largest share of the picture wins. Identities
 * without such a photo get no contact. The choice only depends on the files on disk and
 * the CSV, so every run picks the same photos.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const readline = require('readline');

const COLUMN_NAME = 0;
const COLUMN_RECT = 3;
const COLUMN_DIMS = 4;
const COLUMN_URL = 5;

/** Filename without directory, query string or extension; the same matching as analyse-face-assignments.js. */
function stem(pathOrUrl) {
	const base = pathOrUrl.split('?')[0].split('#')[0].split('/').pop() ?? '';
	const dot = base.lastIndexOf('.');
	return (dot > 0 ? base.slice(0, dot) : base).toLowerCase();
}

async function main() {
	const [csvPath, datasetDir, outputDir] = process.argv.slice(2);
	if (!csvPath || !datasetDir || !outputDir) {
		console.error('Usage: select-contact-photos.js <IMDb-Face.csv> <dataset dir> <output dir>');
		process.exit(2);
	}

	// stem -> {identity, file} for every JPEG on disk
	const photos = new Map();
	const identities = fs.readdirSync(datasetDir, { withFileTypes: true })
		.filter(entry => entry.isDirectory())
		.map(entry => entry.name)
		.sort();
	for (const identity of identities) {
		for (const file of fs.readdirSync(path.join(datasetDir, identity)).sort()) {
			if (/\.jpe?g$/i.test(file)) {
				photos.set(stem(file), { identity, file });
			}
		}
	}

	// stem -> annotations of that photo, for the photos on disk only
	const annotations = new Map();
	const lines = readline.createInterface({ input: fs.createReadStream(csvPath), crlfDelay: Infinity });
	let header = true;
	for await (const line of lines) {
		if (header) {
			header = false;
			continue;
		}
		const row = line.split(',');
		if (row.length <= COLUMN_URL) {
			continue;
		}
		const key = stem(row[COLUMN_URL]);
		if (!photos.has(key)) {
			continue;
		}
		// rect is "x1 y1 x2 y2" in pixels, dims is "height width"
		const [x1, y1, x2, y2] = row[COLUMN_RECT].trim().split(/\s+/).map(Number);
		const [height, width] = row[COLUMN_DIMS].trim().split(/\s+/).map(Number);
		const share = ((x2 - x1) * (y2 - y1)) / (width * height);
		if (!annotations.has(key)) {
			annotations.set(key, []);
		}
		annotations.get(key).push({ identity: row[COLUMN_NAME], share });
	}

	// identity -> best candidate
	const best = new Map();
	for (const [key, photo] of photos) {
		const rows = annotations.get(key) ?? [];
		if (rows.length !== 1 || rows[0].identity !== photo.identity || !Number.isFinite(rows[0].share)) {
			continue;
		}
		const current = best.get(photo.identity);
		if (!current || rows[0].share > current.share || (rows[0].share === current.share && photo.file < current.file)) {
			best.set(photo.identity, { file: photo.file, share: rows[0].share });
		}
	}

	fs.mkdirSync(outputDir, { recursive: true });
	for (const identity of identities) {
		const choice = best.get(identity);
		if (!choice) {
			console.log(`${identity}: no photo with a single annotated face, no contact`);
			continue;
		}
		// rename fails across file systems, so copy and delete
		fs.copyFileSync(path.join(datasetDir, identity, choice.file), path.join(outputDir, identity + '.jpg'));
		fs.unlinkSync(path.join(datasetDir, identity, choice.file));
		console.log(`${identity}: ${choice.file} (face covers ${(choice.share * 100).toFixed(1)}% of the photo)`);
	}
	console.log(`Selected ${best.size} contact photos for ${identities.length} identities`);
}

main().catch(error => {
	console.error(error);
	process.exit(1);
});
