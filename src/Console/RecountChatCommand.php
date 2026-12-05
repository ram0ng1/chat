<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Console;

use Flarum\Console\AbstractCommand;
use Ramon\Chat\Service\CounterRepair;
use Symfony\Component\Console\Input\InputOption;

/**
 * Recalcula os caches de contagem do chat a partir das tabelas. Para rodar depois
 * de mexer no banco à mão, de uma importação ou se algum número parecer errado.
 * Não apaga mensagens; só remove tópicos que já não têm nenhuma.
 */
class RecountChatCommand extends AbstractCommand
{
    public function __construct(
        protected CounterRepair $repair
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->setName('chat:recount')
            ->setDescription('Recalculate chat counters (messages, members, thread replies, unread) from the database.')
            ->addOption('channel', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these channel ids (repeatable).');
    }

    #[\Override]
    protected function fire(): int
    {
        /** @var list<string> $option */
        $option = (array) $this->input->getOption('channel');
        $channelIds = null;

        if ($option !== []) {
            $channelIds = [];

            foreach ($option as $value) {
                if (! ctype_digit($value)) {
                    $this->error('Invalid channel id: '.$value);

                    return 1;
                }

                $channelIds[] = (int) $value;
            }
        }

        $result = $this->repair->repair($channelIds);

        $this->info(sprintf(
            'Recounted %d channel(s), %d thread(s) and %d membership(s); removed %d empty thread(s).',
            $result['channels'],
            $result['threads'],
            $result['memberships'],
            $result['orphanedThreads']
        ));

        return 0;
    }
}
