import app from 'flarum/forum/app';
import username from 'flarum/common/helpers/username';
import type User from 'flarum/common/models/User';

import type Channel from '../../common/models/Channel';
import type { OwnershipTransferState } from '../../common/models/Channel';
import { ownAlert } from '../../common/utils/ownAlert';
import chatState from './chat';
import TransferCodeModal from '../components/TransferCodeModal';
import { rankRequest } from '../components/ChannelRanksTab';
import { loadAddMembersModal } from '../utils/lazy';
import { acceptTransfer, cancelTransfer, declineTransfer, startTransfer } from '../utils/transfers';
import { invitationErrorText } from '../utils/invitations';
import { displayedRank } from '../utils/ranks';

/**
 * Dados e ações da aba de membros do ChannelInfoModal. Fica fora do componente da
 * aba para sobreviver à troca de abas: voltar à aba não relê a lista.
 */
export default class ChannelMembersState {
  members: User[] = [];

  /**
   * Moderadores do canal, da última leitura da lista ou promoção. Guardado aqui:
   * as outras leituras do canal vêm sem membros e devolvem isto vazio.
   */
  moderatorIds: number[] = [];

  /** Convites sem resposta. Só quem gerencia recebe. */
  invited: User[] = [];

  /**
   * Transferência de dono pendente, como o servidor a mostra a este leitor: a do
   * dono ou a oferecida a ele. Lida junto com os membros, como `moderatorIds`.
   */
  transfer: OwnershipTransferState | null = null;

  loading = false;
  private loaded = false;

  /** Ação em andamento; desabilita os controles da aba. */
  working = false;

  /** Para de ouvir pushes de membros; definido depois da primeira leitura. */
  private stopListening: (() => void) | null = null;

  constructor(readonly channel: Channel) {}

  /** Lê membros, moderadores, convites e transferência, uma vez. */
  async load(): Promise<void> {
    if (this.loaded || this.loading) return;

    this.loading = true;

    // Daqui em diante, um push de membros relê a lista com o modal aberto.
    this.stopListening ??= chatState.onMembershipChange((channelId) => {
      if (channelId !== Number(this.channel.id())) return;

      this.reload();
    });

    try {
      // Busca com relações: a cópia da sidebar vem sem participantes. Os convites
      // pendentes só vêm para quem gerencia.
      const channel = (await app.store.find('chat-channels', String(this.channel.id()), {
        include: 'participants,invitedUsers',
      })) as unknown as Channel;

      this.adopt(channel);
      this.invited = (channel.invitedUsers() || []).filter(Boolean) as User[];
    } catch {
      this.members = [];
      this.invited = [];
      this.transfer = null;
    } finally {
      this.loading = false;
      this.loaded = true;
      m.redraw();
    }
  }

  reload(): void {
    this.loaded = false;
    void this.load();
  }

  /** Para de ouvir pushes. Chamado quando o modal fecha. */
  dispose(): void {
    this.stopListening?.();
    this.stopListening = null;
  }

  /**
   * Redesenha a aba a partir do canal devolvido. Os endpoints de transferência
   * incluem participantes, então tudo vem dessa resposta.
   */
  adopt(channel: Channel | null): void {
    if (!channel) {
      this.reload();

      return;
    }

    this.members = (channel.participants() || []).filter(Boolean) as User[];
    this.moderatorIds = (channel.moderatorIds() ?? []).map(Number);
    this.transfer = channel.ownershipTransfer() ?? null;
  }

  isOwner(user: User): boolean {
    const creatorId = this.channel.creatorId();

    return creatorId != null && Number(creatorId) === Number(user.id());
  }

  isModerator(user: User): boolean {
    return this.moderatorIds.some((id) => Number(id) === Number(user.id()));
  }

  /** Rank exibido do membro, do `rankBook` do canal. */
  rankOf(user: User) {
    const book = this.channel.rankBook?.();

    return book && Array.isArray(book.ranks) ? displayedRank(book, Number(user.id())) : null;
  }

  /** Nome do membro pelo id, da lista ou do store. */
  userName(id: number): string {
    const user = this.members.find((member) => Number(member.id()) === Number(id)) ?? (app.store.getById('users', String(id)) as User | undefined);

    return user ? user.displayName() : (app.translator.trans('ramon-chat.forum.notifications.someone', {}, true) as string);
  }

  /**
   * Abre o seletor de pessoas empilhado sobre o modal. É a única forma de entrar
   * num canal privado, que não aparece na busca nem aceita entrada direta.
   */
  openAddMembers(): void {
    app.modal.show(
      loadAddMembersModal,
      {
        channel: this.channel,
        // O seletor mostra membros e convidados marcados, não selecionáveis.
        members: this.members,
        invited: this.invited,
        onAdded: (users: User[]) => this.onInvited(users),
      },
      true
    );
  }

  /**
   * Adiciona o resultado do seletor aos convites pendentes. Ninguém vira membro
   * antes de aceitar, então a contagem não muda.
   */
  onInvited(users: User[]): void {
    const known = new Set([...this.members.map((member) => member.id()), ...this.invited.map((user) => user.id())]);
    const fresh = users.filter((user) => !known.has(user.id()));

    if (fresh.length === 0) return;

    this.invited = [...this.invited, ...fresh];

    m.redraw();
  }

