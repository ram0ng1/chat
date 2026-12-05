<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Ramon\Chat\Channel;
use Ramon\Chat\ChannelUser;
use Ramon\Chat\Draft;
use Ramon\Chat\Thread;
use Ramon\Chat\ThreadUser;

/**
 * O único lugar que recalcula os caches derivados das mensagens e memberships:
 * `messages_count`, `last_message_*` e `user_count` do canal, `replies_count` e
 * `last_message_*` do tópico e as não lidas de cada membership.
 *
 * Esses caches são exceção documentada à regra de não guardar atributo derivado,
 * como o `comment_count` do core: cada um tem um ponto de escrita no dia a dia
 * (CountsMessagesAtomically, MembershipManager, UnreadTracker) e é recalculado
 * aqui depois de operações em lote. Usado por `chat:recount`, `chat:prune` e pelo
 * apagamento do GDPR.
 *
 * `deliveries_count` do webhook fica de fora: é histórico e não deriva de nada que
 * continue no banco.
 */
class CounterRepair
{
    public function __construct(
        protected UnreadTracker $unread
    ) {
    }

    /**
     * @param  int[]|null  $channelIds  null percorre todos os canais
     * @param  bool  $onlyPendingUnread  recalcula só memberships com não lidas; basta
     *                                   quando o lote apenas removeu mensagens
     * @return array{orphanedThreads: int, channels: int, threads: int, memberships: int}
     */
    public function repair(?array $channelIds = null, bool $onlyPendingUnread = false): array
    {
        if ($channelIds !== null) {
            $channelIds = array_values(array_unique(array_map('intval', $channelIds)));

            if ($channelIds === []) {
                return ['orphanedThreads' => 0, 'channels' => 0, 'threads' => 0, 'memberships' => 0];
            }
        }

        $result = ['orphanedThreads' => $this->deleteOrphanedThreads($channelIds), 'channels' => 0, 'threads' => 0, 'memberships' => 0];

        Channel::query()
            ->when($channelIds !== null, fn ($query) => $query->whereIn('id', $channelIds))
            ->each(function (Channel $channel) use (&$result) {
                $channel->refreshMetadata()->save();
                $result['channels']++;
            });

        Thread::query()
            ->when($channelIds !== null, fn ($query) => $query->whereIn('channel_id', $channelIds))
            ->each(function (Thread $thread) use (&$result) {
                $thread->refreshMetadata()->save();
                $result['threads']++;
            });

        ChannelUser::query()
            ->when($channelIds !== null, fn ($query) => $query->whereIn('channel_id', $channelIds))
            ->whereNull('left_at')
            ->when($onlyPendingUnread, fn ($query) => $query->where(
                fn ($query) => $query->where('unread_count', '>', 0)->orWhere('unread_mentions_count', '>', 0)
            ))
            ->each(function (ChannelUser $membership) use (&$result) {
                $this->unread->recalculate($membership)->save();
                $result['memberships']++;
            });

        return $result;
    }

    /**
     * Apaga tópicos sem nenhuma mensagem: nem a raiz nem respostas. Sobram assim
     * quando a retenção ou o GDPR levam todas as mensagens de um tópico parado; a
     * lista de tópicos mostraria um item vazio.
     *
     * As linhas de leitura e os rascunhos do tópico saem junto. Nos bancos com FK
     * isso é cascata; o SQLite do Flarum não aplica FKs, por isso é explícito.
     *
     * @param  int[]|null  $channelIds
     */
    public function deleteOrphanedThreads(?array $channelIds = null): int
    {
        $deleted = 0;

        Thread::query()
            ->when($channelIds !== null, fn ($query) => $query->whereIn('channel_id', $channelIds))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('chat_messages')
                ->whereColumn('chat_messages.id', 'chat_threads.original_message_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('chat_messages')
                ->whereColumn('chat_messages.thread_id', 'chat_threads.id'))
            ->select('id')
            ->chunkById(500, function ($threads) use (&$deleted) {
                $ids = $threads->pluck('id')->all();

                ThreadUser::query()->whereIn('thread_id', $ids)->delete();
                Draft::query()->whereIn('thread_id', $ids)->delete();
                Thread::query()->whereIn('id', $ids)->delete();

                $deleted += count($ids);
            });

        return $deleted;
    }
}
