import app from 'flarum/forum/app';
import FormModal from 'flarum/common/components/FormModal';
import type { IFormModalAttrs } from 'flarum/common/components/FormModal';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import username from 'flarum/common/helpers/username';
import classList from 'flarum/common/utils/classList';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';

import type Channel from '../../common/models/Channel';
import { ownAlert } from '../../common/utils/ownAlert';
import { isOnline } from '../utils/presence';

/** Limite por chamada; espelha ChannelResource::addMembers. */
const MAX_PER_REQUEST = 50;

/** Quantas pessoas recentes sugerir antes da digitação. */
const SUGGESTIONS = 8;

/** O que o seletor de pessoas precisa, com ou sem canal. */
export interface UserPickerAttrs extends IFormModalAttrs {
  /** Já no canal: aparecem, mas não são selecionáveis. */
  members?: User[];
  /** Convite pendente: aparecem, mas não são selecionáveis. */
  invited?: User[];
}

export interface AddMembersModalAttrs extends UserPickerAttrs {
  channel: Channel;
  members: User[];
  invited: User[];
  /** Recebe as pessoas enviadas ao servidor para convite. */
  onAdded: (users: User[]) => void;
}

/**
 * Escolhe pessoas para convidar a um canal, num campo de tokens.
 *
 * Sem digitação, sugere quem foi visto por último. Membros e convidados aparecem
 * marcados e não selecionáveis. Setas navegam, Enter escolhe, Backspace no campo
 * vazio remove o último chip e Escape limpa a busca.
 *
 * O seletor serve a outros fluxos: subclasses trocam o texto, o limite e o envio
 * (ver NewDirectModal).
 */
export default class AddMembersModal<A extends UserPickerAttrs = AddMembersModalAttrs> extends FormModal<A> {
  private query = '';
  private results: User[] = [];
  private suggestions: User[] = [];
  private selected: User[] = [];
  private searching = false;
  private loadingSuggestions = true;
  private highlighted = 0;
  private timer: number | null = null;

  /** Impede que uma busca antiga resolva depois de uma mais nova. */
  private sequence = 0;

  oninit(vnode: Mithril.Vnode<A, this>): void {
    super.oninit(vnode);

    void this.loadSuggestions();
  }

  onremove(vnode: Mithril.VnodeDOM<A, this>): void {
    super.onremove(vnode);

    if (this.timer !== null) window.clearTimeout(this.timer);
  }

  className(): string {
    return 'ChatModal ChatAddMembers Modal--medium';
  }

  title(): Mithril.Children {
    return app.translator.trans(this.isDirect() ? 'ramon-chat.forum.add_members.direct_title' : 'ramon-chat.forum.add_members.title');
  }

  /** Conversa direta não tem convite: a pessoa entra direto e lê o histórico. */
  protected isDirect(): boolean {
    return this.invite().channel?.isDirect?.() ?? false;
  }

  content(): Mithril.Children {
    return (
      <div className="Modal-body ChatAddMembers-body">
        <p className="ChatAddMembers-intro">{this.intro()}</p>

        <div className="ChatAddMembers-field" onclick={() => this.focusInput()}>
          <i className="ChatAddMembers-field-icon fas fa-magnifying-glass" aria-hidden="true" />

          {this.selected.map((user) => (
            <button
              type="button"
              key={user.id()}
              className="ChatAddMembers-chip"
              disabled={this.loading}
              title={app.translator.trans('ramon-chat.forum.add_members.deselect', { username: username(user) }, true)}
              onclick={(e: MouseEvent) => {
                e.stopPropagation();
                this.toggle(user);
              }}
            >
              <Avatar user={user} className="Avatar" />
              <span>{user.displayName()}</span>
              <i className="fas fa-xmark" aria-hidden="true" />
            </button>
          ))}

          <input
            className="ChatAddMembers-input"
            type="text"
            autocomplete="off"
            placeholder={this.selected.length === 0 ? app.translator.trans('ramon-chat.forum.add_members.search_placeholder', {}, true) : ''}
            value={this.query}
            disabled={this.loading}
            oninput={(e: Event) => this.search((e.target as HTMLInputElement).value)}
            onkeydown={(e: KeyboardEvent) => this.onKey(e)}
            oncreate={(vnode: Mithril.VnodeDOM) => (vnode.dom as HTMLInputElement).focus()}
          />

          {this.searching ? <LoadingIndicator display="inline" size="small" /> : null}
        </div>

        {this.list()}
      </div>
    );
  }

