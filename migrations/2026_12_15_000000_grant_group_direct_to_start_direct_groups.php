<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

/**
 * `ramon-chat.groupDirect` separa a conversa em grupo da conversa a dois. Até
 * aqui `startDirect` cobria as duas, então quem já a tinha recebe a nova: a
 * atualização não tira de ninguém o que fazia ontem.
 */
return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();

        $groups = $db->table('group_permission')
            ->where('permission', 'ramon-chat.startDirect')
            ->pluck('group_id');

        foreach ($groups as $groupId) {
            $db->table('group_permission')->insertOrIgnore([
                'group_id'   => $groupId,
                'permission' => 'ramon-chat.groupDirect',
            ]);
        }
    },

    'down' => function (Builder $schema) {
        $schema->getConnection()->table('group_permission')
            ->where('permission', 'ramon-chat.groupDirect')
            ->delete();
    },
];
