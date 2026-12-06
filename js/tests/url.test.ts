import { before, describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { safeFileUrl } from '../src/forum/utils/url.ts';

describe('safeFileUrl', () => {
  before(() => {
    // Só a origem é lida; o resto do `window` não existe no Node.
    (globalThis as any).window = { location: { origin: 'https://forum.example' } };
  });

  test('aceita http(s) e caminho relativo à raiz', () => {
    assert.equal(safeFileUrl('https://cdn.example/a.png'), 'https://cdn.example/a.png');
    assert.equal(safeFileUrl('http://cdn.example/a.png'), 'http://cdn.example/a.png');
    assert.equal(safeFileUrl('/assets/chat/a.png'), '/assets/chat/a.png');
    assert.equal(safeFileUrl('  /assets/a.png  '), '/assets/a.png');
  });

  test('caminho relativo sem barra resolve contra a origem do fórum', () => {
    assert.equal(safeFileUrl('assets/a.png'), 'https://forum.example/assets/a.png');
  });

  test('recusa protocolos perigosos', () => {
    for (const raw of ['javascript:alert(1)', ' JavaScript:alert(1)', 'data:text/html,<script>', 'vbscript:x', 'file:///etc/passwd']) {
      assert.equal(safeFileUrl(raw), '', raw);
    }
  });

  test('URL relativa ao protocolo não pula a checagem: vira o https absoluto', () => {
    // Não entra no atalho de caminho relativo à raiz; resolvida contra a origem,
    // vale o mesmo que qualquer https. A allowlist é de protocolo, não de host.
    assert.equal(safeFileUrl('//cdn.example/a.png'), 'https://cdn.example/a.png');
  });

  test('vazio vira string vazia', () => {
    assert.equal(safeFileUrl(null), '');
    assert.equal(safeFileUrl(undefined), '');
    assert.equal(safeFileUrl('   '), '');
  });
});
