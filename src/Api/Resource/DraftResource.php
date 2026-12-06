<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Locale\Translator;
use Flarum\Post\Exception\FloodingException;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Ramon\Chat\Api\Endpoint\ShowModel;
use Ramon\Chat\Api\RequestAttributes;
use Ramon\Chat\Channel;
use Ramon\Chat\Draft;
use Ramon\Chat\Service\ActionThrottle;
use Ramon\Chat\Thread;
use Tobyz\JsonApiServer\Context as OriginalContext;
use Tobyz\JsonApiServer\Exception\ForbiddenException;

/**
 * Rascunhos do composer do ator, por canal ou thread. Ficam no servidor, não no
 * localStorage, para seguir o usuário entre dispositivos.
 *
 * @extends AbstractDatabaseResource<Draft>
 */
class DraftResource extends AbstractDatabaseResource
{
    /**
     * Piso do limite de tamanho. O rascunho pode passar do limite de uma
     * mensagem (dobro dele, nunca menos que isto), mas é coluna de tabela
     * compartilhada, não lugar para estacionar arquivo.
     */
    protected const MIN_DRAFT_LENGTH = 20000;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Translator $translator,
        protected ActionThrottle $throttle,
        protected RequestAttributes $request
    ) {
    }

    #[\Override]
    public function type(): string
    {
        return 'chat-drafts';
    }

    #[\Override]
    public function model(): string
    {
        return Draft::class;
    }

    /**
     * Só os rascunhos do próprio ator, e só de canais que ele ainda vê: rascunho
     * de canal a que perdeu acesso não volta.
     */
    #[\Override]
    public function scope(Builder $query, OriginalContext $context): void
    {
        $actor = $context->getActor();

        $query
            ->where('chat_drafts.user_id', $actor->id)
            ->whereIn(
                'chat_drafts.channel_id',
                Channel::query()->whereVisibleTo($actor)->select('chat_channels.id')
            );
    }

    #[\Override]
    public function endpoints(): array
    {
        return [
            // Todos de uma vez, sem paginação: o cliente restaura o composer numa
            // só requisição ao abrir o chat, e não uma por canal.
            Endpoint\Index::make()
                ->authenticated(),

            // Upsert, não Create: há no máximo um rascunho por canal ou thread
            // (Draft::store), e gravar um vazio é apagar (204).
            ShowModel::make('save')
                ->route('POST', '/')
                ->authenticated()
                ->action(function (Context $context) {
                    $actor = $context->getActor();

                    // O composer salva com debounce de 1,2 s (~50 por minuto); o teto
                    // é para scripts, não para pessoas.
                    if (! $this->throttle->attempt('draft.'.$actor->id, 60, 60)) {
                        throw new FloodingException();
                    }

                    $max = max(self::MIN_DRAFT_LENGTH, 2 * (int) $this->settings->get('ramon-chat.max_message_length', 3000));

                    $attributes = $this->request->validate($context, [
                        'channelId' => 'required|integer',
                        'threadId'  => 'nullable|integer',
                        'content'   => 'nullable|string|max:'.$max,
                    ], [
                        'content.string' => $this->translator->trans('ramon-chat.api.message_empty'),
                        'content.max'    => $this->translator->trans('ramon-chat.api.draft_too_long', ['max' => $max]),
                    ]);

                    /** @var Channel|null $channel */
                    $channel = Channel::query()->whereVisibleTo($actor)->find((int) $attributes['channelId']);

                    if ($channel === null) {
                        throw new ForbiddenException();
                    }

                    $thread = null;

                    if (($attributes['threadId'] ?? null) !== null) {
                        /** @var Thread|null $thread */
                        $thread = Thread::query()
                            ->whereVisibleTo($actor)
                            ->where('channel_id', $channel->id)
                            ->find((int) $attributes['threadId']);

                        if ($thread === null) {
                            throw new ForbiddenException();
                        }
                    }

                    $content = $attributes['content'] ?? null;

                    return Draft::store($actor, $channel, $thread, is_string($content) ? $content : null);
                }),
        ];
    }

    #[\Override]
    public function fields(): array
    {
        return [
            Schema\Integer::make('channelId'),
            Schema\Integer::make('threadId')->nullable(),
            Schema\Str::make('content')->nullable(),
        ];
    }
}