  /** Sugestões até duas letras digitadas; depois, a busca. */
  protected list(): Mithril.Children {
    const typed = this.query.trim().length;

    if (typed < 2) {
      if (this.loadingSuggestions) {
        return (
          <div className="ChatAddMembers-results ChatAddMembers-results--empty">
            <LoadingIndicator display="inline" size="small" />
          </div>
        );
      }

      const candidates = this.suggestions.filter((user) => this.statusOf(user) === null);

      if (candidates.length === 0) {
        return <p className="ChatAddMembers-hint">{app.translator.trans('ramon-chat.forum.add_members.hint')}</p>;
      }

      return (
        <div className="ChatAddMembers-results">
          <div className="ChatAddMembers-heading">{app.translator.trans('ramon-chat.forum.add_members.suggested')}</div>
          {candidates.map((user, index) => this.row(user, index))}
        </div>
      );
    }

    if (this.results.length === 0) {
      return (
        <p className="ChatAddMembers-hint">
          {this.searching
            ? app.translator.trans('ramon-chat.forum.add_members.searching')
            : app.translator.trans('ramon-chat.forum.add_members.no_results', {
                query: this.query.trim(),
              })}
        </p>
      );
    }

    return (
      <div className="ChatAddMembers-results" role="listbox">
        {this.rows(this.results)}
      </div>
    );
  }

  /**
   * O destaque conta só as linhas selecionáveis, como as setas, para uma linha
   * marcada no meio não deslocá-lo.
   */
  protected rows(users: User[]): Mithril.Children {
    let offeredIndex = 0;

    return users.map((user) => this.row(user, this.statusOf(user) === null ? offeredIndex++ : -1));
  }

  protected row(user: User, index: number): Mithril.Children {
    const status = this.statusOf(user);
    const picked = this.isSelected(user);
    const offered = status === null;

    return (
      <button
        type="button"
        key={user.id()}
        className={classList('ChatAddMembers-result', {
          'ChatAddMembers-result--selected': picked,
          'ChatAddMembers-result--highlighted': offered && index === this.highlighted,
          'ChatAddMembers-result--taken': !offered,
        })}
        role="option"
        aria-selected={picked}
        disabled={this.loading || !offered}
        onmouseenter={() => {
          this.highlighted = index;
        }}
        onclick={() => this.toggle(user)}
      >
        <span
          className={classList('ChatAddMembers-result-avatar', {
            'ChatAddMembers-result-avatar--online': isOnline(user),
          })}
        >
          <Avatar user={user} className="Avatar" />
        </span>

        <span className="ChatAddMembers-result-text">
          <span className="ChatAddMembers-result-name">{user.displayName()}</span>
          {user.displayName() !== user.username() ? <span className="ChatAddMembers-result-handle">@{user.username()}</span> : null}
        </span>

        {status ? (
          <span className="ChatAddMembers-result-status">{app.translator.trans(`ramon-chat.forum.add_members.${status}_badge`)}</span>
        ) : (
          <span className="ChatAddMembers-result-mark" aria-hidden="true">
            <i className={picked ? 'fas fa-check' : 'fas fa-plus'} />
          </span>
        )}
      </button>
    );
  }

  // ── Pontos que as subclasses trocam ──

  protected intro(): Mithril.Children {
    return app.translator.trans(this.isDirect() ? 'ramon-chat.forum.add_members.direct_intro' : 'ramon-chat.forum.add_members.intro', {
      channel: (<strong>{this.invite().channel.displayName()}</strong>) as unknown as string,
    });
  }

