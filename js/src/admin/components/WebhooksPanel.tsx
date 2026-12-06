import app from 'flarum/admin/app';
import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Switch from 'flarum/common/components/Switch';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';

import { ownAlert } from '../../common/utils/ownAlert';

interface WebhookModel {
  id(): string;
  attribute<T = unknown>(name: string): T;
  pushAttributes(attrs: Record<string, unknown>): void;
  save(attrs: Record<string, unknown>, options?: typeof ownAlert): Promise<unknown>;
  delete(body?: Record<string, unknown>, options?: typeof ownAlert): Promise<unknown>;
}

/**
 * Administração dos webhooks de entrada. A API só devolve a chave secreta da
 * URL no create e no rotate, por isso a URL nova fica no estado do componente
 * e é exibida uma única vez.
 */
export default class WebhooksPanel extends Component<ComponentAttrs> {
  private webhooks: WebhookModel[] = [];
  private channels: any[] = [];

  /** Além do bot, só administradores. */
  private admins: User[] = [];
  private loading = true;

  /** Por id do webhook; a API não as devolve de novo. */
  private revealed: Record<string, string> = {};

  private draftName = '';
  private draftChannel = '';

  /** Vazio posta como o bot; senão, id de um admin. */
  private draftAuthor = '';
  private working = false;

  oninit(vnode: Mithril.Vnode<ComponentAttrs, this>): void {
    super.oninit(vnode);

    this.load();
  }

  view(): Mithril.Children {
    return (
      <div className="ChatWebhooks">
        {this.loading ? (
          <LoadingIndicator />
        ) : (
          <>
            {this.createForm()}
            {this.list()}
          </>
        )}
      </div>
    );
  }

  protected createForm(): Mithril.Children {
    return (
      <div className="Form-group ChatWebhooks-create">
        <input
          className="FormControl"
          placeholder={app.translator.trans('ramon-chat.admin.webhooks.name', {}, true)}
          value={this.draftName}
          oninput={(e: Event) => {
            this.draftName = (e.target as HTMLInputElement).value;
          }}
        />

        <select
          className="FormControl"
          value={this.draftChannel}
          onchange={(e: Event) => {
            this.draftChannel = (e.target as HTMLSelectElement).value;
          }}
        >
          <option value="">{app.translator.trans('ramon-chat.admin.webhooks.pick_channel', {}, true)}</option>
          {this.channels.map((channel) => (
            <option key={channel.id()} value={String(channel.id())}>
              {channel.attribute('name') ?? channel.attribute('displayName')}
            </option>
          ))}
        </select>

        {this.authorSelect(this.draftAuthor, (value) => {
          this.draftAuthor = value;
        })}

        <Button
          className="Button Button--primary"
          loading={this.working}
          disabled={!this.draftName.trim() || !this.draftChannel}
          onclick={() => this.create()}
        >
          {app.translator.trans('ramon-chat.admin.webhooks.create')}
        </Button>
      </div>
    );
  }

  // Sempre há um autor: mensagem sem autor aparece no stream como conta apagada.
  protected authorSelect(value: string, onchange: (value: string) => void): Mithril.Children {
    return (
      <select
        className="FormControl ChatWebhooks-author"
        aria-label={app.translator.trans('ramon-chat.admin.webhooks.author', {}, true)}
        title={app.translator.trans('ramon-chat.admin.webhooks.author', {}, true)}
        value={value}
        onchange={(e: Event) => onchange((e.target as HTMLSelectElement).value)}
      >
        <option value="">{app.translator.trans('ramon-chat.admin.webhooks.author_bot', {}, true)}</option>
        {this.admins.map((user) => (
          <option key={user.id()} value={String(user.id())}>
            {user.displayName()}
          </option>
        ))}
      </select>
    );
  }

  protected authorOf(webhook: WebhookModel): string {
    const id = webhook.attribute<number | null>('userId');

    return id ? String(id) : '';
  }

  protected list(): Mithril.Children {
    if (this.webhooks.length === 0) {
      return <p className="helpText ChatWebhooks-empty">{app.translator.trans('ramon-chat.admin.webhooks.empty')}</p>;
    }

    return <div className="ChatWebhooks-list">{this.webhooks.map((webhook) => this.row(webhook))}</div>;
  }

