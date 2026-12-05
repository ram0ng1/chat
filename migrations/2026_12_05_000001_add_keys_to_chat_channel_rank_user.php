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
 * Chave primária e FK composta em `chat_channel_rank_user`.
 *
 * O canal é determinado pelo cargo (`rank_id → channel_id`). A coluna fica como
 * cópia de consulta (os cargos do canal saem numa query só), mas agora o banco
 * garante que ela é a do cargo: FK `(rank_id, channel_id)` para
 * `chat_channel_ranks(id, channel_id)`. A PK `(rank_id, user_id)` atende ao
 * `sql_require_primary_key` do MySQL gerenciado e à replicação por linha.
 *
 * Antes das chaves, a cópia divergente é corrigida pela do cargo. Se o usuário
 * já tinha a linha certa do mesmo cargo, a divergente é removida.
 *
 * A FK usa o nome padrão e é removida pelas colunas: o SQLite não guarda nome
 * de FK.
 */
$ranksUnique = 'chat_channel_ranks_id_channel_unique';
$rankIndex = 'chat_rank_user_rank_channel_index';

return [
    'up' => function (Builder $schema) use ($rankIndex, $ranksUnique) {
        if (! $schema->hasTable('chat_channel_rank_user') || $schema->hasIndex('chat_channel_rank_user', ['rank_id', 'user_id'], 'primary')) {
            return;
        }

        $db = $schema->getConnection();

        $db->table('chat_channel_rank_user')
            ->join('chat_channel_ranks', 'chat_channel_ranks.id', '=', 'chat_channel_rank_user.rank_id')
            ->whereColumn('chat_channel_ranks.channel_id', '<>', 'chat_channel_rank_user.channel_id')
            ->select([
                'chat_channel_rank_user.rank_id',
                'chat_channel_rank_user.user_id',
                'chat_channel_rank_user.channel_id',
                'chat_channel_ranks.channel_id as rank_channel_id',
            ])
            ->get()
            ->each(function ($row) use ($db) {
                $wrong = $db->table('chat_channel_rank_user')
                    ->where('rank_id', $row->rank_id)
                    ->where('user_id', $row->user_id)
                    ->where('channel_id', $row->channel_id);

                $hasRight = $db->table('chat_channel_rank_user')
                    ->where('rank_id', $row->rank_id)
                    ->where('user_id', $row->user_id)
                    ->where('channel_id', $row->rank_channel_id)
                    ->exists();

                $hasRight ? $wrong->delete() : $wrong->update(['channel_id' => $row->rank_channel_id]);
            });

        $schema->table('chat_channel_ranks', function (Blueprint $table) use ($ranksUnique) {
            $table->unique(['id', 'channel_id'], $ranksUnique);
        });

        $schema->table('chat_channel_rank_user', function (Blueprint $table) use ($rankIndex) {
            $table->primary(['rank_id', 'user_id']);

            // Índice da FK com nome próprio: o MySQL criaria um com o nome da FK, que
            // o `down` não removeria.
            $table->index(['rank_id', 'channel_id'], $rankIndex);

            $table->foreign(['rank_id', 'channel_id'])
                ->references(['id', 'channel_id'])
                ->on('chat_channel_ranks')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
        });
    },

    'down' => function (Builder $schema) use ($rankIndex, $ranksUnique) {
        if (! $schema->hasTable('chat_channel_rank_user') || ! $schema->hasIndex('chat_channel_rank_user', ['rank_id', 'user_id'], 'primary')) {
            return;
        }

        $schema->table('chat_channel_rank_user', function (Blueprint $table) {
            $table->dropForeign(['rank_id', 'channel_id']);
        });

        $schema->table('chat_channel_rank_user', function (Blueprint $table) use ($rankIndex) {
            $table->dropIndex($rankIndex);
            $table->dropPrimary();
        });

        $schema->table('chat_channel_ranks', function (Blueprint $table) use ($ranksUnique) {
            $table->dropUnique($ranksUnique);
        });
    },
];
