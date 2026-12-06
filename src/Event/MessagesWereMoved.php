<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Event;

use Flarum\User\User;
use Ramon\Chat\Channel;

/**
 * Uma movimentação inteira, após o commit, agrupada pelo canal de origem.
 *
 * Sai depois dos MessageWasMoved de cada mensagem, que também só disparam após o
 * commit (Service\MessageMover). Este serve ao push do websocket, que assim manda
 * um evento só, já com as não lidas recontadas.
 */
class MessagesWereMoved
{
    /**
     * @param  array<int, int[]>  $messageIdsBySource  id do canal de origem => ids movidos
     * @param  array<int, Channel>  $sources            id do canal de origem => canal
     * @param  array<int, int>  $threadIds             id da mensagem => thread que ela deixou
     */
    public function __construct(
        public array $messageIdsBySource,
        public array $sources,
        public Channel $target,
        public array $threadIds = [],
        public ?User $actor = null
    ) {
    }
}
