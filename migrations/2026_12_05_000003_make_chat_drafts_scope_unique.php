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
 * Um rascunho por usuário, canal e thread, garantido pelo banco também para o
 * rascunho do canal (`thread_id` null).
 *
 * O índice único antigo incluía `thread_id`, mas MySQL, MariaDB, SQLite e
 * PostgreSQL antes do 15 tratam NULL como distinto: duas abas salvando juntas
 * gravavam dois rascunhos do canal. A coluna gerada `thread_scope` vale
 * `thread_id` ou 0, nunca null, e entra no lugar de `thread_id` no índice. Ela é
 * virtual onde dá e gravada no PostgreSQL, que não tem coluna virtual. `thread_id`
 * continua com a FK para a thread.
 *
 * Antes do índice, os rascunhos de canal repetidos são reduzidos ao mais recente.
 */
$oldUnique = 'chat_drafts_scope_unique';
$newUnique = 'chat_drafts_thread_scope_unique';

return [
    'up' => function (Builder $schema) use ($oldUnique, $newUnique) {
        if (! $schema->hasTable('chat_drafts') || $schema->hasColumn('chat_drafts', 'thread_scope')) {
            return;
        }

        $db = $schema->getConnection();

        $db->table('chat_drafts')
            ->whereNull('thread_id')
            ->select(['user_id', 'channel_id'])
            ->groupBy(['user_id', 'channel_id'])
            ->havingRaw('count(*) > 1')
            ->get()
            ->each(function ($scope) use ($db) {
                $drafts = $db->table('chat_drafts')
                    ->where('user_id', $scope->user_id)
                    ->where('channel_id', $scope->channel_id)
                    ->whereNull('thread_id');

                $keep = (clone $drafts)->orderByDesc('updated_at')->orderByDesc('id')->value('id');

                $drafts->where('id', '<>', $keep)->delete();
            });

        $stored = $db->getDriverName() === 'pgsql';

        $schema->table('chat_drafts', function (Blueprint $table) use ($stored) {
            $column = $table->unsignedInteger('thread_scope');

            $stored
                ? $column->storedAs('coalesce(thread_id, 0)')
                : $column->virtualAs('coalesce(thread_id, 0)');
        });

        // Índice novo antes de tirar o antigo: no MySQL, o antigo serve à FK de
        // `user_id` até existir outro que comece pela mesma coluna.
        $schema->table('chat_drafts', function (Blueprint $table) use ($newUnique) {
            $table->unique(['user_id', 'channel_id', 'thread_scope'], $newUnique);
        });

        $schema->table('chat_drafts', function (Blueprint $table) use ($oldUnique) {
            $table->dropUnique($oldUnique);
        });
    },

    'down' => function (Builder $schema) use ($oldUnique, $newUnique) {
        if (! $schema->hasTable('chat_drafts') || ! $schema->hasColumn('chat_drafts', 'thread_scope')) {
            return;
        }

        $schema->table('chat_drafts', function (Blueprint $table) use ($oldUnique) {
            $table->unique(['user_id', 'channel_id', 'thread_id'], $oldUnique);
        });

        $schema->table('chat_drafts', function (Blueprint $table) use ($newUnique) {
            $table->dropUnique($newUnique);
        });

        $schema->table('chat_drafts', function (Blueprint $table) {
            $table->dropColumn('thread_scope');
        });
    },
];
