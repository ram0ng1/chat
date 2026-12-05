<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Service;

use Flarum\Locale\Translator;
use Flarum\User\User;
use Ramon\Chat\Message;

/**
 * Os placeholders das mensagens de sistema e de bot, com os nomes resolvidos.
 *
 * `system_data` guarda ids (`userId`, `actorId`), não nomes: o nome depende do
 * usuário, não da mensagem (3FN), e uma cópia ficaria velha quando a pessoa se
 * renomeia ou é anonimizada. Como nos posts de evento do core, o nome é lido na
 * hora de mostrar. Conta apagada aparece como o "usuário apagado" do core.
 *
 * Payloads antigos que a migration não conseguiu converter (nome sem conta
 * correspondente) continuam com o nome gravado, que é usado como está.
 */
class SystemDataPresenter
{
    /**
     * Chave do id => placeholder que a tradução interpola.
     */
    public const NAME_KEYS = [
        'userId'  => 'username',
        'actorId' => 'actor',
    ];

    public function __construct(protected Translator $translator)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function present(Message $message): ?array
    {
        $data = $message->system_data;

        if (! is_array($data)) {
            return null;
        }

        $ids = [];

        foreach (self::NAME_KEYS as $idKey => $nameKey) {
            if (isset($data[$idKey]) && is_numeric($data[$idKey])) {
                $ids[$idKey] = (int) $data[$idKey];
            }
        }

        if ($ids === []) {
            return $data;
        }

        /** @var array<int, User> $users */
        $users = User::query()->whereIn('id', array_unique(array_values($ids)))->get()->keyBy('id')->all();

        foreach ($ids as $idKey => $id) {
            $data[self::NAME_KEYS[$idKey]] = isset($users[$id])
                ? $users[$id]->display_name
                : $this->translator->trans('core.lib.username.deleted_text');
        }

        return $data;
    }
}
