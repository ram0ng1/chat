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
 * As flags `can*` de cada mensagem não podem custar queries por autor. O caso
 * caro é o leitor que modera o canal: `canDelete` pergunta se o autor o supera
 * (admin, moderação global, dono ou moderador do canal).
 */
class MessageListQueryCountTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const READER = 3;

    private const OWNER = 4;

    private const FIRST_AUTHOR = 100;

    private const AUTHORS = 12;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $users = [
            ['id' => self::READER, 'username' => 'reader', 'email' => 'reader@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ['id' => self::OWNER, 'username' => 'owner', 'email' => 'owner@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
        ];
        $members = [
            ['channel_id' => 1, 'user_id' => self::READER, 'is_moderator' => 1, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now],
            ['channel_id' => 1, 'user_id' => self::OWNER, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ];
        $messages = [];
        $number = 1;

        for ($i = 0; $i < self::AUTHORS; $i++) {
            $id = self::FIRST_AUTHOR + $i;
            $users[] = ['id' => $id, 'username' => 'u'.$id, 'email' => 'u'.$id.'@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1];
            // Um a cada três autores também modera o canal.
            $members[] = ['channel_id' => 1, 'user_id' => $id, 'is_moderator' => $i % 3 === 0 ? 1 : 0, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        }

        // Uma mensagem de cada autor, do dono e do próprio leitor, duas vezes.
        foreach ([0, 1] as $round) {
            foreach (array_merge([self::OWNER, self::READER], range(self::FIRST_AUTHOR, self::FIRST_AUTHOR + self::AUTHORS - 1)) as $author) {
                $messages[] = ['id' => $number, 'channel_id' => 1, 'user_id' => $author, 'number' => $number, 'content' => '<t>m'.$number.'</t>', 'created_at' => $now, 'updated_at' => $now];
                $number++;
            }
        }

        $this->setting('ramon-chat.channel_ownership', 'members');

        $this->prepareDatabase([
            'users' => $users,
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.react'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.flagMessage'],
            ],
            'chat_channels' => [
                ['id' => 1, 'type' => 'category', 'name' => 'sala', 'slug' => 'sala', 'status' => 'open', 'is_private' => 1, 'auto_join' => 0, 'creator_id' => self::OWNER, 'user_count' => self::AUTHORS + 2, 'messages_count' => $number - 1, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_messages' => $messages,
            'chat_channel_user' => $members,
        ]);
    }

    public function test_a_channel_moderator_reads_the_page_without_queries_per_author(): void
    {
        // O send() do flarum/testing reprova a mesma query repetida com bindings
        // diferentes.
        $response = $this->send(
            $this->request('GET', '/api/chat-messages', ['authenticatedAs' => self::READER])
                ->withQueryParams(['filter' => ['channel' => 1], 'sort' => '-id', 'page' => ['limit' => 50]])
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $byAuthor = [];

        foreach (json_decode((string) $response->getBody(), true)['data'] as $row) {
            $byAuthor[(int) $row['relationships']['user']['data']['id']] = $row['attributes']['canDelete'];
        }

        // O moderador do canal apaga a de membros comuns e a própria, nunca a do
        // dono nem a de outro moderador.
        $this->assertTrue($byAuthor[self::READER]);
        $this->assertFalse($byAuthor[self::OWNER]);
        $this->assertFalse($byAuthor[self::FIRST_AUTHOR]);
        $this->assertTrue($byAuthor[self::FIRST_AUTHOR + 1]);
        $this->assertFalse($byAuthor[self::FIRST_AUTHOR + 3]);
        $this->assertTrue($byAuthor[self::FIRST_AUTHOR + 4]);
    }
}
