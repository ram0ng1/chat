<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Flarum\Foundation\ValidationException;
use Flarum\Locale\Translator;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Ramon\Chat\Channel;
use Ramon\Chat\ChannelUser;
use Ramon\Chat\Event\ChannelWasCreated;

/**
 * Acha ou cria a conversa direta de um conjunto de participantes. Reabrir com
 * as mesmas pessoas cai na conversa existente, desde que ninguém tenha saído
 * (ver findExisting()).
 */
class DirectChannels
{
    public const MAX_PARTICIPANTS = Channel::MAX_DIRECT_PARTICIPANTS;

    /** Conversas novas que alguém que não é admin abre por hora. */
    public const NEW_PER_HOUR = 20;

    public function __construct(
        protected Events $events,
        protected Translator $translator,
        protected MembershipManager $memberships,
        protected ActionThrottle $throttle,
        protected IgnoredUsers $ignored
    ) {
    }

    /**
     * A conversa do ator com essas pessoas. `wasRecentlyCreated` no canal
     * devolvido diz se ela acabou de ser criada.
     *
     * @param  int[]  $requested  ids dos outros participantes; o próprio ator e
     *                            repetidos são descartados
     *
     * @throws ValidationException
     */
    public function open(User $actor, array $requested): Channel
    {
        $userIds = array_values(array_unique(array_filter(
            array_map('intval', $requested),
            fn (int $id) => $id > 0 && $id !== (int) $actor->id
        )));

        if ($userIds === []) {
            throw new ValidationException([
                'userIds' => $this->translator->trans('ramon-chat.api.direct_needs_participant'),
            ]);
        }

        if (count($userIds) + 1 > self::MAX_PARTICIPANTS) {
            throw new ValidationException([
                'userIds' => $this->translator->trans('ramon-chat.api.direct_too_many', [
                    'max' => self::MAX_PARTICIPANTS,
                ]),
            ]);
        }

        // Mais de um outro participante é grupo, que tem permissão própria.
        if (count($userIds) > 1 && ! $actor->can('groupDirect')) {
            throw new PermissionDeniedException();
        }

        // Só usuários visíveis ao ator: um id escondido por regra de outra
        // extensão responde igual a um inexistente.
        $users = User::query()->whereVisibleTo($actor)->whereIn('id', $userIds)->get();

        if ($users->count() !== count($userIds)) {
            throw new ValidationException([
                'userIds' => $this->translator->trans('ramon-chat.api.direct_unknown_user'),
            ]);
        }

        // fof/ignore-users: quem ignora o ator não recebe conversa dele, nova ou
        // reaberta. Mesma mensagem para qualquer motivo: ser ignorado não é
        // anunciado.
        if ($this->ignored->blocksAny($actor, $users->pluck('id'))) {
            throw new ValidationException([
                'userIds' => $this->translator->trans('ramon-chat.api.direct_unavailable'),
            ]);
        }

        // O conjunto completo de participantes, com o ator, identifica o canal.
        $participantIds = $userIds;
        $participantIds[] = (int) $actor->id;
        sort($participantIds);

        // Busca e criação na mesma transação, com as linhas dos participantes
        // travadas em ordem de id: dois pedidos ao mesmo grupo ao mesmo tempo
        // não criam duas conversas, e a ordem fixa evita deadlock.
        /** @var Channel $channel */
        $channel = Channel::query()->getConnection()->transaction(function () use ($actor, $users, $participantIds) {
            User::query()->whereIn('id', $participantIds)->orderBy('id')->lockForUpdate()->pluck('id');

            $existing = $this->findExisting($participantIds);

            if ($existing !== null) {
                // Re-join é idempotente.
                $this->memberships->join($existing, $actor);

                return $existing;
            }

            // Só conta conversa nova: reabrir não cria nada na lista de ninguém.
            // Sem o limite, variar os participantes encheria a sidebar alheia.
            if (! $actor->isAdmin() && ! $this->throttle->attempt('direct.'.$actor->id, self::NEW_PER_HOUR, 3600)) {
                throw new ValidationException([
                    'userIds' => $this->translator->trans('ramon-chat.api.action_rate_limited'),
                ]);
            }

            $channel = Channel::build(Channel::TYPE_DIRECT, creator: $actor);
            $channel->save();

            $this->memberships->join($channel, $actor);

            foreach ($users as $user) {
                $this->memberships->join($channel, $user);
            }

            $channel->refreshMetadata()->save();

            return $channel;
        });

        // Depois do commit, como os outros eventos de criação.
        if ($channel->wasRecentlyCreated) {
            $this->events->dispatch(new ChannelWasCreated($channel, $actor));
        }

        return $channel;
    }

    /**
     * Casa quando o conjunto de participantes *ativos* é exatamente o pedido.
     * `left_at IS NULL` faz parte do critério de propósito: sair é definitivo, e
     * uma conversa nova abre outro canal em vez de devolver o histórico deixado.
     *
     * @param  int[]  $participantIds  Ordenados.
     */
    protected function findExisting(array $participantIds): ?Channel
    {
        $count = count($participantIds);

        $candidateIds = ChannelUser::query()
            ->select('channel_id')
            ->whereIn('user_id', $participantIds)
            ->whereNull('left_at')
            ->groupBy('channel_id')
            // Todos os pedidos ainda presentes…
            ->havingRaw('COUNT(DISTINCT user_id) = ?', [$count])
            ->pluck('channel_id');

        if ($candidateIds->isEmpty()) {
            return null;
        }

        return Channel::query()
            ->whereIn('id', $candidateIds)
            ->where('type', Channel::TYPE_DIRECT)
            ->whereNull('deleted_at')
            // …e mais ninguém ativo, o que exclui canal com alguém que saiu e
            // superconjuntos. Pelo query builder para a grammar aplicar prefixo
            // de tabela e quoting.
            ->where(
                fn ($sub) => $sub->from('chat_channel_user')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('chat_channel_user.channel_id', 'chat_channels.id')
                    ->whereNull('chat_channel_user.left_at'),
                '=',
                $count
            )
            ->first();
    }

    /**
     * O nome do canal para quem lê. Conversa direta não tem nome gravado: o
     * rótulo são os outros participantes, do ponto de vista do leitor.
     */
    public function labelFor(Channel $channel, User $reader): string
    {
        if (! $channel->isDirect()) {
            return (string) ($channel->name ?? '');
        }

        if ($channel->name !== null && $channel->name !== '') {
            return $channel->name;
        }

        // O conjunto já carregado pelo endpoint, se houver: uma query para a
        // sidebar toda, não uma por conversa.
        $members = $channel->relationLoaded('directParticipants')
            ? $channel->getRelation('directParticipants')
            : $channel->participants;

        $others = $members
            ->reject(fn (User $u) => $u->id === $reader->id)
            ->map(fn (User $u) => $u->display_name)
            ->values();

        if ($others->isEmpty()) {
            return $this->translator->trans('ramon-chat.api.direct_channel_self');
        }

        return $others->take(3)->join(', ').(
            $others->count() > 3
                ? ' +'.($others->count() - 3)
                : ''
        );
    }
}
