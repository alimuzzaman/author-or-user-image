/* The crop picker plans a smaller copy only for photos the server would refuse. */
'use strict';
const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const module_ = { exports: {} };
vm.runInNewContext(fs.readFileSync(__dirname + '/../assets/js/crop-picker.js', 'utf8'), {
  window: {}, document: { addEventListener: () => {} }, module: module_, URL,
});
const { shrinkPlan } = module_.exports;
assert.equal(typeof shrinkPlan, 'function', 'shrinkPlan is exported for tests');
const limits = { maxDimension: 4096, maxBytes: 8 * 1024 * 1024 };
const plan = (...args) => JSON.parse(JSON.stringify(shrinkPlan(...args)));

assert.deepEqual(plan(4096, 4096, 8 * 1024 * 1024, limits), [], 'a photo exactly at both limits is left alone');
assert.deepEqual(plan(800, 600, 200000, limits), [], 'a small photo is left alone');
assert.deepEqual(plan(4097, 100, 1000, limits), [{ width: 2048, height: 50 }, { width: 1024, height: 25 }], 'one pixel too wide is shrunk');
assert.deepEqual(plan(3000, 6000, 1000, limits), [{ width: 1024, height: 2048 }, { width: 512, height: 1024 }], 'a tall photo keeps its proportions');
assert.deepEqual(plan(4000, 3000, 9 * 1024 * 1024, limits), [{ width: 2048, height: 1536 }, { width: 1024, height: 768 }], 'a photo that is only too heavy is shrunk');
assert.deepEqual(plan(1500, 1000, 9 * 1024 * 1024, limits), [{ width: 1500, height: 1000 }, { width: 1024, height: 683 }], 'a heavy photo under 2048 pixels is first re-encoded at its own size');
assert.deepEqual(plan(900, 900, 9 * 1024 * 1024, limits), [{ width: 900, height: 900 }], 'a heavy photo under 1024 pixels has one candidate and is never enlarged');
assert.deepEqual(plan(10000, 2, 1000, limits), [{ width: 2048, height: 1 }, { width: 1024, height: 1 }], 'no side drops below one pixel');
assert.deepEqual(plan(6000, 4000, 3 * 1024 * 1024, { maxDimension: 4096, maxBytes: 2 * 1024 * 1024 }), [{ width: 2048, height: 1365 }, { width: 1024, height: 683 }], 'a lower site upload limit is used');
assert.deepEqual(plan(6000, 4000, 1000, { maxDimension: 0, maxBytes: 0 }), [], 'without limits from the server nothing is changed');
assert.deepEqual(plan(0, 0, 1000, limits), [], 'an image that did not decode is left alone');
assert.deepEqual(plan(NaN, 100, 1000, limits), [], 'a missing width is left alone');
assert.deepEqual(plan(6000, 4000, 1000, undefined), [], 'missing limits are tolerated');

const { knownStill } = module_.exports;
const chunk = (type, length) => [(length >>> 24) & 255, (length >>> 16) & 255, (length >>> 8) & 255, length & 255, ...Buffer.from(type), ...new Array(length).fill(0), 0, 0, 0, 0];
const signature = [137, 80, 78, 71, 13, 10, 26, 10];
const png = (...chunks) => Uint8Array.from([...signature, ...chunks.flat()]);
assert.equal(knownStill(png(chunk('IHDR', 13), chunk('IDAT', 4), chunk('IEND', 0)), 'image/png'), true, 'a still PNG is known to be still');
assert.equal(knownStill(png(chunk('IHDR', 13), chunk('acTL', 8), chunk('IDAT', 4)), 'image/png'), false, 'an acTL chunk before the image data marks an animated PNG');
assert.equal(knownStill(png(chunk('IHDR', 13), chunk('iCCP', 300), chunk('acTL', 8), chunk('IDAT', 4)), 'image/png'), false, 'chunks before acTL are skipped by their length');
assert.equal(knownStill(png(chunk('IHDR', 13), chunk('IDAT', 4), chunk('acTL', 8)), 'image/png'), true, 'acTL after the image data does not count');
assert.equal(knownStill(png(chunk('IHDR', 13)), 'image/png'), false, 'a header that ends before the image data is not known to be still');
assert.equal(knownStill(png(chunk('IHDR', 13), chunk('iCCP', 2000000).slice(0, 5000)), 'image/png'), false, 'a large chunk that hides what follows leaves the answer open, so the file is not shrunk');
assert.equal(knownStill(new Uint8Array(0), 'image/png'), false, 'no bytes are not known to be still');
const webp = (first, flags) => Uint8Array.from([...Buffer.from('RIFF'), 0, 0, 0, 0, ...Buffer.from('WEBP'), ...Buffer.from(first), 10, 0, 0, 0, flags, 0, 0, 0]);
assert.equal(knownStill(webp('VP8 ', 0), 'image/webp'), true, 'a simple lossy WebP is still');
assert.equal(knownStill(webp('VP8L', 0), 'image/webp'), true, 'a simple lossless WebP is still');
assert.equal(knownStill(webp('VP8X', 16), 'image/webp'), true, 'an extended WebP without the animation flag is still');
assert.equal(knownStill(webp('VP8X', 2), 'image/webp'), false, 'an extended WebP with the animation flag is not shrunk');
assert.equal(knownStill(webp('ANIM', 0), 'image/webp'), false, 'an unknown first chunk leaves the answer open');
assert.equal(knownStill(Uint8Array.from(Buffer.from('RIFF')), 'image/webp'), false, 'a cut-off WebP is not known to be still');
assert.equal(knownStill(new Uint8Array(0), 'image/jpeg'), true, 'a JPEG has one frame');
assert.equal(knownStill(webp('VP8 ', 0), 'image/gif'), false, 'another type is never shrunk');
console.log('PASS crop-picker shrink plan (28 checks)');
