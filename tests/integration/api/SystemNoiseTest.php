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
use Illuminate\Contracts\Cache\Repository;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * Linhas de sistema ("fulano entrou") não acendem o badge, e em canal público o
 * admin pode desligá-las.
 */
class SystemNoiseTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const RESIDENT = 3;
    private const NEWCOMER = 4;

    private const CHANNEL = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => $name.'@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1];

        $this->prepareDatabase([
            'users' => [$user(self::RESIDENT, 'resident'), $user(self::NEWCOMER, 'newcomer')],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
            'chat_channels' => [
                ['id' => self::CHANNEL, 'type' => 'category', 'name' => 'geral', 'slug' => 'geral', 'status' => 'open', 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_channel_user' => [
                ['channel_id' => self::CHANNEL, 'user_id' => self::RESIDENT, 'joined_at' => $now, 'notification_level' => 2, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    private function join(): void
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        $response = $this->send($this->request('POST', '/api/chat-channels/'.self::CHANNEL.'/join', ['authenticatedAs' => self::NEWCOMER]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * @return array<int, string>
     */
    private function systemKeys(): array
    {
        return $this->database()->table('chat_messages')
            ->where('channel_id', self::CHANNEL)
            ->where('type', 'system')
            ->pluck('system_key')
            ->all();
    }

    private function residentUnread(): int
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        $response = $this->send($this->request('GET', '/api/chat-channels/'.self::CHANNEL, ['authenticatedAs' => self::RESIDENT]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (int) json_decode((string) $response->getBody(), true)['data']['attributes']['unreadCount'];
    }

    public function test_a_join_line_does_not_count_as_unread(): void
    {
        $this->join();
        $this->assertSame(0, $this->residentUnread());
    }

    /**
     * Canal para todos conta as não lidas na hora, a partir das mensagens.
     */
    public function test_a_join_line_does_not_count_as_unread_in_a_channel_for_everyone(): void
    {
        $this->database()->table('chat_channels')->where('id', self::CHANNEL)->update(['auto_join' => true]);

        $this->join();

        $this->assertSame(['user_joined'], $this->systemKeys());
        $this->assertSame(0, (int) $this->database()->table('chat_channel_user')
            ->where('channel_id', self::CHANNEL)->where('user_id', self::RESIDENT)->value('unread_count'));
        $this->assertSame(0, $this->residentUnread());
    }

    public function test_the_admin_can_silence_joins_in_public_channels(): void
    {
        $this->setting('ramon-chat.announce_open_channel_membership', false);

        $this->join();

        $this->assertSame([], $this->systemKeys());
    }
}
