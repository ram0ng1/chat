import { afterEach, before, describe, test } from 'node:test';
import assert from 'node:assert/strict';

import { backgroundErrorHandler, markSessionLost, resetSessionLost, sessionLost } from '../src/forum/utils/session.ts';

describe('backgroundErrorHandler', () => {
  before(() => {
    // O aviso do console não interessa aqui.
    console.warn = () => {};
  });

  afterEach(() => resetSessionLost());

  test('401 marca a sessão como encerrada e silencia o alerta', () => {
    assert.equal(sessionLost(), false);
    assert.equal(backgroundErrorHandler({ status: 401 }), undefined);
    assert.equal(sessionLost(), true);
  });

  test('403 e 404 são silenciados sem encerrar a sessão', () => {
    assert.equal(backgroundErrorHandler({ status: 403 }), undefined);
    assert.equal(backgroundErrorHandler({ status: 404 }), undefined);
    assert.equal(sessionLost(), false);
  });

  test('o resto volta ao handler padrão do core', () => {
    assert.equal(backgroundErrorHandler({ status: 500 }), false);
    assert.equal(backgroundErrorHandler({ status: 422 }), false);
    assert.equal(backgroundErrorHandler(undefined), false);
    assert.equal(sessionLost(), false);
  });

  test('markSessionLost é idempotente e avisa uma vez só', () => {
    let warnings = 0;
    console.warn = () => {
      warnings++;
    };

    markSessionLost();
    markSessionLost();
    backgroundErrorHandler({ status: 401 });

    assert.equal(sessionLost(), true);
    assert.equal(warnings, 1);
  });
});
