import type Mithril from 'mithril';
import type Channel from '../../common/models/Channel';
/** Mudança de estado imediata do canal. */
export type LifecycleAction = 'status' | 'archive' | 'unarchive' | 'delete';
export interface LifecycleButtonsOptions {
    /** Ação em andamento; o botão dela mostra o spinner. */
    pending: LifecycleAction | null;
    disabled: boolean;
    onAction: (action: LifecycleAction) => void;
    /** Classe do botão de excluir, que cada modal estiliza à parte. */
    deleteClassName: string;
}
/**
 * Botões de fechar/reabrir, arquivar, desarquivar e excluir, cada um só quando o
 * servidor permite. Usados pelo ChannelFormModal e pelo ChannelInfoModal, que
 * montam o layout em volta.
 *
 * Arquivado é lido do status, não de `archivedAt`, que pode sobrar após reabrir.
 */
export declare function lifecycleButtons(channel: Channel, options: LifecycleButtonsOptions): {
    actions: Mithril.Children[];
    remove: Mithril.Children;
};
/**
 * Executa fechar/reabrir, arquivar ou desarquivar e aplica a resposta ao store.
 * Fechar ou reabrir alterna a partir do status atual.
 */
export declare function changeChannelState(channel: Channel, action: Exclude<LifecycleAction, 'delete'>): Promise<void>;
/**
 * Exclui o canal e o tira da sidebar. O canal ativo não pode ficar apontando para
 * um registro excluído.
 */
export declare function deleteChannel(channel: Channel): Promise<void>;
