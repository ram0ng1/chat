import app from 'flarum/forum/app';

import type Message from '../../common/models/Message';
import type Upload from '../../common/models/Upload';

/** Pausa antes de gravar o rascunho no servidor; ver persistDraft(). */
const DRAFT_DEBOUNCE_MS = 1200;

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
  readonly drafts: Record<string, string> = {};

  /**
   * Se os rascunhos já foram buscados na sessão. O composer os grava ao mudar, então
   * a cópia em memória é a mais nova; buscar de novo poderia sobrescrevê-la.
   */
  private draftsLoaded = false;
  private draftsRequest: Promise<void> | null = null;
  private draftTimer: number | null = null;

  /** Mensagem sendo respondida ou editada, por escopo. */
  private replyTargets: Record<string, Message> = {};
  private editTargets: Record<string, Message> = {};

  /**
   * Escopos cujo próximo envio deve abrir um tópico novo. Responder e ramificar
   * preparam igual (ambos põem um alvo em `replyTargets`), então isto os distingue.
   */
  private branchTargets: Record<string, true> = {};

  /**
   * Anexos preparados e ainda não enviados, por escopo, para um anexo de uma DM não
   * sair na próxima mensagem de outro canal.
   */
  private pendingUploadsByKey: Record<string, Upload[]> = {};

  key(channelId: number, threadId: number | null = null): string {
    return threadId ? `${channelId}:${threadId}` : String(channelId);
  }

  // ── Anexos pendentes ──

  pendingUploadsFor(channelId: number, threadId: number | null = null): Upload[] {
    return this.pendingUploadsByKey[this.key(channelId, threadId)] ?? [];
  }

  addPendingUpload(channelId: number, threadId: number | null, upload: Upload): void {
    const key = this.key(channelId, threadId);

    this.pendingUploadsByKey[key] = [...(this.pendingUploadsByKey[key] ?? []), upload];
  }

  removePendingUpload(channelId: number, threadId: number | null, id: number): void {
    const key = this.key(channelId, threadId);

    this.pendingUploadsByKey[key] = (this.pendingUploadsByKey[key] ?? []).filter((u) => Number(u.id()) !== id);
  }

  /** Os anexos já foram com a mensagem enviada. */
  clearPendingUploads(channelId: number, threadId: number | null = null): void {
    delete this.pendingUploadsByKey[this.key(channelId, threadId)];
  }

  // ── Resposta / edição ──

  replyingTo(channelId: number, threadId: number | null = null): Message | null {
    return this.replyTargets[this.key(channelId, threadId)] ?? null;
  }

  editing(channelId: number, threadId: number | null = null): Message | null {
    return this.editTargets[this.key(channelId, threadId)] ?? null;
  }

  /** Se a resposta preparada começou como ramificação, não como resposta. */
  branchingFrom(channelId: number, threadId: number | null = null): boolean {
    return this.branchTargets[this.key(channelId, threadId)] === true;
  }

  /**
   * Responder e editar se excluem dentro de um escopo. `branch` indica que veio de
   * "responder em tópico"; só o composer lê, para decidir se o envio abre um tópico
   * (ver ChatComposer.submit()).
   */
  setReplyingTo(channelId: number, message: Message | null, threadId: number | null = null, branch = false): void {
    const key = this.key(channelId, threadId);

    delete this.editTargets[key];
    delete this.branchTargets[key];

    if (message) {
      this.replyTargets[key] = message;

      if (branch) this.branchTargets[key] = true;
    } else {
      delete this.replyTargets[key];
    }
  }

  setEditing(channelId: number, message: Message | null, threadId: number | null = null): void {
    const key = this.key(channelId, threadId);

    delete this.replyTargets[key];
    delete this.branchTargets[key];

    if (message) {
      this.editTargets[key] = message;
    } else {
      delete this.editTargets[key];
    }
  }

  clearContext(channelId: number, threadId: number | null = null): void {
    const key = this.key(channelId, threadId);

    delete this.replyTargets[key];
    delete this.editTargets[key];
    delete this.branchTargets[key];
  }

  // ── Rascunhos ──

  draft(channelId: number, threadId: number | null = null): string {
    return this.drafts[this.key(channelId, threadId)] ?? '';
  }

  setDraft(channelId: number, content: string, threadId: number | null = null): void {
    const key = this.key(channelId, threadId);

    if (content.trim() === '') {
      delete this.drafts[key];
    } else {
      this.drafts[key] = content;
    }

    this.persistDraft(channelId, threadId, content);
  }

  clearDraft(channelId: number, threadId: number | null = null): void {
    delete this.drafts[this.key(channelId, threadId)];
    this.persistDraft(channelId, threadId, '');
  }

  /**
   * Com debounce para uma tecla não virar request. Rascunhos ficam no servidor para
   * seguir o usuário entre dispositivos, mas não valem uma gravação por caractere.
   */
  private persistDraft(channelId: number, threadId: number | null, content: string): void {
    if (this.draftTimer !== null) window.clearTimeout(this.draftTimer);

    this.draftTimer = window.setTimeout(() => {
      app
        .request({
          method: 'POST',
          url: `${app.forum.attribute('apiUrl')}/chat-drafts`,
          body: { data: { attributes: { channelId, threadId, content } } },
        })
        .catch(() => {});
    }, DRAFT_DEBOUNCE_MS);
  }

  /**
   * Restaura os rascunhos, no máximo uma vez por sessão. Rebuscar a cada visita
   * competia com uma gravação ainda não concluída e podia trazer a revisão anterior.
   */
  async loadDrafts(): Promise<void> {
    // Rascunhos são da conta e o endpoint é autenticado. A trava fica aqui, não nos
    // três pontos de chamada: um visitante receberia 401 como alerta de erro.
    if (!app.session.user) return;

    if (this.draftsRequest) return this.draftsRequest;
    if (this.draftsLoaded) return;

    this.draftsRequest = this.fetchDrafts().finally(() => {
      this.draftsRequest = null;
    });

    return this.draftsRequest;
  }

  private async fetchDrafts(): Promise<void> {
    try {
      const payload = await app.request<{ data: unknown[] }>({
        method: 'GET',
        url: `${app.forum.attribute('apiUrl')}/chat-drafts`,
      });

      this.applyDrafts(payload.data);
      this.draftsLoaded = true;
    } catch {
      // Rascunho é conveniência e não pode travar a UI. Não marca como carregado, para a
      // próxima visita tentar de novo.
    }
  }

  /** Semeia os rascunhos com o documento do payload de boot. */
  hydrate(document: unknown): void {
    if (this.draftsLoaded) return;

    const rows = (document as { data?: unknown })?.data;

    if (!Array.isArray(rows)) return;

    this.applyDrafts(rows);
    this.draftsLoaded = true;
  }

  private applyDrafts(rows: unknown[] | undefined): void {
    for (const row of rows ?? []) {
      const { channelId, threadId, content } = (row as { attributes?: Record<string, any> } | null)?.attributes ?? {};

      if (channelId && content) {
        this.drafts[this.key(Number(channelId), threadId ? Number(threadId) : null)] = content;
      }
    }
  }
}
