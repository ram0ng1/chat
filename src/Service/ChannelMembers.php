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
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Support\Collection;
use Ramon\Chat\Channel;
use Ramon\Chat\ChannelUser;
use Ramon\Chat\Event\InviteWasCancelled;
use Ramon\Chat\Event\InviteWasDeclined;
use Ramon\Chat\Event\UserJoinedChannel;
use Ramon\Chat\Event\UserLeftChannel;
use Ramon\Chat\Event\UsersWereInvited;
use Ramon\Chat\Event\UserWasInvited;
use Tobyz\JsonApiServer\Exception\ForbiddenException;

/**
 * Entradas, saídas e convites de um canal como o ator os pede: cotas, regras
 * de hierarquia e os eventos que a sala, as notificações e o realtime ouvem.
 *
 * O MembershipManager e o InvitationManager gravam as linhas; este serviço
 * decide se a ação vale e o que anunciar. Quem pode chamar cada ação (as
 * abilities da ChannelPolicy) continua no endpoint.
 */
class ChannelMembers
{
    /**
     * Pessoas que alguém que não é admin convida por hora, somando todos os canais.
     */
    public const INVITES_PER_HOUR = 100;

    /**
     * Entradas mais saídas por minuto num canal, para quem não é admin.
     */
    public const MEMBERSHIP_CHANGES_PER_MINUTE = 6;

    /** Pessoas por pedido de convite. */
    public const MAX_INVITES_PER_REQUEST = 50;

    public function __construct(
        protected Events $events,
        protected Translator $translator,
        protected MembershipManager $memberships,
        protected InvitationManager $invitations,
        protected ChannelOwnership $ownership,
        protected ActionThrottle $throttle,
        protected IgnoredUsers $ignored
    ) {
    }

    /**
     * O ator entra, visível ou oculto. Aceitar convite é entrar: o convite é
     * consumido antes, para o anúncio dizer quem convidou.
     */
    public function join(Channel $channel, User $actor, bool $hidden = false): void
    {
        $this->assertNotToggling($channel, $actor);

        $invite = $this->invitations->accept($channel, $actor);

        $membership = $this->memberships->join($channel, $actor, hidden: $hidden);

        // Só anuncia se algo mudou: entrar onde já está é no-op e não pode
        // gravar outra linha "entrou".
        if ($membership->wasRecentlyCreated || $membership->wasChanged(['left_at', 'hidden'])) {
            $this->events->dispatch(new UserJoinedChannel(
                $channel,
                $actor,
                $actor,
                $hidden,
                acceptedInvite: $invite !== null,
                invitedBy: $invite?->inviter
            ));
        }
    }

    public function leave(Channel $channel, User $actor): void
    {
        $this->assertNotToggling($channel, $actor);

        $membership = $this->memberships->leave($channel, $actor, $actor);

        // Sair de onde não está não muda nada e não pode ser anunciado.
        if ($membership !== null) {
            $this->events->dispatch(new UserLeftChannel($channel, $actor, $actor, $membership->isHidden()));
        }
    }

    /**
     * Remove outra pessoa. Quem pode gerenciar membros já foi conferido; aqui
     * ficam as regras de hierarquia.
     *
     * @throws ForbiddenException
     * @throws ValidationException
     */
    public function remove(Channel $channel, User $actor, User $user): void
    {
        // Remover a si mesmo é `leave`, que não exige manageMembers.
        if ((int) $user->id === (int) $actor->id) {
            throw new ValidationException([
                'userId' => $this->translator->trans('ramon-chat.api.cannot_remove_self'),
            ]);
        }

        // Ninguém expulsa quem tem permissão maior, senão dois moderadores se
        // expulsariam em turnos. Admin é exceção: a palavra dele é final.
        if (! $actor->isAdmin() && $user->can('ramon-chat.moderate')) {
            throw new ForbiddenException();
        }

        // Em conversa direta, `controls()` é só a permissão global de moderar:
        // ela não basta para tirar quem abriu a conversa. Só admin.
        if ($channel->isDirect() && (int) $channel->creator_id === (int) $user->id && ! $actor->isAdmin()) {
            throw new ForbiddenException();
        }

        $target = $this->visibleMembership($channel, $actor, $user);

        // Mesma regra dentro da sala: moderador do canal não expulsa o dono nem
        // outro moderador; só quem controla o canal pode.
        if (! $this->ownership->controls($actor, $channel)
            && ((int) $channel->creator_id === (int) $user->id
                || ($target !== null && $target->isModerator()))) {
            throw new ForbiddenException();
        }

        $membership = $target !== null ? $this->memberships->leave($channel, $user, $actor) : null;

        // Não é membro: sucesso aqui afirmaria uma remoção que não houve.
        if ($membership === null) {
            throw new ValidationException([
                'userId' => $this->translator->trans('ramon-chat.api.not_a_member'),
            ]);
        }

        $this->events->dispatch(new UserLeftChannel($channel, $user, $actor, $membership->isHidden()));
    }

