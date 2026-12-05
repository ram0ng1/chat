import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import Switch from 'flarum/common/components/Switch';
import FieldSet from 'flarum/common/components/FieldSet';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import { SOUND_OFF, soundMuted } from './sound';

/**
 * Seção "Chat" em /settings, com as preferências registradas em extend.php
 * (`Extend\User::registerPreference`). Sem ela o usuário não tinha como desligar
 * o chat, o som ou os e-mails de menção.
 *
 * A tecla de envio fica fora: ela já é escolhida nas informações do canal, ao lado
 * do composer.
 */

type PreferenceValue = boolean | string;

/** Switches salvando agora, por chave de preferência. */
const saving = new Set<string>();

/**
 * Grava uma preferência de forma otimista. `savePreferences` altera o objeto antes
 * do pedido, então uma falha volta o valor à mão; o alerta de erro já vem do
 * `app.request` do core.
 */
function save(key: string, value: PreferenceValue, previous: PreferenceValue): void {
  const user = app.session.user;

  if (!user || saving.has(key)) return;

  saving.add(key);

  user
    .savePreferences({ [key]: value })
    .catch(() => {
      Object.assign(user.preferences() ?? {}, { [key]: previous });
    })
    .finally(() => {
      saving.delete(key);
      m.redraw();
    });
}

/** Lê uma preferência booleana; ausente vale o padrão ligado de extend.php. */
function enabled(key: string): boolean {
  return app.session.user?.preferences()?.[key] !== false;
}

function toggle(key: string, label: string): Mithril.Children {
  const state = enabled(key);

  return (
    <Switch state={state} loading={saving.has(key)} onchange={(value: boolean) => save(key, value, state)}>
      {app.translator.trans(`ramon-chat.forum.settings.${label}`)}
    </Switch>
  );
}

export function chatPreferenceItems(): ItemList<Mithril.Children> {
  const items = new ItemList<Mithril.Children>();

  items.add('enabled', toggle('ramon-chat.enabled', 'enabled'), 100);

  // O resto não tem efeito com o chat desligado na conta.
  if (!enabled('ramon-chat.enabled')) return items;

  items.add('openInDrawer', toggle('ramon-chat.openInDrawer', 'open_in_drawer'), 90);

  // Só quando o admin escolheu um som: senão o switch não mudaria nada.
  const forumSound = app.forum.attribute<string>('ramon-chat.notificationSound');

  if (forumSound && forumSound !== 'none') {
    const previous = (app.session.user?.preferences()?.['ramon-chat.sound'] as PreferenceValue | undefined) ?? 'default';

    items.add(
      'sound',
      <Switch
        state={!soundMuted()}
        loading={saving.has('ramon-chat.sound')}
        onchange={(value: boolean) => save('ramon-chat.sound', value ? 'default' : SOUND_OFF, previous)}
      >
        {app.translator.trans('ramon-chat.forum.settings.sound')}
      </Switch>,
      80
    );
  }

  items.add('channelWideMentions', toggle('ramon-chat.allowChannelWideMentions', 'channel_wide_mentions'), 70);
  items.add('emailNotifications', toggle('ramon-chat.emailNotifications', 'email_notifications'), 60);

  return items;
}

/**
 * Pendura a seção na `SettingsPage`. Por nome de módulo, como o NotificationGrid
 * em index.tsx: a página fica num chunk lazy do core.
 */
export function bindSettingsPage(): void {
  extend('flarum/forum/components/SettingsPage', 'settingsItems', function (items: ItemList<Mithril.Children>) {
    // Mesma regra do servidor para quem vê o chat. A preferência própria fica de fora
    // para quem desligou o chat poder religar.
    if (!app.forum.attribute<boolean>('canUseChat')) return;

    items.add(
      'ramon-chat',
      <FieldSet className="Settings-ramonChat FieldSet--min" label={app.translator.trans('ramon-chat.forum.settings.title')}>
        {chatPreferenceItems().toArray()}
      </FieldSet>,
      // Depois de notificações (90) e antes de privacidade (80).
      85
    );
  });
}
