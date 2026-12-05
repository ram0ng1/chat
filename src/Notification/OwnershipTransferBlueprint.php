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
use Ramon\Chat\ChannelTransfer;

/**
 * "X quer passar #canal para você", com aceitar e recusar na linha.
 *
 * Só ids. O id da transferência separa um pedido do outro, para que fechar um
 * não tire outro do sino (ver NotifyOwnershipTransfers).
 */
class OwnershipTransferBlueprint implements AlertableInterface, BlueprintInterface
{
    public function __construct(
        public Channel $channel,
        public ChannelTransfer $transfer,
        public ?User $from = null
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
        return $this->from;
    }

    #[\Override]
    public function getData(): array
    {
        return [
            'channelId'  => (int) $this->channel->id,
            'transferId' => (int) $this->transfer->id,
        ];
    }

    #[\Override]
    public static function getType(): string
    {
        return 'chatOwnershipTransfer';
    }

    #[\Override]
    public static function getSubjectModel(): string
    {
        return Channel::class;
    }
}
