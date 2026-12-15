import Notification from 'flarum/forum/components/Notification';
import type Mithril from 'mithril';
/**
 * "X mandou mensagem para você." Sem o texto: o sino e o toast ficam à vista de
 * quem estiver perto da tela.
 */
export default class DirectMessageNotification extends Notification {
    icon(): string;
    href(): string;
    content(): Mithril.Children;
    excerpt(): Mithril.Children;
    onclick(e: MouseEvent): void;
}
