import type User from 'flarum/common/models/User';
import type Channel from '../../common/models/Channel';
import type { OwnershipTransferState } from '../../common/models/Channel';
/**
 * Dados e ações da aba de membros do ChannelInfoModal. Fica fora do componente da
 * aba para sobreviver à troca de abas: voltar à aba não relê a lista.
 */
export default class ChannelMembersState {
    readonly channel: Channel;
    members: User[];
    /**
     * Moderadores do canal, da última leitura da lista ou promoção. Guardado aqui:
     * as outras leituras do canal vêm sem membros e devolvem isto vazio.
     */
    moderatorIds: number[];
    /** Convites sem resposta. Só quem gerencia recebe. */
    invited: User[];
    /**
     * Transferência de dono pendente, como o servidor a mostra a este leitor: a do
     * dono ou a oferecida a ele. Lida junto com os membros, como `moderatorIds`.
     */
    transfer: OwnershipTransferState | null;
    loading: boolean;
    private loaded;
    /** Ação em andamento; desabilita os controles da aba. */
    working: boolean;
    /** Para de ouvir pushes de membros; definido depois da primeira leitura. */
    private stopListening;
    constructor(channel: Channel);
    /** Lê membros, moderadores, convites e transferência, uma vez. */
    load(): Promise<void>;
    reload(): void;
    /** Para de ouvir pushes. Chamado quando o modal fecha. */
    dispose(): void;
    /**
     * Redesenha a aba a partir do canal devolvido. Os endpoints de transferência
     * incluem participantes, então tudo vem dessa resposta.
     */
    adopt(channel: Channel | null): void;
    isOwner(user: User): boolean;
    isModerator(user: User): boolean;
    /** Rank exibido do membro, do `rankBook` do canal. */
    rankOf(user: User): import("../../common/models/Channel").RankEntry | null;
    /** Nome do membro pelo id, da lista ou do store. */
    userName(id: number): string;
    /**
     * Abre o seletor de pessoas empilhado sobre o modal. É a única forma de entrar
     * num canal privado, que não aparece na busca nem aceita entrada direta.
     */
    openAddMembers(): void;
    /**
     * Adiciona o resultado do seletor aos convites pendentes. Ninguém vira membro
     * antes de aceitar, então a contagem não muda.
     */
    onInvited(users: User[]): void;
    /** Retira um convite, com confirmação: a notificação do convidado some junto. */
    cancelInvite(user: User): Promise<void>;
    /**
     * Remove alguém do canal, com confirmação: de canal privado a pessoa não volta
     * sozinha.
     */
    remove(user: User): Promise<void>;
    /**
     * Dá ou tira o papel de moderador. A resposta traz o canal com participantes, o
     * que atualiza `moderatorIds`.
     */
    setModerator(user: User, moderator: boolean): Promise<void>;
    assignRanks(user: User, rankIds: number[]): Promise<void>;
    /**
     * Primeiro passo da transferência: após confirmar, o servidor manda o código por
     * e-mail ao dono e o diálogo do código abre por cima.
     */
    startTransfer(user: User): Promise<void>;
    openCodeModal(recipientName: string): void;
    cancelTransfer(): Promise<void>;
    answerTransfer(accept: boolean): Promise<void>;
    /** POST numa sub-rota do canal; a resposta vai para o store. */
    private post;
    /** Roda uma ação de membro com `working` ligado e o alerta de erro padrão. */
    private run;
    /**
     * Como {@link run}, com o erro de transferência. Uma falha relê a lista, porque
     * a outra parte pode ter respondido antes; menos ao iniciar, quando nada mudou.
     */
    private runTransfer;
}
