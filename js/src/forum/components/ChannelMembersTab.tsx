import app from 'flarum/forum/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Avatar from 'flarum/common/components/Avatar';
import username from 'flarum/common/helpers/username';
import classList from 'flarum/common/utils/classList';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';

import type ChannelMembersState from '../state/ChannelMembersState';
import userLink from '../utils/userLink';
import { isOnline } from '../utils/presence';
import iconLabel from '../utils/iconLabel';
import { displayedRank, heldRankIds, rankName, rankNameAttrs, rankTag } from '../utils/ranks';
import { MembersSkeleton } from './Skeletons';

export interface ChannelMembersTabAttrs extends ComponentAttrs {
  state: ChannelMembersState;
}

/**
 * Aba de membros do ChannelInfoModal: lista com busca, papéis, ranks, convites
 * pendentes e transferência de dono. Os dados e as ações ficam em
 * {@link ChannelMembersState}, que o modal guarda entre as trocas de aba.
 */
export default class ChannelMembersTab extends Component<ChannelMembersTabAttrs> {
  /** Membro com os ranks abertos para edição, ou null. */
  private assigningUserId: string | null = null;
  private filter = '';

  view(): Mithril.Children {
    const state = this.attrs.state;
    const channel = state.channel;

    if (state.loading) {
      return <div className="ChatChannelInfo-section">{MembersSkeleton()}</div>;
    }

    const term = this.filter.trim().toLowerCase();
    const shown = term ? state.members.filter((user) => (user.displayName() + ' ' + user.username()).toLowerCase().includes(term)) : state.members;

    // Em canal para todos a lista mostra só quem administra, e não há quem adicionar.
    const forEveryone = channel.isForEveryone();

    return (
      <div className="ChatChannelInfo-section">
        <div className="ChatChannelInfo-memberHeader">
          <span className="ChatChannelInfo-memberCount">
            {forEveryone
              ? app.translator.trans('ramon-chat.forum.channel.everyone')
              : app.translator.trans('ramon-chat.forum.channel.members', {
                  count: state.members.length,
                })}
          </span>

          {/* Abre um seletor à parte: um campo de candidatos sobre o de busca de
              membros pareceria o mesmo controle. */}
          {channel.canManageMembers() && !forEveryone ? (
            <Button
              className="Button Button--primary Button--compact"
              icon="fas fa-user-plus"
              disabled={state.working}
              onclick={() => state.openAddMembers()}
            >
              {/* Título do diálogo; `info.add_member` é texto de campo de busca. */}
              {app.translator.trans('ramon-chat.forum.add_members.title')}
            </Button>
          ) : null}
        </div>

        {forEveryone ? <p className="helpText ChatChannelInfo-everyoneHelp">{app.translator.trans('ramon-chat.forum.info.everyone_help')}</p> : null}

        {/* Explica o papel para quem pode atribuí-lo. */}
        {channel.canManageModerators() ? (
          <p className="helpText ChatChannelInfo-moderatorHelp">{app.translator.trans('ramon-chat.forum.info.moderator_help')}</p>
        ) : null}

        {this.transferBanner()}

        <input
          className="FormControl ChatChannelInfo-filter"
          type="search"
          placeholder={app.translator.trans('ramon-chat.forum.info.member_search', {}, true)}
          value={this.filter}
          oninput={(e: Event) => {
            this.filter = (e.target as HTMLInputElement).value;
          }}
        />

        <div className="ChatChannelInfo-memberList">
          {/* Um item com key por membro, com os ranks dentro: lista com key não
              pode ter buracos. */}
          {shown.map((user) => (
            <div key={user.id()} className="ChatChannelInfo-memberItem">
              <div
                className={classList('ChatChannelInfo-member', {
                  'ChatChannelInfo-member--online': isOnline(user),
                })}
              >
                <Avatar user={user} className="Avatar" />
                <span {...rankNameAttrs(state.rankOf(user))}>{userLink(user)}</span>
                {this.memberBadge(user)}
                {this.rankControl(user)}
                {this.memberControls(user)}
              </div>

              {this.assigningUserId === user.id() ? this.rankPicker(user) : null}
            </div>
          ))}

          {shown.length === 0 ? <div className="ChatBrowse-empty">{app.translator.trans('ramon-chat.forum.info.no_members')}</div> : null}
        </div>

        {this.invitedList()}
      </div>
    );
  }

