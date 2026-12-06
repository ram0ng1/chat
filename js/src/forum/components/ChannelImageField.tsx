import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type Mithril from 'mithril';

import type Channel from '../../common/models/Channel';
import { ownAlert } from '../../common/utils/ownAlert';

/** Envia a imagem do canal; a rota precisa do id, então o canal já tem de existir. */
async function uploadChannelImage(channel: Channel, file: File): Promise<void> {
  const body = new FormData();
  body.append('image', file);

  const response = await app.request<any>({
    method: 'POST',
    url: `${app.forum.attribute('apiUrl')}/chat/channels/${channel.id()}/image`,
    // O serializer padrão transformaria o FormData em "[object FormData]".
    serialize: (raw: any) => raw,
    body,
    ...ownAlert,
  });

  channel.pushAttributes({ imageUrl: response?.data?.imageUrl ?? null });
}

/**
 * Imagem do canal no lugar do emoji. Na edição o upload é imediato; na criação o
 * arquivo fica pendente até o canal existir ({@link attachTo}).
 */
export class ChannelImageDraft {
  /** Upload ou remoção em andamento. */
  uploading = false;

  /** Arquivo escolhido ao criar, guardado até o canal existir. */
  private pending: File | null = null;

  /**
   * URL de `URL.createObjectURL` da prévia de {@link pending}. Precisa ser
   * revogada, senão o blob vive até o documento fechar.
   */
  private pendingUrl: string | null = null;

  /** Sem canal, cria; com canal, edita. */
  constructor(private readonly channel: Channel | undefined) {}

  /** Imagem do canal: pendente na criação, salva na edição. */
  url(): string | null {
    return this.channel ? this.channel.imageUrl() : this.pendingUrl;
  }

  hasPending(): boolean {
    return this.pending !== null;
  }

  /** Envia o arquivo direto se o canal existe; senão guarda como pendente. */
  choose(e: Event): void {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];

    if (this.channel) {
      void this.upload(input, file);
      return;
    }

    // Zera para escolher o mesmo arquivo de novo ainda disparar change.
    input.value = '';

    if (!file) return;

    this.discard();
    this.pending = file;
    this.pendingUrl = URL.createObjectURL(file);
    m.redraw();
  }

  /** Remove a imagem: DELETE se salva, descarte local se pendente. */
  remove(): void {
    if (this.channel) {
      void this.clearSaved();
      return;
    }

    this.discard();
    m.redraw();
  }

  /** Descarta o arquivo pendente e libera a object URL. */
  discard(): void {
    if (this.pendingUrl) URL.revokeObjectURL(this.pendingUrl);

    this.pending = null;
    this.pendingUrl = null;
  }

  /**
   * Envia a imagem pendente ao canal recém-criado. Uma falha aqui não desfaz o
   * canal; o usuário é avisado e pode enviar pelas configurações.
   */
  async attachTo(channel: Channel): Promise<void> {
    const file = this.pending;

    if (!file) return;

    try {
      await uploadChannelImage(channel, file);
    } catch (err: any) {
      app.alerts.show(
        { type: 'error' },
        err?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.forum.new_channel.image_failed_after_create')
      );
    } finally {
      this.discard();
    }
  }

  /** Apaga a imagem salva do canal em edição. */
  async clearSaved(): Promise<void> {
    const channel = this.channel;

    if (!channel) return;

    this.uploading = true;
    m.redraw();

    try {
      await app.request({
        method: 'DELETE',
        url: `${app.forum.attribute('apiUrl')}/chat/channels/${channel.id()}/image`,
        ...ownAlert,
      });

      channel.pushAttributes({ imageUrl: null });
    } catch {
      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.forum.new_channel.image_failed'));
    } finally {
      this.uploading = false;
      m.redraw();
    }
  }

  private async upload(input: HTMLInputElement, file: File | undefined): Promise<void> {
    const channel = this.channel;

    if (!file || !channel) return;

    this.uploading = true;
    m.redraw();

    try {
      await uploadChannelImage(channel, file);
    } catch (err: any) {
      app.alerts.show({ type: 'error' }, err?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.forum.new_channel.image_failed'));
    } finally {
      this.uploading = false;
      // Zera para escolher o mesmo arquivo de novo ainda disparar change.
      input.value = '';
      m.redraw();
    }
  }
}

export interface ChannelImageFieldAttrs extends ComponentAttrs {
  draft: ChannelImageDraft;
}

/** Prévia, botões de enviar/remover e ajuda. O label vem do campo de ícone do form. */
export default class ChannelImageField extends Component<ChannelImageFieldAttrs> {
  view(): Mithril.Children {
    const draft = this.attrs.draft;
    const url = draft.url();

    return (
      <div className="ChatChannelForm-image">
        <div className="ChatChannelForm-imageRow">
          <div className="ChatChannelForm-imagePreview">{url ? <img src={url} alt="" /> : <i className="fas fa-hashtag" aria-hidden="true" />}</div>

          {draft.uploading ? (
            <LoadingIndicator display="inline" size="small" />
          ) : (
            <>
              <label className="Button">
                {app.translator.trans('ramon-chat.forum.new_channel.image_upload')}
                <input type="file" accept="image/*" style={{ display: 'none' }} onchange={(e: Event) => draft.choose(e)} />
              </label>

              {url ? (
                <Button className="Button" onclick={() => draft.remove()}>
                  {app.translator.trans('ramon-chat.forum.new_channel.image_remove')}
                </Button>
              ) : null}
            </>
          )}
        </div>

        <div className="helpText">{app.translator.trans('ramon-chat.forum.new_channel.image_help')}</div>
      </div>
    );
  }
}
