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
use Psr\Http\Message\ResponseInterface;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * Conversa em grupo tem permissão própria (`ramon-chat.groupDirect`), e quem é
 * posto numa conversa direta entra nela, em vez de receber um convite que não
 * consegue ver.
 */
class GroupDirectTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const CREATOR = 3;
    private const PARTNER = 4;
    private const THIRD = 5;
    private const FOURTH = 6;
    private const GROUPER = 7;

    private const GROUPERS = 10;

    private const GROUP_DM = 1;
    private const EMPTY_DM = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $user = fn (int $id, string $name) => ['id' => $id, 'username' => $name, 'email' => $name.'@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1];
        $member = fn (int $channel, int $id, ?string $left = null) => ['channel_id' => $channel, 'user_id' => $id, 'joined_at' => $now, 'left_at' => $left, 'created_at' => $now, 'updated_at' => $now];

        $this->prepareDatabase([
            'users' => [
                $user(self::CREATOR, 'creator'),
                $user(self::PARTNER, 'partner'),
                $user(self::THIRD, 'third'),
                $user(self::FOURTH, 'fourth'),
                $user(self::GROUPER, 'grouper'),
            ],
            'groups' => [
                ['id' => self::GROUPERS, 'name_singular' => 'Grouper', 'name_plural' => 'Groupers'],
            ],
            'group_user' => [
                ['user_id' => self::GROUPER, 'group_id' => self::GROUPERS],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.startDirect'],
                ['group_id' => self::GROUPERS, 'permission' => 'ramon-chat.groupDirect'],
            ],
            'chat_channels' => [
                ['id' => self::GROUP_DM, 'type' => 'direct', 'creator_id' => self::GROUPER, 'status' => 'open', 'messages_count' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['id' => self::EMPTY_DM, 'type' => 'direct', 'creator_id' => self::CREATOR, 'status' => 'open', 'messages_count' => 0, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_channel_user' => [
                $member(self::GROUP_DM, self::GROUPER),
                $member(self::GROUP_DM, self::PARTNER),
                $member(self::GROUP_DM, self::THIRD),
                $member(self::GROUP_DM, self::FOURTH, $now),
                $member(self::EMPTY_DM, self::CREATOR),
                $member(self::EMPTY_DM, self::PARTNER),
            ],
        ]);

        // A migration copia `groupDirect` para quem tinha `startDirect` (MEMBER,
        // nos padrões). Aqui só o grupo de teste a tem.
        $this->app();
        $this->database()->table('group_permission')
            ->where('permission', 'ramon-chat.groupDirect')
            ->where('group_id', '<>', self::GROUPERS)
            ->delete();
    }

    /**
     * @param  int[]  $userIds
     */
    private function open(array $userIds, int $as): ResponseInterface
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        return $this->send($this->request('POST', '/api/chat-channels/direct', [
            'authenticatedAs' => $as,
            'json'            => ['data' => ['attributes' => ['userIds' => $userIds]]],
        ]));
    }

    private function add(int $channelId, int $userId, int $as): ResponseInterface
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        return $this->send($this->request('POST', '/api/chat-channels/'.$channelId.'/members', [
            'authenticatedAs' => $as,
            'json'            => ['data' => ['attributes' => ['userIds' => [$userId]]]],
        ]));
    }

    private function sees(int $channelId, int $as): bool
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        return $this->send($this->request('GET', '/api/chat-channels/'.$channelId, ['authenticatedAs' => $as]))->getStatusCode() === 200;
    }

    public function test_a_one_to_one_needs_only_start_direct(): void
    {
        $this->assertSame(201, $this->open([self::THIRD], self::CREATOR)->getStatusCode());
    }

    public function test_a_group_needs_group_direct(): void
    {
        $this->assertSame(403, $this->open([self::PARTNER, self::THIRD], self::CREATOR)->getStatusCode());
        $this->assertSame(0, $this->database()->table('chat_channels')->where('creator_id', self::CREATOR)->where('id', '<>', self::EMPTY_DM)->count());

        $this->assertSame(201, $this->open([self::PARTNER, self::CREATOR], self::GROUPER)->getStatusCode());
    }

    public function test_turning_a_one_to_one_into_a_group_needs_group_direct(): void
    {
        $this->assertSame(403, $this->add(self::EMPTY_DM, self::THIRD, self::CREATOR)->getStatusCode());
        $this->assertFalse($this->sees(self::EMPTY_DM, self::THIRD));
    }

    public function test_whoever_is_added_to_a_conversation_is_in_it(): void
    {
        $this->assertFalse($this->sees(self::GROUP_DM, self::CREATOR));

        $response = $this->add(self::GROUP_DM, self::CREATOR, self::GROUPER);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($this->sees(self::GROUP_DM, self::CREATOR));
        $this->assertSame(0, $this->database()->table('chat_channel_invites')->where('channel_id', self::GROUP_DM)->count());
        $this->assertSame(
            1,
            $this->database()->table('chat_messages')->where('channel_id', self::GROUP_DM)->where('type', 'system')->count()
        );
    }

    public function test_whoever_left_is_not_pulled_back_in(): void
    {
        $this->assertSame(422, $this->add(self::GROUP_DM, self::FOURTH, self::GROUPER)->getStatusCode());
        $this->assertNotNull($this->database()->table('chat_channel_user')->where('channel_id', self::GROUP_DM)->where('user_id', self::FOURTH)->value('left_at'));
    }
}