  /**
   * Convites pendentes, para quem gerencia. Ficam abaixo dos membros porque
   * convite não é participação; cada um pode ser retirado.
   */
  protected invitedList(): Mithril.Children {
    const state = this.attrs.state;

    if (!state.channel.canManageMembers() || state.invited.length === 0) {
      return null;
    }

    return (
      <div className="ChatChannelInfo-invited">
        <div className="ChatChannelInfo-memberHeader">
          <span className="ChatChannelInfo-memberCount">
            {app.translator.trans('ramon-chat.forum.info.invited_heading', {
              count: state.invited.length,
            })}
          </span>
        </div>

        <div className="ChatChannelInfo-memberList">
          {state.invited.map((user) => (
            <div key={user.id()} className="ChatChannelInfo-member ChatChannelInfo-member--invited">
              <Avatar user={user} className="Avatar" />
              <span>{userLink(user)}</span>
              <span className="ChatChannelInfo-member-badge">{app.translator.trans('ramon-chat.forum.info.invited_badge')}</span>
              <Button
                className="Button Button--icon Button--flat ChatChannelInfo-member-remove"
                icon="fas fa-user-xmark"
                disabled={state.working}
                {...iconLabel(app.translator.trans('ramon-chat.forum.info.cancel_invite', { username: username(user) }, true))}
                onclick={() => state.cancelInvite(user)}
              />
            </div>
          ))}
        </div>
      </div>
    );
  }

  /**
   * Rank do membro como nas linhas de autor: tag, ou nada se o rank só colore o
   * nome. Sem `rankBook` (conversa direta), usa os rótulos de papel.
   */
  protected memberBadge(user: User): Mithril.Children {
    const state = this.attrs.state;
    const book = state.channel.rankBook?.();

    if (book && Array.isArray(book.ranks)) {
      const rank = displayedRank(book, Number(user.id()));

      return rank?.showBadge ? rankTag(rank, 'ChatChannelInfo-memberRank') : null;
    }

    if (state.isOwner(user)) {
      return (
        <span className="ChatChannelInfo-member-badge ChatChannelInfo-member-badge--owner">
          {app.translator.trans('ramon-chat.forum.info.owner_badge')}
        </span>
      );
    }

    if (state.isModerator(user)) {
      return (
        <span className="ChatChannelInfo-member-badge ChatChannelInfo-member-badge--moderator">
          {app.translator.trans('ramon-chat.forum.info.moderator_badge')}
        </span>
      );
    }

    return null;
  }

  /**
   * Abre os ranks do membro para quem gerencia, inclusive os próprios: um
   * moderador do chat pode ter rank no canal de outra pessoa.
   */
  protected rankControl(user: User): Mithril.Children {
    const state = this.attrs.state;

    if (!state.channel.canManageRanks()) return null;

    const open = this.assigningUserId === user.id();

    return (
      <Button
        className={classList('Button Button--icon Button--flat ChatChannelInfo-member-ranks', { active: open })}
        icon="fas fa-tags"
        disabled={state.working}
        aria-expanded={open ? 'true' : 'false'}
        {...iconLabel(app.translator.trans('ramon-chat.forum.ranks.assign', { username: username(user) }, true))}
        onclick={() => {
          this.assigningUserId = open ? null : (user.id() as string);
        }}
      />
    );
  }

  /**
   * Checklist de ranks sob a linha do membro. Cada marcação grava o conjunto
   * inteiro; o servidor devolve o `rankBook`, que redesenha tudo junto.
   */
  protected rankPicker(user: User): Mithril.Children {
    const state = this.attrs.state;
    const book = state.channel.rankBook?.();
    const custom = book && Array.isArray(book.ranks) ? book.ranks.filter((rank) => rank.builtin === null) : [];
    const held = book ? heldRankIds(book, Number(user.id())) : [];

    return (
      <div
        className="ChatChannelInfo-rankPicker"
        role="group"
        aria-label={app.translator.trans('ramon-chat.forum.ranks.assign', { username: username(user) }, true)}
      >
        {custom.length === 0 ? (
          <span className="helpText">{app.translator.trans('ramon-chat.forum.ranks.assign_empty')}</span>
        ) : (
          custom.map((rank) => {
            const checked = held.includes(Number(rank.id));

            return (
              <label
                key={rank.key}
                className={classList('ChatChannelInfo-rankOption', {
                  'ChatChannelInfo-rankOption--checked': checked,
                })}
              >
                <input
                  type="checkbox"
                  checked={checked}
                  disabled={state.working}
                  onchange={() => state.assignRanks(user, checked ? held.filter((id) => id !== Number(rank.id)) : [...held, Number(rank.id)])}
                />
                {rank.showBadge ? rankTag(rank) : <span {...rankNameAttrs(rank)}>{rankName(rank)}</span>}
              </label>
            );
          })
        )}
      </div>
    );
  }

