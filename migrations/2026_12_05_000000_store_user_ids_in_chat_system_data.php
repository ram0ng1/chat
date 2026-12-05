<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;

/**
 * Troca os nomes gravados em `chat_messages.system_data` pelos ids das contas.
 *
 * O nome depende do usuário, não da mensagem (3FN): a cópia ficava velha quando
 * a pessoa se renomeava, e o GDPR precisava varrer o JSON pelo nome. Agora o
 * payload guarda `userId`/`actorId` e o nome é lido ao mostrar.
 *
 * `username` vira `userId` e `actor` vira `actorId` quando o nome casa com
 * exatamente uma conta (pelo `username` e, se existir, pelo `nickname`). Nome sem
 * conta correspondente fica como está e é mostrado assim. Payload que já tinha o
 * id (o aviso de discussão) só perde a cópia do nome. Idempotente.
 *
 * O `down` grava de volta o nome atual de cada id, mantendo os ids.
 */
$pairs = ['username' => 'userId', 'actor' => 'actorId'];

$rows = function (ConnectionInterface $db) {
    return $db->table('chat_messages')
        ->whereIn('type', ['system', 'bot'])
        ->whereNotNull('system_data')
        ->select(['id', 'system_data']);
};

return [
    'up' => function (Builder $schema) use ($pairs, $rows) {
        if (! $schema->hasTable('chat_messages')) {
            return;
        }

        $db = $schema->getConnection();
        $hasNickname = $schema->hasColumn('users', 'nickname');

        /** @var array<string, int|null> $cache */
        $cache = [];

        $idFor = function (string $name) use ($db, $hasNickname, &$cache): ?int {
            if (array_key_exists($name, $cache)) {
                return $cache[$name];
            }

            $ids = $db->table('users')->where('username', $name)->limit(2)->pluck('id')->all();

            if ($ids === [] && $hasNickname) {
                $ids = $db->table('users')->where('nickname', $name)->limit(2)->pluck('id')->all();
            }

            return $cache[$name] = count($ids) === 1 ? (int) $ids[0] : null;
        };

        $rows($db)->chunkById(500, function ($messages) use ($db, $pairs, $idFor) {
            foreach ($messages as $message) {
                $data = json_decode((string) $message->system_data, true);

                if (! is_array($data)) {
                    continue;
                }

                $changed = false;

                foreach ($pairs as $nameKey => $idKey) {
                    if (! isset($data[$nameKey]) || ! is_string($data[$nameKey])) {
                        continue;
                    }

                    $id = isset($data[$idKey]) && is_numeric($data[$idKey])
                        ? (int) $data[$idKey]
                        : $idFor($data[$nameKey]);

                    if ($id !== null) {
                        $data[$idKey] = $id;
                        unset($data[$nameKey]);
                        $changed = true;
                    }
                }

                if ($changed) {
                    $db->table('chat_messages')->where('id', $message->id)->update(['system_data' => json_encode($data)]);
                }
            }
        }, 'id');
    },

    'down' => function (Builder $schema) use ($pairs, $rows) {
        if (! $schema->hasTable('chat_messages')) {
            return;
        }

        $db = $schema->getConnection();
        $hasNickname = $schema->hasColumn('users', 'nickname');

        $rows($db)->chunkById(500, function ($messages) use ($db, $pairs, $hasNickname) {
            foreach ($messages as $message) {
                $data = json_decode((string) $message->system_data, true);

                if (! is_array($data)) {
                    continue;
                }

                $changed = false;

                foreach ($pairs as $nameKey => $idKey) {
                    if (isset($data[$nameKey]) || ! isset($data[$idKey]) || ! is_numeric($data[$idKey])) {
                        continue;
                    }

                    $user = $db->table('users')->where('id', (int) $data[$idKey])->first();
                    $nickname = $hasNickname && $user !== null ? (string) ($user->nickname ?? '') : '';

                    $data[$nameKey] = $user === null ? '[deleted]' : ($nickname !== '' ? $nickname : $user->username);
                    $changed = true;
                }

                if ($changed) {
                    $db->table('chat_messages')->where('id', $message->id)->update(['system_data' => json_encode($data)]);
                }
            }
        }, 'id');
    },
];
