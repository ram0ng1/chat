import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';

import type Channel from '../../common/models/Channel';
import { ownAlert } from '../../common/utils/ownAlert';
import chatState from '../state/chat';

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
export function lifecycleButtons(channel: Channel, options: LifecycleButtonsOptions): { actions: Mithril.Children[]; remove: Mithril.Children } {
  const { pending, disabled, onAction, deleteClassName } = options;
  const archived = channel.isArchived();
  const actions: Mithril.Children[] = [];

  if (channel.canClose() && !archived) {
    const closed = channel.status() === 'closed';

    actions.push(
      <Button
        className="Button"
        icon={closed ? 'fas fa-lock-open' : 'fas fa-lock'}
        loading={pending === 'status'}
        disabled={disabled}
        onclick={() => onAction('status')}
      >
        {app.translator.trans(closed ? 'ramon-chat.forum.info.reopen_channel' : 'ramon-chat.forum.info.close_channel')}
      </Button>
    );
  }

  if (channel.canArchive() && !archived) {
    actions.push(
      <Button className="Button" icon="fas fa-box-archive" loading={pending === 'archive'} disabled={disabled} onclick={() => onAction('archive')}>
        {app.translator.trans('ramon-chat.forum.info.archive_channel')}
      </Button>
    );
  }

  if (archived && channel.canUnarchive()) {
    actions.push(
      <Button className="Button" icon="fas fa-box-open" loading={pending === 'unarchive'} disabled={disabled} onclick={() => onAction('unarchive')}>
        {app.translator.trans('ramon-chat.forum.info.unarchive_channel')}
      </Button>
    );
  }

  const remove = channel.canDelete() ? (
    <Button
      className={`Button ${deleteClassName}`}
      icon="fas fa-trash"
      loading={pending === 'delete'}
      disabled={disabled}
      onclick={() => onAction('delete')}
    >
      {app.translator.trans('ramon-chat.forum.info.delete_channel')}
    </Button>
  ) : null;

  return { actions, remove };
}

/**
 * Executa fechar/reabrir, arquivar ou desarquivar e aplica a resposta ao store.
 * Fechar ou reabrir alterna a partir do status atual.
 */
export async function changeChannelState(channel: Channel, action: Exclude<LifecycleAction, 'delete'>): Promise<void> {
  const attributes = action === 'status' ? { status: channel.status() === 'closed' ? 'open' : 'closed' } : {};

  const payload = await app.request<any>({
    method: 'POST',
    url: `${app.forum.attribute('apiUrl')}/chat-channels/${channel.id()}/${action}`,
    body: { data: { attributes } },
    ...ownAlert,
  });

  if (payload?.data) app.store.pushPayload(payload);
}

/**
 * Exclui o canal e o tira da sidebar. O canal ativo não pode ficar apontando para
 * um registro excluído.
 */
export async function deleteChannel(channel: Channel): Promise<void> {
  await channel.delete({}, ownAlert);

  chatState.channels = chatState.channels.filter((c) => c.id() !== channel.id());

  if (chatState.activeChannelId === Number(channel.id())) {
    chatState.setActiveChannel(null);
  }
}
