<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\Translator;
use Flarum\User\User;
use Ramon\Chat\Channel;

/**
 * As configurações de canal que decidem quem vê o canal ou que conteúdo do
 * fórum entra nele: a tag e as chaves de público (auto-join e anúncio de
 * discussões). O resource só diz se o campo é gravável; aqui fica o que pode
 * ser gravado.
 */
class ChannelSettings
{
    /** Chave de público => campo da API, para a mensagem de erro. */
    public const AUDIENCE_FLAGS = [
        'auto_join'          => 'autoJoin',
        'post_discussions'   => 'postDiscussions',
        'auto_join_on_reply' => 'autoJoinOnReply',
    ];

    public function __construct(
        protected Translator $translator,
        protected ExtensionManager $extensions
    ) {
    }

    /**
     * Quem faz curadoria global de canais: moderador do chat, `editChannel` ou
     * admin (que tem toda permissão).
     */
    public function curates(User $actor): bool
    {
        return $actor->hasPermission('ramon-chat.moderate')
            || $actor->hasPermission('ramon-chat.editChannel');
    }

    /**
     * Grava uma chave que vai além da sala (incluir contas, copiar conteúdo do
     * fórum), mas só muda o valor para quem faz curadoria global. O campo segue
     * gravável porque o formulário manda tudo em todo save: o valor igual ao
     * salvo passa, só a mudança é recusada.
     *
     * @param  key-of<self::AUDIENCE_FLAGS>  $column
     *
     * @throws ValidationException
     */
    public function setAudienceFlag(Channel $channel, string $column, mixed $value, User $actor): void
    {
        $value = (bool) $value;

        if ($value === (bool) $channel->getAttribute($column)) {
            return;
        }

        if (! $this->curates($actor)) {
            throw new ValidationException([
                self::AUDIENCE_FLAGS[$column] => $this->translator->trans('ramon-chat.api.channel_flag_not_allowed'),
            ]);
        }

        $channel->setAttribute($column, $value);
    }

    /**
     * Vincula ou desvincula a categoria. Recusa categoria invisível ao ator, e
     * qualquer uma com o flarum/tags desligado: o canal sumiria, porque o
     * ScopeChannelVisibility falha fechado.
     *
     * @throws ValidationException
     */
    public function setTagId(Channel $channel, mixed $value, User $actor): void
    {
        $tagId = ($value === null || (int) $value <= 0) ? null : (int) $value;

        if ($tagId === ($channel->tag_id === null ? null : (int) $channel->tag_id)) {
            return;
        }

        if ($tagId !== null) {
            $visible = $this->extensions->isEnabled('flarum-tags')
                && \Flarum\Tags\Tag::query()
                    // @phpstan-ignore method.notFound (Flarum model scope)
                    ->whereVisibleTo($actor)
                    ->whereKey($tagId)
                    ->exists();

            if (! $visible) {
                throw new ValidationException([
                    'tagId' => $this->translator->trans('ramon-chat.api.channel_tag_not_found'),
                ]);
            }
        }

        $channel->tag_id = $tagId;
    }
}
