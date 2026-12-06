import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import type Mithril from 'mithril';
export interface MessageLengthFieldAttrs extends ComponentAttrs {
    /** String porque alimenta um <select>. "" segue o fórum. */
    value: Stream<string>;
    /** Se o campo numérico próprio aparece no lugar das opções. */
    custom: Stream<boolean>;
    disabled?: boolean;
}
/**
 * Tamanho máximo da mensagem: opções prontas mais "personalizado". A primeira
 * opção segue a configuração do fórum. O valor gravado sai de
 * {@link clampMessageLength}.
 */
export default class MessageLengthField extends Component<MessageLengthFieldAttrs> {
    view(): Mithril.Children;
    /** Frase sob o campo, sobre a opção selecionada. */
    protected help(forumDefault: number): Mithril.Children;
    /** Alterna entre opção pronta, padrão do fórum e campo próprio. */
    protected choose(picked: string): void;
}
