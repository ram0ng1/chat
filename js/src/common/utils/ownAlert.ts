/**
 * Opção de request para quando o `catch` já mostra o próprio alerta de erro.
 *
 * Sem `errorHandler`, o core mostra o alerta padrão e ainda rejeita a promise,
 * então o usuário via dois alertas para a mesma falha. Com um `errorHandler`
 * que não retorna `false`, o core não mostra nada e continua rejeitando, e o
 * alerta fica só a cargo do `catch`.
 */
export const ownAlert = {
  errorHandler: (): void => undefined,
};
