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
/**
 * Indicadores de digitação: quem está digitando em cada canal (vindo do realtime)
 * e o aviso que este usuário manda ao digitar. Separado do ChatState, que continua
 * expondo os mesmos métodos e delega para cá.
 */
export default class TypingState {
    /** Indicadores de digitação, por id de canal e depois de usuário. */
    readonly entries: Record<number, Record<number, TypingEntry>>;
    private sentAt;
    /** Quem está digitando no canal, sem as entradas vencidas. */
    typistsIn(channelId: number): string[];
    note(channelId: number, userId: number, username: string, typing: boolean, expiresIn?: number): void;
    /**
     * Remove quem digitava na hora: acabou de enviar. Esperar expirar deixaria
     * "X está digitando…" embaixo da mensagem de X.
     */
    clear(channelId: number, userId: number): void;
    /** Avisa que está digitando, no máximo a cada 3s; sem isso seria um request por tecla. */
    announce(channelId: number): void;
}
