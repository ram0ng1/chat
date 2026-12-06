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
 * Os endpoints próprios validam `data.attributes` antes de agir. Antes liam o
 * corpo com cast silencioso: `"abc"` virava 0, um array virava `true` e um array
 * no lugar de texto estourava em 500.
 */
class RequestValidationTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const MEMBER = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'users' => [
                ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.flagMessage'],
            ],
            'chat_channels' => [
                ['id' => 1, 'type' => 'category', 'name' => 'geral', 'slug' => 'geral', 'status' => 'open', 'threading_enabled' => 1, 'created_at' => $now, 'updated_at' => $now],
                // Arquivar só vale para canal fechado.
                ['id' => 2, 'type' => 'category', 'name' => 'fechado', 'slug' => 'fechado', 'status' => 'closed', 'created_at' => $now, 'updated_at' => $now],
            ],
            // Postar exige ser membro.
            'chat_channel_user' => [
                ['channel_id' => 1, 'user_id' => self::MEMBER, 'hidden' => 0, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_messages' => [
                ['id' => 1, 'channel_id' => 1, 'user_id' => 1, 'number' => 1, 'type' => 'text', 'content' => '<t>raiz</t>', 'thread_id' => 7, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'channel_id' => 1, 'user_id' => 1, 'number' => 2, 'type' => 'text', 'content' => '<t>resposta</t>', 'thread_id' => 7, 'pinned_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_threads' => [
                ['id' => 7, 'channel_id' => 1, 'original_message_id' => 1, 'creator_id' => 1, 'status' => 'open', 'replies_count' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function post(string $path, string $type, array $attributes, int $as = self::MEMBER): array
    {
        $response = $this->send($this->request('POST', $path, [
            'authenticatedAs' => $as,
            'json'            => ['data' => ['type' => $type, 'attributes' => $attributes]],
        ]));

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getBody(), true) ?? [];

        return [$response->getStatusCode(), $body];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function assertErrorOn(string $field, array $body): void
    {
        $pointers = array_map(
            fn (array $error) => $error['source']['pointer'] ?? null,
            $body['errors'] ?? []
        );

        $this->assertContains('/data/attributes/'.$field, $pointers, json_encode($body) ?: '');
    }

    public function test_a_non_numeric_channel_id_is_rejected_on_send(): void
    {
        [$status, $body] = $this->post('/api/chat-messages', 'chat-messages', ['channelId' => 'abc', 'content' => 'oi']);

        $this->assertSame(422, $status);
        $this->assertErrorOn('channelId', $body);
    }

    public function test_upload_ids_must_be_a_list_of_ids(): void
    {
        [$status, $body] = $this->post('/api/chat-messages', 'chat-messages', ['channelId' => 1, 'content' => 'oi', 'uploadIds' => ['x']]);

        $this->assertSame(422, $status);
        $this->assertErrorOn('uploadIds.0', $body);
    }

    public function test_a_valid_message_still_sends(): void
    {
        [$status] = $this->post('/api/chat-messages', 'chat-messages', ['channelId' => '1', 'content' => 'oi']);

        $this->assertSame(201, $status);
    }

    public function test_read_marker_must_be_an_id(): void
    {
        [$status, $body] = $this->post('/api/chat-channels/1/read', 'chat-channels', ['lastReadMessageId' => 'abc']);

        $this->assertSame(422, $status);
        $this->assertErrorOn('lastReadMessageId', $body);
    }

    /**
     * `hidden: "yes"` virava true pelo cast; agora não passa por booleano.
     */
    public function test_join_hidden_must_be_a_boolean(): void
    {
        [$status, $body] = $this->post('/api/chat-channels/1/join', 'chat-channels', ['hidden' => 'yes']);

        $this->assertSame(422, $status);
        $this->assertErrorOn('hidden', $body);
    }

    /**
     * Um título em array chegava ao ChannelArchiver como `?string` e dava 500.
     */
    public function test_archive_title_must_be_text(): void
    {
        [$status, $body] = $this->post('/api/chat-channels/2/archive', 'chat-channels', ['title' => ['x']], 1);

        $this->assertSame(422, $status);
        $this->assertErrorOn('title', $body);
    }

    /**
     * Nível fora da lista era trocado por "sempre" em silêncio.
     */
    public function test_thread_tracking_level_must_be_known(): void
    {
        [$status, $body] = $this->post('/api/chat-threads/7/tracking', 'chat-threads', ['notificationLevel' => 9]);

        $this->assertSame(422, $status);
        $this->assertErrorOn('notificationLevel', $body);
    }

    public function test_a_flag_needs_a_message_id(): void
    {
        [$status, $body] = $this->post('/api/chat-message-flags', 'chat-message-flags', ['reason' => 'spam']);

        $this->assertSame(422, $status);
        $this->assertErrorOn('messageId', $body);
    }

    /**
     * A lista de fixadas pede `includeThreadReplies`; sem filtro registrado com
     * essa chave, a resposta fixada nunca aparecia.
     */
    public function test_pinned_thread_replies_are_listed_when_asked(): void
    {
        $ids = function (array $filter): array {
            $response = $this->send($this->request('GET', '/api/chat-messages', [
                'authenticatedAs' => self::MEMBER,
            ])->withQueryParams(['filter' => $filter]));

            $this->assertSame(200, $response->getStatusCode());

            /** @var array{data: array<int, array{id: string}>} $body */
            $body = json_decode((string) $response->getBody(), true);

            return array_map(fn (array $row) => (int) $row['id'], $body['data']);
        };

        $this->assertSame([], $ids(['channel' => '1', 'pinned' => '1']));
        $this->assertSame([2], $ids(['channel' => '1', 'pinned' => '1', 'includeThreadReplies' => '1']));
    }
}
