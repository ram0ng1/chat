import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';
import type ChannelMembersState from '../state/ChannelMembersState';
export interface ChannelMembersTabAttrs extends ComponentAttrs {
    state: ChannelMembersState;
}
/**
 * Aba de membros do ChannelInfoModal: lista com busca, papéis, ranks, convites
 * pendentes e transferência de dono. Os dados e as ações ficam em
 * {@link ChannelMembersState}, que o modal guarda entre as trocas de aba.
 */
export default class ChannelMembersTab extends Component<ChannelMembersTabAttrs> {
    /** Membro com os ranks abertos para edição, ou null. */
    private assigningUserId;
    private filter;
    view(): Mithril.Children;
    /**
     * Convites pendentes, para quem gerencia. Ficam abaixo dos membros porque
     * convite não é participação; cada um pode ser retirado.
     */
    protected invitedList(): Mithril.Children;
    /**
     * Rank do membro como nas linhas de autor: tag, ou nada se o rank só colore o
     * nome. Sem `rankBook` (conversa direta), usa os rótulos de papel.
     */
    protected memberBadge(user: User): Mithril.Children;
    /**
     * Abre os ranks do membro para quem gerencia, inclusive os próprios: um
     * moderador do chat pode ter rank no canal de outra pessoa.
     */
    protected rankControl(user: User): Mithril.Children;
    /**
     * Checklist de ranks sob a linha do membro. Cada marcação grava o conjunto
     * inteiro; o servidor devolve o `rankBook`, que redesenha tudo junto.
     */
    protected rankPicker(user: User): Mithril.Children;
    /**
     * Promover, rebaixar, transferir e remover, só para quem o usuário pode afetar.
     * Nada para si mesmo: para isso existe "Sair do canal".
     */
    protected memberControls(user: User): Mithril.Children;
    /**
     * Transferência pendente: o dono digita o código ou cancela; quem recebe aceita
     * ou recusa, como na notificação.
     */
    protected transferBanner(): Mithril.Children;
}
