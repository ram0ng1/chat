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
 * Rascunhos (`chat-drafts`), transcrição (`chat-messages/transcript`) e histórico
 * de edições como endpoints dos resources.
 */
class DraftAndTranscriptEndpointsTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const ALICE = 3;
    private const BOB = 4;

    private const CH_PUBLIC = 1;
    private const CH_PRIVATE = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $channel = fn (int $id, int $private) => ['id' => $id, 'type' => 'category', 'name' => 'c'.$id, 'slug' => 'c'.$id, 'status' => 'open', 'is_private' => $private, 'created_at' => $now, 'updated_at' => $now];
        $member = fn (int $channel, int $user) => ['channel_id' => $channel, 'user_id' => $user, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        $message = fn (int $id, int $channel, int $number, int $user) => ['id' => $id, 'channel_id' => $channel, 'user_id' => $user, 'number' => $number, 'type' => 'text', 'content' => '<t>m'.$id.'</t>', 'created_at' => $now, 'updated_at' => $now];
        $draft = fn (int $id, int $user, int $channel, string $content) => ['id' => $id, 'user_id' => $user, 'channel_id' => $channel, 'thread_id' => null, 'content' => $content, 'created_at' => $now, 'updated_at' => $now];

        $this->prepareDatabase([
            'users' => [
                ['id' => self::ALICE, 'username' => 'alice', 'email' => 'alice@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::BOB, 'username' => 'bob', 'email' => 'bob@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
            'chat_channels' => [
                $channel(self::CH_PUBLIC, 0),
                $channel(self::CH_PRIVATE, 1),
            ],
            'chat_channel_user' => [
                $member(self::CH_PUBLIC, self::ALICE),
                $member(self::CH_PUBLIC, self::BOB),
                $member(self::CH_PRIVATE, self::BOB),
            ],
            'chat_messages' => [
                $message(1, self::CH_PUBLIC, 1, self::ALICE),
                $message(2, self::CH_PUBLIC, 2, self::BOB),
                $message(3, self::CH_PRIVATE, 1, self::BOB),
            ],
            'chat_message_revisions' => [
                ['id' => 1, 'message_id' => 1, 'content' => '<t>antes</t>', 'edited_by_id' => self::ALICE, 'created_at' => $now],
            ],
            'chat_drafts' => [
                $draft(1, self::ALICE, self::CH_PUBLIC, 'rascunho da alice'),
                $draft(2, self::BOB, self::CH_PUBLIC, 'rascunho do bob'),
                // Canal que a Alice não vê mais: o rascunho não volta.
                $draft(3, self::ALICE, self::CH_PRIVATE, 'rascunho perdido'),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $attributes
     */
    private function call(string $method, string $path, ?int $as, ?array $attributes = null): ResponseInterface
    {
        $options = $as === null ? [] : ['authenticatedAs' => $as];

        if ($attributes !== null) {
            $options['json'] = ['data' => ['attributes' => $attributes]];
        }

        return $this->send($this->request($method, $path, $options));
    }

    /** @return array<string, mixed> */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function test_drafts_list_only_the_actors_own_in_visible_channels(): void
    {
        $response = $this->call('GET', '/api/chat-drafts', self::ALICE);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $data = $this->json($response)['data'];

        $this->assertCount(1, $data);
        $this->assertSame('chat-drafts', $data[0]['type']);
        $this->assertSame('1', $data[0]['id']);
        $this->assertSame(['channelId' => self::CH_PUBLIC, 'threadId' => null, 'content' => 'rascunho da alice'], $data[0]['attributes']);
    }

    public function test_drafts_need_an_account(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/chat-drafts', null)->getStatusCode());
        // Sem sessão o POST para antes (CSRF ou autenticação); nada é gravado.
        $this->assertGreaterThanOrEqual(400, $this->call('POST', '/api/chat-drafts', null, ['channelId' => self::CH_PUBLIC, 'content' => 'x'])->getStatusCode());
        $this->assertSame(3, $this->database()->table('chat_drafts')->count());
    }

    public function test_saving_a_draft_updates_the_existing_one(): void
    {
        $response = $this->call('POST', '/api/chat-drafts', self::ALICE, ['channelId' => self::CH_PUBLIC, 'content' => 'texto novo']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $data = $this->json($response)['data'];

        $this->assertSame('1', $data['id']);
        $this->assertSame('texto novo', $data['attributes']['content']);
        $this->assertSame(1, $this->database()->table('chat_drafts')->where('user_id', self::ALICE)->where('channel_id', self::CH_PUBLIC)->count());
    }

    public function test_an_empty_draft_is_deleted(): void
    {
        $response = $this->call('POST', '/api/chat-drafts', self::ALICE, ['channelId' => self::CH_PUBLIC, 'content' => null]);

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull($this->database()->table('chat_drafts')->find(1));
    }

    public function test_a_draft_is_not_saved_in_a_channel_the_actor_cannot_see(): void
    {
        $this->assertSame(403, $this->call('POST', '/api/chat-drafts', self::ALICE, ['channelId' => self::CH_PRIVATE, 'content' => 'x'])->getStatusCode());
        $this->assertSame('rascunho perdido', $this->database()->table('chat_drafts')->where('id', 3)->value('content'));
    }

    public function test_draft_input_is_validated(): void
    {
        $this->assertSame(422, $this->call('POST', '/api/chat-drafts', self::ALICE, ['content' => 'sem canal'])->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/chat-drafts', self::ALICE, ['channelId' => 'abc', 'content' => 'x'])->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/chat-drafts', self::ALICE, ['channelId' => self::CH_PUBLIC, 'content' => ['lista']])->getStatusCode());
        $this->assertSame('rascunho da alice', $this->database()->table('chat_drafts')->where('id', 1)->value('content'));
    }

    public function test_transcript_renders_only_what_the_actor_can_read(): void
    {
        $response = $this->call('POST', '/api/chat-messages/transcript', self::ALICE, ['messageIds' => [1, 2, 3], 'format' => 'plain']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $attributes = $this->json($response)['data']['attributes'];

        $this->assertSame('plain', $attributes['format']);
        $this->assertSame(2, $attributes['count']);
        $this->assertSame(1, $attributes['omitted']);
        $this->assertStringContainsString('m1', $attributes['content']);
        $this->assertStringNotContainsString('m3', $attributes['content']);
    }

    public function test_transcript_input_is_validated(): void
    {
        $this->assertGreaterThanOrEqual(400, $this->call('POST', '/api/chat-messages/transcript', null, ['messageIds' => [1]])->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/chat-messages/transcript', self::ALICE, ['messageIds' => []])->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/chat-messages/transcript', self::ALICE, ['messageIds' => ['abc']])->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/chat-messages/transcript', self::ALICE, ['messageIds' => [1], 'format' => 'html'])->getStatusCode());
        // Só ids ilegíveis: nada a transcrever.
        $this->assertSame(422, $this->call('POST', '/api/chat-messages/transcript', self::ALICE, ['messageIds' => [3]])->getStatusCode());
    }

    public function test_revisions_return_the_edit_history(): void
    {
        $response = $this->call('GET', '/api/chat-messages/1/revisions', self::ALICE);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $revisions = $this->json($response)['data']['attributes']['revisions'];

        $this->assertIsList($revisions);
        $this->assertCount(1, $revisions);
        $this->assertSame(1, $revisions[0]['id']);
        $this->assertSame(self::ALICE, $revisions[0]['editedBy']['id']);
    }
}
