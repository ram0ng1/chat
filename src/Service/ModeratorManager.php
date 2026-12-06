<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\Translator;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Ramon\Chat\Channel;
use Ramon\Chat\Event\ChannelModeratorChanged;

/**
 * Dá e tira o papel de moderador do canal. O que o papel permite é do
 * ChannelOwnership; quem pode conceder, da ChannelPolicy::manageModerators,
 * conferida no endpoint.
 */
class ModeratorManager
{
    public function __construct(
        protected Events $events,
        protected Translator $translator,
        protected ChannelMembers $members
    ) {
    }

    /**
     * Só em membership ativa: dado a quem saiu, o papel viraria surpresa no
     * dia em que a pessoa voltasse.
     *
     * @throws ValidationException
     */
    public function set(Channel $channel, User $actor, User $user, bool $moderator): void
    {
        // Membro oculto que o ator não vê é tratado como não membro, como em
        // ChannelMembers::remove(): a resposta diferente denunciaria quem
        // inspeciona, e promovê-lo anunciaria o nome dele à sala.
        $membership = $this->members->visibleMembership($channel, $actor, $user);

        if ($membership === null || $membership->hasLeft()) {
            throw new ValidationException([
                'userId' => $this->translator->trans('ramon-chat.api.not_a_member'),
            ]);
        }

        if ($membership->isModerator() === $moderator) {
            return;
        }

        $membership->is_moderator = $moderator;
        // Quando o papel foi dado decide quem herda o canal se o dono sair
        // (OwnershipSuccession).
        $membership->moderator_since = $moderator ? Carbon::now() : null;
        $membership->save();

        $this->events->dispatch(new ChannelModeratorChanged($channel, $user, $moderator, $actor));
    }
}
