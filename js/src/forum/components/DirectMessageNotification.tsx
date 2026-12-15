import app from 'flarum/forum/app';
import Notification from 'flarum/forum/components/Notification';
import type Mithril from 'mithril';

import { channelIdOf, fromName, openChannelFromNotification } from './ModeratorPromotedNotification';

/**
 * "X mandou mensagem para você." Sem o texto: o sino e o toast ficam à vista de
 * quem estiver perto da tela.
 */
export default class DirectMessageNotification extends Notification {
  icon(): string {
    return 'fas fa-paper-plane';
  }

  href(): string {
    const channelId = channelIdOf(this);

    return channelId ? app.route('chat.channel', { id: channelId }) : app.route('chat.index');
  }

  content(): Mithril.Children {
    return app.translator.trans('ramon-chat.forum.notifications.direct_message', { username: fromName(this) });
  }

  excerpt(): Mithril.Children {
    return null;
  }

  onclick(e: MouseEvent): void {
    openChannelFromNotification(this, e);
  }
}
