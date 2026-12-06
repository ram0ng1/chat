<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * O índice só de `message_id` em `chat_message_reactions` repete o começo do
 * `unique(message_id, user_id, emoji)`: toda busca por mensagem já usa o
 * unique, e a FK de `message_id` também se apoia nele. Sobrava só o custo em
 * cada reação gravada.
 */
return [
    'up' => function (Builder $schema) {
        $schema->table('chat_message_reactions', function (Blueprint $table) {
            $table->dropIndex(['message_id']);
        });
    },

    'down' => function (Builder $schema) {
        $schema->table('chat_message_reactions', function (Blueprint $table) {
            $table->index('message_id');
        });
    },
];
