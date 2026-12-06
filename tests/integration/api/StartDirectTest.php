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
use Psr\Http\Message\ResponseInterface;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * `POST /api/chat-channels/direct`: o endpoint do resource responde com o canal
 * serializado pelo próprio resource, com os outros participantes incluídos e
 * `meta.created` dizendo se a conversa é nova.
 */
class StartDirectTest extends TestCase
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
     * @param  array<string, mixed>|null  $attributes
     */
    private function start(?array $attributes, ?int $as = self::MEMBER): ResponseInterface
    {
        $options = ['json' => ['data' => ['attributes' => $attributes]]];

        if ($as !== null) {
            $options['authenticatedAs'] = $as;
        }

        return $this->send($this->request('POST', '/api/chat-channels/direct', $options));
    }

    /**
     * @return array<string, mixed>
     */
    private function document(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function test_a_new_conversation_answers_with_the_full_channel_document(): void
    {
        $response = $this->start(['userIds' => [self::FRIEND]]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $document = $this->document($response);

        $this->assertSame('chat-channels', $document['data']['type']);
        $this->assertSame('direct', $document['data']['attributes']['type']);
        $this->assertTrue($document['data']['attributes']['canPostMessage']);
        $this->assertSame(['created' => true], $document['meta']);

        // O outro lado vem incluído para a sidebar; o próprio ator, não.
        $this->assertSame(
            [['type' => 'users', 'id' => (string) self::FRIEND]],
            $document['data']['relationships']['directParticipants']['data']
        );
        $this->assertContains(
            (string) self::FRIEND,
            array_map(fn (array $resource) => $resource['id'], array_filter(
                $document['included'] ?? [],
                fn (array $resource) => $resource['type'] === 'users'
            ))
        );

        $this->assertSame(1, $this->database()->table('chat_channels')->where('type', 'direct')->count());
        $this->assertSame(2, $this->database()->table('chat_channel_user')->where('channel_id', (int) $document['data']['id'])->count());
    }

    public function test_reopening_returns_the_same_conversation_without_creating_one(): void
    {
        $first = $this->document($this->start(['userIds' => [self::FRIEND]]));

        $again = $this->start(['userIds' => [self::FRIEND, self::MEMBER, self::FRIEND]]);

        $this->assertSame(200, $again->getStatusCode(), (string) $again->getBody());

        $document = $this->document($again);

        $this->assertSame($first['data']['id'], $document['data']['id']);
        $this->assertSame(['created' => false], $document['meta']);
        $this->assertSame(1, $this->database()->table('chat_channels')->where('type', 'direct')->count());
    }

    public function test_participants_are_validated(): void
    {
        foreach ([
            'missing'       => [],
            'not a list'    => ['userIds' => 'abc'],
            'not integers'  => ['userIds' => ['abc']],
            'only the actor' => ['userIds' => [self::MEMBER]],
            'unknown user'  => ['userIds' => [999]],
        ] as $case => $attributes) {
            $response = $this->start($attributes);

            $this->assertSame(422, $response->getStatusCode(), $case.': '.$response->getBody());
            // `userIds` ou `userIds.0`, conforme a regra que reprovou.
            $this->assertStringStartsWith('/data/attributes/userIds', (string) ($this->document($response)['errors'][0]['source']['pointer'] ?? ''), $case);
        }

        $this->assertSame(0, $this->database()->table('chat_channels')->count());
    }

    public function test_guests_cannot_start_a_conversation(): void
    {
        // Sem sessão o pedido para antes (CSRF ou autenticação); nada é criado.
        $this->assertGreaterThanOrEqual(400, $this->start(['userIds' => [self::FRIEND]], null)->getStatusCode());
        $this->assertSame(0, $this->database()->table('chat_channels')->count());
    }
}
