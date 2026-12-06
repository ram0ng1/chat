import Modal from 'flarum/common/components/Modal';
import type { IInternalModalAttrs } from 'flarum/common/components/Modal';
import type Mithril from 'mithril';
import type Channel from '../../common/models/Channel';
import { type LifecycleAction } from '../utils/channelLifecycle';
import { type SendKey } from '../utils/shortcuts';
export interface ChannelInfoModalAttrs extends IInternalModalAttrs {
    channel: Channel;
}
/**
 * Detalhes do canal: notificações, membros e ações de moderação.
 *
 * O ChannelFormModal edita o canal em si e exige permissão de edição; este é o
 * que qualquer membro vê, com cada ação liberada pela flag de permissão dela.
 * A aba de membros fica em ChannelMembersTab, e a de ranks em ChannelRanksTab.
 */
export default class ChannelInfoModal extends Modal<ChannelInfoModalAttrs> {
    private tab;
    /** Dados da aba de membros, guardados aqui para sobreviver à troca de abas. */
    private members;
    /** Gravação em andamento na aba de configurações; desabilita os controles. */
    private working;
    /**
     * Ação imediata em andamento, ou null. `working` desabilita todos os controles;
     * isto decide qual botão mostra o spinner.
     */
    private pending;
    oninit(vnode: Mithril.Vnode<ChannelInfoModalAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<ChannelInfoModalAttrs, this>): void;
    className(): string;
    title(): Mithril.Children;
    content(): Mithril.Children;
    protected tabButton(tab: 'settings' | 'members' | 'ranks', key: string): Mithril.Children;
    protected settings(): Mithril.Children;
    /**
     * Comportamento do composer do membro. A tecla de envio vale para todos os
     * canais, não só este; o texto de ajuda deixa isso claro.
     */
    protected composerSection(): Mithril.Children;
    /** Descrição do nível de notificação selecionado. */
    protected notificationLevelHelp(channel: Channel): string;
    /**
     * Ações que mudam o canal para todos; cada uma só aparece se o servidor permitir.
     */
    protected moderation(): Mithril.Children;
    /**
     * Executa uma mudança de estado imediata e fecha o modal. `pending` diz qual
     * botão mostra o spinner; `working` bloqueia os demais controles.
     */
    protected runLifecycle(action: LifecycleAction): Promise<void>;
    protected saveNotifications(level: number | null, muted: boolean | null): Promise<void>;
    /**
     * Grava a tecla de envio no usuário, de forma otimista: o composer lê a
     * preferência a cada tecla.
     *
     * O rollback manual é necessário: `savePreferences` altera o objeto antes do
     * `Model.save`, então o snapshot do core já contém o valor novo.
     */
    protected saveSendKey(value: SendKey): Promise<void>;
}