  /** Quantas pessoas cabem num envio. */
  protected maxSelection(): number {
    return MAX_PER_REQUEST;
  }

  protected tooManyText(max: number): Mithril.Children {
    return app.translator.trans('ramon-chat.api.members_too_many', { max });
  }

  protected submitText(count: number): Mithril.Children {
    const prefix = this.isDirect() ? 'ramon-chat.forum.add_members.direct_' : 'ramon-chat.forum.add_members.';

    return count === 0 ? app.translator.trans(prefix + 'submit') : app.translator.trans(prefix + 'submit_count', { count });
  }

  /** Envia a seleção. Resolve true para fechar o modal; false o deixa aberto. */
  protected submit(chosen: User[]): Promise<boolean> {
    return this.sendInvites(chosen);
  }

  /** Os attrs do convite, que só este fluxo tem. */
  protected invite(): AddMembersModalAttrs {
    return this.attrs as unknown as AddMembersModalAttrs;
  }

  protected footer(): Mithril.Children {
    const count = this.selected.length;
    const max = this.maxSelection();
    const tooMany = count > max;

    return (
      <div className="Modal-footer ChatAddMembers-footer">
        <span className="ChatAddMembers-footer-count">
          {tooMany ? this.tooManyText(max) : count > 0 ? app.translator.trans('ramon-chat.forum.add_members.selected_count', { count }) : null}
        </span>

        <Button className="Button Button--link" type="button" disabled={this.loading} onclick={() => this.hide()}>
          {app.translator.trans('ramon-chat.forum.new_channel.cancel')}
        </Button>

        <Button
          className="Button Button--primary"
          type="submit"
          icon="fas fa-paper-plane"
          loading={this.loading}
          disabled={this.loading || count === 0 || tooMany}
        >
          {this.submitText(count)}
        </Button>
      </div>
    );
  }

  protected inner(): Mithril.Children {
    return (
      <>
        {super.inner()}
        {this.footer()}
      </>
    );
  }

  // ── Comportamento ──

  /** Por que a pessoa não pode ser escolhida, ou null se pode. */
  protected statusOf(user: User): 'you' | 'member' | 'invited' | null {
    const id = user.id();

    if (id === app.session.user?.id()) return 'you';
    if ((this.attrs.members ?? []).some((member) => member.id() === id)) return 'member';
    if ((this.attrs.invited ?? []).some((pending) => pending.id() === id)) {
      return 'invited';
    }

    return null;
  }

  protected isSelected(user: User): boolean {
    return this.selected.some((picked) => picked.id() === user.id());
  }

  protected toggle(user: User): void {
    if (this.statusOf(user) !== null) return;

    this.selected = this.isSelected(user) ? this.selected.filter((picked) => picked.id() !== user.id()) : [...this.selected, user];

    // Escolher alguém limpa a busca, como num campo de tokens.
    if (this.query !== '') {
      this.query = '';
      this.results = [];
      this.searching = false;
      this.sequence++;
    }

    this.highlighted = 0;
    this.focusInput();
  }

  protected offered(): User[] {
    const typed = this.query.trim().length;
    const pool = typed < 2 ? this.suggestions : this.results;

    return pool.filter((user) => this.statusOf(user) === null);
  }

  protected onKey(e: KeyboardEvent): void {
    const offered = this.offered();

    if (e.key === 'ArrowDown' && offered.length > 0) {
      e.preventDefault();
      this.highlighted = (this.highlighted + 1) % offered.length;
    } else if (e.key === 'ArrowUp' && offered.length > 0) {
      e.preventDefault();
      this.highlighted = (this.highlighted - 1 + offered.length) % offered.length;
    } else if (e.key === 'Enter') {
      // Enter escolhe; não pode enviar o form.
      e.preventDefault();

      const pick = offered[this.highlighted];

      if (pick) this.toggle(pick);
    } else if (e.key === 'Backspace' && this.query === '') {
      const last = this.selected[this.selected.length - 1];

      if (last) this.toggle(last);
    } else if (e.key === 'Escape' && this.query !== '') {
      e.stopPropagation();
      this.search('');
    }
  }

