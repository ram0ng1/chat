/**
 * Fim da sessão visto por um request que o chat faz sozinho (poll, reconciliação
 * do websocket, releitura de capacidades).
 *
 * A sessão pode acabar por baixo da página: expirou, ou a conta saiu em outra aba.
 * Daí em diante todo GET em /api/chat-messages volta 401, e cada um levantaria o
 * alerta de "permissão negada" do core e um trace no console. Nada aqui traz a
 * sessão de volta; a próxima ação do leitor pedirá login.
 *
 * Um estado só, compartilhado entre o poller (index.tsx) e o websocket
 * (realtime.ts). Antes cada um tinha o seu, e o websocket não tinha nenhum.
 */
let lost = false;

/** Se um request em segundo plano já recebeu 401 nesta página. */
export function sessionLost(): boolean {
  return lost;
}

/** Marca o fim da sessão. Idempotente; avisa no console uma vez só. */
export function markSessionLost(): void {
  if (lost) return;

  lost = true;
  console.warn('[ramon-chat] session ended; live updates stopped');
}

/**
 * Handler de erro dos requests em segundo plano. `.catch()` não basta:
 * `Application.requestErrorCatch` mostra o alerta antes de rejeitar, e este hook
 * é o único ponto de interceptação.
 *
 * - 401: a sessão acabou; marca e silencia.
 * - 403 e 404: o canal, tópico ou mensagem não é mais visível ao leitor, o que o
 *   websocket ou a próxima navegação resolve.
 * - O resto volta ao handler padrão (`false`), e um 500 ainda aparece.
 */
export function backgroundErrorHandler(error: { status?: number } | null | undefined): false | void {
  if (error?.status === 401) {
    markSessionLost();

    return;
  }

  if (error?.status === 403 || error?.status === 404) return;

  return false;
}

/** Só para os testes. */
export function resetSessionLost(): void {
  lost = false;
}
