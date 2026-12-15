<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\Translator;
use Flarum\Notification\Notification;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laminas\Diactoros\Response\EmptyResponse;
use Ramon\Chat\Access\ScopeChannelVisibility;
use Ramon\Chat\Api\Endpoint\ShowModel;
use Ramon\Chat\Api\RequestAttributes;
use Ramon\Chat\Access\VisibilityCache;
use Ramon\Chat\Channel;
use Ramon\Chat\ChannelRank;
use Ramon\Chat\ChannelUser;
use Ramon\Chat\Notification\DirectMessageBlueprint;
use Ramon\Chat\Schedule\CalendarEvents;
use Ramon\Chat\Schedule\ChannelSchedule;
use Ramon\Chat\Schedule\OpeningHours;
use Ramon\Chat\Service\ChannelArchiver;
use Ramon\Chat\Service\ChannelLifecycle;
use Ramon\Chat\Service\ChannelMembers;
use Ramon\Chat\Service\ChannelRanks;
use Ramon\Chat\Service\ChannelSettings;
use Ramon\Chat\Service\DirectChannels;
use Ramon\Chat\Service\InvitationManager;
use Ramon\Chat\Service\MembershipManager;
use Ramon\Chat\Service\ModeratorManager;
use Ramon\Chat\Service\OwnershipTransfers;
use Ramon\Chat\Service\SlowMode;
use Ramon\Chat\Service\UnreadTracker;
use Tobyz\JsonApiServer\Context as OriginalContext;
use Tobyz\JsonApiServer\Exception\ForbiddenException;

/**
 * @extends AbstractDatabaseResource<Channel>
 */
class ChannelResource extends AbstractDatabaseResource
{
    /** @deprecated 0.5 Use ChannelMembers::INVITES_PER_HOUR. */
    public const INVITES_PER_HOUR = ChannelMembers::INVITES_PER_HOUR;

    /** @deprecated 0.5 Use ChannelMembers::MEMBERSHIP_CHANGES_PER_MINUTE. */
    public const MEMBERSHIP_CHANGES_PER_MINUTE = ChannelMembers::MEMBERSHIP_CHANGES_PER_MINUTE;

    /** @deprecated 0.5 Use ChannelLifecycle::CREATED_PER_HOUR. */
    public const CHANNELS_PER_HOUR = ChannelLifecycle::CREATED_PER_HOUR;

    /** @deprecated 0.5 Use ChannelRanks::CHANGES_PER_MINUTE. */
    public const RANK_CHANGES_PER_MINUTE = ChannelRanks::CHANGES_PER_MINUTE;

    /**
     * O resource traduz HTTP para os serviços: valida o corpo, confere as
     * abilities da ChannelPolicy e monta a resposta. As regras e os eventos de
     * cada ação moram em Service\ (membros, moderadores, ciclo de vida,
     * configurações, cargos, transferência, arquivo).
     */
    public function __construct(
        protected Translator $translator,
        protected UnreadTracker $unread,
        protected MembershipManager $memberships,
        protected ChannelMembers $members,
        protected ModeratorManager $moderators,
        protected ChannelLifecycle $lifecycle,
        protected ChannelSettings $channelSettings,
        protected ChannelArchiver $archiver,
        protected InvitationManager $invitations,
        protected SlowMode $slowMode,
        protected OwnershipTransfers $transfers,
        protected ChannelRanks $ranks,
        protected ChannelSchedule $schedule,
        protected CalendarEvents $calendar,
        protected VisibilityCache $visibility,
        protected RequestAttributes $request,
        protected DirectChannels $directChannels
    ) {
    }

    /**
     * Resolve numa query por página o que os campos e as policies perguntariam
     * canal a canal: visibilidade, associação, saída e não lidas contadas.
     *
     * Todo canal aqui veio do scope (`whereVisibleTo`), o mesmo que
     * ScopeChannelVisibility::visibleTo() consultaria; por isso a página inteira
     * pode ser marcada como visível sem consultar.
     *
     * @param  iterable<mixed>  $models
     */
    protected function preloadActorState(iterable $models, Context $context): void
    {
        $actor = $context->getActor();
        $channels = array_values(array_filter(
            is_array($models) ? $models : iterator_to_array($models, false),
            fn ($model) => $model instanceof Channel && $model->exists
        ));

        if ($channels === [] || ! $actor->exists) {
            return;
        }

        $this->visibility->prime($actor, 'channel', array_map(fn (Channel $c) => (int) $c->id, $channels), true);

        Channel::rememberActorStatesFor($channels, $actor);

        $this->unread->rememberCountsFor(array_map(
            fn (Channel $c) => [$c, $c->membershipFor($actor)],
            $channels
        ));
    }

    /**
     * O que todo endpoint que mostra canal ao ator carrega e serializa: a
     * associação e o convite dele e, nas conversas diretas, os outros
     * participantes.
     *
     * @template T of Endpoint\Endpoint
     *
     * @param  T  $endpoint
     * @return T
     */
    protected function withActorState(Endpoint\Endpoint $endpoint): Endpoint\Endpoint
    {
        return $endpoint
            ->eagerLoad(['creator', 'lastMessage.user'])
            // Vários campos e as policies leem a membership do ator; carregada
            // uma vez por página, não por canal. `membershipFor()` confere que a
            // linha é do ator antes de confiar nela.
            ->eagerLoadWhere(
                'actorMembership',
                fn ($query, Context $context) => $query
                    ->where('user_id', $context->getActor()->id)
                    ->whereNull('left_at')
            )
            ->eagerLoadWhere(
                'actorInvite',
                fn ($query, Context $context) => $query
                    ->where('user_id', $context->getActor()->id)
            )
            // Só conversas diretas: canal de categoria tira o rótulo do próprio
            // nome, e carregar todos os membros seria a query que isto evita.
            ->eagerLoadWhere(
                'directParticipants',
                fn ($query, Context $context) => $query
                    ->whereIn(
                        'chat_channel_user.channel_id',
                        Channel::query()
                            ->where('type', Channel::TYPE_DIRECT)
                            ->select('chat_channels.id')
                    )
                    // O leitor nunca entra no próprio rótulo nem nos avatares
                    // (`displayName()` e `Channel#others()` o descartam). Fora no
                    // SQL para o usuário do ator não ir para `included` em toda
                    // listagem, onde os três contadores de não lidas custam query.
                    ->where('users.id', '!=', (int) $context->getActor()->id)
            )
            // Serializada além de carregada: já vem para o rótulo, e assim a
            // sidebar desenha os avatares da conversa na primeira pintura.
            ->defaultInclude(['directParticipants']);
    }

