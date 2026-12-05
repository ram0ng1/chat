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
 * "X saiu de #canal, e agora você é o dono." Vai ao moderador herdeiro.
 *
 * Só ids; o nome vem do canal (subject). O id do herdeiro separa uma sucessão
 * da outra no NotificationSyncer.
 */
class OwnershipInheritedBlueprint implements AlertableInterface, BlueprintInterface
{
    public function __construct(
        public Channel $channel,
        public User $owner,
        public ?User $previousOwner = null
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
        return $this->previousOwner;
    }

    #[\Override]
    public function getData(): array
    {
        return [
            'channelId' => (int) $this->channel->id,
            'userId'    => (int) $this->owner->id,
        ];
    }

    #[\Override]
    public static function getType(): string
    {
        return 'chatOwnershipInherited';
    }

    #[\Override]
    public static function getSubjectModel(): string
    {
        return Channel::class;
    }
}
