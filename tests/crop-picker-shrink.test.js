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
console.log('PASS crop-picker shrink plan (13 checks)');
