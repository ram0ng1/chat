<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Notification;

use Flarum\Database\AbstractModel;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\User\User;
use Ramon\Chat\Channel;

/**
 * "X mandou mensagem para você", no sino.
 *
 * Sem o texto da mensagem: a linha fica visível na lista de notificações e no
 * toast, onde mais alguém pode estar olhando a tela. Uma linha por conversa e
 * remetente; Listener\SendChatNotifications decide quando ela volta a tocar.
 */
class DirectMessageBlueprint implements AlertableInterface, BlueprintInterface
{
    public function __construct(
        public Channel $channel,
        public User $sender
    ) {
    }

    #[\Override]
    public function getSubject(): ?AbstractModel
    {
        return $this->channel;
    }

    #[\Override]
    public function getFromUser(): ?User
    {
        return $this->sender;
    }

    #[\Override]
    public function getData(): array
    {
        return [
            'channelId' => (int) $this->channel->id,
        ];
    }

    #[\Override]
    public static function getType(): string
    {
        return 'chatDirectMessage';
    }

    #[\Override]
    public static function getSubjectModel(): string
    {
        return Channel::class;
    }
}