  /**
   * Promover, rebaixar, transferir e remover, só para quem o usuário pode afetar.
   * Nada para si mesmo: para isso existe "Sair do canal".
   */
  protected memberControls(user: User): Mithril.Children {
    const state = this.attrs.state;
    const channel = state.channel;

    if (user.id() === app.session.user?.id()) return null;

    const controls: Mithril.Children[] = [];

    if (channel.canManageModerators() && !state.isOwner(user)) {
      const moderator = state.isModerator(user);

      controls.push(
        <Button
          className="Button Button--icon Button--flat ChatChannelInfo-member-role"
          icon={moderator ? 'fas fa-user-slash' : 'fas fa-user-shield'}
          disabled={state.working}
          {...iconLabel(
            app.translator.trans(
              moderator ? 'ramon-chat.forum.info.demote_moderator' : 'ramon-chat.forum.info.promote_moderator',
              { username: username(user) },
              true
            )
          )}
          onclick={() => state.setModerator(user, !moderator)}
        />
      );
    }

    // Transferir o canal: para o dono e admins. O servidor decide se o membro pode
    // ser dono.
    if (channel.canTransferOwnership() && !state.isOwner(user)) {
      controls.push(
        <Button
          className="Button Button--icon Button--flat ChatChannelInfo-member-transfer"
          icon="fas fa-crown"
          disabled={state.working}
          {...iconLabel(app.translator.trans('ramon-chat.forum.info.transfer_ownership', { username: username(user) }, true))}
          onclick={() => state.startTransfer(user)}
        />
      );
    }

    if (channel.canManageMembers()) {
      controls.push(
        <Button
          className="Button Button--icon Button--flat ChatChannelInfo-member-remove"
          icon="fas fa-user-minus"
          disabled={state.working}
          {...iconLabel(app.translator.trans('ramon-chat.forum.info.remove_member', { username: username(user) }, true))}
          onclick={() => state.remove(user)}
        />
      );
    }

    return controls;
  }

  /**
   * Transferência pendente: o dono digita o código ou cancela; quem recebe aceita
   * ou recusa, como na notificação.
   */
  protected transferBanner(): Mithril.Children {
    const state = this.attrs.state;
    const transfer = state.transfer;

    if (!transfer) return null;

    let text: Mithril.Children;
    const actions: Mithril.Children[] = [];

    if (transfer.incoming) {
      text = app.translator.trans('ramon-chat.forum.info.transfer_incoming', {
        username: state.userName(transfer.fromUserId),
      });

      actions.push(
        <Button
          className="Button Button--primary Button--compact"
          icon="fas fa-check"
          disabled={state.working}
          onclick={() => state.answerTransfer(true)}
        >
          {app.translator.trans('ramon-chat.forum.notifications.invite_accept')}
        </Button>,
        <Button className="Button Button--compact" icon="fas fa-xmark" disabled={state.working} onclick={() => state.answerTransfer(false)}>
          {app.translator.trans('ramon-chat.forum.notifications.invite_decline')}
        </Button>
      );
    } else {
      const recipient = state.userName(transfer.toUserId);

      text = app.translator.trans(
        transfer.confirmed ? 'ramon-chat.forum.info.transfer_pending_answer' : 'ramon-chat.forum.info.transfer_pending_code',
        { username: recipient }
      );

      if (!transfer.confirmed && String(transfer.fromUserId) === String(app.session.user?.id())) {
        actions.push(
          <Button
            className="Button Button--primary Button--compact"
            icon="fas fa-key"
            disabled={state.working}
            onclick={() => state.openCodeModal(recipient)}
          >
            {app.translator.trans('ramon-chat.forum.info.transfer_enter_code')}
          </Button>
        );
      }

      actions.push(
        <Button className="Button Button--compact" icon="fas fa-xmark" disabled={state.working} onclick={() => state.cancelTransfer()}>
          {app.translator.trans('ramon-chat.forum.info.transfer_cancel')}
        </Button>
      );
    }

    return (
      <div className="ChatChannelInfo-transfer">
        <i className="fas fa-crown" aria-hidden="true" />
        <span className="ChatChannelInfo-transfer-text">{text}</span>
        <span className="ChatChannelInfo-transfer-actions">{actions}</span>
      </div>
    );
  }
}
