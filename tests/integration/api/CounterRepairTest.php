<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Ramon\Chat\Channel;
use Ramon\Chat\Console\PruneChatCommand;
use Ramon\Chat\Console\RecountChatCommand;
use Ramon\Chat\Service\MembershipManager;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;
use Ramon\Chat\Webhook;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Os caches de contagem têm uma definição só e uma rotina só de recálculo:
 * `chat:recount` conserta o que divergiu, `user_count` conta memberships ativas e
 * visíveis em todo caminho, entregas de webhook não se perdem e a retenção purga
 * os canais excluídos.
 */
class CounterRepairTest extends TestCase
{
    use ResetsVisibilityScopers;
    use RetrievesAuthorizedUsers;

    private const PASSWORD_HASH = '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim';

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $now = Carbon::now()->toDateTimeString();
        $message = fn (int $id, int $channel, int $number, array $extra = []) => array_merge([
            'id' => $id, 'channel_id' => $channel, 'user_id' => 1, 'number' => $number, 'type' => 'text',
            'content' => '<t>m'.$id.'</t>', 'created_at' => $now, 'updated_at' => $now,
        ], $extra);

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'observer', 'password' => self::PASSWORD_HASH, 'email' => 'observer@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'gone', 'password' => self::PASSWORD_HASH, 'email' => 'gone@machine.local', 'is_email_confirmed' => 1],
            ],
            // Números todos errados de propósito.
            'chat_channels' => [
                ['id' => 1, 'type' => 'category', 'name' => 'geral', 'slug' => 'geral', 'status' => 'open', 'creator_id' => 1, 'messages_count' => 99, 'user_count' => 99, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'type' => 'category', 'name' => 'outro', 'slug' => 'outro', 'status' => 'open', 'creator_id' => 1, 'messages_count' => 99, 'user_count' => 99, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_channel_user' => [
                ['channel_id' => 1, 'user_id' => 1, 'joined_at' => $now, 'last_read_message_id' => 0, 'unread_count' => 50, 'created_at' => $now],
                ['channel_id' => 1, 'user_id' => 2, 'joined_at' => $now, 'created_at' => $now],
                // Oculto e quem saiu não contam.
                ['channel_id' => 1, 'user_id' => 3, 'hidden' => 1, 'joined_at' => $now, 'created_at' => $now],
                ['channel_id' => 1, 'user_id' => 4, 'joined_at' => $now, 'left_at' => $now, 'created_at' => $now],
                ['channel_id' => 2, 'user_id' => 1, 'joined_at' => $now, 'created_at' => $now],
            ],
            'chat_messages' => [
                $message(1, 1, 1),
                $message(2, 1, 2, ['thread_id' => 1]),
                $message(3, 1, 3, ['thread_id' => 1, 'user_id' => 2]),
                $message(4, 1, 4, ['deleted_at' => $now]),
                $message(5, 2, 1),
            ],
            'chat_threads' => [
                // Tópico 1: raiz (2) e uma resposta (3). Tópico 2: nenhuma mensagem.
                ['id' => 1, 'channel_id' => 1, 'original_message_id' => 2, 'creator_id' => 1, 'status' => 'open', 'replies_count' => 7, 'created_at' => $now, 'updated_at' => $now],
                ['id' => 2, 'channel_id' => 1, 'original_message_id' => 77, 'creator_id' => 1, 'status' => 'open', 'replies_count' => 3, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_thread_user' => [
                ['thread_id' => 2, 'user_id' => 1, 'created_at' => $now],
            ],
            'chat_webhooks' => [
                ['id' => 1, 'name' => 'bot', 'channel_id' => 1, 'key' => str_repeat('k', 32), 'active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    /** @param array<string, mixed> $input */
    private function runCommand(string $class, array $input = []): string
    {
        $output = new BufferedOutput();
        $this->app()->getContainer()->make($class)->run(new ArrayInput($input), $output);

        return $output->fetch();
    }

    private function channel(int $id): ?object
    {
        return $this->database()->table('chat_channels')->where('id', $id)->first();
    }

    public function test_recount_fixes_every_cache_of_the_channel(): void
    {
        $output = $this->runCommand(RecountChatCommand::class);

        $this->assertStringContainsString('removed 1 empty thread', $output);

        $channel = $this->channel(1);
        $this->assertSame(3, (int) $channel->messages_count, 'the soft-deleted message is not counted');
        $this->assertSame(3, (int) $channel->last_message_id);
        $this->assertSame(2, (int) $channel->user_count, 'hidden and departed members are not counted');

        $this->assertSame(1, (int) $this->database()->table('chat_threads')->where('id', 1)->value('replies_count'));
        $this->assertSame(0, $this->database()->table('chat_threads')->where('id', 2)->count(), 'an empty thread is removed');
        $this->assertSame(0, $this->database()->table('chat_thread_user')->where('thread_id', 2)->count());

        // Só a 3 é de outra pessoa: 1 e 2 são dele e a 4 está apagada.
        $this->assertSame(1, (int) $this->database()->table('chat_channel_user')->where('channel_id', 1)->where('user_id', 1)->value('unread_count'));
    }

    public function test_recount_can_be_limited_to_some_channels(): void
    {
        $this->runCommand(RecountChatCommand::class, ['--channel' => ['2']]);

        $this->assertSame(1, (int) $this->channel(2)->user_count);
        $this->assertSame(1, (int) $this->channel(2)->messages_count);
        $this->assertSame(99, (int) $this->channel(1)->user_count, 'other channels are left alone');
    }

    public function test_recount_rejects_an_invalid_channel_id(): void
    {
        $output = new BufferedOutput();
        $code = $this->app()->getContainer()->make(RecountChatCommand::class)->run(new ArrayInput(['--channel' => ['1; drop']]), $output);

        $this->assertSame(1, $code);
        $this->assertSame(99, (int) $this->channel(1)->user_count);
    }

    public function test_joining_and_leaving_recount_from_the_table(): void
    {
        $this->app();
        $manager = resolve(MembershipManager::class);

        /** @var Channel $channel */
        $channel = Channel::query()->findOrFail(1);
        $this->assertSame(99, $channel->user_count);

        // Quem volta conta; o número sai da tabela, não de 99 + 1.
        $manager->join($channel, User::query()->findOrFail(4));
        $this->assertSame(3, $channel->user_count);
        $this->assertSame(3, (int) $this->channel(1)->user_count);

        // Ficar oculto tira da conta; sair oculto não muda nada.
        $manager->join($channel, User::query()->findOrFail(4), hidden: true);
        $this->assertSame(2, (int) $this->channel(1)->user_count);

        $manager->leave($channel, User::query()->findOrFail(2));
        $this->assertSame(1, (int) $this->channel(1)->user_count);
        $this->assertSame(1, $channel->user_count);
    }

    public function test_concurrent_webhook_deliveries_are_all_counted(): void
    {
        $this->app();

        // Duas requisições carregaram o webhook antes de qualquer uma gravar.
        $first = Webhook::query()->findOrFail(1);
        $second = Webhook::query()->findOrFail(1);

        $first->recordDelivery();
        $second->recordDelivery();

        $this->assertSame(2, (int) $this->database()->table('chat_webhooks')->where('id', 1)->value('deliveries_count'));
        $this->assertNotNull($this->database()->table('chat_webhooks')->where('id', 1)->value('last_delivered_at'));
    }

    public function test_the_migration_recounts_user_count_without_hidden_members(): void
    {
        $migration = require __DIR__.'/../../../migrations/2026_12_05_000005_recount_chat_channel_user_count.php';
        $migration['up']($this->database()->getSchemaBuilder());

        $this->assertSame(2, (int) $this->channel(1)->user_count);
        $this->assertSame(1, (int) $this->channel(2)->user_count);
    }

    public function test_prune_purges_channels_deleted_past_the_retention_window(): void
    {
        $long = Carbon::now()->subDays(200)->toDateTimeString();
        $recent = Carbon::now()->subDays(3)->toDateTimeString();

        $this->database()->table('chat_channels')->where('id', 1)->update(['deleted_at' => $long, 'deleted_by_id' => 1]);
        $this->database()->table('chat_channels')->where('id', 2)->update(['deleted_at' => $recent, 'deleted_by_id' => 1]);

        $dry = $this->runCommand(PruneChatCommand::class, ['--dry-run' => true]);
        $this->assertStringContainsString('1 deleted channel(s) purged', $dry);
        $this->assertSame(2, $this->database()->table('chat_channels')->count(), 'a dry run deletes nothing');

        $this->runCommand(PruneChatCommand::class);

        $this->assertNull($this->channel(1));
        $this->assertSame(0, $this->database()->table('chat_messages')->where('channel_id', 1)->count());
        $this->assertSame(0, $this->database()->table('chat_threads')->where('channel_id', 1)->count());
        $this->assertSame(0, $this->database()->table('chat_channel_user')->where('channel_id', 1)->count());

        $this->assertNotNull($this->channel(2), 'deleted three days ago: still inside the window');
        $this->assertSame(1, $this->database()->table('chat_messages')->where('channel_id', 2)->count());
    }
}