    /**
     * Convida. Ninguém é posto no canal sem escolher: o convidado recebe a
     * notificação, e aceitar é o que cria a membership. Membros e já
     * convidados são pulados, então repetir não acumula convites nem
     * renotifica.
     *
     * @param  iterable<User>  $users  já filtrados pelo que o ator vê
     *
     * @throws ValidationException
     */
    public function invite(Channel $channel, User $actor, iterable $users): void
    {
        $users = collect($users);

        // O mesmo teto de quem abre a conversa direta vale para quem entra
        // depois, convites pendentes contados.
        if ($channel->isDirect()) {
            $present = $channel->memberships()->whereNull('left_at')->pluck('user_id')
                ->merge($channel->invites()->pluck('user_id'));
            $newcomers = $users->pluck('id')->diff($present);

            $active = $channel->memberships()->whereNull('left_at')->pluck('user_id');

            // Conversa com mais de duas pessoas é grupo, e grupo tem permissão
            // própria (`ramon-chat.groupDirect`).
            if ($active->merge($newcomers)->unique()->count() > 2 && ! $actor->can('groupDirect')) {
                throw new ForbiddenException();
            }

            if ($present->unique()->count() + $newcomers->count() > Channel::MAX_DIRECT_PARTICIPANTS) {
                throw new ValidationException([
                    'userIds' => $this->translator->trans('ramon-chat.api.direct_too_many', [
                        'max' => Channel::MAX_DIRECT_PARTICIPANTS,
                    ]),
                ]);
            }

            // fof/ignore-users: ninguém é chamado para uma conversa direta por quem
            // ignora. Só os que chegam agora, como o fof/byobu faz com destinatários
            // novos: quem já estava não é afetado.
            if ($this->ignored->blocksAny($actor, $newcomers)) {
                throw new ValidationException([
                    'userIds' => $this->translator->trans('ramon-chat.api.direct_unavailable'),
                ]);
            }
        }

        // Cada convite é uma notificação alheia, então há cota por hora. Cobra
        // por pessoa pedida, não por convite criado: descobrir quais seriam
        // pulados é o trabalho que a cota protege.
        if (! $actor->isAdmin()) {
            foreach ($users as $ignored) {
                if (! $this->throttle->attempt('invite.'.$actor->id, self::INVITES_PER_HOUR, 3600)) {
                    throw new ValidationException([
                        'userIds' => $this->translator->trans('ramon-chat.api.invite_rate_limited'),
                    ]);
                }
            }
        }

        // Conversa direta não usa convite: só participantes ativos a enxergam
        // (ScopeChannelVisibility), então o convite ficaria invisível para quem o
        // recebe. A pessoa entra direto, como quem abre a conversa já faz com os
        // outros participantes.
        if ($channel->isDirect()) {
            $this->addToDirect($channel, $actor, $users);

            return;
        }

        $invited = $this->invitations->invite($channel, $users, $actor);

        foreach ($invited as $invite) {
            $this->events->dispatch(new UserWasInvited($channel, $invite->user, $actor, $invite));
        }

        if ($invited !== []) {
            $this->events->dispatch(new UsersWereInvited($channel, $actor, $invited));
        }
    }

