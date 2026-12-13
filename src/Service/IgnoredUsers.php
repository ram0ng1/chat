<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Flarum\Extension\ExtensionManager;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use WeakMap;

/**
 * Ponte com fof/ignore-users nas conversas diretas.
 *
 * A FoF expõe a ability `sendDirectMessage` (User, User): nega quando o
 * destinatário ignora o ator, salvo se o ator tem `notBeIgnored` (staff). É a
 * mesma pergunta que ela faz para o flarum/messages e o fof/byobu, então o chat
 * segue a regra dela em vez de copiar a lógica.
 *
 * Só pergunta com a extensão ativa: sem nenhuma policy respondendo, o Gate cai
 * na permissão de grupo com o nome da ability, que ninguém tem, e todo mundo
 * seria barrado.
 *
 * O caso comum (ninguém ignora o ator) custa uma query por request: os ids de
 * quem ignora o ator ficam guardados, e só um id nessa lista leva à policy.
 */
class IgnoredUsers
{
    public const EXTENSION = 'fof-ignore-users';

    public const ABILITY = 'sendDirectMessage';

    /** @var WeakMap<User, array<int, true>> */
    protected WeakMap $ignoredBy;

    public function __construct(
        protected ExtensionManager $extensions,
        protected ConnectionInterface $db
    ) {
        $this->ignoredBy = new WeakMap();
    }

    public function enabled(): bool
    {
        return $this->extensions->isEnabled(self::EXTENSION);
    }

    /**
     * Se alguém ignora $actor. Falso na grande maioria das requests, e aí nenhuma
     * outra query é feita.
     */
    public function isIgnoredByAnyone(User $actor): bool
    {
        if (! $actor->exists || ! $this->enabled()) {
            return false;
        }

        return $this->idsIgnoring($actor) !== [];
    }

    /**
     * Se $recipient não aceita conversa direta de $actor porque o ignora.
     */
    public function blocks(User $actor, User $recipient): bool
    {
        if (! $this->mayBeIgnoredBy($actor, (int) $recipient->id)) {
            return false;
        }

        return ! $actor->can(self::ABILITY, $recipient);
    }

    /**
     * Se algum dos ids ignora $actor a ponto de barrar a conversa. Carrega só os
     * usuários que aparecem na lista de quem ignora o ator.
     *
     * @param  iterable<int|string>  $userIds
     */
    public function blocksAny(User $actor, iterable $userIds): bool
    {
        $suspects = [];

        foreach ($userIds as $id) {
            if ($this->mayBeIgnoredBy($actor, (int) $id)) {
                $suspects[] = (int) $id;
            }
        }

        if ($suspects === []) {
            return false;
        }

        foreach (User::query()->whereIn('id', $suspects)->get() as $recipient) {
            if (! $actor->can(self::ABILITY, $recipient)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filtro barato antes da policy: $userId está entre quem ignora $actor.
     */
    protected function mayBeIgnoredBy(User $actor, int $userId): bool
    {
        if (! $actor->exists || $userId === (int) $actor->id || ! $this->enabled()) {
            return false;
        }

        return isset($this->idsIgnoring($actor)[$userId]);
    }

    /**
     * @return array<int, true>
     */
    protected function idsIgnoring(User $actor): array
    {
        if (! isset($this->ignoredBy[$actor])) {
            $ids = $this->db->table('ignored_user')
                ->where('ignored_user_id', $actor->id)
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $this->ignoredBy[$actor] = array_fill_keys($ids, true);
        }

        return $this->ignoredBy[$actor];
    }
}