  protected row(webhook: WebhookModel): Mithril.Children {
    const id = webhook.id();
    const url = this.revealed[id];

    return (
      <div className="ChatWebhooks-row" key={id}>
        <div className="ChatWebhooks-row-main">
          <strong>{webhook.attribute<string>('name')}</strong>

          <span className="ChatWebhooks-row-meta">
            {app.translator.trans('ramon-chat.admin.webhooks.deliveries', {
              count: webhook.attribute<number>('deliveriesCount') ?? 0,
            })}
          </span>
        </div>

        {url ? (
          <div className="ChatWebhooks-row-url">
            <p className="helpText">{app.translator.trans('ramon-chat.admin.webhooks.url_once')}</p>
            <input className="FormControl" readonly value={url} onclick={(e: Event) => (e.target as HTMLInputElement).select()} />
          </div>
        ) : null}

        <div className="ChatWebhooks-row-actions">
          {this.authorSelect(this.authorOf(webhook), (value) => this.setAuthor(webhook, value))}

          <Switch state={Boolean(webhook.attribute<boolean>('active'))} onchange={(value: boolean) => this.setActive(webhook, value)}>
            {app.translator.trans('ramon-chat.admin.webhooks.active')}
          </Switch>

          <Button className="Button Button--text" icon="fas fa-rotate" onclick={() => this.rotate(webhook)}>
            {app.translator.trans('ramon-chat.admin.webhooks.rotate')}
          </Button>

          <Button className="Button Button--text" icon="fas fa-trash" onclick={() => this.remove(webhook)}>
            {app.translator.trans('ramon-chat.admin.webhooks.delete')}
          </Button>
        </div>
      </div>
    );
  }

  // ── Dados ──

  protected async load(): Promise<void> {
    try {
      const [webhooks, channels, admins] = await Promise.all([
        app.store.find('chat-webhooks', { include: 'channel,user' }),
        app.store.find('chat-channels', {
          filter: { type: 'category' },
          page: { limit: 100 },
        }),
        app.store.find<User[]>('users', {
          filter: { group: '1' },
          page: { limit: 50 },
        }),
      ]);

      this.webhooks = (Array.isArray(webhooks) ? webhooks : []) as unknown as WebhookModel[];
      this.channels = Array.isArray(channels) ? channels : [];
      this.admins = Array.isArray(admins) ? admins : [];
    } catch {
      this.webhooks = [];
      this.channels = [];
      this.admins = [];
    } finally {
      this.loading = false;
      m.redraw();
    }
  }

  protected async create(): Promise<void> {
    this.working = true;

    try {
      const webhook = (await app.store.createRecord('chat-webhooks').save(
        {
          name: this.draftName.trim(),
          channelId: Number(this.draftChannel),
          userId: this.draftAuthor ? Number(this.draftAuthor) : null,
        },
        ownAlert
      )) as unknown as WebhookModel;

      this.webhooks = [webhook, ...this.webhooks];
      this.remember(webhook);

      this.draftName = '';
      this.draftChannel = '';
      this.draftAuthor = '';
    } catch (e: any) {
      app.alerts.show({ type: 'error' }, e?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.admin.webhooks.failed'));
    } finally {
      this.working = false;
      m.redraw();
    }
  }

  protected async setActive(webhook: WebhookModel, active: boolean): Promise<void> {
    webhook.pushAttributes({ active });
    m.redraw();

    try {
      await webhook.save({ active }, ownAlert);
    } catch {
      webhook.pushAttributes({ active: !active });
      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.admin.webhooks.failed'));
    } finally {
      m.redraw();
    }
  }

  protected async setAuthor(webhook: WebhookModel, value: string): Promise<void> {
    const previous = webhook.attribute<number | null>('userId') ?? null;
    const userId = value ? Number(value) : null;

    webhook.pushAttributes({ userId });
    m.redraw();

    try {
      await webhook.save({ userId }, ownAlert);
    } catch (e: any) {
      webhook.pushAttributes({ userId: previous });
      app.alerts.show({ type: 'error' }, e?.response?.errors?.[0]?.detail ?? app.translator.trans('ramon-chat.admin.webhooks.failed'));
    } finally {
      m.redraw();
    }
  }

  protected async rotate(webhook: WebhookModel): Promise<void> {
    if (!confirm(app.translator.trans('ramon-chat.admin.webhooks.rotate_confirm', {}, true))) return;

    try {
      const payload = await app.request<any>({
        method: 'POST',
        url: `${app.forum.attribute('apiUrl')}/chat-webhooks/${webhook.id()}/rotate`,
        body: { data: { attributes: {} } },
        ...ownAlert,
      });

      app.store.pushPayload(payload);

      // Do payload cru, não do model: `url` vem null nas outras respostas e o
      // store a sobrescreveria.
      const url = payload?.data?.attributes?.url;

      if (url) this.revealed[webhook.id()] = url;
    } catch {
      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.admin.webhooks.failed'));
    } finally {
      m.redraw();
    }
  }

  protected async remove(webhook: WebhookModel): Promise<void> {
    if (!confirm(app.translator.trans('ramon-chat.admin.webhooks.delete_confirm', {}, true))) return;

    try {
      await webhook.delete({}, ownAlert);

      this.webhooks = this.webhooks.filter((row) => row.id() !== webhook.id());
    } catch {
      app.alerts.show({ type: 'error' }, app.translator.trans('ramon-chat.admin.webhooks.failed'));
    } finally {
      m.redraw();
    }
  }

  protected remember(webhook: WebhookModel): void {
    const url = webhook.attribute<string | null>('url');

    if (url) this.revealed[webhook.id()] = url;
  }
}
