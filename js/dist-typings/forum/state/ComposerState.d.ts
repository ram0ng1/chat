import type Message from '../../common/models/Message';
import type Upload from '../../common/models/Upload';
/**
 * Estado dos composers: rascunhos, mensagem sendo respondida ou editada e anexos
 * ainda não enviados. Tudo por escopo (`channelId` ou `channelId:threadId`),
 * porque o canal e um tópico aberto desenham dois composers ao mesmo tempo.
 *
 * Separado do ChatState para o envio, a paginação e o realtime não dividirem o
 * mesmo arquivo com o que é só do campo de texto. O ChatState continua expondo os
 * mesmos métodos e delega para cá.
 */
export default class ComposerState {
    /** Rascunhos do composer, por `channelId` ou `channelId:threadId`. */
    readonly drafts: Record<string, string>;
    /**
     * Se os rascunhos já foram buscados na sessão. O composer os grava ao mudar, então
     * a cópia em memória é a mais nova; buscar de novo poderia sobrescrevê-la.
     */
    private draftsLoaded;
    private draftsRequest;
    private draftTimer;
    /** Mensagem sendo respondida ou editada, por escopo. */
    private replyTargets;
    private editTargets;
    /**
     * Escopos cujo próximo envio deve abrir um tópico novo. Responder e ramificar
     * preparam igual (ambos põem um alvo em `replyTargets`), então isto os distingue.
     */
    private branchTargets;
    /**
     * Anexos preparados e ainda não enviados, por escopo, para um anexo de uma DM não
     * sair na próxima mensagem de outro canal.
     */
    private pendingUploadsByKey;
    key(channelId: number, threadId?: number | null): string;
    pendingUploadsFor(channelId: number, threadId?: number | null): Upload[];
    addPendingUpload(channelId: number, threadId: number | null, upload: Upload): void;
    removePendingUpload(channelId: number, threadId: number | null, id: number): void;
    /** Os anexos já foram com a mensagem enviada. */
    clearPendingUploads(channelId: number, threadId?: number | null): void;
    replyingTo(channelId: number, threadId?: number | null): Message | null;
    editing(channelId: number, threadId?: number | null): Message | null;
    /** Se a resposta preparada começou como ramificação, não como resposta. */
    branchingFrom(channelId: number, threadId?: number | null): boolean;
    /**
     * Responder e editar se excluem dentro de um escopo. `branch` indica que veio de
     * "responder em tópico"; só o composer lê, para decidir se o envio abre um tópico
     * (ver ChatComposer.submit()).
     */
    setReplyingTo(channelId: number, message: Message | null, threadId?: number | null, branch?: boolean): void;
    setEditing(channelId: number, message: Message | null, threadId?: number | null): void;
    clearContext(channelId: number, threadId?: number | null): void;
    draft(channelId: number, threadId?: number | null): string;
    setDraft(channelId: number, content: string, threadId?: number | null): void;
    clearDraft(channelId: number, threadId?: number | null): void;
    /**
     * Com debounce para uma tecla não virar request. Rascunhos ficam no servidor para
     * seguir o usuário entre dispositivos, mas não valem uma gravação por caractere.
     */
    private persistDraft;
    /**
     * Restaura os rascunhos, no máximo uma vez por sessão. Rebuscar a cada visita
     * competia com uma gravação ainda não concluída e podia trazer a revisão anterior.
     */
    loadDrafts(): Promise<void>;
    private fetchDrafts;
    /** Semeia os rascunhos com o documento do payload de boot. */
    hydrate(document: unknown): void;
    private applyDrafts;
}
