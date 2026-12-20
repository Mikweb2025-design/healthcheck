/* Node tests for the personal challenge (js/hc-challenge.js, js/hc-i18n-challenge.js): node tests/frontend/challenge.test.js */
'use strict';
const assert = require('assert');
global.self = global;
const i18n = require('../../js/hc-i18n.js'); require('../../js/hc-core.js');
const add = require('../../js/hc-i18n-challenge.js');
const C = require('../../js/hc-challenge.js');
const P = C._pure;
let n = 0, failed = 0;
function test(name, fn) { n++; try { fn(); } catch (e) { failed++; console.log('FAIL ' + name + '\n  ' + (e && e.message)); } }
const LANGS = ['en', 'de', 'it', 'es'];
test('i18n: same keys and placeholders in four languages', () => {
  const keys = Object.keys(add.en).sort();
  const ph = (s) => (s.match(/\{\w+\}/g) || []).sort().join();
  LANGS.forEach((l) => {
    assert.deepStrictEqual(Object.keys(add[l]).sort(), keys, l);
    keys.forEach((k) => { assert.ok(add[l][k] && add[l][k].trim(), l + ':' + k); assert.strictEqual(ph(add[l][k]), ph(add.en[k]), l + ' ' + k); });
    assert.strictEqual(i18n.dict[l]['ch.title'], add[l]['ch.title']);
  });
});
test('pure: day state and value text', () => {
  assert.strictEqual(P.dayState({ future: true, met: false }), 'future');
  assert.strictEqual(P.dayState({ future: false, met: true }), 'met');
  assert.strictEqual(P.dayState({ future: false, met: false }), 'open');
  assert.strictEqual(P.valText('steps', null), '–');
});
console.log((failed ? 'FAILED' : 'OK') + ': ' + n + ' tests, ' + failed + ' failed');
process.exit(failed ? 1 : 0);