    /**
     * Põe as pessoas na conversa direta. Quem saiu dela não volta pela mão de
     * outro: sair de conversa direta é definitivo (DirectChannels::findExisting).
     *
     * @param  Collection<int, User>  $users
     *
     * @throws ValidationException
     */
    protected function addToDirect(Channel $channel, User $actor, Collection $users): void
    {
        $left = $channel->memberships()->whereNotNull('left_at')
            ->whereIn('user_id', $users->pluck('id'))->exists();

        if ($left) {
            throw new ValidationException([
                'userIds' => $this->translator->trans('ramon-chat.api.direct_unavailable'),
            ]);
        }

        $joined = [];

        foreach ($users as $user) {
            $membership = $this->memberships->join($channel, $user);

            if ($membership->wasRecentlyCreated) {
                $joined[] = $user;
            }
        }

        if ($joined === []) {
            return;
        }

        $channel->refreshMetadata()->save();

        foreach ($joined as $user) {
            $this->events->dispatch(new UserJoinedChannel($channel, $user, $actor));
        }
    }

    /**
     * Retira um convite ainda sem resposta.
     *
     * @throws ValidationException
     */
    public function cancelInvite(Channel $channel, User $actor, User $user): void
    {
        $invite = $this->invitations->cancel($channel, $user);

        if ($invite === null) {
            throw new ValidationException([
                'userId' => $this->translator->trans('ramon-chat.api.invite_not_found'),
            ]);
        }

        $this->events->dispatch(new InviteWasCancelled($channel, $user, $actor, $invite->inviter));
    }

    /**
     * O convidado aceita e entra. Se o convite pode ser usado (existe e não
     * fura a permissão da tag) o endpoint já conferiu.
     */
    public function acceptInvite(Channel $channel, User $actor): void
    {
        $invite = $this->invitations->accept($channel, $actor);

        // Outro aceite em paralelo já usou o convite: a entrada é dele, e
        // anunciar de novo gravaria a linha "entrou" duas vezes.
        if ($invite === null) {
            return;
        }

        $this->memberships->join($channel, $actor);

        $this->events->dispatch(new UserJoinedChannel(
            $channel,
            $actor,
            $actor,
            acceptedInvite: true,
            invitedBy: $invite->inviter
        ));
    }

    /**
     * O convidado recusa: o convite some, e quem convidou e o dono do canal são
     * avisados (Listener\NotifyInvitations).
     */
    public function declineInvite(Channel $channel, User $actor): void
    {
        $invite = $this->invitations->decline($channel, $actor);

        // Null se uma resposta em paralelo já consumiu o convite: o aviso dela
        // já saiu.
        if ($invite !== null) {
            $this->events->dispatch(new InviteWasDeclined($channel, $actor, $invite->inviter));
        }
    }

    /**
     * A membership de `$user` como o ator pode vê-la. Para quem não vê ocultos,
     * membro oculto não é membro: a resposta é a de um estranho, senão o dono
     * acharia quem inspeciona pela diferença.
     */
    public function visibleMembership(Channel $channel, User $actor, User $user): ?ChannelUser
    {
        $membership = $channel->membershipFor($user);

        if ($membership !== null && $membership->isHidden() && ! $this->ownership->seesHiddenMembers($actor)) {
            return null;
        }

        return $membership;
    }

    /**
     * Entrar e sair gravam uma linha na sala, então ir e voltar vira flood.
     * Admins ficam isentos, como no RateLimiter.
     *
     * @throws ValidationException
     */
    protected function assertNotToggling(Channel $channel, User $actor): void
    {
        if ($actor->isAdmin()) {
            return;
        }

        if (! $this->throttle->attempt('membership.'.$actor->id.'.'.$channel->id, self::MEMBERSHIP_CHANGES_PER_MINUTE, 60)) {
            throw new ValidationException([
                'channel' => $this->translator->trans('ramon-chat.api.membership_rate_limited'),
            ]);
        }
    }
}
