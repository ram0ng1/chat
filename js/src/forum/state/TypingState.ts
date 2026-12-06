import app from 'flarum/forum/app';

export interface TypingEntry {
  username: string;
  /** Epoch ms após o qual o indicador sai. */
  expiresAt: number;
  /**
   * Redesenho agendado para quando expira. `typistsIn()` só descarta entradas
   * vencidas quando chamado, e quem para de digitar não gera evento; sem o timer o
   * nome ficaria na tela.
   */
  timer: number;
}

/** Intervalo mínimo entre dois avisos de "digitando" enviados ao servidor. */
const ANNOUNCE_INTERVAL_MS = 3000;

/**
 * Indicadores de digitação: quem está digitando em cada canal (vindo do realtime)
 * e o aviso que este usuário manda ao digitar. Separado do ChatState, que continua
 * expondo os mesmos métodos e delega para cá.
 */
export default class TypingState {
  /** Indicadores de digitação, por id de canal e depois de usuário. */
  readonly entries: Record<number, Record<number, TypingEntry>> = {};

  private sentAt = 0;

  /** Quem está digitando no canal, sem as entradas vencidas. */
  typistsIn(channelId: number): string[] {
    const entries = this.entries[channelId];

    if (!entries) return [];

    const now = Date.now();
    const names: string[] = [];

    for (const [userId, entry] of Object.entries(entries)) {
      if (entry.expiresAt <= now) {
        window.clearTimeout(entry.timer);
        delete entries[Number(userId)];
        continue;
      }

      names.push(entry.username);
    }

    return names;
  }

  note(channelId: number, userId: number, username: string, typing: boolean, expiresIn = 6): void {
    if (!this.entries[channelId]) this.entries[channelId] = {};

    // O que vier a seguir substitui esta entrada, então o redesenho pendente fica
    // velho; senão cada tecla empilharia um timer.
    const previous = this.entries[channelId][userId];

    if (previous) window.clearTimeout(previous.timer);

    if (!typing) {
      delete this.entries[channelId][userId];

      return;
    }

    // Um pouco depois do prazo, para o redesenho ler uma entrada já vencida.
    const timer = window.setTimeout(() => m.redraw(), expiresIn * 1000 + 100);

    this.entries[channelId][userId] = {
      username,
      expiresAt: Date.now() + expiresIn * 1000,
      timer,
    };
  }

  /**
   * Remove quem digitava na hora: acabou de enviar. Esperar expirar deixaria
   * "X está digitando…" embaixo da mensagem de X.
   */
  clear(channelId: number, userId: number): void {
    this.note(channelId, userId, '', false);
  }

  /** Avisa que está digitando, no máximo a cada 3s; sem isso seria um request por tecla. */
  announce(channelId: number): void {
    const now = Date.now();

    if (now - this.sentAt < ANNOUNCE_INTERVAL_MS) return;

    this.sentAt = now;

    app
      .request({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/chat/typing`,
        body: { data: { attributes: { channelId, typing: true } } },
        // Fire-and-forget: um sinal recusado (canal fechado, leitor removido) não vale
        // alerta a cada tecla. O push do canal ou a próxima leitura resolvem.
        errorHandler: () => {},
      })
      .catch(() => {});
  }
}
