<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Search\Filter;

use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchState;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Ramon\Chat\Message;
use RuntimeException;

/**
 * `filter[q]=termo`: busca de mensagens, num canal com `filter[channel]` ou em
 * todos os visíveis. O scope do searcher já restringe a visibilidade.
 *
 * Segue o `Flarum\Post\Filter\FulltextFilter` do core, um caminho por banco:
 * - MySQL/MariaDB: `MATCH ... AGAINST` sobre o índice `FULLTEXT` de `content`;
 * - PostgreSQL: `to_tsvector`/`plainto_tsquery` com `pgsql_search_configuration`,
 *   servido pelo índice GIN da migration 2026_12_06_000000;
 * - SQLite e o modo CJK do core: `LIKE`, porque não há tokenizador que sirva.
 *
 * Como no core, a busca roda sobre o XML do TextFormatter. Nomes de tag e
 * atributos da marcação ainda podem casar; é o mesmo comportamento da busca
 * de posts do fórum.
 *
 * @extends AbstractFulltextFilter<DatabaseSearchState>
 */
class MessageTextFilter extends AbstractFulltextFilter
{
    /**
     * Menor palavra que o índice FULLTEXT do InnoDB guarda por padrão
     * (`innodb_ft_min_token_size`). Termo só com palavras menores não casaria
     * nada no índice, então vai pelo `LIKE`.
     */
    private const MYSQL_MIN_TOKEN = 3;

    /** `LIKE` com `!` como escape: o SQLite não tem escape padrão. */
    private const LIKE_ESCAPED = "content like ? escape '!'";

    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    #[\Override]
    public function search(SearchState $state, string $value): void
    {
        $value = trim($value);

        if ($value === '') {
            return;
        }

        $query = $state->getQuery()
            // Apagadas e de sistema nunca são o que se procura.
            ->whereNull('chat_messages.deleted_at')
            ->where('chat_messages.type', Message::TYPE_TEXT);

        if ($this->settings->get('search_cjk_mode')) {
            $this->like($state, $value);

            return;
        }

        $driver = $query->getConnection()->getDriverName();

        match ($driver) {
            'mysql', 'mariadb' => $this->mysql($state, $value),
            'pgsql' => $this->pgsql($state, $value),
            'sqlite' => $this->like($state, $value),
            default => throw new RuntimeException('Unsupported database driver: '.$driver),
        };
    }

    protected function like(DatabaseSearchState $state, string $value): void
    {
        // Escapa os curingas do LIKE: buscar "100%" não casa com tudo. O escape
        // é `!` e vai explícito porque o SQLite não tem caractere de escape padrão
        // e a barra invertida muda de sentido entre os bancos.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value).'%';

        // SQL literal, sem nada interpolado (regra do Semgrep do projeto). A coluna
        // vai sem tabela: a query do MessageSearcher só lê `chat_messages`, sem
        // join, então `content` não é ambíguo, e o prefixo de tabela não importa.
        // O valor entra por binding logo em seguida, na mesma posição do `?`.
        $state->getQuery()->whereRaw(self::LIKE_ESCAPED)->addBinding($like, 'where');

        $this->newestFirst($state);
    }

    /**
     * Mais novas primeiro, a mesma ordem que o fórum pede (`sort=-id`). A
     * relevância ficaria em `orderByRaw` com a coluna no texto do SQL.
     */
    private function newestFirst(DatabaseSearchState $state): void
    {
        $state->setDefaultSort(fn (Builder $query) => $query->orderByDesc('chat_messages.id'));
    }

    protected function mysql(DatabaseSearchState $state, string $value): void
    {
        // Troca tudo o que não é letra/número por espaço, como o core: impede
        // que operadores do modo booleano (`+`, `-`, `*`, `"`) mudem a busca.
        $words = trim((string) preg_replace('/[^\p{L}\p{N}\p{M}_]+/u', ' ', $value));

        $indexable = array_filter(
            explode(' ', $words),
            static fn (string $word) => mb_strlen($word) >= self::MYSQL_MIN_TOKEN
        );

        // Só pontuação ou só palavras curtas ("oi", ":)"): o índice não tem o
        // que achar, e no chat isso é busca comum.
        if ($indexable === []) {
            $this->like($state, $value);

            return;
        }

        // `match (...) against (? in boolean mode)`, montado pelo Query Builder.
        $state->getQuery()->whereFullText('chat_messages.content', $words, ['mode' => 'boolean']);

        $this->newestFirst($state);
    }

    protected function pgsql(DatabaseSearchState $state, string $value): void
    {
        // `to_tsvector('<config>', content) @@ plainto_tsquery('<config>', ?)`,
        // montado pelo Query Builder. Ele só aceita configurações conhecidas e
        // cai em `english` nas outras; a mesma expressão do índice GIN, então o
        // PostgreSQL o usa.
        $config = (string) ($this->settings->get('pgsql_search_configuration') ?: 'english');

        $state->getQuery()->whereFullText('chat_messages.content', $value, ['language' => $config]);

        $this->newestFirst($state);
    }
}
