<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Ramon\Chat\Message;
use Ramon\Chat\Service\SystemDataPresenter;

/**
 * `system_data` guarda ids, e o nome é lido ao mostrar (3FN).
 *
 * Cobre a migration que converte os payloads antigos (nome para id, nos dois
 * sentidos e sem repetir trabalho) e a leitura dos nomes: quem se renomeia
 * aparece com o nome novo, e conta apagada aparece como a do core.
 */
class SystemDataNamesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const MEMBER = 3;
    private const OTHER = 4;
    private const GONE = 99;

    private const MIGRATION = __DIR__.'/../../../migrations/2026_12_05_000000_store_user_ids_in_chat_system_data.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'users' => [
                $this->user(self::MEMBER, 'member'),
                $this->user(self::OTHER, 'other'),
            ],
            'chat_channels' => [
                [
                    'id' => 1, 'type' => 'category', 'name' => 'room', 'slug' => 'room', 'status' => 'open',
                    'is_private' => 0, 'post_permission' => 'all', 'threading_enabled' => 0, 'auto_join' => 0,
                    'auto_join_on_reply' => 0, 'post_discussions' => 0, 'allow_channel_wide_mentions' => 1,
                    'messages_count' => 0, 'user_count' => 0, 'created_at' => $now, 'updated_at' => $now,
                ],
            ],
            'chat_messages' => [
                // Formato antigo: nomes.
                $this->row(201, 'system', 'user_added', ['username' => 'member', 'actor' => 'other'], $now),
                $this->row(202, 'bot', 'discussion_started', ['title' => 'Mine', 'username' => 'member', 'userId' => self::MEMBER], $now),
                $this->row(203, 'system', 'user_joined', ['username' => 'nobody-by-that-name'], $now),
                // Formato novo, de uma conta que não existe mais.
                $this->row(204, 'system', 'user_left', ['userId' => self::GONE], $now),
            ],
        ]);
    }

    public function test_the_migration_trades_names_for_ids_and_back(): void
    {
        $migration = require self::MIGRATION;
        $schema = $this->database()->getSchemaBuilder();

        $migration['up']($schema);
        $migration['up']($schema);

        $this->assertSame(['userId' => self::MEMBER, 'actorId' => self::OTHER], $this->stored(201));
        $this->assertSame(['title' => 'Mine', 'userId' => self::MEMBER], $this->stored(202), 'the copy of the name goes, the id stays');
        $this->assertSame(['username' => 'nobody-by-that-name'], $this->stored(203), 'a name with no account is left as it was');
        $this->assertSame(['userId' => self::GONE], $this->stored(204));

        $migration['down']($schema);

        $this->assertSame(['userId' => self::MEMBER, 'actorId' => self::OTHER, 'username' => 'member', 'actor' => 'other'], $this->stored(201));
        $this->assertSame('member', $this->stored(202)['username']);
        $this->assertSame(['username' => 'nobody-by-that-name'], $this->stored(203));
        $this->assertSame('[deleted]', $this->stored(204)['username']);
    }

    public function test_names_are_read_when_shown(): void
    {
        $migration = require self::MIGRATION;
        $migration['up']($this->database()->getSchemaBuilder());

        $this->database()->table('users')->where('id', self::MEMBER)->update(['username' => 'renamed']);

        $presenter = $this->app()->getContainer()->make(SystemDataPresenter::class);
        $present = fn (int $id) => $presenter->present(Message::query()->findOrFail($id));

        $added = $present(201);
        $this->assertSame('renamed', $added['username'], 'a rename reaches old narration');
        $this->assertSame('other', $added['actor']);

        $this->assertSame('renamed', $present(202)['username']);
        $this->assertSame('nobody-by-that-name', $present(203)['username']);
        $this->assertSame('[deleted]', $present(204)['username']);
    }

    /** @return array<string, mixed> */
    private function stored(int $id): array
    {
        return json_decode((string) $this->database()->table('chat_messages')->where('id', $id)->value('system_data'), true);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function row(int $id, string $type, string $key, array $data, string $now): array
    {
        return [
            'id'          => $id,
            'channel_id'  => 1,
            'user_id'     => null,
            'type'        => $type,
            'system_key'  => $key,
            'content'     => $type === 'bot' ? '<t>bot</t>' : null,
            'system_data' => json_encode($data),
            'created_at'  => $now,
            'updated_at'  => $now,
        ];
    }

    /** @return array<string, mixed> */
    private function user(int $id, string $username): array
    {
        return [
            'id'                 => $id,
            'username'           => $username,
            'password'           => self::PASSWORD_HASH,
            'email'              => $username.'@machine.local',
            'is_email_confirmed' => 1,
        ];
    }
}
