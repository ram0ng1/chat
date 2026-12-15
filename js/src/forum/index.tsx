import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import HeaderSecondary from 'flarum/forum/components/HeaderSecondary';
import IndexSidebar from 'flarum/forum/components/IndexSidebar';
import UserControls from 'flarum/forum/utils/UserControls';
import Button from 'flarum/common/components/Button';
import LinkButton from 'flarum/common/components/LinkButton';
import type ItemList from 'flarum/common/utils/ItemList';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';

import Channel from '../common/models/Channel';
import Message from '../common/models/Message';
import Thread from '../common/models/Thread';
import Upload from '../common/models/Upload';
import MessageFlag from '../common/models/MessageFlag';

import chatState from './state/chat';
import ChatState from './state/ChatState';
import ChatNavButton from './components/ChatNavButton';
import ChatDrawer, { loadDrawerPanel } from './components/ChatDrawer';
import ChannelInviteNotification from './components/ChannelInviteNotification';
import DirectMessageNotification from './components/DirectMessageNotification';
import ChannelInviteDeclinedNotification from './components/ChannelInviteDeclinedNotification';
import MessageFlaggedNotification from './components/MessageFlaggedNotification';
import ModeratorPromotedNotification from './components/ModeratorPromotedNotification';
import OwnershipTransferNotification from './components/OwnershipTransferNotification';
import OwnershipTransferDeclinedNotification from './components/OwnershipTransferDeclinedNotification';
import OwnershipInheritedNotification from './components/OwnershipInheritedNotification';
import {
  bindRealtime,
  setPollingFallback,
  setConnectionHandlers,
  realtimeBound,
  realtimeDelivered,
  realtimeDownForMs,
  realtimeLive,
} from './realtime';
import { bindShortcuts } from './utils/shortcuts';
import { installComposerStacking } from './utils/stacking';
import { chatTitle, chatIcon } from './utils/branding';
import ChatPageResolver from './resolvers/ChatPageResolver';
import bindFlagsIntegration from './utils/flagsIntegration';
import { loadChatUi } from './utils/lazy';
import { startDirect } from './utils/startDirect';
import { bindSettingsPage } from './utils/settingsPage';
import { backgroundErrorHandler, sessionLost } from './utils/session';

export { default as extend } from './extend';

export {
  Channel,
  Message,
  Thread,
  Upload,
  MessageFlag,
  ChatState,
  chatState,
  ChatNavButton,
  ChatDrawer,
  ChannelInviteNotification,
  ChannelInviteDeclinedNotification,
  DirectMessageNotification,
  MessageFlaggedNotification,
  ModeratorPromotedNotification,
  OwnershipTransferNotification,
  OwnershipTransferDeclinedNotification,
  OwnershipInheritedNotification,
  // Exposto para diagnóstico no console:
  //   flarum.extensions['ramon-chat'].realtimeBound()
  // diz se o chat está no websocket ou no polling.
  realtimeBound,
  // E se algo já chegou por ele. `realtimeBound() === true` com
  // `realtimeDelivered() === false` após algum tráfego indica que o PHP não alcança
  // o daemon do websocket.
  realtimeDelivered,
  // Conectado e comprovado: o estado em que o poller recua.
  realtimeLive,
};

/**
 * Intervalo de polling sem websocket. 3s mantém uma conversa usável; o poll é
 * pulado com a aba oculta e só pede mensagens mais novas que a última conhecida.
 */
const POLL_INTERVAL = 3000;

/**
 * Intervalo com o websocket inscrito mas sem nunca ter entregado. A inscrição só
 * prova que o cliente alcança o daemon; se o servidor não alcança, isto limita a
 * falha a alguns segundos.
 */
const POLL_INTERVAL_UNPROVEN = 15000;

/**
 * Intervalo com o socket conectado e comprovado; na prática desligado. Queda de
 * conexão já reinicia o poller pela mudança de estado, então sobra só a rede de
 * segurança para um evento perdido, e só com o chat na tela (ver poll()).
 */
const POLL_INTERVAL_PROVEN = 300000;

/**
 * Espera depois de o socket cair antes de consultar: uma queda curta volta sozinha,
 * e cair no polling na hora punha todas as abas abertas a consultar juntas.
 */
const SOCKET_GRACE_MS = 10_000;

