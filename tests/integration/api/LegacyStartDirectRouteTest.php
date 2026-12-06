<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use Psr\Http\Message\ResponseInterface;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * `POST /api/chat/direct`, o alias depreciado de `POST /api/chat-channels/direct`:
 * mesma resposta, mesma conversa e mesmas recusas do endpoint novo.
 */
class LegacyStartDirectRouteTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const MEMBER = 3;

    private const FRIEND = 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $this->prepareDatabase([
            'users' => [
                ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::FRIEND, 'username' => 'friend', 'email' => 'friend@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'viewForum'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.startDirect'],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function start(string $path, array $attributes, ?int $as = self::MEMBER): ResponseInterface
    {
        $options = ['json' => ['data' => ['attributes' => $attributes]]];

        if ($as !== null) {
            $options['authenticatedAs'] = $as;
        }

        return $this->send($this->request('POST', $path, $options));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function test_the_old_route_starts_a_conversation_like_the_new_one(): void
    {
        $response = $this->start('/api/chat/direct', ['userIds' => [self::FRIEND]]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $document = $this->document($response);

        $this->assertSame('chat-channels', $document['data']['type']);
        $this->assertSame('direct', $document['data']['attributes']['type']);
        $this->assertSame(['created' => true], $document['meta']);

        // O endpoint novo acha a mesma conversa: as duas rotas são o mesmo fluxo.
        $again = $this->start('/api/chat-channels/direct', ['userIds' => [self::FRIEND]]);

        $this->assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        $this->assertSame($document['data']['id'], $this->document($again)['data']['id']);
        $this->assertSame(1, $this->database()->table('chat_channels')->where('type', 'direct')->count());
    }

    public function test_the_old_route_validates_participants(): void
    {
        $response = $this->start('/api/chat/direct', ['userIds' => [999]]);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('chat_channels')->count());
    }

    public function test_guests_cannot_use_the_old_route(): void
    {
        $this->assertGreaterThanOrEqual(400, $this->start('/api/chat/direct', ['userIds' => [self::FRIEND]], null)->getStatusCode());
        $this->assertSame(0, $this->database()->table('chat_channels')->count());
    }

    public function test_members_without_the_permission_cannot_use_the_old_route(): void
    {
        $this->database()->table('group_permission')
            ->where('permission', 'ramon-chat.startDirect')
            ->delete();

        $this->assertSame(403, $this->start('/api/chat/direct', ['userIds' => [self::FRIEND]])->getStatusCode());
        $this->assertSame(0, $this->database()->table('chat_channels')->count());
    }
}
