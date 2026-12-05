<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Search\Filter;

use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;

/**
 * `filter[thread]=1`: todas as mensagens da thread, raiz inclusa.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class MessageThreadFilter implements FilterInterface
{
    #[\Override]
    public function getFilterKey(): string
    {
        return 'thread';
    }

    #[\Override]
    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $threadId = (int) (is_array($value) ? reset($value) : $value);

        if ($threadId <= 0) {
            return;
        }

        $state->getQuery()->where('chat_messages.thread_id', $negate ? '!=' : '=', $threadId);
    }
}