/**
 * Ritmo com o socket fora depois da espera. Com o chat na tela a conversa segue
 * quase ao vivo; fora dela só a lista de canais importa (badge do header).
 */
const POLL_INTERVAL_DOWN_ON_SCREEN = 5_000;
const POLL_INTERVAL_DOWN_OFF_SCREEN = 30_000;

/**
 * Intervalo mínimo entre buscas de recuperação (reconexão, volta à aba, rede de
 * volta). Cada uma pede a lista de canais; três eventos juntos viravam três pedidos.
 */
const CATCH_UP_MIN_MS = 10_000;

/**
 * Intervalo mínimo entre atualizações da lista de canais, seja qual for o poll. A
 * lista é o pedido mais caro (cinquenta linhas, cada uma com membership e dez
 * policies); o fim das mensagens é uma leitura por keyset, geralmente vazia.
 * Separados, a conversa segue a 3s e a lista fica alguns segundos atrás.
 */
const CHANNEL_POLL_INTERVAL = 15000;

/**
 * O mesmo piso com o socket comprovado. Tudo o que a lista carrega chega pelo
 * socket, então isto só cobre um daemon que morre no meio da sessão.
 */
const CHANNEL_POLL_INTERVAL_PROVEN = 60000;

/** O piso com o chat fora da tela e sem socket: só o badge do header depende disto. */
const CHANNEL_POLL_INTERVAL_OFF_SCREEN = 30000;