  /** Retira um convite, com confirmação: a notificação do convidado some junto. */
  async cancelInvite(user: User): Promise<void> {
    if (!confirm(app.translator.trans('ramon-chat.forum.info.cancel_invite_confirm', { username: username(user) }, true))) return;

    await this.run(async () => {
      await this.post('/invites/cancel', { userId: Number(user.id()) });

      this.invited = this.invited.filter((entry) => entry.id() !== user.id());

      app.alerts.show({ type: 'success' }, app.translator.trans('ramon-chat.forum.info.invite_cancelled', { username: username(user) }));
    });
  }

  /**
   * Remove alguém do canal, com confirmação: de canal privado a pessoa não volta
   * sozinha.
   */
  async remove(user: User): Promise<void> {
    if (!confirm(app.translator.trans('ramon-chat.forum.info.remove_member_confirm', { username: username(user) }, true))) return;

    await this.run(async () => {
      await this.post('/members/remove', { userId: Number(user.id()) });

      this.members = this.members.filter((member) => member.id() !== user.id());

      // Acompanha o decremento do servidor até o próximo fetch.
      this.channel.pushAttributes({
        userCount: Math.max(0, (this.channel.userCount() ?? 1) - 1),
      });

      app.alerts.show({ type: 'success' }, app.translator.trans('ramon-chat.forum.info.member_removed', { username: username(user) }));
    });
  }

  /**
   * Dá ou tira o papel de moderador. A resposta traz o canal com participantes, o
   * que atualiza `moderatorIds`.
   */
  async setModerator(user: User, moderator: boolean): Promise<void> {
    if (this.working) return;

    await this.run(async () => {
      const payload = await this.post(moderator ? '/moderators' : '/moderators/remove', { userId: Number(user.id()) });
      const ids = payload?.data?.attributes?.moderatorIds;

      if (Array.isArray(ids)) this.moderatorIds = ids.map(Number);

      app.alerts.show(
        { type: 'success' },
        app.translator.trans(moderator ? 'ramon-chat.forum.info.moderator_promoted' : 'ramon-chat.forum.info.moderator_demoted', {
          username: username(user),
        })
      );
    });
  }

  async assignRanks(user: User, rankIds: number[]): Promise<void> {
    if (this.working) return;

    this.working = true;
    m.redraw();

    try {
      await rankRequest(this.channel.id() as string, '/assign', { userId: Number(user.id()), rankIds });
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, invitationErrorText(e, 'ramon-chat.forum.ranks.save_failed'));
    } finally {
      this.working = false;
      m.redraw();
    }
  }

  /**
   * Primeiro passo da transferência: após confirmar, o servidor manda o código por
   * e-mail ao dono e o diálogo do código abre por cima.
   */
  async startTransfer(user: User): Promise<void> {
    if (this.working) return;

    const confirmed = confirm(
      app.translator.trans('ramon-chat.forum.info.transfer_confirm_start', { channel: this.channel.displayName(), username: username(user) }, true)
    );

    if (!confirmed) return;

    await this.runTransfer(async () => {
      this.adopt(await startTransfer(this.channel.id() as string, Number(user.id())));
      this.openCodeModal(user.displayName());
    }, false);
  }

  openCodeModal(recipientName: string): void {
    app.modal.show(
      TransferCodeModal,
      {
        channel: this.channel,
        recipientName,
        onConfirmed: (channel: Channel | null) => this.adopt(channel),
      },
      true
    );
  }

  async cancelTransfer(): Promise<void> {
    if (this.working) return;

    await this.runTransfer(async () => {
      this.adopt(await cancelTransfer(this.channel.id() as string));

      app.alerts.show({ type: 'success' }, app.translator.trans('ramon-chat.forum.info.transfer_cancelled'));
    });
  }

  async answerTransfer(accept: boolean): Promise<void> {
    if (this.working) return;

    await this.runTransfer(async () => {
      const id = this.channel.id() as string;

      this.adopt(await (accept ? acceptTransfer(id) : declineTransfer(id)));

      app.alerts.show(
        { type: 'success' },
        app.translator.trans(accept ? 'ramon-chat.forum.info.transfer_accepted' : 'ramon-chat.forum.info.transfer_declined')
      );
    });
  }

  /** POST numa sub-rota do canal; a resposta vai para o store. */
  private async post(path: string, attributes: Record<string, unknown>): Promise<any> {
    const payload = await app.request<any>({
      method: 'POST',
      url: `${app.forum.attribute('apiUrl')}/chat-channels/${this.channel.id()}${path}`,
      body: { data: { attributes } },
      ...ownAlert,
    });

    if (payload?.data) app.store.pushPayload(payload);

    return payload;
  }

  /** Roda uma ação de membro com `working` ligado e o alerta de erro padrão. */
  private async run(action: () => Promise<void>): Promise<void> {
    this.working = true;
    m.redraw();

    try {
      await action();
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, e?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.forum.info.save_failed'));
    } finally {
      this.working = false;
      m.redraw();
    }
  }

  /**
   * Como {@link run}, com o erro de transferência. Uma falha relê a lista, porque
   * a outra parte pode ter respondido antes; menos ao iniciar, quando nada mudou.
   */
  private async runTransfer(action: () => Promise<void>, reloadOnError = true): Promise<void> {
    this.working = true;
    m.redraw();

    try {
      await action();
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, invitationErrorText(e, 'ramon-chat.forum.info.transfer_failed'));

      if (reloadOnError) this.reload();
    } finally {
      this.working = false;
      m.redraw();
    }
  }
}
