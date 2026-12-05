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
use Illuminate\Database\Events\QueryExecuted;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * A listagem de canais não pode fazer queries por canal (N+1). Mede a mesma
 * página com poucos e com muitos canais, de todos os tipos que a sidebar mostra:
 * o número de queries tem de ser o mesmo.
 */
class ChannelListQueryCountTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const READER = 3;

    private const OTHER = 4;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');
    }

    /**
     * `$perKind` canais de cada tipo: para todos (sem membership), para todos com
     * membership, privado como membro, conversa direta, um canal para todos de
     * onde o leitor saiu e um para todos já lido.
     */
    private function seed(int $perKind): void
    {
        $now = Carbon::now()->toDateTimeString();
        $channels = [];
        $members = [];
        $messages = [];
        $id = 1;
        $messageId = 1;

        $channel = function (array $attributes) use (&$channels, &$messages, &$id, &$messageId, $now): int {
            $channels[] = array_merge([
                'id' => $id, 'type' => 'category', 'name' => 'c'.$id, 'slug' => 'c'.$id, 'status' => 'open',
                'auto_join' => 1, 'is_private' => 0, 'user_count' => 2, 'messages_count' => 1,
                'last_message_id' => $messageId, 'last_message_at' => $now,
                'creator_id' => self::OTHER, 'created_at' => $now, 'updated_at' => $now,
            ], $attributes);
            $messages[] = ['id' => $messageId, 'channel_id' => $id, 'user_id' => self::OTHER, 'number' => 1, 'content' => 'oi', 'created_at' => $now, 'updated_at' => $now];
            $messageId++;

            return $id++;
        };

        $member = function (int $channelId, int $userId, array $attributes = []) use (&$members, $now): void {
            $members[] = array_merge([
                'channel_id' => $channelId, 'user_id' => $userId, 'joined_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ], $attributes);
        };

        for ($i = 0; $i < $perKind; $i++) {
            $channel([]);

            $c = $channel([]);
            $member($c, self::READER, ['last_read_message_id' => 0]);

            $c = $channel(['is_private' => 1, 'auto_join' => 0]);
            $member($c, self::READER);
            $member($c, self::OTHER);

            $c = $channel(['type' => 'direct', 'auto_join' => 0, 'is_private' => 1, 'name' => null, 'slug' => null]);
            $member($c, self::READER);
            $member($c, self::OTHER);

            $c = $channel([]);
            $member($c, self::READER, ['left_at' => $now]);

            // Para todos, membro que já leu tudo: a parte dele no UNION volta vazia.
            $c = $channel([]);
            $member($c, self::READER, ['last_read_message_id' => 1000000]);
        }

        $this->prepareDatabase([
            'users' => [
                ['id' => self::READER, 'username' => 'reader', 'email' => 'reader@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::OTHER, 'username' => 'other', 'email' => 'other@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
            'chat_channels' => $channels,
            'chat_messages' => $messages,
            'chat_channel_user' => $members,
        ]);
    }

    /**
     * Uma página da listagem. O `send()` do flarum/testing já reprova a mesma
     * query repetida com bindings diferentes (N+1); aqui conta-se o total.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function listPage(int $limit): array
    {
        $queries = 0;
        $listening = false;
        $this->database()->listen(function (QueryExecuted $query) use (&$queries, &$listening) {
            if ($listening) {
                $queries++;
            }
        });

        $request = $this->request('GET', '/api/chat-channels', ['authenticatedAs' => self::READER])
            ->withQueryParams(['page' => ['limit' => $limit]]);
        $this->app();
        $listening = true;
        $response = $this->send($request);
        $listening = false;

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return [$queries, json_decode((string) $response->getBody(), true)];
    }

    public function test_a_full_page_costs_the_same_queries_as_a_short_one(): void
    {
        $this->seed(8);

        [$short, $shortDocument] = $this->listPage(5);
        [$full, $fullDocument] = $this->listPage(40);

        $this->assertCount(5, $shortDocument['data']);
        $this->assertCount(40, $fullDocument['data']);
        // Menor ou igual, não igual: a segunda request já encontra caches do
        // processo aquecidos (settings, permissões).
        $this->assertLessThanOrEqual($short, $full, "5 canais: $short queries; 40 canais: $full queries");
    }

    /**
     * O estado carregado em lote tem de dar o mesmo que a leitura canal a canal.
     */
    public function test_the_preloaded_actor_state_is_right_for_each_kind(): void
    {
        $this->seed(1);

        [, $document] = $this->listPage(50);
        $byId = [];

        foreach ($document['data'] as $row) {
            $byId[(int) $row['id']] = $row['attributes'];
        }

        // 1: para todos, sem linha. 2: para todos, membro com marcador em 0.
        // 3: privado. 4: direta. 5: para todos, de onde o leitor saiu.
        $this->assertTrue($byId[1]['isFollowing']);
        $this->assertSame(0, $byId[1]['unreadCount']);
        $this->assertTrue($byId[2]['isFollowing']);
        $this->assertSame(1, $byId[2]['unreadCount']);
        $this->assertTrue($byId[3]['isFollowing']);
        $this->assertTrue($byId[4]['isFollowing']);
        $this->assertFalse($byId[5]['isFollowing']);
        $this->assertSame(0, $byId[5]['unreadCount']);
        $this->assertTrue($byId[5]['canJoin']);
        $this->assertTrue($byId[6]['isFollowing']);
        $this->assertSame(0, $byId[6]['unreadCount']);
    }
}
