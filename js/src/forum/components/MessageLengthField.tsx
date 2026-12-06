import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Stream from 'flarum/common/utils/Stream';
import withAttr from 'flarum/common/utils/withAttr';
import type Mithril from 'mithril';

import { forumMaxMessageLength } from '../utils/messageLimit';
import { clampMessageLength, LENGTH_STEPS, MAX_LENGTH, MIN_LENGTH } from '../utils/messageLength';

/** Marcador da opção "personalizado"; nunca é gravado. */
const CUSTOM_LENGTH = 'custom';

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
  view(): Mithril.Children {
    const forumDefault = forumMaxMessageLength();
    const value = this.attrs.value();
    const custom = this.attrs.custom();

    return (
      <div className="Form-group">
        <label>{app.translator.trans('ramon-chat.forum.new_channel.message_length')}</label>

        <select
          className="FormControl"
          value={custom ? CUSTOM_LENGTH : value}
          onchange={withAttr('value', (picked: string) => this.choose(picked))}
          disabled={this.attrs.disabled}
        >
          <option value="">{app.translator.trans('ramon-chat.forum.new_channel.message_length_inherit', { count: forumDefault }, true)}</option>

          {LENGTH_STEPS.map((chars) => (
            <option key={chars} value={String(chars)}>
              {app.translator.trans('ramon-chat.forum.new_channel.message_length_chars', { count: chars }, true)}
            </option>
          ))}

          <option value={CUSTOM_LENGTH}>{app.translator.trans('ramon-chat.forum.new_channel.message_length_custom', {}, true)}</option>
        </select>

        {custom ? (
          <input
            className="FormControl ChannelFormModal-customLength"
            type="number"
            min={MIN_LENGTH}
            max={MAX_LENGTH}
            step={100}
            // Sem `bidi` nem limite por tecla ("5" viraria "100" antes do "00"); o
            // limite é aplicado no envio, como no servidor.
            value={value}
            placeholder={String(forumDefault)}
            disabled={this.attrs.disabled}
            oninput={withAttr('value', this.attrs.value)}
            oncreate={(vnode: Mithril.VnodeDOM) => (vnode.dom as HTMLInputElement).focus()}
          />
        ) : null}

        <p className="helpText">{this.help(forumDefault)}</p>
      </div>
    );
  }

  /** Frase sob o campo, sobre a opção selecionada. */
  protected help(forumDefault: number): Mithril.Children {
    const raw = this.attrs.value().trim();

    if (raw === '') {
      return app.translator.trans(
        this.attrs.custom() ? 'ramon-chat.forum.new_channel.message_length_help_empty' : 'ramon-chat.forum.new_channel.message_length_help_inherit',
        { count: forumDefault }
      );
    }

    const chars = Number(raw);

    // Mostra o valor que será gravado após o limite, não o digitado.
    if (chars < MIN_LENGTH || chars > MAX_LENGTH) {
      return app.translator.trans('ramon-chat.forum.new_channel.message_length_help_clamped', {
        count: clampMessageLength(raw) ?? forumDefault,
      });
    }

    return app.translator.trans('ramon-chat.forum.new_channel.message_length_help_own', { count: chars });
  }

  /** Alterna entre opção pronta, padrão do fórum e campo próprio. */
  protected choose(picked: string): void {
    if (picked === CUSTOM_LENGTH) {
      this.attrs.custom(true);

      // Começa com a opção que estava visível, em vez de vazio.
      if (this.attrs.value() === '') {
        this.attrs.value(String(forumMaxMessageLength()));
      }

      return;
    }

    this.attrs.custom(false);
    this.attrs.value(picked);
  }
}
