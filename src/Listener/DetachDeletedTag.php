<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Listener;

use Flarum\Database\AbstractModel;
use Psr\Log\LoggerInterface;
use Ramon\Chat\Channel;
use Ramon\Chat\Service\UploadPrivacy;

/**
 * Tag apagada: os canais dela viram privados e perdem o vínculo.
 *
 * Sem isso o canal ficava apontando para uma tag que não existe. Ninguém o via
 * (a visibilidade falha fechada), e no SQLite o id podia ser reaproveitado por
 * uma tag nova, cujas permissões o canal herdaria.
 *
 * Zerar só o `tag_id` abriria o canal para o fórum todo, porque canal de
 * categoria sem tag é público. Privado, ele fica com os membros, e o admin pode
 * vinculá-lo a outra tag ou abri-lo.
 *
 * Tipado de forma solta para não citar classe de uma extensão que pode faltar;
 * só é registrado com o flarum/tags ativo.
 */
class DetachDeletedTag
{
    public function __construct(
        protected UploadPrivacy $privacy,
        protected LoggerInterface $log
    ) {
    }

    public function whenTagDeleted(AbstractModel $tag): void
    {
        Channel::query()
            ->where('tag_id', $tag->getKey())
            ->each(function (Channel $channel) {
                $channel->tag_id = null;
                $channel->is_private = true;
                $channel->save();

                try {
                    $this->privacy->privatizeChannel($channel);
                } catch (\Throwable $e) {
                    // A tag já foi apagada e isso não pode falhar; a varredura de hora
                    // em hora encontra os anexos.
                    $this->log->error('[ramon-chat] could not privatize the uploads of a channel whose tag was deleted', [
                        'channel' => $channel->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            });
    }
}