app.initializers.add('ramon-chat', () => {
  // Antes de montar qualquer coisa (os models vêm de ./extend, aplicado antes dos
  // initializers): lista de canais, conversa aberta, mensagem fixada e rascunhos já
  // vêm na página (ver Content\PreloadChat), e o chat pinta pronto.
  //
  // Não pode esperar `app.mount`: o router já teria montado o ChatPage sem dados.
  // `app.data` existe antes dos initializers; `app.forum` e `app.session` não, e
  // hydrateFromBoot não os toca.
  chatState.hydrateFromBoot();

  // Depois a cópia local, para o que a página não trouxe: a sidebar e os últimos
  // canais vistos na visita anterior. Síncrono pelo mesmo motivo; revalidado ao exibir.
  chatState.hydrateFromSnapshot();

  // ── Rotas ──
  // Os nomes batem com extend.php. As rotas do ChatPage dividem um resolver de key
  // constante, então navegar entre elas redesenha em vez de remontar (ver
  // ChatPageResolver). A página fica no chunk chatUi; o loader resolve sempre a
  // mesma classe, então a key constante continua valendo.
  const chatPage = {
    component: () => loadChatUi().then((ui) => ({ default: ui.ChatPage })),
    resolverClass: ChatPageResolver,
  };
  const browsePage = () => loadChatUi().then((ui) => ({ default: ui.BrowseChannelsPage }));

  app.routes['chat.index'] = { path: '/chat', ...chatPage };
  app.routes['chat.channel'] = { path: '/chat/c/:id', ...chatPage };
  app.routes['chat.thread'] = { path: '/chat/c/:id/t/:threadId', ...chatPage };
  app.routes['chat.threads'] = { path: '/chat/threads', ...chatPage };
  app.routes['chat.search'] = { path: '/chat/search', ...chatPage };
  app.routes['chat.bookmarks'] = { path: '/chat/bookmarks', ...chatPage };
  app.routes['chat.flags'] = { path: '/chat/flags', ...chatPage };

  // Página de fato separada, com o resolver padrão.
  app.routes['chat.browse'] = {
    path: '/chat/browse',
    component: browsePage,
  };
  app.routes['chat.browse.filter'] = {
    path: '/chat/browse/:filter',
    component: browsePage,
  };

  // Aquece a UI do chat quando o fórum fica ocioso. Checado na hora, após o mount e
  // com a sessão conhecida: visitante ou membro que desativou o chat não baixa nada.
  app.prefetch?.add('ramon-chat-ui', () => (canUseChat() ? loadChatUi() : Promise.resolve()), -10);

  // ── Notificações ──
  // Os componentes dos alertas vêm de ./extend; aqui fica a linha nas preferências
  // de notificação.
  extend('flarum/forum/components/NotificationGrid', 'notificationTypes', function (items: ItemList<unknown>) {
    items.add('chatDirectMessage', {
      name: 'chatDirectMessage',
      icon: 'fas fa-paper-plane',
      label: app.translator.trans('ramon-chat.forum.settings.notify_direct_message'),
    });

    items.add('chatChannelInvite', {
      name: 'chatChannelInvite',
      icon: 'fas fa-envelope-open',
      label: app.translator.trans('ramon-chat.forum.settings.notify_channel_invite'),
    });

    items.add('chatChannelInviteDeclined', {
      name: 'chatChannelInviteDeclined',
      icon: 'fas fa-user-xmark',
      label: app.translator.trans('ramon-chat.forum.settings.notify_channel_invite_declined'),
    });

    items.add('chatModeratorPromoted', {
      name: 'chatModeratorPromoted',
      icon: 'fas fa-user-shield',
      label: app.translator.trans('ramon-chat.forum.settings.notify_moderator_promoted'),
    });

    items.add('chatOwnershipTransfer', {
      name: 'chatOwnershipTransfer',
      icon: 'fas fa-crown',
      label: app.translator.trans('ramon-chat.forum.settings.notify_ownership_transfer'),
    });

    items.add('chatOwnershipTransferDeclined', {
      name: 'chatOwnershipTransferDeclined',
      icon: 'fas fa-user-xmark',
      label: app.translator.trans('ramon-chat.forum.settings.notify_ownership_transfer_declined'),
    });

    items.add('chatOwnershipInherited', {
      name: 'chatOwnershipInherited',
      icon: 'fas fa-crown',
      label: app.translator.trans('ramon-chat.forum.settings.notify_ownership_inherited'),
    });

    // Só administradores, que são quem o servidor notifica.
    if (app.session.user?.isAdmin()) {
      items.add('chatMessageFlagged', {
        name: 'chatMessageFlagged',
        icon: 'fas fa-flag',
        label: app.translator.trans('ramon-chat.forum.settings.notify_message_flagged'),
      });
    }
  });

  // ── Preferências do usuário em /settings ──
  bindSettingsPage();

  // ── Botão do header ──
  extend(HeaderSecondary.prototype, 'items', function (items) {
    if (!canUseChat()) return;

    items.add('chat', <ChatNavButton />, 15);
  });

  // ── Navegação do fórum ──
  // Mesma lista de "Todas as discussões", "Tags" e "Mensagens":
  // `IndexSidebar#navItems`. No celular o core a põe no `SelectDropdown`
  // `App-titleControl` da toolbar, então isto já põe o chat no menu mobile.
  //
  // `LinkButton` para `chat.index`, sempre a página cheia: um item de navegação que
  // às vezes abre um painel seriam dois controles com um rótulo. Prioridade 90 fica
  // abaixo de "Todas as discussões" (100) e de "Mensagens" (95).
  extend(IndexSidebar.prototype, 'navItems', function (items) {
    if (!canUseChat()) return;

    items.add(
      'chat',
      <LinkButton href={app.route('chat.index')} icon={chatIcon() ?? undefined}>
        {chatTitle()}
      </LinkButton>,
      90
    );
  });

  // O que lê `app.forum`/`app.session` ou monta uma raiz Mithril própria precisa
  // rodar depois de ForumApplication.mount(): o boot() roda os initializers antes de
  // preencher `forum` e `session`, e o mount() é quem chama m.route().
  //
  // `app.beforeMount()` não serve: runBeforeMount() não tem try/catch, e um erro ali
  // impede o mount() e a SPA não renderiza.
  //
  // Estende a instância `app`, não ForumApplication.prototype: a classe fica num
  // chunk lazy e importá-la aqui dá `undefined`. A propriedade própria sombreia o
  // método do protótipo, e o boot() chama `this.mount()`.
  extend(app, 'mount', function () {
    // O core também não protege esta chamada, e o chat nunca pode derrubar o fórum.
    try {
      // Sem sessão: nada das conversas da última conta fica no disco.
      if (!app.session.user) chatState.purgeSnapshots();

      if (!canUseChat()) return;

      // ── Atualizações ao vivo ──
      // Os dois, sempre. O websocket traz as mensagens; o poller é a rede de segurança,
      // ajusta o ritmo pelo que o socket comprovou e é idempotente (só pede o que é mais
      // novo). Cobre o caso em que o cliente se inscreve mas o servidor não alcança o
      // daemon e nada chega.
      setPollingFallback(startPolling);
      setConnectionHandlers({
        reconnect: () => catchUp(),
        change: () => reschedulePolling(),
      });
      bindRealtime();
      startPolling();

      // Voltar à aba ou à rede pede na hora o que chegou no meio tempo; sem isto uma
      // aba acordada podia ficar até um minuto atrás. Ocultar a aba grava o snapshot.
      // Ocultar ou fechar a aba manda já os recibos de leitura que esperavam o lote.
      document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
          chatState.flushSnapshot();
          chatState.flushReads(true);
        } else if (!realtimeLive()) {
          catchUp();
        }
      });
      window.addEventListener('online', () => {
        if (!realtimeLive()) catchUp();
      });
      window.addEventListener('pagehide', () => {
        chatState.flushSnapshot();
        chatState.flushReads(true);
      });

      // ── Gaveta ──
      // Raiz própria fora da árvore da página, para navegar no fórum não desmontar a
      // conversa aberta. Não renderiza nada até abrir.
      mountDrawer();

      bindShortcuts();
      installComposerStacking();

      // Denúncias do chat na lista do flarum/flags, quando presente.
      bindFlagsIntegration();

      // Reabre se a última visita a deixou aberta. Só o botão de fechar (e ir para a
      // página cheia) limpa isto.
      if (chatState.restoreDrawer()) {
        loadDrawerPanel().catch(() => {});

        Promise.all([chatState.loadChannels(), chatState.loadDrafts()])
          .catch(() => {})
          .then(() => m.redraw());
      }
    } catch (e) {
      console.error('[ramon-chat] failed to start:', e);
    }
  });
});

