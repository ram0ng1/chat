import { describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { clampMessageLength, isPresetLength, LENGTH_STEPS, MAX_LENGTH, MIN_LENGTH } from '../src/forum/utils/messageLength.ts';

describe('clampMessageLength', () => {
  test('vazio ou inválido segue o fórum (null)', () => {
    for (const raw of ['', '   ', '0', '-50', 'abc', 'NaN', 'Infinity']) {
      assert.equal(clampMessageLength(raw), null, JSON.stringify(raw));
    }
  });

  test('valor dentro do intervalo passa, arredondado', () => {
    assert.equal(clampMessageLength('2500'), 2500);
    assert.equal(clampMessageLength(' 1234.6 '), 1235);
  });

  test('fora do intervalo é limitado como na API', () => {
    assert.equal(clampMessageLength('5'), MIN_LENGTH);
    assert.equal(clampMessageLength('999999'), MAX_LENGTH);
  });
});

describe('isPresetLength', () => {
  test('reconhece só as opções prontas', () => {
    for (const chars of LENGTH_STEPS) assert.equal(isPresetLength(chars), true);

    assert.equal(isPresetLength(2500), false);
    assert.equal(isPresetLength(0), false);
  });

  test('toda opção pronta está dentro dos limites da API', () => {
    for (const chars of LENGTH_STEPS) {
      assert.ok(chars >= MIN_LENGTH && chars <= MAX_LENGTH, String(chars));
    }
  });
});
