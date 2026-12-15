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
 * O sino de mensagem direta: uma notificação por rajada, sem o texto, que não
 * toca para quem está com a conversa aberta e some quando a conversa é lida.
 */
class DirectMessageBellTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const SENDER = 3;
    private const RECIPIENT = 4;

    private const DM = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => $name.'@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1];
        $member = fn (int $id, ?string $viewed = null) => ['channel_id' => self::DM, 'user_id' => $id, 'joined_at' => $now, 'last_viewed_at' => $viewed, 'created_at' => $now, 'updated_at' => $now];

        $this->setting('ramon-chat.max_messages_per_second', 0);

        $this->prepareDatabase([
            'users' => [
                $user(self::SENDER, 'sender'),
                $user(self::RECIPIENT, 'recipient'),
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.startDirect'],
            ],
            'chat_channels' => [
                ['id' => self::DM, 'type' => 'direct', 'creator_id' => self::SENDER, 'status' => 'open', 'messages_count' => 0, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_channel_user' => [
                $member(self::SENDER),
                $member(self::RECIPIENT),
            ],
        ]);
    }

    private function post(string $content): void
    {
        $response = $this->send($this->request('POST', '/api/chat-messages', [
            'authenticatedAs' => self::SENDER,
            'json'            => ['data' => ['attributes' => ['channelId' => self::DM, 'content' => $content]]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return array<int, object>
     */
    private function bells(): array
    {
        return $this->database()->table('notifications')
            ->where('user_id', self::RECIPIENT)
            ->where('type', 'chatDirectMessage')
            ->where('is_deleted', false)
            ->get()
            ->all();
    }

    public function test_a_burst_of_messages_rings_once_without_the_text(): void
    {
        $this->post('primeira, segredo');
        $this->post('segunda');
        $this->post('terceira');

        $bells = $this->bells();

        $this->assertCount(1, $bells);
        $this->assertSame(self::SENDER, (int) $bells[0]->from_user_id);
        $this->assertSame(self::DM, (int) $bells[0]->subject_id);
        $this->assertNull($bells[0]->read_at);
        $this->assertStringNotContainsString('segredo', (string) $bells[0]->data);
    }

    public function test_reading_the_conversation_clears_the_bell(): void
    {
        $this->post('oi');

        $response = $this->send($this->request('POST', '/api/chat-channels/'.self::DM.'/read', [
            'authenticatedAs' => self::RECIPIENT,
            'json'            => ['data' => ['attributes' => []]],
        ]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull($this->bells()[0]->read_at);
    }

    public function test_someone_with_the_conversation_open_is_not_rung(): void
    {
        $this->database()->table('chat_channel_user')
            ->where('channel_id', self::DM)->where('user_id', self::RECIPIENT)
            ->update(['last_viewed_at' => Carbon::now()]);

        $this->post('oi');

        $this->assertSame([], $this->bells());
    }

    public function test_the_sender_is_never_rung(): void
    {
        $this->post('oi');

        $this->assertSame(0, $this->database()->table('notifications')->where('user_id', self::SENDER)->where('type', 'chatDirectMessage')->count());
    }
}
