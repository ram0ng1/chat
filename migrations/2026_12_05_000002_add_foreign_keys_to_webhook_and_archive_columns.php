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
 * FKs que faltavam em duas colunas de referência:
 *
 * - `chat_messages.webhook_id` → `chat_webhooks.id`: apagar o webhook deixava o id
 *   pendurado. A mensagem fica (é do canal) e perde só o vínculo.
 * - `chat_channels.archived_discussion_id` → `discussions.id`: a discussão é do
 *   core e sempre existe. Apagada, o canal deixa de apontar para ela.
 *
 * Os ids órfãos de hoje são zerados antes, senão a FK é recusada.
 *
 * Ficam sem FK, por decisão: `last_message_id` (canal e thread),
 * `original_message_id` e `last_read_message_id` (canal e thread). São ponteiros
 * circulares para `chat_messages`, regravados a cada mensagem; o código os trata
 * como dica, e o recálculo dos contadores os corrige.
 *
 * As FKs usam o nome padrão e são achadas e removidas pelas colunas: o SQLite
 * não guarda nome de FK.
 */
$keys = [
    ['chat_messages', 'webhook_id', 'chat_webhooks'],
    ['chat_channels', 'archived_discussion_id', 'discussions'],
];

$hasForeign = function (Builder $schema, string $table, string $column): bool {
    foreach ($schema->getForeignKeys($table) as $key) {
        if ($key['columns'] === [$column]) {
            return true;
        }
    }

    return false;
};

return [
    'up' => function (Builder $schema) use ($keys, $hasForeign) {
        $db = $schema->getConnection();

        foreach ($keys as [$table, $column, $parent]) {
            if (! $schema->hasTable($table) || ! $schema->hasTable($parent) || $hasForeign($schema, $table, $column)) {
                continue;
            }

            $db->table($table)
                ->whereNotNull($column)
                ->whereNotExists(function ($sub) use ($table, $column, $parent) {
                    $sub->selectRaw(1)
                        ->from($parent)
                        ->whereColumn("$parent.id", "$table.$column");
                })
                ->update([$column => null]);

            $schema->table($table, function (Blueprint $blueprint) use ($column, $parent) {
                // Índice próprio: atende ao `on delete set null` e não depende do que
                // o MySQL cria sozinho (e deixaria para trás no `down`).
                $blueprint->index($column);
                $blueprint->foreign($column)->references('id')->on($parent)->nullOnDelete();
            });
        }
    },

    'down' => function (Builder $schema) use ($keys, $hasForeign) {
        foreach ($keys as [$table, $column]) {
            if (! $schema->hasTable($table) || ! $hasForeign($schema, $table, $column)) {
                continue;
            }

            $schema->table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->dropForeign([$column]);
            });

            $schema->table($table, function (Blueprint $blueprint) use ($column) {
                $blueprint->dropIndex([$column]);
            });
        }
    },
];