    #[\Override]
    public function type(): string
    {
        return 'chat-channels';
    }

    #[\Override]
    public function model(): string
    {
        return Channel::class;
    }

    #[\Override]
    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    /**
     * O endpoint Create monta o model aqui, não pelo Channel::build(), então os
     * defaults daquela factory precisam ser postos à mão.
     */
    #[\Override]
    public function newModel(OriginalContext $context): object
    {
        if ($context->creating(self::class)) {
            return $this->lifecycle->draft($context->getActor());
        }

        return parent::newModel($context);
    }

    /**
     * Cota de criação, slug, criador como membro e anúncio: ChannelLifecycle.
     */
    #[\Override]
    protected function saveModel(\Illuminate\Database\Eloquent\Model $model, OriginalContext $context): void
    {
        /** @var Channel $model */
        $created = ! $model->exists;
        $actor = $context->getActor();

        $this->lifecycle->saving($model, $actor);

        parent::saveModel($model, $context);

        $this->lifecycle->saved($model, $actor, $created);
    }

    #[\Override]
    public function endpoints(): array
    {
        return [
            // Ler o chat exige conta. Sem a trava, estes endpoints responderiam
            // 200 com coleção vazia a qualquer um.
            $this->withActorState(Endpoint\Show::make()->authenticated())
                // Leitura da aba Membros. Grupos pelo mesmo motivo de withMembers().
                ->eagerLoadWhenIncluded(['participants' => ['participants.groups']]),

            $this->withActorState(Endpoint\Index::make()->authenticated())
                ->defaultSort('-lastMessageAt')
                // Depois do eager load: sem isto, cada canal da página custa as
                // queries de visibilidade, associação, saída e não lidas.
                ->beforeSerialization(fn (Context $context, array $results) => $this->preloadActorState($results['models'], $context))
                ->paginate(50),

            // visible() recebe (model, context) quando há model e só (context)
            // quando não há. No Create ainda não há model, então closure de dois
            // argumentos é TypeError. Os endpoints com model usam ->can(), como o core.
            Endpoint\Create::make()
                ->authenticated()
                ->visible(fn (Context $context) => $context->getActor()->can('createChannel'))
                ->defaultInclude(['creator']),

            // Conversa direta não passa pelo Create: acha a existente com as
            // mesmas pessoas ou cria uma (Service\DirectChannels). 201 e
            // `meta.created` quando é nova, para o cliente não buscar mensagens
            // que não existem.
            $this->withActorState(ShowModel::make('startDirect'))
                ->status(fn (Context $context, Channel $channel) => $channel->wasRecentlyCreated ? 201 : 200)
                ->documentMeta(fn (Context $context, Channel $channel) => ['created' => $channel->wasRecentlyCreated])
                ->route('POST', '/direct')
                ->authenticated()
                ->can('startDirect')
                ->action(function (Context $context) {
                    $userIds = $this->request->validate($context, [
                        'userIds'   => 'required|array|max:'.DirectChannels::MAX_PARTICIPANTS,
                        'userIds.*' => 'integer',
                    ], [
                        'userIds.required' => $this->translator->trans('ramon-chat.api.direct_needs_participant'),
                        'userIds.max'      => $this->translator->trans('ramon-chat.api.direct_too_many', [
                            'max' => DirectChannels::MAX_PARTICIPANTS,
                        ]),
                    ])['userIds'];

                    /** @var array<int|string> $userIds */
                    return $this->directChannels->open($context->getActor(), array_map('intval', $userIds));
                }),

            Endpoint\Update::make()
                ->authenticated()
                ->can('edit'),

            Endpoint\Delete::make()
                ->authenticated()
                ->can('delete')
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;

                    $this->lifecycle->delete($channel, $context->getActor());
                }),

