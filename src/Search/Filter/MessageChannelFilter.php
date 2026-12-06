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
 * `filter[channel]=1`: as mensagens de um canal.
 *
 * Tirar as respostas de thread (a thread aparece só pela raiz) é do
 * Search\ExcludeThreadReplies, que roda depois de todos os filtros: só ali dá
 * para saber se o pedido trouxe `filter[includeThreadReplies]`.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class MessageChannelFilter implements FilterInterface
{
    #[\Override]
    public function getFilterKey(): string
    {
        return 'channel';
    }

    #[\Override]
    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $channelId = self::channelId($value);

        if ($channelId <= 0) {
            return;
        }

        $state->getQuery()->where('chat_messages.channel_id', $negate ? '!=' : '=', $channelId);
    }

    /**
     * @param  string|array<mixed>  $value
     */
    public static function channelId(string|array $value): int
    {
        $value = is_array($value) ? reset($value) : $value;

        return is_numeric($value) ? (int) $value : 0;
    }
}
