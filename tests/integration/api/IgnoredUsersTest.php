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
use FoF\IgnoreUsers\User\IgnoredUserIds;
use Psr\Http\Message\ResponseInterface;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * Integração com fof/ignore-users nas conversas diretas: quem é ignorado não
 * abre conversa com quem o ignora, não convida essa pessoa para um grupo e não
 * continua escrevendo numa conversa a dois que já existia. Ignorar é de mão
 * única: quem ignora continua podendo escrever.
 */
class IgnoredUsersTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    /** Ignorado por IGNORER. */
    private const MEMBER = 3;

    /** Ignora MEMBER. */
    private const IGNORER = 4;

    private const OTHER = 5;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(IgnoredUserIds::class)) {
            $this->markTestSkipped('fof/ignore-users is not installed; composer install with dev dependencies.');
        }

        $this->resetVisibilityScopers();

        $this->extension('fof-ignore-users', 'ramon-chat');

        $this->prepareDatabase([
            'users' => [
                ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::IGNORER, 'username' => 'ignorer', 'email' => 'ignorer@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::OTHER, 'username' => 'other', 'email' => 'other@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.startDirect'],
            ],
        ]);
    }

    private function ignore(int $who, int $whom): void
    {
        $this->database()->table('ignored_user')->insert([
            'user_id'         => $who,
            'ignored_user_id' => $whom,
            'ignored_at'      => Carbon::now(),
        ]);
    }

    /**
     * @param  int[]  $userIds
     */
    private function start(array $userIds, int $as): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/chat-channels/direct', [
            'authenticatedAs' => $as,
            'json'            => ['data' => ['attributes' => ['userIds' => $userIds]]],
        ]));
    }

    private function post(int $channelId, int $as): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/chat-messages', [
            'authenticatedAs' => $as,
            'json'            => ['data' => ['attributes' => [
                'channelId' => $channelId,
                'content'   => 'hello there',
            ]]],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(int $channelId, int $as): array
    {
        $response = $this->send($this->request('GET', '/api/chat-channels/'.$channelId, [
            'authenticatedAs' => $as,
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    public function test_an_ignored_user_cannot_start_a_conversation(): void
    {
        $this->ignore(self::IGNORER, self::MEMBER);

        $response = $this->start([self::IGNORER], self::MEMBER);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('chat_channels')->where('type', 'direct')->count());
    }

    public function test_nor_a_group_conversation_that_includes_the_ignorer(): void
    {
        $this->ignore(self::IGNORER, self::MEMBER);

        $response = $this->start([self::IGNORER, self::OTHER], self::MEMBER);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
    }

    public function test_ignoring_is_one_way(): void
    {
        $this->ignore(self::IGNORER, self::MEMBER);

        $response = $this->start([self::MEMBER], self::IGNORER);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $channelId = (int) json_decode((string) $response->getBody(), true)['data']['id'];

        $this->assertSame(201, $this->post($channelId, self::IGNORER)->getStatusCode());
    }

    public function test_an_existing_one_to_one_conversation_stops_taking_messages_from_the_ignored_user(): void
    {
        $created = $this->start([self::IGNORER], self::MEMBER);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        $channelId = (int) json_decode((string) $created->getBody(), true)['data']['id'];

        $this->assertSame(201, $this->post($channelId, self::MEMBER)->getStatusCode());

        $this->ignore(self::IGNORER, self::MEMBER);

        $this->assertFalse($this->attributes($channelId, self::MEMBER)['canPostMessage']);
        $this->assertSame(403, $this->post($channelId, self::MEMBER)->getStatusCode());

        // A outra pessoa segue escrevendo.
        $this->assertTrue($this->attributes($channelId, self::IGNORER)['canPostMessage']);
        $this->assertSame(201, $this->post($channelId, self::IGNORER)->getStatusCode());
    }

    public function test_a_group_conversation_keeps_working(): void
    {
        $created = $this->start([self::IGNORER, self::OTHER], self::MEMBER);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        $channelId = (int) json_decode((string) $created->getBody(), true)['data']['id'];

        $this->ignore(self::IGNORER, self::MEMBER);

        $this->assertTrue($this->attributes($channelId, self::MEMBER)['canPostMessage']);
        $this->assertSame(201, $this->post($channelId, self::MEMBER)->getStatusCode());
    }

    public function test_conversations_are_untouched_when_nobody_is_ignored(): void
    {
        $this->ignore(self::IGNORER, self::OTHER);

        $created = $this->start([self::IGNORER], self::MEMBER);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getBody());

        $channelId = (int) json_decode((string) $created->getBody(), true)['data']['id'];

        $this->assertSame(201, $this->post($channelId, self::MEMBER)->getStatusCode());
    }
}
