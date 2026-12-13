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

/** Ids das mensagens que o leitor escolheu revelar nesta página. */
const revealed = new Set<string>();

/** Se o autor da mensagem é alguém que o leitor ignora. */
export function isFromIgnoredUser(message: MessageLike): boolean {
  if (message.isBot()) return false;

  const user = message.user();

  if (!user) return false;

  return user.attribute<boolean | undefined>('ignored') === true;
}

/** Se a mensagem deve aparecer recolhida: autor ignorado e ainda não revelada. */
export function isCollapsedAsIgnored(message: MessageLike): boolean {
  if (!isFromIgnoredUser(message)) return false;

  const id = message.id();

  return !(id && revealed.has(id));
}

/** Mostra a mensagem recolhida. Vale até recarregar a página, como nos posts. */
export function revealIgnored(message: MessageLike): void {
  const id = message.id();

  if (id) revealed.add(id);
}

/** Só para os testes. */
export function resetRevealed(): void {
  revealed.clear();
}
