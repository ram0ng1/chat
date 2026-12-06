import app from 'flarum/forum/app';
import Modal from 'flarum/common/components/Modal';
import type { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Switch from 'flarum/common/components/Switch';
import classList from 'flarum/common/utils/classList';
import type Mithril from 'mithril';

import type Channel from '../../common/models/Channel';
import { NotificationLevel } from '../../common/models/Channel';
import { ownAlert } from '../../common/utils/ownAlert';
import ChannelMembersState from '../state/ChannelMembersState';
import { channelIcon } from '../utils/channelIcon';
import { changeChannelState, deleteChannel, lifecycleButtons, type LifecycleAction } from '../utils/channelLifecycle';
import { sendKeyPreference, type SendKey } from '../utils/shortcuts';
import ChannelMembersTab from './ChannelMembersTab';
import ChannelRanksTab from './ChannelRanksTab';

export interface ChannelInfoModalAttrs extends IInternalModalAttrs {
  channel: Channel;
}

/**
 * Detalhes do canal: notificações, membros e ações de moderação.
 *
 * O ChannelFormModal edita o canal em si e exige permissão de edição; este é o
 * que qualquer membro vê, com cada ação liberada pela flag de permissão dela.
 * A aba de membros fica em ChannelMembersTab, e a de ranks em ChannelRanksTab.
 */
export default class ChannelInfoModal extends Modal<ChannelInfoModalAttrs> {
  private tab: 'settings' | 'members' | 'ranks' = 'settings';

  /** Dados da aba de membros, guardados aqui para sobreviver à troca de abas. */
  private members!: ChannelMembersState;

  /** Gravação em andamento na aba de configurações; desabilita os controles. */
  private working = false;

  /**
   * Ação imediata em andamento, ou null. `working` desabilita todos os controles;
   * isto decide qual botão mostra o spinner.
   */
  private pending: LifecycleAction | null = null;

  oninit(vnode: Mithril.Vnode<ChannelInfoModalAttrs, this>): void {
    super.oninit(vnode);

    this.members = new ChannelMembersState(this.attrs.channel);
  }

  onremove(vnode: Mithril.VnodeDOM<ChannelInfoModalAttrs, this>): void {
    super.onremove(vnode);

    this.members.dispose();
  }

  className(): string {
    return 'ChatModal ChatChannelInfoModal Modal--medium';
  }

  title(): Mithril.Children {
    const channel = this.attrs.channel;

    return (
      <>
        {channelIcon(channel, 'ChatChannelInfo-icon')}
        {channel.displayName()}
      </>
    );
  }
  content(): Mithril.Children {
    return (
      <div className="ChatChannelInfo">
        <div className="ChatChannelInfo-tabs">
          {this.tabButton('settings', 'ramon-chat.forum.info.tab_settings')}
          {this.tabButton('members', 'ramon-chat.forum.info.tab_members')}
          {this.attrs.channel.canManageRanks() ? this.tabButton('ranks', 'ramon-chat.forum.ranks.tab') : null}
        </div>

        {this.tab === 'settings'
          ? this.settings()
          : this.tab === 'ranks'
            ? ChannelRanksTab.component({ channel: this.attrs.channel })
            : ChannelMembersTab.component({ state: this.members })}
      </div>
    );
  }

  protected tabButton(tab: 'settings' | 'members' | 'ranks', key: string): Mithril.Children {
    return (
      <button
        type="button"
        className={classList('ChatChannelInfo-tab', {
          'ChatChannelInfo-tab--active': this.tab === tab,
        })}
        onclick={() => {
          this.tab = tab;

          if (tab === 'members') void this.members.load();
        }}
      >
        {app.translator.trans(key)}
      </button>
    );
  }

  // ── Aba de configurações ──

  protected settings(): Mithril.Children {
    const channel = this.attrs.channel;

    return (
      <div>
        {channel.description() ? (
          <div className="ChatChannelInfo-section">
            <div className="ChatChannelInfo-section-label">{app.translator.trans('ramon-chat.forum.info.description')}</div>
            <div>{channel.description()}</div>
          </div>
        ) : null}

        <div className="ChatChannelInfo-section">
          <div className="ChatChannelInfo-section-label">{app.translator.trans('ramon-chat.forum.info.notifications')}</div>

          <label>
            {app.translator.trans('ramon-chat.forum.info.notification_level')}
            <select
              className="FormControl"
              value={String(channel.notificationLevel() ?? NotificationLevel.Mentions)}
              onchange={(e: Event) => this.saveNotifications(Number((e.target as HTMLSelectElement).value), null)}
            >
              <option value={String(NotificationLevel.Always)}>{app.translator.trans('ramon-chat.forum.info.level_always', {}, true)}</option>
              <option value={String(NotificationLevel.Mentions)}>{app.translator.trans('ramon-chat.forum.info.level_mentions', {}, true)}</option>
              <option value={String(NotificationLevel.Never)}>{app.translator.trans('ramon-chat.forum.info.level_never', {}, true)}</option>
            </select>
          </label>

          {/* O que o nível escolhido faz. */}
          <div className="helpText">{app.translator.trans(this.notificationLevelHelp(channel))}</div>

          <Switch state={Boolean(channel.isMuted())} onchange={(value: boolean) => this.saveNotifications(null, value)} disabled={this.working}>
            {app.translator.trans('ramon-chat.forum.info.mute')}
          </Switch>

          <div className="helpText">{app.translator.trans('ramon-chat.forum.info.mute_help')}</div>
        </div>

        {this.composerSection()}

        {this.moderation()}
      </div>
    );
  }

  /**
   * Comportamento do composer do membro. A tecla de envio vale para todos os
   * canais, não só este; o texto de ajuda deixa isso claro.
   */
  protected composerSection(): Mithril.Children {
    if (!app.session.user) return null;

    const preference = sendKeyPreference();

    return (
      <div className="ChatChannelInfo-section">
        <div className="ChatChannelInfo-section-label">{app.translator.trans('ramon-chat.forum.info.composer')}</div>

        <label>
          {app.translator.trans('ramon-chat.forum.info.send_key')}
          <select
            className="FormControl"
            value={preference}
            disabled={this.working}
            onchange={(e: Event) => this.saveSendKey((e.target as HTMLSelectElement).value as SendKey)}
          >
            <option value="enter">{app.translator.trans('ramon-chat.forum.info.send_key_enter', {}, true)}</option>
            <option value="ctrl">{app.translator.trans('ramon-chat.forum.info.send_key_ctrl', {}, true)}</option>
          </select>
        </label>

        <div className="helpText">
          {app.translator.trans(preference === 'ctrl' ? 'ramon-chat.forum.info.send_key_help_ctrl' : 'ramon-chat.forum.info.send_key_help_enter')}
        </div>
      </div>
    );
  }

  /** Descrição do nível de notificação selecionado. */
  protected notificationLevelHelp(channel: Channel): string {
    switch (channel.notificationLevel() ?? NotificationLevel.Mentions) {
      case NotificationLevel.Always:
        return 'ramon-chat.forum.info.level_always_help';
      case NotificationLevel.Never:
        return 'ramon-chat.forum.info.level_never_help';
      default:
        return 'ramon-chat.forum.info.level_mentions_help';
    }
  }

  /**
   * Ações que mudam o canal para todos; cada uma só aparece se o servidor permitir.
   */
  protected moderation(): Mithril.Children {
    const { actions, remove } = lifecycleButtons(this.attrs.channel, {
      pending: this.pending,
      disabled: this.working,
      onAction: (action) => void this.runLifecycle(action),
      deleteClassName: 'ChatChannelInfo-deleteButton',
    });

    if (actions.length === 0 && !remove) return null;

    return (
      <>
        {actions.length > 0 ? <div className="ChatChannelInfo-section">{actions}</div> : null}

        {remove ? <div className="ChatChannelInfo-danger">{remove}</div> : null}
      </>
    );
  }

  /**
   * Executa uma mudança de estado imediata e fecha o modal. `pending` diz qual
   * botão mostra o spinner; `working` bloqueia os demais controles.
   */
  protected async runLifecycle(action: LifecycleAction): Promise<void> {
    const channel = this.attrs.channel;

    if (action === 'delete' && !confirm(app.translator.trans('ramon-chat.forum.info.delete_confirm', {}, true))) return;

    this.pending = action;
    this.working = true;
    m.redraw();

    try {
      if (action === 'delete') {
        await deleteChannel(channel);
      } else {
        await changeChannelState(channel, action);
      }

      this.hide();
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, e?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.forum.info.save_failed'));
    } finally {
      this.pending = null;
      this.working = false;
      m.redraw();
    }
  }
  // ── Ações ──

  protected async saveNotifications(level: number | null, muted: boolean | null): Promise<void> {
    const channel = this.attrs.channel;

    // Otimista: o endpoint responde 204, sem nada a aplicar.
    channel.pushAttributes({
      ...(level !== null ? { notificationLevel: level } : {}),
      ...(muted !== null ? { isMuted: muted } : {}),
    });

    this.working = true;
    m.redraw();

    try {
      await app.request({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/chat-channels/${channel.id()}/notifications`,
        body: {
          data: {
            attributes: {
              ...(level !== null ? { notificationLevel: level } : {}),
              ...(muted !== null ? { muted } : {}),
            },
          },
        },
        ...ownAlert,
      });
    } catch {
      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.forum.info.save_failed'));
    } finally {
      this.working = false;
      m.redraw();
    }
  }

  /**
   * Grava a tecla de envio no usuário, de forma otimista: o composer lê a
   * preferência a cada tecla.
   *
   * O rollback manual é necessário: `savePreferences` altera o objeto antes do
   * `Model.save`, então o snapshot do core já contém o valor novo.
   */
  protected async saveSendKey(value: SendKey): Promise<void> {
    const user = app.session.user;

    if (!user) return;

    const previous = sendKeyPreference();

    if (value === previous) return;

    this.working = true;

    try {
      await user.savePreferences({ 'ramon-chat.sendWithCtrlEnter': value });
    } catch {
      await user.savePreferences({ 'ramon-chat.sendWithCtrlEnter': previous }).catch(() => {});

      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.forum.info.save_failed'));
    } finally {
      this.working = false;
      m.redraw();
    }
  }
}
