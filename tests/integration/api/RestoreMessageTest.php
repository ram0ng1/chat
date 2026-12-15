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
use Flarum\Testing\integration\TestCase;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * Restaurar uma mensagem apagada: o cliente precisa saber se pode (o
 * `canRestore`), e quem pode traz o texto de volta.
 */
class RestoreMessageTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const AUTHOR = 3;
    private const MODERATOR = 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => $name.'@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1];

        $this->prepareDatabase([
            'users' => [$user(self::AUTHOR, 'author'), $user(self::MODERATOR, 'moderator')],
            'group_user' => [['user_id' => self::MODERATOR, 'group_id' => Group::MODERATOR_ID]],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MODERATOR_ID, 'permission' => 'ramon-chat.moderate'],
            ],
            'chat_channels' => [
                ['id' => 1, 'type' => 'category', 'name' => 'geral', 'slug' => 'geral', 'status' => 'open', 'messages_count' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_channel_user' => [
                ['channel_id' => 1, 'user_id' => self::AUTHOR, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now],
                ['channel_id' => 1, 'user_id' => self::MODERATOR, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_messages' => [
                ['id' => 1, 'channel_id' => 1, 'user_id' => self::AUTHOR, 'number' => 1, 'type' => 'text', 'content' => '<t>volta</t>', 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $now, 'deleted_by_id' => self::MODERATOR],
                ['id' => 2, 'channel_id' => 1, 'user_id' => self::AUTHOR, 'number' => 2, 'type' => 'text', 'content' => '<t>viva</t>', 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(int $message, int $as): array
    {
        $response = $this->send($this->request('GET', '/api/chat-messages/'.$message, ['authenticatedAs' => $as]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    public function test_the_client_is_told_who_may_restore(): void
    {
        $this->assertTrue($this->attributes(1, self::MODERATOR)['canRestore'] ?? null);
        $this->assertFalse($this->attributes(1, self::AUTHOR)['canRestore'] ?? null);
        $this->assertFalse($this->attributes(2, self::MODERATOR)['canRestore'] ?? null);
    }

    public function test_restoring_brings_the_message_back(): void
    {
        $response = $this->send($this->request('POST', '/api/chat-messages/1/restore', ['authenticatedAs' => self::MODERATOR]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->database()->table('chat_messages')->where('id', 1)->value('deleted_at'));
    }
}
