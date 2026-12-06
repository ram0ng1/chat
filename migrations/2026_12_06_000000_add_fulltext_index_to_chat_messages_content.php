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
 * Índice de texto em `chat_messages.content` para o MessageTextFilter, como o
 * core faz em `posts.content`:
 * - MySQL/MariaDB: índice `FULLTEXT`, que o `MATCH ... AGAINST` exige;
 * - PostgreSQL: índice GIN sobre `to_tsvector(<configuração>, content)`, com a
 *   configuração de busca do fórum (`pgsql_search_configuration`) no momento da
 *   migration. Se o admin trocar a configuração depois, a busca continua certa,
 *   só deixa de usar o índice (o mesmo que acontece com os posts do core);
 * - SQLite: nada, a busca vai por `LIKE`.
 *
 * Em tabela grande o MySQL reconstrói a tabela para criar o índice; pode
 * demorar alguns minutos na atualização.
 */
return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();
        $driver = $db->getDriverName();

        if ($driver === 'sqlite') {
            return;
        }

        $language = null;

        if ($driver === 'pgsql') {
            $configured = $db->table('settings')
                ->where('key', 'pgsql_search_configuration')
                ->value('value');

            // O nome vai para o DDL como literal; só aceita identificador simples.
            $language = is_string($configured) && preg_match('/^[a-z_][a-z0-9_]*$/i', $configured)
                ? $configured
                : 'english';
        }

        $schema->table('chat_messages', function (Blueprint $table) use ($language) {
            $index = $table->fullText('content');

            if ($language !== null) {
                $index->language($language);
            }
        });
    },

    'down' => function (Builder $schema) {
        if ($schema->getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        $schema->table('chat_messages', function (Blueprint $table) {
            $table->dropFullText(['content']);
        });
    },
];