// ── "Chat" no perfil e no dropdown de controles do usuário ──
// Mesmo ponto que o flarum/messages usa para "Enviar mensagem".
//
// A tipagem publicada do UserControls perde o parâmetro `user`, embora ele seja
// passado em runtime; `UserControlsShape` descreve a assinatura real.
type UserControlsShape = {
  userControls(user: User, context: unknown): ItemList<Mithril.Children>;
};

const addChatToUserControls = (items: ItemList<Mithril.Children>, user: User) => {
  if (!canUseChat()) return;
  if (!app.forum.attribute<boolean>('canStartChatDirect')) return;

  if (app.session.user?.id() === user.id()) return;

  // Com o flarum/messages ativo, o admin escolhe quem atende "Enviar mensagem".
  // Quem não pode usar o chat já saiu acima e fica com o botão do flarum/messages.
  const withMessages = 'flarum-messages' in flarum.extensions;

  if (withMessages) {
    if (app.forum.attribute<string>('ramon-chat.directMessagesProvider') !== 'chat') return;

    if (items.has('sendMessage')) items.remove('sendMessage');
  }

  items.add(
    'chatDirect',
    <Button icon="fas fa-envelope" onclick={() => startDirectMessage(user)}>
      {app.translator.trans('ramon-chat.forum.user_controls.start_chat')}
    </Button>,
    // No lugar do botão do flarum/messages, que fica na prioridade padrão 0.
    withMessages ? 0 : -5
  );
};

// Num initializer próprio de prioridade baixa: roda depois do flarum/messages
// qualquer que seja a ordem de carga das extensões, então o botão dele já está na
// lista para ser trocado.
app.initializers.add(
  'ramon-chat-user-controls',
  () => {
    extend(UserControls as unknown as UserControlsShape, 'userControls', addChatToUserControls);
  },
  -100
);

/**
 * Abre (ou cria) a conversa direta com o usuário. Fica exportada para outras
 * extensões; o trabalho está em `utils/startDirect`.
 */
export async function startDirectMessage(user: User): Promise<void> {
  await startDirect([user]);
}

function mountDrawer(): void {
  const attach = () => {
    if (document.getElementById('ramon-chat-drawer')) return;

    const node = document.createElement('div');
    node.id = 'ramon-chat-drawer';
    document.body.appendChild(node);

    m.mount(node, ChatDrawer);
  };

  if (document.body) {
    attach();
  } else {
    document.addEventListener('DOMContentLoaded', attach, { once: true });
  }
}

/**
 * Se o chat aparece. Exige conta: as rotas `/chat/*` respondem 404 a quem não tem
 * acesso, e o cliente concorda com o servidor.
 */