            Endpoint\Endpoint::make('read')
                ->route('POST', '/{id}/read')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('view', $channel)) {
                        throw new ForbiddenException();
                    }

                    $upTo = $this->request->validate($context, [
                        'lastReadMessageId' => 'nullable|integer|min:1',
                    ])['lastReadMessageId'] ?? null;

                    // O marcador de leitura mora na membership; num canal para todos
                    // o leitor pode ainda não ter uma, e ler é o que a cria.
                    $this->memberships->ensure($channel, $actor);

                    $this->unread->markChannelRead(
                        $channel,
                        $actor,
                        $upTo === null ? null : (int) $upTo
                    );

                    // Quem leu a conversa já viu o que o sino anunciava.
                    if ($channel->isDirect()) {
                        Notification::query()
                            ->where('user_id', $actor->id)
                            ->where('type', DirectMessageBlueprint::getType())
                            ->where('subject_id', $channel->id)
                            ->whereNull('read_at')
                            ->update(['read_at' => Carbon::now()]);
                    }
                })
                ->response(fn () => new EmptyResponse(204)),

            Endpoint\Endpoint::make('join')
                ->route('POST', '/{id}/join')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    $hidden = (bool) ($this->request->validate($context, [
                        'hidden' => 'boolean',
                    ])['hidden'] ?? false);

                    // Entrar e entrar oculto são direitos separados: forjar
                    // `hidden: true` dá 403, não uma membership invisível.
                    if (! $actor->can($hidden ? 'joinHidden' : 'join', $channel)) {
                        throw new ForbiddenException();
                    }

                    $this->members->join($channel, $actor, $hidden);

                    // O registro atualizado, com as flags: o cliente desenha o
                    // composer a partir de `canPostMessage`.
                    return $channel;
                }),

            // Convidar outras pessoas; em canal privado é a única entrada. Ninguém
            // é posto no canal sem escolher: o convidado recebe a notificação, e
            // aceitar é o que cria a membership.
            Endpoint\Endpoint::make('addMembers')
                ->route('POST', '/{id}/members')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('manageMembers', $channel)) {
                        throw new ForbiddenException();
                    }

                    $ids = array_values(array_unique(array_map(
                        'intval',
                        $this->request->validate($context, [
                            'userIds' => 'array',
                            'userIds.*' => 'integer|min:1',
                        ])['userIds'] ?? []
                    )));

                    if ($ids === []) {
                        throw new ValidationException([
                            'userIds' => $this->translator->trans('ramon-chat.api.members_empty'),
                        ]);
                    }

                    if (count($ids) > ChannelMembers::MAX_INVITES_PER_REQUEST) {
                        throw new ValidationException([
                            'userIds' => $this->translator->trans('ramon-chat.api.members_too_many', [
                                'max' => ChannelMembers::MAX_INVITES_PER_REQUEST,
                            ]),
                        ]);
                    }

                    // Só usuários visíveis ao ator: uma lista de ids não pode revelar
                    // quais contas existem.
                    $users = User::query()
                        ->whereVisibleTo($actor)
                        ->whereIn('id', $ids)
                        ->get();

                    $this->members->invite($channel, $actor, $users);

                    return $this->withMembers($channel)->load('invitedUsers.groups');
                })
                ->defaultInclude(['participants', 'invitedUsers']),

            // O convidado aceita e entra. Não é o `join`: num canal privado a
            // autorização é o convite, somado a InvitationManager::mayEnter para o
            // convite não furar a permissão da tag. O canal privado já é visível
            // ao convidado (ScopeChannelVisibility::restrictPrivate), então o
            // scope o acha; sem convite pendente, a resposta é 404.
            $this->withActorState(ShowModel::make('acceptInvite'))
                ->route('POST', '/{id}/invites/accept')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if ($channel->pendingInviteFor($actor) === null) {
                        throw new ModelNotFoundException();
                    }

                    if (! $this->invitations->mayEnter($actor, $channel)) {
                        throw new ForbiddenException();
                    }

                    $this->members->acceptInvite($channel, $actor);

                    return $channel;
                }),

            // O convidado recusa: o convite some, e quem convidou e o dono do
            // canal são avisados (Listener\NotifyInvitations).
            Endpoint\Endpoint::make('declineInvite')
                ->route('POST', '/{id}/invites/decline')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if ($channel->pendingInviteFor($actor) === null) {
                        throw new ModelNotFoundException();
                    }

                    $this->members->declineInvite($channel, $actor);
                })
                ->response(fn () => new EmptyResponse(204)),

            // Retira um convite ainda sem resposta.
            Endpoint\Endpoint::make('cancelInvite')
                ->route('POST', '/{id}/invites/cancel')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('manageMembers', $channel)) {
                        throw new ForbiddenException();
                    }

                    $user = $this->findTargetUser($context);

                    if ($user === null) {
                        throw new ValidationException([
                            'userId' => $this->translator->trans('ramon-chat.api.members_empty'),
                        ]);
                    }

                    $this->members->cancelInvite($channel, $actor, $user);

                    return $this->withMembers($channel)->load('invitedUsers.groups');
                })
                ->defaultInclude(['participants', 'invitedUsers']),

            // Remover outra pessoa. Separado de `leave` para a checagem de permissão
            // não virar um branch dentro de toda saída comum.
            Endpoint\Endpoint::make('removeMember')
                ->route('POST', '/{id}/members/remove')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('manageMembers', $channel)) {
                        throw new ForbiddenException();
                    }

                    // Com scope de visibilidade, como em `addMembers`, para não servir
                    // de sonda de contas.
                    $user = $this->findTargetUser($context);

                    if ($user === null) {
                        throw new ValidationException([
                            'userId' => $this->translator->trans('ramon-chat.api.members_empty'),
                        ]);
                    }

                    // Hierarquia (ninguém expulsa quem está acima) em ChannelMembers.
                    $this->members->remove($channel, $actor, $user);

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            // Moderador do canal: o que o papel dá é do ChannelOwnership; quem pode
            // conceder, do ChannelPolicy::manageModerators.
            Endpoint\Endpoint::make('promoteModerator')
                ->route('POST', '/{id}/moderators')
                ->authenticated()
                ->action(fn (Context $context) => $this->setModerator($context, true))
                ->defaultInclude(['participants']),

            Endpoint\Endpoint::make('demoteModerator')
                ->route('POST', '/{id}/moderators/remove')
                ->authenticated()
                ->action(fn (Context $context) => $this->setModerator($context, false))
                ->defaultInclude(['participants']),

            // Transferência em três passos: o dono escolhe e recebe um código por
            // e-mail, digita o código, e o membro aceita ou recusa. Cada passo
            // responde com canal e membros. Regras em Service\OwnershipTransfers.
            Endpoint\Endpoint::make('startTransfer')
                ->route('POST', '/{id}/transfer')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('transferOwnership', $channel)) {
                        throw new ForbiddenException();
                    }

                    $user = $this->findTargetUser($context);

                    if ($user === null) {
                        throw new ValidationException([
                            'userId' => $this->translator->trans('ramon-chat.api.not_a_member'),
                        ]);
                    }

                    $this->transfers->start($channel, $actor, $user);

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            Endpoint\Endpoint::make('confirmTransfer')
                ->route('POST', '/{id}/transfer/confirm')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;

                    $this->transfers->confirm(
                        $channel,
                        $context->getActor(),
                        (string) ($this->request->validate($context, [
                            'code' => 'nullable|string|max:64',
                        ])['code'] ?? '')
                    );

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            Endpoint\Endpoint::make('cancelTransfer')
                ->route('POST', '/{id}/transfer/cancel')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;

                    $this->transfers->cancel($channel, $context->getActor());

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            Endpoint\Endpoint::make('acceptTransfer')
                ->route('POST', '/{id}/transfer/accept')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;

                    $this->transfers->accept($channel, $context->getActor());

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            Endpoint\Endpoint::make('declineTransfer')
                ->route('POST', '/{id}/transfer/decline')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;

                    $this->transfers->decline($channel, $context->getActor());

                    return $this->withMembers($channel);
                })
                ->defaultInclude(['participants']),

            // Ranks do canal (rótulos antes do nome dos membros). Cada endpoint
            // responde com o canal, cujo `rankBook` é o estado novo. Quem pode:
            // ChannelPolicy::manageRanks; o que é aceito: Service\ChannelRanks.
            Endpoint\Endpoint::make('createRank')
                ->route('POST', '/{id}/ranks')
                ->authenticated()
                ->action(fn (Context $context) => $this->rankAction(
                    $context,
                    fn (Channel $channel, User $actor, array $attributes) => $this->ranks->create($channel, $actor, $attributes)
                )),

            // `rankId` é o id do rank, ou `owner` / `moderator` para os dois que
            // todo canal tem.
            Endpoint\Endpoint::make('updateRank')
                ->route('POST', '/{id}/ranks/update')
                ->authenticated()
                ->action(fn (Context $context) => $this->rankAction(
                    $context,
                    fn (Channel $channel, User $actor, array $attributes) => $this->ranks->update($channel, $actor, $this->rankTarget($attributes), $attributes)
                )),

            // Apaga o rank e quem o tinha; num rank embutido, volta aos defaults.
            Endpoint\Endpoint::make('deleteRank')
                ->route('POST', '/{id}/ranks/delete')
                ->authenticated()
                ->action(fn (Context $context) => $this->rankAction(
                    $context,
                    fn (Channel $channel, User $actor, array $attributes) => $this->ranks->delete($channel, $actor, $this->rankTarget($attributes))
                )),

            Endpoint\Endpoint::make('reorderRanks')
                ->route('POST', '/{id}/ranks/order')
                ->authenticated()
                ->action(fn (Context $context) => $this->rankAction(
                    $context,
                    fn (Channel $channel, User $actor, array $attributes) => $this->ranks->reorder($channel, $actor, (array) ($attributes['rankIds'] ?? []))
                )),

            // Todos os ranks de um membro de uma vez: os omitidos são retirados.
            Endpoint\Endpoint::make('assignRanks')
                ->route('POST', '/{id}/ranks/assign')
                ->authenticated()
                ->action(fn (Context $context) => $this->rankAction(
                    $context,
                    function (Channel $channel, User $actor, array $attributes) {
                        $user = $this->findVisibleUser($actor, (int) ($attributes['userId'] ?? 0));

                        if ($user === null) {
                            throw new ValidationException([
                                'userId' => $this->translator->trans('ramon-chat.api.not_a_member'),
                            ]);
                        }

                        $this->ranks->assign($channel, $actor, $user, (array) ($attributes['rankIds'] ?? []));
                    }
                )),

            Endpoint\Endpoint::make('leave')
                ->route('POST', '/{id}/leave')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('view', $channel)) {
                        throw new ForbiddenException();
                    }

                    $this->members->leave($channel, $actor);
                })
                ->response(fn () => new EmptyResponse(204)),

            // Preferências de notificação do canal: nível e mute.
            Endpoint\Endpoint::make('notifications')
                ->route('POST', '/{id}/notifications')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    // Preferências moram na membership, mas não são porta de entrada:
                    // `ensure()` só cria uma para quem um canal para todos já inclui,
                    // senão daria para entrar passando por cima da policy de join.
                    if (! $actor->can('view', $channel) || $this->memberships->ensure($channel, $actor) === null) {
                        throw new ForbiddenException();
                    }

                    $attributes = $this->request->validate($context, [
                        'notificationLevel' => ['nullable', 'integer', Rule::in(ChannelUser::levels())],
                        'muted' => 'nullable|boolean',
                    ]);

                    $this->memberships->updatePreferences(
                        $channel,
                        $actor,
                        isset($attributes['notificationLevel']) ? (int) $attributes['notificationLevel'] : null,
                        isset($attributes['muted']) ? (bool) $attributes['muted'] : null
                    );
                })
                ->response(fn () => new EmptyResponse(204)),

            Endpoint\Endpoint::make('status')
                ->route('POST', '/{id}/status')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    $status = $this->request->validate($context, [
                        'status' => 'nullable|string',
                    ])['status'] ?? '';

                    if (! in_array($status, [Channel::STATUS_OPEN, Channel::STATUS_CLOSED], true)) {
                        throw new ValidationException([
                            'status' => $this->translator->trans('ramon-chat.api.invalid_channel_status'),
                        ]);
                    }

                    // Antes da ability, que um canal arquivado também reprova: um 403
                    // diria ao dono que ele não pode, quando só não pode por aqui.
                    if ($channel->isArchived()) {
                        throw new ValidationException([
                            'status' => $this->translator->trans('ramon-chat.api.channel_archived_status'),
                        ]);
                    }

                    if (! $actor->can('close', $channel)) {
                        throw new ForbiddenException();
                    }

                    $this->lifecycle->setStatus($channel, $actor, $status);

                    return $channel;
                }),

            Endpoint\Endpoint::make('archive')
                ->route('POST', '/{id}/archive')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('archive', $channel)) {
                        throw new ForbiddenException();
                    }

                    // 80 é o teto de título de discussão do core (DiscussionValidator).
                    $attributes = $this->request->validate($context, [
                        'discussionId' => 'nullable|integer|min:1',
                        'title' => 'nullable|string|max:80',
                    ]);

                    $this->archiver->archive(
                        $channel,
                        $actor,
                        discussionId: isset($attributes['discussionId']) ? (int) $attributes['discussionId'] : null,
                        title: $attributes['title'] ?? null
                    );

                    return $channel;
                }),

            // Sai do arquivo como fechado. O realtime é o da mudança de status, que
            // já atualiza o composer dos membros.
            Endpoint\Endpoint::make('unarchive')
                ->route('POST', '/{id}/unarchive')
                ->authenticated()
                ->action(function (Context $context) {
                    /** @var Channel $channel */
                    $channel = $context->model;
                    $actor = $context->getActor();

                    if (! $actor->can('unarchive', $channel)) {
                        throw new ForbiddenException();
                    }

                    return $this->archiver->unarchive($channel, $actor);
                }),
        ];
    }

    #[\Override]
    public function fields(): array
    {
        return [
            // Aqui só se cria `category`. Conversa direta é com o endpoint
            // `startDirect`, que valida os participantes e reaproveita a
            // conversa existente.
            Schema\Str::make('type')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->in([Channel::TYPE_CATEGORY]),

            Schema\Str::make('name')
                ->nullable()
                ->maxLength(100)
                ->writable(fn (Channel $c, Context $context) => $this->mayWrite($c, $context)),

            Schema\Str::make('slug')
                ->nullable(),

            Schema\Str::make('description')
                ->nullable()
                ->maxLength(1000)
                ->writable(fn (Channel $c, Context $context) => $this->mayWrite($c, $context)),

            // Só leitura: a imagem é definida pelo endpoint multipart próprio.
            Schema\Str::make('imageUrl')
                ->get(fn (Channel $c) => $c->imageUrl()),

            // Pictograma Unicode (o que o picker grava) ou shortcode simples (API
            // ou linhas antigas). Qualquer outra coisa apareceria como texto cru.
            Schema\Str::make('emoji')
                ->nullable()
                ->maxLength(60)
                ->regex('/^(?:[a-z0-9_+\-]{1,60}|[\p{Extended_Pictographic}\x{FE0F}\x{200D}\x{1F3FB}-\x{1F3FF}]{1,16})$/u')
                ->writable(fn (Channel $c, Context $context) => $this->mayWrite($c, $context)),

            Schema\Str::make('status'),

            // Público ou só por convite. Passa por mayWriteCategoryField, como
            // tagId: os dois decidem quem vê o canal. Quem pode criar canal escolhe
            // o tipo; não há permissão separada para privado.
            Schema\Boolean::make('isPrivate')
                ->get(fn (Channel $c) => $c->isPrivate())
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context)),

            // Quem posta: todos ou só moderadores. Validado contra os dois valores,
            // para um erro de digitação não gerar canal onde ninguém posta.
            Schema\Str::make('postPermission')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(function (Channel $channel, $value) {
                    $channel->post_permission = $value === Channel::POST_MODERATORS
                        ? Channel::POST_MODERATORS
                        : Channel::POST_ALL;
                }),

            Schema\Boolean::make('threadingEnabled')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context)),

            // Slow mode em segundos (0 desliga). Editável por quem edita o canal,
            // não só admin. Valor fora da faixa é ajustado, não recusado: a
            // interface só oferece passos fixos. Teto de seis horas.
            Schema\Integer::make('slowModeSeconds')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(function (Channel $channel, $value) {
                    $channel->slow_mode_seconds = max(0, min(21600, (int) $value));
                }),

            // Horário de funcionamento (ver Schedule\OpeningHours); null é sempre aberto.
            // Quem edita o canal muda. Público para quem vê o canal: são só horários, e
            // o composer precisa deles para dizer quando abre.
            Schema\Arr::make('schedule')
                ->nullable()
                ->get(fn (Channel $c) => ChannelSchedule::of($c))
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(function (Channel $channel, $value) {
                    try {
                        $schedule = OpeningHours::normalize($value, $this->calendar);
                    } catch (InvalidArgumentException $e) {
                        throw new ValidationException([
                            'schedule' => $this->translator->trans('ramon-chat.api.'.$e->getMessage()),
                        ]);
                    }

                    $channel->setAttribute('schedule', $schedule === null ? null : json_encode($schedule));
                    $this->schedule->forget($channel);
                }),

            // O estado agora e a próxima mudança, calculados no servidor: o cliente não
            // expande recorrência de calendário nem confia no relógio do aparelho.
            Schema\Boolean::make('scheduleOpen')
                ->get(fn (Channel $c) => $this->schedule->state($c)['open']),

            Schema\DateTime::make('scheduleNextChange')
                ->nullable()
                ->get(fn (Channel $c) => $this->schedule->state($c)['nextChange']),

            // O evento ligado sumiu ou saiu do ar: o canal fica fechado até trocarem o
            // horário, e o formulário avisa.
            Schema\Boolean::make('scheduleUnavailable')
                ->get(fn (Channel $c) => $this->schedule->state($c)['unavailable']),

            Schema\Str::make('scheduleEventTitle')
                ->nullable()
                ->get(function (Channel $c) {
                    $schedule = ChannelSchedule::of($c);

                    return ($schedule['mode'] ?? null) === OpeningHours::MODE_EVENT
                        ? $this->calendar->title((int) $schedule['eventId'])
                        : null;
                }),

            // Tamanho máximo da mensagem. Null segue a setting do fórum, não "sem
            // limite" (ver Channel::maxMessageLength()). Ajustado como o slow mode;
            // piso de 100 e teto igual ao maior que a setting do fórum aceita.
            Schema\Integer::make('maxMessageLength')
                ->nullable()
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(function (Channel $channel, $value) {
                    $channel->max_message_length = ($value === null || (int) $value <= 0)
                        ? null
                        : max(100, min(50000, (int) $value));
                }),

            // De onde o composer conta. Por ator e vindo do servidor, para um
            // reload não esquecer a espera.
            Schema\Integer::make('slowModeRemaining')
                ->get(fn (Channel $c, Context $context) => $c->exists
                    ? $this->slowMode->remainingFor($c, $context->getActor())
                    : 0),

            // Se o slow mode vale para o ator: não vale com a permissão de bypass
            // nem para quem cuida da sala (dono e moderadores). O composer reinicia
            // a contagem sozinho e precisa disto.
            Schema\Boolean::make('bypassesSlowMode')
                ->get(fn (Channel $c, Context $context) => $c->exists
                    && $this->slowMode->isExempt($c, $context->getActor())),

            // Mesma trava dos outros campos de propósito: o json-api-server responde
            // 403 a um campo só *presente* no body e não gravável, e o
            // ChannelFormModal manda `autoJoin` em todo save, mesmo `false`.
            //
            // Ligar não grava nada por conta: quem vê o canal já está nele
            // (Channel::isForEveryone()), e a membership nasce quando houver o que
            // guardar. Mudar o valor exige curadoria global (ver setAudienceFlag()).
            Schema\Boolean::make('autoJoin')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(fn (Channel $c, $value, Context $context) => $this->channelSettings->setAudienceFlag($c, 'auto_join', $value, $context->getActor())),

            // Traz as discussões novas da categoria para o canal. Mesma trava: decide
            // que conteúdo do fórum é copiado; o AnnounceDiscussions é a segunda linha.
            Schema\Boolean::make('postDiscussions')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(fn (Channel $c, $value, Context $context) => $this->channelSettings->setAudienceFlag($c, 'post_discussions', $value, $context->getActor())),

            // Adiciona quem participa da categoria, não todo mundo como o autoJoin,
            // mas ainda inclui quem não pediu: mesma trava.
            Schema\Boolean::make('autoJoinOnReply')
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(fn (Channel $c, $value, Context $context) => $this->channelSettings->setAudienceFlag($c, 'auto_join_on_reply', $value, $context->getActor())),

            Schema\Boolean::make('allowChannelWideMentions')
                ->writable(fn (Channel $c, Context $context) => $this->mayWrite($c, $context)),

            // Vincular categoria restringe quem vê o canal. Escolha do criador, mas
            // só entre as categorias que ele mesmo vê.
            Schema\Integer::make('tagId')
                ->nullable()
                ->writable(fn (Channel $c, Context $context) => $this->mayWriteCategoryField($c, $context))
                ->set(fn (Channel $c, $value, Context $context) => $this->channelSettings->setTagId($c, $value, $context->getActor())),

            Schema\Integer::make('messagesCount'),
            Schema\Integer::make('userCount'),
            Schema\Integer::make('lastMessageId')->nullable(),
            Schema\DateTime::make('lastMessageAt')->nullable(),
            Schema\DateTime::make('createdAt'),
            Schema\DateTime::make('archivedAt')->nullable(),
            Schema\Integer::make('archivedDiscussionId')->nullable(),

            // ── Exibição ──
            Schema\Str::make('displayName')
                ->get(fn (Channel $c, Context $context) => $this->directChannels->labelFor($c, $context->getActor())),

            // ── Membership do ator ──
            Schema\Boolean::make('isFollowing')
                ->get(fn (Channel $c, Context $context) => $this->membership($c, $context->getActor())->following
                    ?? $c->includes($context->getActor())),

            Schema\Boolean::make('isMuted')
                ->get(fn (Channel $c, Context $context) => $this->membership($c, $context->getActor())->muted ?? false),

            Schema\Integer::make('notificationLevel')
                ->get(fn (Channel $c, Context $context) => $this->membership($c, $context->getActor())->notification_level
                    ?? ChannelUser::LEVEL_MENTIONS),

            Schema\Integer::make('lastReadMessageId')
                ->get(fn (Channel $c, Context $context) => $this->membership($c, $context->getActor())->last_read_message_id ?? 0),

            Schema\Integer::make('unreadCount')
                ->get(fn (Channel $c, Context $context) => $this->unread->unreadFor($c, $this->membership($c, $context->getActor()))),

            Schema\Integer::make('unreadMentionsCount')
                ->get(fn (Channel $c, Context $context) => $this->membership($c, $context->getActor())->unread_mentions_count ?? 0),

            // ── Flags de capacidade (o cliente não desenha controle morto) ──
            Schema\Boolean::make('canPostMessage')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('postMessage', $c)),

            Schema\Boolean::make('canEdit')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('edit', $c)),

            // Duas ações distintas: voltar e voltar oculto.
            Schema\Boolean::make('canJoinHidden')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('joinHidden', $c)),

            // Para o moderador oculto saber que está oculto.
            Schema\Boolean::make('isHiddenMember')
                ->get(fn (Channel $c, Context $context) => (bool) $this->membership($c, $context->getActor())?->isHidden()),

            Schema\Boolean::make('canJoin')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('join', $c)),

            // Convite pendente do leitor e quem enviou. Lido da relação
            // `actorInvite`, que as listagens já fazem eager-load.
            Schema\Boolean::make('isInvited')
                ->get(fn (Channel $c, Context $context) => $c->pendingInviteFor($context->getActor()) !== null),

            Schema\Integer::make('invitedById')
                ->nullable()
                ->get(fn (Channel $c, Context $context) => $c->pendingInviteFor($context->getActor())?->inviter_id),

            Schema\Str::make('invitedByName')
                ->nullable()
                ->get(fn (Channel $c, Context $context) => $c->pendingInviteFor($context->getActor())?->inviter?->display_name),

            Schema\Boolean::make('canClose')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('close', $c)),

            Schema\Boolean::make('canArchive')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('archive', $c)),

            Schema\Boolean::make('canUnarchive')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('unarchive', $c)),

            Schema\Boolean::make('canDelete')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('delete', $c)),

            Schema\Boolean::make('canManageMembers')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('manageMembers', $c)),

            Schema\Boolean::make('canManageModerators')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('manageModerators', $c)),

            Schema\Boolean::make('canManageRanks')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('manageRanks', $c)),

            // Ranks e quem tem cada um. Igual para todo leitor, então vem de cache
            // por canal. Fica fora da listagem (omitido, não null, para um refresh
            // não apagar o que o cliente já tem); mensagens trazem o rank do autor.
            Schema\Arr::make('rankBook')
                ->nullable()
                ->visible(fn (Channel $c, Context $context) => ! $context->listing()
                    && ScopeChannelVisibility::readsContents($context->getActor(), $c))
                ->get(fn (Channel $c) => $this->ranks->book($c)),

            Schema\Boolean::make('canTransferOwnership')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('transferOwnership', $c)),

            // Transferência pendente, como o leitor pode vê-la: quem iniciou (ou
            // pode iniciar) desde o código; o destinatário depois do código; mais
            // ninguém. Só junto da lista de membros, como `moderatorIds`.
            Schema\Arr::make('ownershipTransfer')
                ->nullable()
                ->get(fn (Channel $c, Context $context) => $this->transferState($c, $context)),

            // A aba Membros marca o dono sem carregar o criador.
            Schema\Integer::make('creatorId')
                ->property('creator_id')
                ->nullable(),

            // Moderadores do canal, sempre que a lista de membros vem na resposta;
            // vazio na listagem. O serializer calcula atributos antes de resolver
            // includes, então não basta ler a relação carregada: os endpoints de
            // membros a carregam (ver withMembers()) e o resto é resolvido aqui.
            Schema\Arr::make('moderatorIds')
                ->get(function (Channel $c, Context $context) {
                    if (! ScopeChannelVisibility::readsContents($context->getActor(), $c)) {
                        return [];
                    }

                    if (! $c->relationLoaded('participants')) {
                        if (! $this->includes($context, 'participants')) {
                            return [];
                        }

                        return $c->memberships()
                            ->whereNull('left_at')
                            ->where('hidden', false)
                            ->where('is_moderator', true)
                            ->pluck('user_id')
                            ->map(fn ($id) => (int) $id)
                            ->values()
                            ->all();
                    }

                    return $c->participants
                        ->filter(fn (User $user) => (bool) ($user->pivot->is_moderator ?? false))
                        ->map(fn (User $user) => (int) $user->id)
                        ->values()
                        ->all();
                }),

            Schema\Boolean::make('canMentionChannelWide')
                ->get(fn (Channel $c, Context $context) => $context->getActor()->can('mentionChannelWide', $c)),

            Schema\Relationship\ToOne::make('creator')
                ->type('users')
                ->includable(),

            // Só onde o conteúdo pode ser lido: o convidado de canal privado vê a
            // linha, não a última mensagem.
            Schema\Relationship\ToOne::make('lastMessage')
                ->type('chat-messages')
                ->includable()
                ->visible(fn (Channel $c, Context $context) => ScopeChannelVisibility::readsContents($context->getActor(), $c)),

            // Sem `includable()`, `?include=participants` dá 400. Só na leitura de
            // um canal (aba Membros): na listagem carregaria todos os membros de
            // até 50 canais.
            Schema\Relationship\ToMany::make('participants')
                ->type('users')
                ->includable()
                ->visible(fn (Channel $c, Context $context) => ! $context->endpoint instanceof Endpoint\Index
                    && $context->getActor()->can('viewMembers', $c)),

            // Convidados sem resposta, só para quem gerencia membros: não é algo
            // que a sala lê.
            Schema\Relationship\ToMany::make('invitedUsers')
                ->type('users')
                ->includable()
                ->visible(fn (Channel $c, Context $context) => $context->getActor()->can('manageMembers', $c)),

            /*
             * O outro lado da conversa direta, para os avatares da sidebar. Não é
             * `participants`, que na listagem traria todos os membros de todo canal:
             * esta só tem eager-load em conversas diretas (`eagerLoadWhere` no Index
             * e no Show).
             */
            Schema\Relationship\ToMany::make('directParticipants')
                ->type('users')
                ->includable()
                ->visible(fn (Channel $c, Context $context) => $c->isDirect() && $context->getActor()->can('viewMembers', $c)),
        ];
    }

    #[\Override]
    public function sorts(): array
    {
        return [
            SortColumn::make('lastMessageAt'),
            SortColumn::make('name'),
            SortColumn::make('messagesCount'),
            SortColumn::make('createdAt'),
        ];
    }


    /**
     * Se o ator pode gravar um campo configurável. Criar e editar são direitos
     * distintos: só com `edit`, quem tem `createChannel` não poderia nomear o canal,
     * porque ChannelPolicy::edit cai em `moderate` enquanto não há criador.
     */
    protected function mayWrite(Channel $channel, Context $context): bool
    {
        if (! $channel->exists) {
            return $context->getActor()->can('createChannel');
        }

        return $context->getActor()->can('edit', $channel);
    }

    /**
     * Campos só de canal de categoria (tag, threads, os dois auto-join). Reforço ao
     * ChannelPolicy::edit: conversa direta tira a visibilidade dos participantes, e
     * uma tag criaria uma segunda regra conflitante.
     */
    protected function mayWriteCategoryField(Channel $channel, Context $context): bool
    {
        if ($channel->exists && $channel->isDirect()) {
            return false;
        }

        return $this->mayWrite($channel, $context);
    }


    /**
     * Executa uma escrita de cargo e responde com o canal, que traz o `rankBook`
     * novo. Regras e cota: ChannelRanks.
     *
     * @param  callable(Channel, User, array<string, mixed>): mixed  $write
     */
    protected function rankAction(Context $context, callable $write): Channel
    {
        /** @var Channel $channel */
        $channel = $context->model;
        $actor = $context->getActor();

        if (! $actor->can('manageRanks', $channel)) {
            throw new ForbiddenException();
        }

        $this->ranks->assertWithinRate($actor);

        // Nome, cor, ícone e permissões o ChannelRanks valida campo a campo; aqui
        // fica a forma do que ele recebe já convertido (listas e ids).
        $structural = $this->request->validate($context, [
            'rankIds' => 'array',
            'rankIds.*' => 'integer|min:1',
            'userId' => 'nullable|integer|min:1',
        ]);

        /** @var array<string, mixed> $attributes */
        $attributes = array_merge((array) Arr::get($context->body() ?? [], 'data.attributes', []), $structural);

        $write($channel, $actor, $attributes);

        return $channel;
    }

    /**
     * O `userId` do corpo, resolvido só entre quem o ator vê: um id fora disso
     * dá a mesma resposta de um inexistente, para a rota não sondar contas.
     *
     * @throws ValidationException quando `userId` não é um id
     */
    protected function findTargetUser(Context $context): ?User
    {
        $userId = $this->request->validate($context, [
            'userId' => 'nullable|integer|min:1',
        ])['userId'] ?? 0;

        return $this->findVisibleUser($context->getActor(), (int) $userId);
    }

    protected function findVisibleUser(User $actor, int $userId): ?User
    {
        if ($userId <= 0) {
            return null;
        }

        /** @var User|null */
        // @phpstan-ignore method.notFound (Flarum model scope)
        return User::query()->whereVisibleTo($actor)->whereKey($userId)->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function rankTarget(array $attributes): int|string
    {
        $target = $attributes['rankId'] ?? null;

        if (is_string($target) && in_array($target, ChannelRank::builtins(), true)) {
            return $target;
        }

        return is_numeric($target) ? (int) $target : 0;
    }

    /**
     * Dá ou tira o papel de moderador do canal (ModeratorManager).
     */
    protected function setModerator(Context $context, bool $moderator): Channel
    {
        /** @var Channel $channel */
        $channel = $context->model;
        $actor = $context->getActor();

        if (! $actor->can('manageModerators', $channel)) {
            throw new ForbiddenException();
        }

        $user = $this->findTargetUser($context);

        if ($user === null) {
            throw new ValidationException([
                'userId' => $this->translator->trans('ramon-chat.api.members_empty'),
            ]);
        }

        $this->moderators->set($channel, $actor, $user, $moderator);

        return $this->withMembers($channel);
    }

    /**
     * A transferência pendente, só junto da lista de membros (como
     * `moderatorIds`). O que cada leitor vê: OwnershipTransfers::stateFor().
     *
     * @return array<string, mixed>|null
     */
    protected function transferState(Channel $channel, Context $context): ?array
    {
        if (! $channel->relationLoaded('participants') && ! $this->includes($context, 'participants')) {
            return null;
        }

        return $this->transfers->stateFor($channel, $context->getActor());
    }

    /**
     * Se o pedido trouxe `?include=` com a relação.
     */
    protected function includes(Context $context, string $relation): bool
    {
        $include = explode(',', (string) ($context->request->getQueryParams()['include'] ?? ''));

        return in_array($relation, array_map('trim', $include), true);
    }

    /**
     * O canal com a lista de membros recarregada: uma cópia anterior traria os
     * papéis antigos nos pivots, e o serializer lê `moderatorIds` antes do include.
     * Com os grupos, porque para admin o UserResource do core pergunta
     * `editCredentials` de cada usuário, e isso faria uma query por membro.
     */
    protected function withMembers(Channel $channel): Channel
    {
        return $channel->load('participants.groups');
    }

    /**
     * A membership do ator, lida por vários campos. O memo fica na instância do
     * canal (`membershipFor()`), não aqui: o resource vive tanto quanto o container
     * e vazaria estado entre requisições. Cada requisição carrega seus models.
     */
    protected function membership(Channel $channel, User $actor): ?ChannelUser
    {
        if (! $actor->exists) {
            return null;
        }

        return $channel->membershipFor($actor);
    }
}