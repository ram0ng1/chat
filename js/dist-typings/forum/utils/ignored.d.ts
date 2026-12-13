/**
 * Integração com fof/ignore-users no cliente.
 *
 * A extensão serializa `ignored` em cada usuário: true quando o leitor ignora a
 * pessoa (e ela pode ser ignorada; staff com `notBeIgnored` volta false). Nos
 * posts, a FoF recolhe o conteúdo e deixa um botão para revelar; o chat faz o
 * mesmo com as mensagens. Sem a extensão o atributo não existe e nada muda.
 *
 * Tipos mínimos, sem importar os models, para este arquivo rodar nos testes do
 * Node sem o Flarum.
 */
interface UserLike {
    attribute<T>(name: string): T;
}
interface MessageLike {
    id(): string | undefined;
    isBot(): boolean;
    user(): UserLike | false | null | undefined;
}
/** Se o autor da mensagem é alguém que o leitor ignora. */
export declare function isFromIgnoredUser(message: MessageLike): boolean;
/** Se a mensagem deve aparecer recolhida: autor ignorado e ainda não revelada. */
export declare function isCollapsedAsIgnored(message: MessageLike): boolean;
/** Mostra a mensagem recolhida. Vale até recarregar a página, como nos posts. */
export declare function revealIgnored(message: MessageLike): void;
/** Só para os testes. */
export declare function resetRevealed(): void;
export {};