function canUseChat(): boolean {
  if (!app.forum.attribute<boolean>('canUseChat')) return false;
  if (!app.session.user) return false;

  // Respeita a desativação por usuário em /settings.
  return app.session.user.preferences()?.['ramon-chat.enabled'] !== false;
}

/** Evita um segundo loop quando os dois chamadores pedem um. */
let polling = false;

/**
 * Atualiza a lista de canais e o fim do canal aberto em intervalos. Roda sempre,
 * no ritmo do que o websocket comprovou (ver as constantes POLL_INTERVAL_*): um
 * socket inscrito que nunca entrega parece saudável daqui.
 *
 * Timeout encadeado em vez de setInterval para o ritmo mudar na sessão. Só roda com
 * o documento visível.
 */
function startPolling(): void {
  if (polling || sessionLost()) return;

  polling = true;
  schedulePoll();
}

let pollTimer: number | null = null;

function schedulePoll(): void {
  pollTimer = window.setTimeout(() => {
    poll();

    // Sessão encerrada: nada mais a perguntar, então o loop para aqui. `polling`
    // fica true para o fallback do websocket não ligar um loop novo.
    if (sessionLost()) {
      pollTimer = null;

      return;
    }

    schedulePoll();
  }, pollInterval());
}

/**
 * Reinicia a contagem no ritmo atual. Chamado quando o socket cai ou volta, para o
 * cliente desconectado não esperar um timeout agendado enquanto estava online.
 */
function reschedulePolling(): void {
  if (!polling || sessionLost()) return;

  if (pollTimer !== null) window.clearTimeout(pollTimer);

  schedulePoll();
}

/** Tempo até o próximo poll, lido a cada tick para o ritmo mudar sem reiniciar nada. */
function pollInterval(): number {
  // Sem websocket o polling é o único canal.
  if (!realtimeBound()) return POLL_INTERVAL;

  if (realtimeLive()) return POLL_INTERVAL_PROVEN;

  if (!realtimeDelivered()) return POLL_INTERVAL_UNPROVEN;

  // Caiu depois de funcionar: dá tempo para a reconexão antes de consultar.
  const down = realtimeDownForMs();

  if (down < SOCKET_GRACE_MS) return SOCKET_GRACE_MS - down;

  return chatOnScreen() ? POLL_INTERVAL_DOWN_ON_SCREEN : POLL_INTERVAL_DOWN_OFF_SCREEN;
}

/** Se o canal ativo está na tela agora (ver ChatState#isOnScreen). */
function chatOnScreen(): boolean {
  const activeId = chatState.activeChannelId;

  return activeId !== null && chatState.isOnScreen(activeId);
}

/** Quando rodou a última busca de recuperação; ver CATCH_UP_MIN_MS. */
let lastCatchUp = 0;

/**
 * Busca o que chegou enquanto a aba dormia ou o socket estava fora, no máximo uma
 * vez a cada CATCH_UP_MIN_MS.
 */
function catchUp(): void {
  const now = Date.now();

  if (now - lastCatchUp < CATCH_UP_MIN_MS) return;

  lastCatchUp = now;
  lastChannelPoll = 0;
  poll();
}

/** Quando a lista de canais foi atualizada pela última vez; ver CHANNEL_POLL_INTERVAL. */
let lastChannelPoll = 0;

