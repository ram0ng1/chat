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
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Ramon\Chat\Channel;
use Ramon\Chat\Event\ChannelStatusChanged;
use Ramon\Chat\Event\ChannelWasCreated;
use Ramon\Chat\Event\ChannelWasDeleted;
use Ramon\Chat\Event\ChannelWasEdited;

/**
 * Criação, edição, abertura e exclusão de canal de categoria pela API: o que
 * acontece em volta do save do resource. Conversa direta nasce pelo
 * DirectChannels; arquivamento é do ChannelArchiver.
 */
class ChannelLifecycle
{
    /** Canais que alguém que não é admin cria por hora. */
    public const CREATED_PER_HOUR = 10;

    public function __construct(
        protected Events $events,
        protected Translator $translator,
        protected SettingsRepositoryInterface $settings,
        protected MembershipManager $memberships,
        protected ActionThrottle $throttle
    ) {
    }

    /**
     * O canal que o endpoint Create preenche. O resource monta o model sem o
     * Channel::build(), então os defaults daquela factory vêm daqui.
     */
    public function draft(User $actor): Channel
    {
        $channel = new Channel();

        $channel->type = Channel::TYPE_CATEGORY;
        $channel->status = Channel::STATUS_OPEN;
        $channel->creator_id = $actor->id;

        // Explícitos, não defaults da coluna: a resposta sai deste model em
        // memória, e o que não for setado volta null onde o cliente espera bool.
        $channel->threading_enabled = (bool) $this->settings->get('ramon-chat.threading_default', false);
        $channel->is_private = false;
        $channel->post_permission = Channel::POST_ALL;
        $channel->auto_join = false;
        $channel->auto_join_on_reply = false;
        $channel->post_discussions = false;
        $channel->allow_channel_wide_mentions = true;
        $channel->messages_count = 0;
        $channel->user_count = 0;

        return $channel;
    }

    /**
     * Antes do save: cota de criação e slug.
     *
     * @throws ValidationException
     */
    public function saving(Channel $channel, User $actor): void
    {
        $isNew = ! $channel->exists;

        if ($isNew && ! $actor->isAdmin() && ! $this->throttle->attempt('channel.'.$actor->id, self::CREATED_PER_HOUR, 3600)) {
            throw new ValidationException([
                'name' => $this->translator->trans('ramon-chat.api.action_rate_limited'),
            ]);
        }

        // Slug identifica canal de categoria na URL; conversa direta vai por id,
        // porque o nome vem dos participantes.
        if ($channel->type === Channel::TYPE_CATEGORY && $channel->name !== null && $channel->name !== '') {
            if ($isNew || $channel->isDirty('name') || $channel->slug === null) {
                $channel->slug = $channel->generateSlug($channel->name);
            }
        }
    }

    /**
     * Depois do save. No canal novo, completa o que o Channel::build() faria:
     * criador como membro (senão o canal não aparece na sidebar dele) e o
     * anúncio do canal.
     */
    public function saved(Channel $channel, User $actor, bool $created): void
    {
        if (! $created) {
            // Edição sem mudança não vai para broadcast; `wasChanged` reflete o
            // que o save gravou de fato.
            if ($channel->wasChanged()) {
                $this->events->dispatch(new ChannelWasEdited($channel, $actor));
            }

            return;
        }

        if ($actor->exists) {
            $this->memberships->join($channel, $actor);
        }

        $channel->refreshMetadata()->save();

        $this->events->dispatch(new ChannelWasCreated($channel, $actor));
    }

    /**
     * Abre ou fecha o canal para mensagens. O valor e o arquivamento o
     * endpoint já conferiu.
     */
    public function setStatus(Channel $channel, User $actor, string $status): void
    {
        $previous = $channel->status;
        $channel->status = $status;
        $channel->save();

        $this->events->dispatch(new ChannelStatusChanged($channel, $previous, $actor));
    }

    /**
     * Soft delete: uma discussão de arquivo pode citar a transcrição, então as
     * linhas ficam até o `chat:prune` purgar o canal.
     */
    public function delete(Channel $channel, User $actor): void
    {
        $channel->deleted_at = Carbon::now();
        $channel->deleted_by_id = $actor->id;
        $channel->save();

        $this->events->dispatch(new ChannelWasDeleted($channel, $actor));
    }
}
