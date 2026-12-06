<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Search;

use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchCriteria;
use Ramon\Chat\Search\Filter\MessageChannelFilter;
use Ramon\Chat\Search\Filter\MessageIncludeThreadRepliesFilter;

/**
 * No fluxo de um canal, a thread aparece só pela raiz; as respostas ficam no
 * painel da thread. `filter[includeThreadReplies]=1` desliga isso (lista de
 * fixadas).
 *
 * É mutator, não filtro: filtros rodam na ordem dos parâmetros e não veem os
 * outros, então o de canal não saberia se a exceção foi pedida.
 */
class ExcludeThreadReplies
{
    public function __invoke(DatabaseSearchState $search, SearchCriteria $criteria): void
    {
        $filters = $criteria->filters;

        if (! isset($filters['channel']) || MessageChannelFilter::channelId($filters['channel']) <= 0) {
            return;
        }

        if (MessageIncludeThreadRepliesFilter::isOn($filters[MessageIncludeThreadRepliesFilter::KEY] ?? null)) {
            return;
        }

        // A raiz também tem thread_id; fica ela, saem as respostas.
        $search->getQuery()->where(function ($query) {
            $query->whereNull('chat_messages.thread_id')
                ->orWhereExists(function ($sub) {
                    $sub->selectRaw(1)
                        ->from('chat_threads')
                        ->whereColumn('chat_threads.id', 'chat_messages.thread_id')
                        ->whereColumn('chat_threads.original_message_id', 'chat_messages.id');
                });
        });
    }
}