  protected focusInput(): void {
    const input = this.element?.querySelector<HTMLInputElement>('.ChatAddMembers-input');

    input?.focus();
  }

  /**
   * Sugestões antes da digitação, buscadas uma vez por abertura. Ordena por
   * `lastSeenAt` quando possível (o core exige `user.viewLastSeenAt`, e sem ela a
   * API responde 400); senão, por quem mais posta.
   */
  protected async loadSuggestions(): Promise<void> {
    const limit = SUGGESTIONS + 1 + (this.attrs.members ?? []).length;
    // Admin tem toda permissão; para os demais, `lastSeenAt` fica como fallback.
    const orders = app.session.user?.isAdmin() ? ['-lastSeenAt', '-commentCount'] : ['-commentCount', '-lastSeenAt'];

    try {
      let results: User[] = [];

      for (const sort of orders) {
        try {
          const found = await app.store.find<User[]>('users', {
            sort,
            page: { limit },
          });

          results = Array.isArray(found) ? found : [];

          break;
        } catch {
          // Ordenação proibida para este usuário; tenta a próxima.
        }
      }

      this.suggestions = results.slice(0, limit);
    } finally {
      this.loadingSuggestions = false;
      m.redraw();
    }
  }

  /** Com debounce, para não disparar uma requisição por tecla. */
  protected search(value: string): void {
    this.query = value;
    this.highlighted = 0;

    if (this.timer !== null) window.clearTimeout(this.timer);

    if (value.trim().length < 2) {
      this.results = [];
      this.searching = false;
      this.sequence++;

      return;
    }

    this.searching = true;
    const mine = ++this.sequence;

    this.timer = window.setTimeout(() => {
      app.store
        .find<User[]>(
          'users',
          {
            filter: { q: value.trim() },
            page: { limit: 10 },
          },
          undefined,
          ownAlert
        )
        .then((results) => {
          if (mine !== this.sequence) return;

          this.results = Array.isArray(results) ? results : [];
          this.searching = false;

          m.redraw();
        })
        .catch(() => {
          if (mine !== this.sequence) return;

          this.results = [];
          this.searching = false;

          app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.forum.add_members.search_failed'));

          m.redraw();
        });
    }, 250);
  }

  onsubmit(e: SubmitEvent): void {
    e.preventDefault();

    if (this.loading || this.selected.length === 0) return;

    this.loading = true;
    m.redraw();

    void this.submit(this.selected).then((done) => {
      if (done) {
        this.hide();

        return;
      }

      this.loading = false;
      m.redraw();
    });
  }

  /** O convite ao canal: uma requisição para a seleção inteira. */
  protected sendInvites(chosen: User[]): Promise<boolean> {
    const attrs = this.invite();

    return app
      .request<any>({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/chat-channels/${attrs.channel.id()}/members`,
        body: {
          data: { attributes: { userIds: chosen.map((u) => Number(u.id())) } },
        },
        ...ownAlert,
      })
      .then((payload) => {
        if (payload?.data) app.store.pushPayload(payload);

        app.alerts.show(
          { type: 'success' },
          app.translator.trans(this.isDirect() ? 'ramon-chat.forum.add_members.direct_added' : 'ramon-chat.forum.add_members.added', {
            count: chosen.length,
            names: chosen.map((user) => user.displayName()).join(', '),
          })
        );

        attrs.onAdded(chosen);

        return true;
      })
      .catch((error: any) => {
        if (error?.alert) {
          this.onerror(error);
        } else {
          app.alerts.show({ type: 'error' }, error?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.forum.add_members.failed'));
        }

        return false;
      });
  }
}
