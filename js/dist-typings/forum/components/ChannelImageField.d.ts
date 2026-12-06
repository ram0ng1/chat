import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
import type Channel from '../../common/models/Channel';
/**
 * Imagem do canal no lugar do emoji. Na edição o upload é imediato; na criação o
 * arquivo fica pendente até o canal existir ({@link attachTo}).
 */
export declare class ChannelImageDraft {
    private readonly channel;
    /** Upload ou remoção em andamento. */
    uploading: boolean;
    /** Arquivo escolhido ao criar, guardado até o canal existir. */
    private pending;
    /**
     * URL de `URL.createObjectURL` da prévia de {@link pending}. Precisa ser
     * revogada, senão o blob vive até o documento fechar.
     */
    private pendingUrl;
    /** Sem canal, cria; com canal, edita. */
    constructor(channel: Channel | undefined);
    /** Imagem do canal: pendente na criação, salva na edição. */
    url(): string | null;
    hasPending(): boolean;
    /** Envia o arquivo direto se o canal existe; senão guarda como pendente. */
    choose(e: Event): void;
    /** Remove a imagem: DELETE se salva, descarte local se pendente. */
    remove(): void;
    /** Descarta o arquivo pendente e libera a object URL. */
    discard(): void;
    /**
     * Envia a imagem pendente ao canal recém-criado. Uma falha aqui não desfaz o
     * canal; o usuário é avisado e pode enviar pelas configurações.
     */
    attachTo(channel: Channel): Promise<void>;
    /** Apaga a imagem salva do canal em edição. */
    clearSaved(): Promise<void>;
    private upload;
}
export interface ChannelImageFieldAttrs extends ComponentAttrs {
    draft: ChannelImageDraft;
}
/** Prévia, botões de enviar/remover e ajuda. O label vem do campo de ícone do form. */
export default class ChannelImageField extends Component<ChannelImageFieldAttrs> {
    view(): Mithril.Children;
}
