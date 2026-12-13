/** Se um request em segundo plano já recebeu 401 nesta página. */
export declare function sessionLost(): boolean;
/** Marca o fim da sessão. Idempotente; avisa no console uma vez só. */
export declare function markSessionLost(): void;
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
export declare function backgroundErrorHandler(error: {
    status?: number;
} | null | undefined): false | void;
/** Só para os testes. */
export declare function resetSessionLost(): void;
