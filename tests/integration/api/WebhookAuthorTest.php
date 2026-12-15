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
use Ramon\Chat\Message;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;
use Ramon\Chat\Webhook;

/**
 * A quem uma entrega de webhook é atribuída: sem conta escolhida vira mensagem
 * do bot (não texto sem autor, que o stream desenha como conta apagada); com
 * conta, pertence àquele admin, e só um admin pode ser escolhido.
 */
class WebhookAuthorTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    private const ADMIN = 1;
    private const MEMBER = 3;
    private const DEMOTED = 4;

    /** Montado em partes para scanners de segredo não lerem a fixture como credencial. */
    private const KEY_BOT = 'test'.'webhook'.'bot'.'00000000000000000000000000000000000';
    private const KEY_ADMIN = 'test'.'webhook'.'adm'.'00000000000000000000000000000000000';
    private const KEY_DEMOTED = 'test'.'webhook'.'dem'.'00000000000000000000000000000000000';

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'users' => [
                ['id' => self::MEMBER, 'username' => 'member', 'email' => 'member@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
                ['id' => self::DEMOTED, 'username' => 'demoted', 'email' => 'demoted@machine.local', 'password' => self::PASSWORD_HASH, 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
            'chat_channels' => [
                ['id' => 1, 'type' => 'category', 'name' => 'Geral', 'slug' => 'geral', 'status' => 'open', 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_webhooks' => [
                ['id' => 1, 'name' => 'bot', 'channel_id' => 1, 'key' => self::KEY_BOT, 'active' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'name' => 'admin', 'channel_id' => 1, 'user_id' => self::ADMIN, 'key' => self::KEY_ADMIN, 'active' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 3, 'name' => 'demoted', 'channel_id' => 1, 'user_id' => self::DEMOTED, 'key' => self::KEY_DEMOTED, 'active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    private function deliver(string $key, mixed $text = 'hello from CI'): int
    {
        $this->app()->getContainer()->make(Repository::class)->clear();

        return $this->send(
            $this->request('POST', '/api/chat/hooks/'.$key, [
                'json' => ['text' => $text],
            ])
        )->getStatusCode();
    }

    public function test_without_an_account_a_delivery_is_a_bot_message(): void
    {
        $this->assertSame(201, $this->deliver(self::KEY_BOT));

        $message = Message::query()->where('webhook_id', 1)->firstOrFail();

        $this->assertSame(Message::TYPE_BOT, $message->type);
        $this->assertNull($message->user_id);
    }

    public function test_a_delivery_is_posted_as_the_chosen_admin(): void
    {
        $this->assertSame(201, $this->deliver(self::KEY_ADMIN));

        $message = Message::query()->where('webhook_id', 2)->firstOrFail();

        $this->assertSame(Message::TYPE_TEXT, $message->type);
        $this->assertSame(self::ADMIN, $message->user_id);
    }

    public function test_an_account_that_is_no_longer_admin_falls_back_to_the_bot(): void
    {
        $this->assertSame(201, $this->deliver(self::KEY_DEMOTED));

        $message = Message::query()->where('webhook_id', 3)->firstOrFail();

        $this->assertSame(Message::TYPE_BOT, $message->type);
        $this->assertNull($message->user_id);
    }

    /*
     * A entrega passa pelo MessageDispatcher: contador e última mensagem do canal,
     * não lida para os membros e registro da entrega, tudo junto.
     */
    public function test_a_delivery_counts_like_any_other_message(): void
    {
        $now = Carbon::now()->toDateTimeString();

        $this->database()->table('chat_channel_user')->insert([
            'channel_id' => 1, 'user_id' => self::MEMBER, 'joined_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->assertSame(201, $this->deliver(self::KEY_BOT));

        $message = Message::query()->where('webhook_id', 1)->firstOrFail();

        $channel = $this->database()->table('chat_channels')->where('id', 1)->first();
        $this->assertSame(1, (int) $channel->messages_count);
        $this->assertSame($message->id, (int) $channel->last_message_id);

        $this->assertSame(1, (int) $this->database()->table('chat_channel_user')
            ->where('channel_id', 1)
            ->where('user_id', self::MEMBER)
            ->value('unread_count'));

        $webhook = Webhook::query()->findOrFail(1);
        $this->assertSame(1, (int) $webhook->deliveries_count);
        $this->assertNotNull($webhook->last_delivered_at);
    }

    public function test_a_channel_wide_mention_reaches_the_channel_where_it_is_allowed(): void
    {
        foreach ([true, false] as $allowed) {
            $this->database()->table('chat_messages')->delete();
            $this->database()->table('chat_channel_user')->delete();
            $this->database()->table('chat_channels')->where('id', 1)->update(['allow_channel_wide_mentions' => $allowed]);
            $this->database()->table('chat_channel_user')->insert([
                'channel_id' => 1, 'user_id' => self::MEMBER, 'joined_at' => Carbon::now(), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);

            $this->assertSame(201, $this->deliver(self::KEY_BOT, 'deploy falhou @here'));

            $message = Message::query()->where('webhook_id', 1)->firstOrFail();

            $this->assertSame(
                $allowed ? ['here'] : [],
                $this->database()->table('chat_message_mentions')->where('message_id', $message->id)->pluck('type')->all()
            );
            $this->assertSame($allowed ? 1 : 0, (int) $this->database()->table('chat_channel_user')
                ->where('channel_id', 1)
                ->where('user_id', self::MEMBER)
                ->value('unread_mentions_count'));
        }
    }

    public function test_a_channel_for_everyone_takes_no_channel_wide_mention_from_a_webhook(): void
    {
        $this->database()->table('chat_channels')->where('id', 1)->update(['allow_channel_wide_mentions' => true, 'auto_join' => true]);

        $this->assertSame(201, $this->deliver(self::KEY_BOT, 'deploy falhou @all'));

        $message = Message::query()->where('webhook_id', 1)->firstOrFail();

        $this->assertSame(0, $this->database()->table('chat_message_mentions')->where('message_id', $message->id)->count());
    }

    public function test_a_webhook_does_not_borrow_its_authors_group_mentions(): void
    {
        $this->assertSame(201, $this->deliver(self::KEY_ADMIN, '@Mods olhem isto'));

        $message = Message::query()->where('webhook_id', 2)->firstOrFail();

        $this->assertSame(0, $this->database()->table('chat_message_mentions')->where('message_id', $message->id)->where('type', 'group')->count());
    }

    public function test_only_an_admin_can_be_chosen(): void
    {
        $patch = fn (?int $userId) => $this->send(
            $this->request('PATCH', '/api/chat-webhooks/1', [
                'authenticatedAs' => self::ADMIN,
                'json'            => ['data' => ['type' => 'chat-webhooks', 'id' => '1', 'attributes' => ['userId' => $userId]]],
            ])
        )->getStatusCode();

        $this->assertSame(422, $patch(self::MEMBER));
        $this->assertNull(Webhook::query()->findOrFail(1)->user_id);

        $this->assertSame(200, $patch(self::ADMIN));
        $this->assertSame(self::ADMIN, Webhook::query()->findOrFail(1)->user_id);

        $this->assertSame(200, $patch(null));
        $this->assertNull(Webhook::query()->findOrFail(1)->user_id);
    }

    public function test_a_text_that_is_not_a_string_is_refused(): void
    {
        $this->assertSame(422, $this->deliver(self::KEY_BOT, ['a', 'b']));
        $this->assertSame(422, $this->deliver(self::KEY_BOT, ['nested' => 'object']));
        $this->assertSame(0, Message::query()->where('webhook_id', 1)->count());
    }
}