function poll(): void {
  if (document.hidden) return;
  if (sessionLost()) return;
  if (!chatState.channelsLoaded) return;

  const onScreen = chatOnScreen();

  const now = Date.now();
  const channelFloor = realtimeLive() ? CHANNEL_POLL_INTERVAL_PROVEN : onScreen ? CHANNEL_POLL_INTERVAL : CHANNEL_POLL_INTERVAL_OFF_SCREEN;

  if (now - lastChannelPoll >= channelFloor) {
    lastChannelPoll = now;

    // Forçado: a lista fica em cache na sessão para a navegação não refazer o pedido,
    // e o poller é justamente quem a mantém atual sem websocket.
    chatState.loadChannels(true, backgroundErrorHandler).catch(() => {});
  }

  // Com o socket funcionando e o chat fora da tela, as mensagens chegam pelo socket;
  // fica só a lista de canais no piso acima. Ela cobre quem está num canal "para
  // todos" sem linha de filiação, que não recebe push desse canal.
  if (realtimeLive() && !onScreen) return;

  const activeId = chatState.activeChannelId;

  if (activeId === null) return;

  const stream = chatState.streams[activeId];

  if (!stream || stream.loading) return;

  // Canal fora da tela (gaveta fechada): em vez de buscar, marca o histórico como
  // desatualizado; ele é relido do servidor quando o canal for exibido.
  if (!onScreen) {
    if (stream.loadedInitial) stream.stale = true;

    return;
  }

  // Só o que for mais novo que a última mensagem conhecida.
  const newest = stream.messages[stream.messages.length - 1];

  app.store
    .find<Message[]>(
      'chat-messages',
      {
        filter: {
          channel: activeId,
          ...(newest ? { greaterThan: Number(newest.id()) } : {}),
        },
        sort: 'id',
        page: { limit: 50 },
      },
      undefined,
      { errorHandler: backgroundErrorHandler }
    )
    .then((results) => {
      for (const message of (Array.isArray(results) ? results : []) as Message[]) {
        chatState.upsertMessage(message);
      }

      m.redraw();
    })
    .catch(() => {});

  pollChanges(`channel:${activeId}`, { channel: activeId }, stream.messages);

  // O painel de tópico renderiza do próprio stream, e o filtro do canal exclui
  // respostas de tópico; sem isto o tópico aberto nunca seria consultado.
  const threadId = chatState.activeThreadId;

  if (threadId === null) return;

  const threadStream = chatState.threadStreams[threadId];

  if (!threadStream || threadStream.loading) return;

  const newestReply = threadStream.messages[threadStream.messages.length - 1];

  app.store
    .find<Message[]>(
      'chat-messages',
      {
        filter: {
          thread: threadId,
          ...(newestReply ? { greaterThan: Number(newestReply.id()) } : {}),
        },
        sort: 'id',
        page: { limit: 50 },
      },
      undefined,
      { errorHandler: backgroundErrorHandler }
    )
    .then((results) => {
      for (const message of (Array.isArray(results) ? results : []) as Message[]) {
        chatState.upsertMessage(message);
      }

      m.redraw();
    })
    .catch(() => {});

  pollChanges(`thread:${threadId}`, { thread: threadId }, threadStream.messages);
}

/**
 * Até onde avançou o cursor de mudanças de cada stream. Guardado aqui, não derivado
 * da janela carregada: a edição de uma mensagem fora da janela nunca entra nela, e
 * o cursor recalculado pediria a mesma edição a cada poll.
 */
const changeCursors = new Map<string, number>();

/**
 * Relê as mensagens de um stream que mudaram (reação, edição, exclusão, fixação),
 * que os polls por id mais novo não veem. Com websocket isso vem dos handlers de
 * realtime.ts.
 *
 * Nada é inserido no stream: o store tem um registro por id e o atualiza no lugar,
 * e o stream guarda esses mesmos objetos. Inserir encaixaria uma mensagem de fora
 * da janela no meio dela.
 */
function pollChanges(key: string, filter: Record<string, unknown>, messages: Message[]): void {
  const since = changeCursors.get(key) ?? newestChange(messages);

  if (since === null) return;

  app.store
    .find<Message[]>(
      'chat-messages',
      {
        filter: { ...filter, updatedSince: since },
        sort: 'id',
        page: { limit: 50 },
      },
      undefined,
      { errorHandler: backgroundErrorHandler }
    )
    .then((results) => {
      const advanced = newestChange((Array.isArray(results) ? results : []) as Message[]);

      // Só avança. Uma página cortada no limite pode voltar com máximo menor que o
      // cursor, e recuar repetiria as mesmas linhas para sempre.
      if (advanced !== null && advanced > since) {
        changeCursors.set(key, advanced);
      } else {
        changeCursors.set(key, since);
      }

      m.redraw();
    })
    .catch(() => {});
}

/**
 * O `updatedAt` mais recente de um conjunto de mensagens, em unix timestamp. Valor
 * do servidor, não do relógio do navegador: um relógio adiantado pediria mudanças
 * de um momento que ainda não aconteceu.
 */
function newestChange(messages: Message[]): number | null {
  let newest = 0;

  for (const message of messages) {
    const at = message.updatedAt()?.getTime();

    if (at && at > newest) newest = at;
  }

  return newest > 0 ? Math.floor(newest / 1000) : null;
}
