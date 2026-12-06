import { describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { contrast, DARK_SURFACE, deriveRankColors, isHex, LIGHT_SURFACE } from '../src/forum/utils/rankPalette.ts';

/**
 * Saída de Ramon\Chat\Rank\RankPalette::derive() para as mesmas cores do
 * RankPaletteTest do PHP. O espelho em JS precisa dar exatamente o mesmo
 * resultado, senão a prévia do editor mostra uma cor e o servidor grava outra.
 */
const PHP_DERIVED: Record<string, { textColor: string; nameLight: string; nameDark: string }> = {
  '#ffffff': { textColor: '#16161a', nameLight: '#737373', nameDark: '#ffffff' },
  '#000000': { textColor: '#ffffff', nameLight: '#000000', nameDark: '#8c8c8c' },
  '#f1c40f': { textColor: '#16161a', nameLight: '#856c08', nameDark: '#f1c40f' },
  '#1e3799': { textColor: '#ffffff', nameLight: '#1e3799', nameDark: '#7887c2' },
  '#777777': { textColor: '#ffffff', nameLight: '#717171', nameDark: '#8b8b8b' },
  '#ff0000': { textColor: '#16161a', nameLight: '#e60000', nameDark: '#ff4040' },
  '#ffd1dc': { textColor: '#16161a', nameLight: '#80696e', nameDark: '#ffd1dc' },
  '#2c003e': { textColor: '#ffffff', nameLight: '#2c003e', nameDark: '#a08ca8' },
  '#5865f2': { textColor: '#ffffff', nameLight: '#5865f2', nameDark: '#7984f5' },
};

describe('rankPalette', () => {
  test('contraste segue os valores de referência do WCAG', () => {
    assert.ok(Math.abs(contrast('#000000', '#ffffff') - 21) < 0.01);
    assert.ok(Math.abs(contrast('#777777', '#777777') - 1) < 0.001);
    assert.ok(Math.abs(contrast('#777777', '#ffffff') - 4.48) < 0.01);
  });

  for (const [colour, expected] of Object.entries(PHP_DERIVED)) {
    test(`${colour} deriva as mesmas cores que o servidor`, () => {
      assert.deepEqual(deriveRankColors(colour), expected);
    });

    test(`${colour} fica legível nos dois temas`, () => {
      const derived = deriveRankColors(colour);

      assert.ok(contrast(derived.nameLight!, LIGHT_SURFACE) >= 4.5);
      assert.ok(contrast(derived.nameDark!, DARK_SURFACE) >= 4.5);
    });
  }

  test('maiúsculas dão o mesmo resultado', () => {
    assert.deepEqual(deriveRankColors('#1E3799'), PHP_DERIVED['#1e3799']);
  });

  test('sem cor válida não deriva nada', () => {
    const none = { textColor: null, nameLight: null, nameDark: null };

    assert.deepEqual(deriveRankColors(null), none);
    assert.deepEqual(deriveRankColors('red'), none);
    assert.deepEqual(deriveRankColors('#fff'), none);
  });

  test('isHex aceita só #rrggbb', () => {
    assert.equal(isHex('#a1B2c3'), true);
    assert.equal(isHex('a1b2c3'), false);
    assert.equal(isHex('#abc'), false);
    assert.equal(isHex(123), false);
  });
});
