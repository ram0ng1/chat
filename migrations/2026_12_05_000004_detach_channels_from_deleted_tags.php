<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

/**
 * Canais que apontam para uma tag que não existe mais ficam privados e sem tag,
 * como faz o `Listener\DetachDeletedTag` daqui em diante.
 *
 * Só roda com a tabela `tags` presente: sem ela não dá para saber o que é órfão,
 * e os canais seguem ocultos como antes. Os anexos desses canais saem do disco
 * público na varredura de hora em hora (`chat:uploads:privatize-pending`).
 *
 * O `down` não faz nada: a tag foi apagada, não há vínculo para devolver.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('chat_channels') || ! $schema->hasTable('tags')) {
            return;
        }

        $schema->getConnection()->table('chat_channels')
            ->whereNotNull('tag_id')
            ->whereNotExists(function ($sub) {
                $sub->selectRaw(1)
                    ->from('tags')
                    ->whereColumn('tags.id', 'chat_channels.tag_id');
            })
            ->update(['tag_id' => null, 'is_private' => true]);
    },

    'down' => function (Builder $schema) {
        //
    },
];
