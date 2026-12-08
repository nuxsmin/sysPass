// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from 'node:assert/strict';
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import path from 'node:path';

const output = process.argv[2];
const groups = ['signed-out', 'administrator', 'restricted', 'public-links', 'password-reset', 'installer', 'totp'];
const viewport = { width: 1440, height: 900 };
const pngHeader = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);
const images = new Set();
const counts = {};

for (const group of groups) {
  const manifest = JSON.parse(readFileSync(path.join(output, `${group}.json`), 'utf8'));
  assert.deepEqual(manifest.viewport, viewport, `${group} dimensions`);
  assert.deepEqual(manifest.failed ?? [], [], `${group} failed captures`);
  assert.ok(Array.isArray(manifest.images) && manifest.images.length, `${group} images`);
  for (const image of manifest.images) {
    assert.match(image, /^(light|dark)\/(?:[A-Za-z0-9._-]+\/)*[A-Za-z0-9._-]+\.png$/);
    assert.ok(!image.split('/').some(part => part === '.' || part === '..'));
    assert.ok(!images.has(image), `Duplicate screenshot: ${image}`);
    images.add(image);
  }
  counts[group] = manifest.images.length;
}

for (const mode of ['light', 'dark']) {
  const files = readdirSync(path.join(output, mode), { recursive: true, withFileTypes: true })
    .filter(entry => entry.isFile())
    .map(entry => path.relative(output, path.join(entry.parentPath, entry.name)))
    .sort();
  assert.deepEqual(files, [...images].filter(file => file.startsWith(`${mode}/`)).sort());
  for (const file of files) {
    const png = readFileSync(path.join(output, file));
    assert.ok(png.subarray(0, 8).equals(pngHeader), `Invalid PNG: ${file}`);
    assert.equal(png.readUInt32BE(16), viewport.width, file);
    assert.equal(png.readUInt32BE(20), viewport.height, file);
    const paired = file.replace(/^(light|dark)\//, mode === 'light' ? 'dark/' : 'light/');
    assert.ok(images.has(paired), `Missing screenshot: ${paired}`);
    if (mode === 'light') {
      assert.ok(!png.equals(readFileSync(path.join(output, paired))), `Identical appearance pair: ${file}`);
    }
  }
}

writeFileSync(path.join(output, 'index.json'), JSON.stringify({
  viewport, screenshotCount: images.size, pairCount: images.size / 2, counts,
  images: [...images].sort(),
}, null, 2) + '\n');
console.log(`Verified ${images.size / 2} light/dark screenshot pairs at ${viewport.width}×${viewport.height}.`);
