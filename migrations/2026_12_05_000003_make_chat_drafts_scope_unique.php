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
 * gravavam dois rascunhos do canal. O índice novo usa `coalesce(thread_id, 0)`,
 * que nunca é null, no lugar de `thread_id`:
 *
 * - MySQL, MariaDB e SQLite: coluna virtual `thread_scope` com essa expressão.
 * - PostgreSQL: índice único de expressão, sem coluna. Coluna gerada só existe a
 *   partir do PostgreSQL 12, e a extensão ainda roda no 10.
 *
 * `thread_id` continua com a FK para a thread.
 *
 * Antes do índice, os rascunhos de canal repetidos são reduzidos ao mais recente.
 */
$oldUnique = 'chat_drafts_scope_unique';
$newUnique = 'chat_drafts_thread_scope_unique';

$applied = function (Builder $schema) use ($newUnique): bool {
    return $schema->getConnection()->getDriverName() === 'pgsql'
        ? $schema->hasIndex('chat_drafts', $newUnique)
        : $schema->hasColumn('chat_drafts', 'thread_scope');
};

return [
    'up' => function (Builder $schema) use ($oldUnique, $newUnique, $applied) {
        if (! $schema->hasTable('chat_drafts') || $applied($schema)) {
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

        // Índice novo antes de tirar o antigo: no MySQL, o antigo serve à FK de
        // `user_id` até existir outro que comece pela mesma coluna.
        if ($db->getDriverName() === 'pgsql') {
            $db->statement(sprintf(
                'create unique index %s on %s (user_id, channel_id, (coalesce(thread_id, 0)))',
                $db->getQueryGrammar()->wrap($newUnique),
                $db->getQueryGrammar()->wrapTable('chat_drafts')
            ));
        } else {
            $schema->table('chat_drafts', function (Blueprint $table) {
                $table->unsignedInteger('thread_scope')->virtualAs('coalesce(thread_id, 0)');
            });

            $schema->table('chat_drafts', function (Blueprint $table) use ($newUnique) {
                $table->unique(['user_id', 'channel_id', 'thread_scope'], $newUnique);
            });
        }

        $schema->table('chat_drafts', function (Blueprint $table) use ($oldUnique) {
            $table->dropUnique($oldUnique);
        });
    },

    'down' => function (Builder $schema) use ($oldUnique, $newUnique, $applied) {
        if (! $schema->hasTable('chat_drafts') || ! $applied($schema)) {
            return;
        }

        $db = $schema->getConnection();

        $schema->table('chat_drafts', function (Blueprint $table) use ($oldUnique) {
            $table->unique(['user_id', 'channel_id', 'thread_id'], $oldUnique);
        });

        if ($db->getDriverName() === 'pgsql') {
            $db->statement('drop index '.$db->getQueryGrammar()->wrap($newUnique));

            return;
        }

        $schema->table('chat_drafts', function (Blueprint $table) use ($newUnique) {
            $table->dropUnique($newUnique);
        });

        $schema->table('chat_drafts', function (Blueprint $table) {
            $table->dropColumn('thread_scope');
        });
    },
];
