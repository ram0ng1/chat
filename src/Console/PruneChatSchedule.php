<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Console;

use Illuminate\Console\Scheduling\Event;

class PruneChatSchedule
{
    public function __invoke(Event $event): void
    {
        // 03:30 mantém um job destrutivo longe do horário de pico.
        // Sem sobreposição: numa base grande a rodada pode passar de 24 h, e duas
        // ao mesmo tempo apagariam e recontariam as mesmas linhas.
        $event->daily()->at('03:30')->withoutOverlapping();
    }
}
