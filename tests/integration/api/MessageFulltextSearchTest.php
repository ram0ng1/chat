<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * `filter[q]` das mensagens, pelo caminho de cada banco (MessageTextFilter).
 *
 * Canais e mensagens são gravados FORA da transação do teste: o índice FULLTEXT
 * do InnoDB só enxerga linhas já confirmadas, então dentro da transação a busca
 * no MySQL/MariaDB não acharia nada (o core testa a busca de discussões do mesmo
 * jeito). Por isso o tearDown apaga essas linhas explicitamente.
 *
 * Os usuários e as permissões continuam na transação, como de costume. As
 * mensagens são do admin (id 1), que a instalação já confirmou, para a FK de
 * `user_id` valer mesmo fora da transação.
 */
class MessageFulltextSearchTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const MIGRATION = __DIR__.'/../../../migrations/2026_12_06_000000_add_fulltext_index_to_chat_messages_content.php';

    private const ADMIN = 1;
    private const MEMBER = 2;

    private const CH_PUBLIC = 901;
    private const CH_PRIVATE = 902;

    /** @var int[] */
    private const MESSAGE_IDS = [9001, 9002, 9003, 9004, 9005, 9006, 9007, 9008];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ramon-chat');

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
        ]);

        // Sobe o app (e abre a transação), desfaz e grava o que a busca precisa
        // enxergar já confirmado; depois reabre a transação para o resto.
        $db = $this->database();
        $db->rollBack();

        $this->removeCommittedRows();

        $now = Carbon::now()->toDateTimeString();

        $db->table('chat_channels')->insert([
            $this->channel(self::CH_PUBLIC, 'ft-public', private: false, now: $now),
            $this->channel(self::CH_PRIVATE, 'ft-private', private: true, now: $now),
        ]);

        $db->table('chat_messages')->insert([
            $this->message(9001, self::CH_PUBLIC, 1, 'Banana smoothie recipe for everyone', $now),
            $this->message(9002, self::CH_PUBLIC, 2, 'Apple pie is better', $now),
            $this->message(9003, self::CH_PRIVATE, 1, 'Secret smoothie stash', $now),
            $this->message(9004, self::CH_PUBLIC, 3, 'Deleted smoothie message', $now, deleted: true),
            $this->message(9005, self::CH_PUBLIC, 4, 'smoothie', $now, type: 'system'),
            $this->message(9006, self::CH_PUBLIC, 5, 'oi pessoal', $now),
            $this->message(9007, self::CH_PUBLIC, 6, 'Desconto de 100% hoje', $now),
            $this->message(9008, self::CH_PUBLIC, 7, 'Desconto de 1000 reais', $now),
        ]);

        $db->beginTransaction();
        $this->populateDatabase();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeCommittedRows();
    }

    public function test_a_word_finds_the_message_that_contains_it(): void
    {
        $this->assertSame(
            ['Banana smoothie recipe for everyone'],
            $this->search(self::MEMBER, 'smoothie')
        );

        $this->assertSame(['Apple pie is better'], $this->search(self::MEMBER, 'apple'));
        $this->assertSame([], $this->search(self::MEMBER, 'pineapple'));
    }

    public function test_search_stays_inside_what_the_actor_can_read(): void
    {
        $this->assertSame(
            ['Banana smoothie recipe for everyone'],
            $this->search(self::MEMBER, 'smoothie'),
            'the private channel stays out of a plain member\'s results'
        );

        $this->assertSame(
            ['Banana smoothie recipe for everyone', 'Secret smoothie stash'],
            $this->search(self::ADMIN, 'smoothie'),
            'deleted and system messages never show up, even for the admin'
        );
    }

    public function test_a_short_word_still_finds_its_message(): void
    {
        // Abaixo do tamanho mínimo do índice do InnoDB; vai pelo LIKE.
        $this->assertSame(['oi pessoal'], $this->search(self::MEMBER, 'oi'));
    }

    public function test_like_wildcards_in_the_term_are_literal(): void
    {
        $this->assertSame(['Desconto de 100% hoje'], $this->search(self::MEMBER, '100%'));
        $this->assertSame([], $this->search(self::MEMBER, '%_%'));
    }

    public function test_the_index_migration_goes_down_and_up(): void
    {
        $db = $this->database();
        $driver = $db->getDriverName();

        if ($driver === 'sqlite') {
            $this->assertFalse($this->hasContentIndex(), 'SQLite searches with LIKE and gets no index');

            return;
        }

        $this->assertTrue($this->hasContentIndex(), 'the installed schema carries the text index');

        // No MySQL/MariaDB o DDL confirma a transação na hora; lá o vai-e-volta
        // vazaria para os outros testes, então só o Postgres o faz aqui.
        if ($driver !== 'pgsql') {
            return;
        }

        $migration = require self::MIGRATION;
        $schema = $db->getSchemaBuilder();

        $migration['down']($schema);
        $this->assertFalse($this->hasContentIndex());

        $migration['up']($schema);
        $this->assertTrue($this->hasContentIndex());

        $this->assertSame(
            ['Banana smoothie recipe for everyone'],
            $this->search(self::MEMBER, 'smoothie'),
            'search still works once the index is back'
        );
    }

    /** @return string[] */
    private function search(int $as, string $term): array
    {
        $response = $this->send(
            $this->request('GET', '/api/chat-messages', ['authenticatedAs' => $as])
                ->withQueryParams(['filter' => ['q' => $term]])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $contents = $this->contentsOf($response);
        sort($contents);

        return $contents;
    }

    /** @return string[] */
    private function contentsOf(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true);

        return array_values(array_filter(array_map(
            static fn (array $row) => $row['attributes']['content'] ?? null,
            $body['data'] ?? []
        )));
    }

    private function hasContentIndex(): bool
    {
        $schema = $this->database()->getSchemaBuilder();

        foreach ($schema->getIndexes('chat_messages') as $index) {
            if (str_ends_with((string) $index['name'], 'content_fulltext')) {
                return true;
            }
        }

        return false;
    }

    private function removeCommittedRows(): void
    {
        $db = $this->database();

        $db->table('chat_messages')->whereIn('id', self::MESSAGE_IDS)->delete();
        $db->table('chat_channels')->whereIn('id', [self::CH_PUBLIC, self::CH_PRIVATE])->delete();
    }

    /** @return array<string, mixed> */
    private function channel(int $id, string $slug, bool $private, string $now): array
    {
        return [
            'id'         => $id,
            'type'       => 'category',
            'name'       => $slug,
            'slug'       => $slug,
            'status'     => 'open',
            'tag_id'     => null,
            'is_private' => $private ? 1 : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** @return array<string, mixed> */
    private function message(
        int $id,
        int $channelId,
        int $number,
        string $text,
        string $now,
        bool $deleted = false,
        string $type = 'text',
    ): array {
        return [
            'id'         => $id,
            'channel_id' => $channelId,
            'user_id'    => self::ADMIN,
            'type'       => $type,
            // XML válido do TextFormatter, como uma mensagem real.
            'content'    => '<t><p>'.htmlspecialchars($text, ENT_XML1).'</p></t>',
            'number'     => $number,
            'deleted_at' => $deleted ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
}
