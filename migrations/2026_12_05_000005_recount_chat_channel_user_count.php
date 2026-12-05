<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

/**
 * Recalcula `chat_channels.user_count` pela regra única (membership ativa e visível,
 * veja ChannelUser::whereCounted).
 *
 * A migration 2026_08_02_000000 recontou sem filtrar `hidden`, e canais tocados por
 * ela ficaram contando moderadores ocultos. Migration publicada não se edita, então
 * a correção vem aqui. A regra está repetida em vez de chamar o model, para esta
 * migration não mudar de sentido se o model mudar.
 *
 * Um único UPDATE com subconsulta; pode rodar de novo. Sem `down`: o valor anterior
 * estava errado e não há o que restaurar.
 */
return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();

        $members = $db->table('chat_channel_user')
            ->selectRaw('count(*)')
            ->whereColumn('chat_channel_user.channel_id', 'chat_channels.id')
            ->whereNull('chat_channel_user.left_at')
            ->where('chat_channel_user.hidden', false);

        $db->table('chat_channels')->update(['user_count' => $members]);
    },

    'down' => function () {
    },
];
