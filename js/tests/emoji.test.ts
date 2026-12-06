import { before, describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { displayEmoji, isValidEmoji, looksLikeEmoji, resolveEmoji, searchEmoji } from '../src/forum/utils/emoji.ts';

/**
 * Testa a tabela embutida (COMMON). O mapa completo vem de um chunk do webpack que
 * não existe no Node: o carregamento falha e o módulo fica na tabela embutida,
 * que é justamente o comportamento quando o chunk não chega.
 */
describe('emoji', () => {
  before(() => {
    (globalThis as any).m = { redraw: () => {} };
  });

  test('looksLikeEmoji distingue emoji colado de shortcode digitado', () => {
    assert.equal(looksLikeEmoji('💬'), true);
    assert.equal(looksLikeEmoji(' ❤️ '), true);
    assert.equal(looksLikeEmoji('speech_balloon'), false);
    assert.equal(looksLikeEmoji(''), false);
    assert.equal(looksLikeEmoji('💬 um texto longo'), false);
  });

  test('resolveEmoji aceita shortcode com ou sem dois-pontos', () => {
    assert.equal(resolveEmoji(':heart:'), '❤️');
    assert.equal(resolveEmoji('heart'), '❤️');
    assert.equal(resolveEmoji(' :TADA: '), '🎉');
    assert.equal(resolveEmoji('+1'), '👍');
  });

  test('resolveEmoji devolve o emoji já pronto e null para o desconhecido', () => {
    assert.equal(resolveEmoji(' 🚀 '), '🚀');
    assert.equal(resolveEmoji('nao_existe_xyz'), null);
    assert.equal(resolveEmoji('::'), null);
    assert.equal(resolveEmoji(null), null);
  });

  test('displayEmoji cai no shortcode cru em vez de ficar em branco', () => {
    assert.equal(displayEmoji('fire'), '🔥');
    assert.equal(displayEmoji('nao_existe_xyz'), ':nao_existe_xyz:');
    assert.equal(displayEmoji(null, '#'), '#');
  });

  test('isValidEmoji: vazio é permitido, shortcode desconhecido não', () => {
    assert.equal(isValidEmoji(''), true);
    assert.equal(isValidEmoji(null), true);
    assert.equal(isValidEmoji('rocket'), true);
    assert.equal(isValidEmoji('nao_existe_xyz'), false);
  });

  test('searchEmoji põe o prefixo antes da substring e respeita o limite', () => {
    const names = searchEmoji('s').map((entry) => entry.name);

    // `smile` e `speech_balloon` começam com "s"; `eyes` só contém.
    assert.ok(names.indexOf('smile') < names.indexOf('eyes'));
    assert.ok(names.indexOf('speech_balloon') < names.indexOf('eyes'));
    assert.equal(searchEmoji('', 3).length, 3);
  });
});
