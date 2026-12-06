<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Search\Filter;

use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;

/**
 * `filter[includeThreadReplies]=1`, junto de `filter[channel]`: traz também as
 * respostas de thread, como pede a lista de fixadas.
 *
 * Registrado para a chave ser conhecida; quem lê o valor é o
 * Search\ExcludeThreadReplies, porque o efeito é deixar de aplicar uma restrição
 * que o filtro de canal sozinho aplicaria.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class MessageIncludeThreadRepliesFilter implements FilterInterface
{
    public const KEY = 'includeThreadReplies';

    #[\Override]
    public function getFilterKey(): string
    {
        return self::KEY;
    }

    #[\Override]
    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
    }

    /**
     * @param  string|array<mixed>|bool|null  $value
     */
    public static function isOn(string|array|bool|null $value): bool
    {
        $value = is_array($value) ? reset($value) : $value;

        return in_array($value, [true, 1, '1', 'true'], true);
    }
}
