import { test } from 'node:test';
import assert from 'node:assert/strict';
import { POS_GAP, posicionEntre, posicionParaIndice } from '../../app/web/assets/js/nucleo/posiciones.js';

test('posicionEntre', () => {
  assert.equal(POS_GAP, 65536);
  assert.equal(posicionEntre(null, null), 65536);
  assert.equal(posicionEntre(null, 65536), 32768);
  assert.equal(posicionEntre(65536, null), 131072);
  assert.equal(posicionEntre(1, 2), 1.5);
});

test('posicionParaIndice', () => {
  assert.equal(posicionParaIndice([65536, 131072], 1), 98304);
  assert.equal(posicionParaIndice([65536, 131072], 0), 32768);
  assert.equal(posicionParaIndice([65536, 131072], 2), 196608);
  assert.equal(posicionParaIndice([], 0), 65536);
});
