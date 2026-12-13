import { afterEach, describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { isCollapsedAsIgnored, isFromIgnoredUser, resetRevealed, revealIgnored } from '../src/forum/utils/ignored.ts';

function message(id: string, user: Record<string, unknown> | null, bot = false) {
  return {
    id: () => id,
    isBot: () => bot,
    user: () => (user ? { attribute: <T>(name: string) => user[name] as T } : false),
  };
}

describe('mensagens de usuários ignorados (fof/ignore-users)', () => {
  afterEach(() => resetRevealed());

  test('só o atributo `ignored` true conta', () => {
    assert.equal(isFromIgnoredUser(message('1', { ignored: true })), true);
    assert.equal(isFromIgnoredUser(message('2', { ignored: false })), false);
    // Sem a extensão o atributo não existe.
    assert.equal(isFromIgnoredUser(message('3', {})), false);
  });

  test('sem autor ou mensagem do bot nunca recolhe', () => {
    assert.equal(isFromIgnoredUser(message('4', null)), false);
    assert.equal(isFromIgnoredUser(message('5', { ignored: true }, true)), false);
  });

  test('revelar mostra só aquela mensagem', () => {
    const a = message('10', { ignored: true });
    const b = message('11', { ignored: true });

    assert.equal(isCollapsedAsIgnored(a), true);

    revealIgnored(a);

    assert.equal(isCollapsedAsIgnored(a), false);
    assert.equal(isCollapsedAsIgnored(b), true);
  });
});
