<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\QueryException;
use Ramon\Chat\Channel;
use Ramon\Chat\Draft;

/**
 * Chaves e FKs da integridade do banco: cada migration limpa o que já está
 * errado, o banco passa a recusar o erro, e o `down` desfaz.
 */
class DatabaseIntegrityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const MIGRATIONS = __DIR__.'/../../../migrations/';

    private const MEMBER = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'ramon-chat');

        $now = Carbon::now()->toDateTimeString();

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
            'tags' => [
                ['id' => 1, 'name' => 'Lounge', 'slug' => 'lounge', 'position' => 0, 'is_restricted' => 0],
            ],
            'chat_channels' => [
                $this->channel(1, 'one', $now, tagId: 1),
                $this->channel(2, 'two', $now),
            ],
            'chat_channel_ranks' => [
                ['id' => 10, 'channel_id' => 1, 'name' => 'Helper', 'show_badge' => 1, 'position' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
            'chat_webhooks' => [
                ['id' => 1, 'name' => 'bot', 'channel_id' => 2, 'key' => str_repeat('k', 40), 'active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ],
        ]);
    }

    public function test_rank_members_follow_the_channel_of_their_rank(): void
    {
        $migration = $this->migration('2026_12_05_000001_add_keys_to_chat_channel_rank_user.php');
        $schema = $this->database()->getSchemaBuilder();

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);

            // Cópia errada do canal: o cargo 10 é do canal 1.
            $this->database()->table('chat_channel_rank_user')->insert(['rank_id' => 10, 'user_id' => self::MEMBER, 'channel_id' => 2]);

            $migration['up']($schema);
            $migration['up']($schema);

            $this->assertSame([1], $this->database()->table('chat_channel_rank_user')->pluck('channel_id')->map(fn ($id) => (int) $id)->all());
        } else {
            $this->database()->table('chat_channel_rank_user')->insert(['rank_id' => 10, 'user_id' => self::MEMBER, 'channel_id' => 1]);
        }

        $this->assertTrue($schema->hasIndex('chat_channel_rank_user', ['rank_id', 'user_id'], 'primary'));
        $this->assertHasForeign('chat_channel_rank_user', ['rank_id', 'channel_id'], 'chat_channel_ranks');

        if ($this->enforcesForeignKeys()) {
            $this->assertRefused(fn () => $this->database()->table('chat_channel_rank_user')->insert(['rank_id' => 10, 'user_id' => 1, 'channel_id' => 2]));
        }

        $this->assertRefused(fn () => $this->database()->table('chat_channel_rank_user')->insert(['rank_id' => 10, 'user_id' => self::MEMBER, 'channel_id' => 1]));

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);
            $this->assertFalse($schema->hasIndex('chat_channel_rank_user', ['rank_id', 'user_id'], 'primary'));
            $migration['up']($schema);
        }
    }

    public function test_dangling_webhook_and_discussion_ids_are_cleared_and_then_kept_clear(): void
    {
        $migration = $this->migration('2026_12_05_000002_add_foreign_keys_to_webhook_and_archive_columns.php');
        $schema = $this->database()->getSchemaBuilder();
        $now = Carbon::now()->toDateTimeString();

        $valid = ['id' => 1, 'channel_id' => 2, 'number' => 1, 'type' => 'bot', 'webhook_id' => 1, 'content' => '<t>a</t>', 'created_at' => $now, 'updated_at' => $now];

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);

            $this->database()->table('chat_messages')->insert([
                $valid,
                ['id' => 2, 'channel_id' => 2, 'number' => 2, 'type' => 'bot', 'webhook_id' => 99, 'content' => '<t>b</t>', 'created_at' => $now, 'updated_at' => $now],
            ]);
            $this->database()->table('chat_channels')->where('id', 2)->update(['archived_discussion_id' => 99]);

            $migration['up']($schema);
            $migration['up']($schema);

            $this->assertNull($this->database()->table('chat_messages')->where('id', 2)->value('webhook_id'));
            $this->assertNull($this->database()->table('chat_channels')->where('id', 2)->value('archived_discussion_id'));
        } else {
            $this->database()->table('chat_messages')->insert($valid);
        }

        $this->assertSame(1, (int) $this->database()->table('chat_messages')->where('id', 1)->value('webhook_id'));

        $this->assertHasForeign('chat_messages', ['webhook_id'], 'chat_webhooks');
        $this->assertHasForeign('chat_channels', ['archived_discussion_id'], 'discussions');

        if ($this->enforcesForeignKeys()) {
            $this->database()->table('chat_webhooks')->where('id', 1)->delete();
            $this->assertNull($this->database()->table('chat_messages')->where('id', 1)->value('webhook_id'), 'deleting the webhook keeps the message');

            $this->assertRefused(fn () => $this->database()->table('chat_channels')->where('id', 2)->update(['archived_discussion_id' => 99]));
        }

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);
            $migration['up']($schema);
        }
    }

    public function test_one_channel_draft_per_user_and_channel(): void
    {
        $migration = $this->migration('2026_12_05_000003_make_chat_drafts_scope_unique.php');
        $schema = $this->database()->getSchemaBuilder();

        $newest = ['id' => 2, 'user_id' => self::MEMBER, 'channel_id' => 1, 'thread_id' => null, 'content' => 'new', 'created_at' => '2026-01-02 00:00:00', 'updated_at' => '2026-01-02 00:00:00'];

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);

            $this->database()->table('chat_drafts')->insert([
                ['id' => 1, 'user_id' => self::MEMBER, 'channel_id' => 1, 'thread_id' => null, 'content' => 'old', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
                $newest,
            ]);

            $migration['up']($schema);
            $migration['up']($schema);
        } else {
            $this->database()->table('chat_drafts')->insert($newest);
        }

        $this->assertSame(['new'], $this->database()->table('chat_drafts')->pluck('content')->all());

        $this->assertRefused(fn () => $this->database()->table('chat_drafts')->insert(
            ['user_id' => self::MEMBER, 'channel_id' => 1, 'thread_id' => null, 'content' => 'again', 'created_at' => '2026-01-03 00:00:00', 'updated_at' => '2026-01-03 00:00:00'],
        ));

        $member = \Flarum\User\User::query()->findOrFail(self::MEMBER);
        $channel = Channel::query()->findOrFail(1);

        $this->assertSame('newer', Draft::store($member, $channel, null, 'newer')?->content);
        $this->assertSame(['newer'], $this->database()->table('chat_drafts')->pluck('content')->all());

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);
            $this->assertFalse($schema->hasColumn('chat_drafts', 'thread_scope'));
            $this->assertFalse($schema->hasIndex('chat_drafts', 'chat_drafts_thread_scope_unique'));
            $migration['up']($schema);
            $this->assertTrue($schema->hasIndex('chat_drafts', 'chat_drafts_thread_scope_unique'));
        }
    }

    public function test_a_deleted_tag_leaves_its_channels_private_and_unlinked(): void
    {
        $this->app();

        Tag::query()->findOrFail(1)->delete();

        $channel = $this->database()->table('chat_channels')->where('id', 1)->first();
        $this->assertNull($channel->tag_id);
        $this->assertTrue((bool) $channel->is_private, 'without a tag the channel would be public');
    }

    public function test_the_migration_unlinks_channels_whose_tag_is_already_gone(): void
    {
        $migration = $this->migration('2026_12_05_000004_detach_channels_from_deleted_tags.php');

        $this->database()->table('chat_channels')->where('id', 2)->update(['tag_id' => 77]);

        $migration['up']($this->database()->getSchemaBuilder());

        $orphan = $this->database()->table('chat_channels')->where('id', 2)->first();
        $this->assertNull($orphan->tag_id);
        $this->assertTrue((bool) $orphan->is_private);

        $kept = $this->database()->table('chat_channels')->where('id', 1)->first();
        $this->assertSame(1, (int) $kept->tag_id);
        $this->assertFalse((bool) $kept->is_private);
    }

    public function test_reactions_keep_only_the_unique_index_on_message_id(): void
    {
        $migration = $this->migration('2026_12_06_000001_drop_redundant_reaction_message_index.php');
        $schema = $this->database()->getSchemaBuilder();

        $this->assertFalse($this->hasPlainIndex('chat_message_reactions', ['message_id']));
        $this->assertTrue($schema->hasIndex('chat_message_reactions', ['message_id', 'user_id', 'emoji'], 'unique'));
        $this->assertHasForeign('chat_message_reactions', ['message_id'], 'chat_messages');

        if ($this->rollsBackSchemaChanges()) {
            $migration['down']($schema);
            $this->assertTrue($this->hasPlainIndex('chat_message_reactions', ['message_id']));

            $migration['up']($schema);
            $this->assertFalse($this->hasPlainIndex('chat_message_reactions', ['message_id']));
        }
    }

    /**
     * `hasIndex` sem tipo também casaria o unique; `type` vem nulo no SQLite.
     *
     * @param list<string> $columns
     */
    private function hasPlainIndex(string $table, array $columns): bool
    {
        foreach ($this->database()->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['columns'] === $columns && ! $index['unique'] && ! $index['primary']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cada teste roda dentro de uma transação que o flarum/testing desfaz no fim.
     * No MySQL e no MariaDB, DDL confirma essa transação sozinho e os dados do
     * teste vazariam para os seguintes; lá o vai-e-volta da migration fica de
     * fora e o teste confere só as chaves e as FKs que o `up` da instalação criou.
     */
    private function rollsBackSchemaChanges(): bool
    {
        return in_array($this->database()->getDriverName(), ['sqlite', 'pgsql'], true);
    }

    /** O SQLite do Flarum não liga `foreign_keys`: a FK existe, mas só o CI com os outros bancos a vê agir. */
    private function enforcesForeignKeys(): bool
    {
        $db = $this->database();

        return $db->getDriverName() !== 'sqlite' || (int) $db->scalar('pragma foreign_keys') === 1;
    }

    /** @param  list<string>  $columns */
    private function assertHasForeign(string $table, array $columns, string $parent): void
    {
        $prefix = $this->database()->getTablePrefix();

        foreach ($this->database()->getSchemaBuilder()->getForeignKeys($table) as $key) {
            if ($key['columns'] === $columns && $key['foreign_table'] === $prefix.$parent) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail("missing foreign key on $table(".implode(', ', $columns).')');
    }

    /** Num savepoint: no PostgreSQL a recusa abortaria a transação do teste inteiro. */
    private function assertRefused(callable $write): void
    {
        try {
            $this->database()->transaction(fn () => $write());
        } catch (QueryException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('the database accepted a write it should refuse');
    }

    /** @return array{up: callable, down: callable} */
    private function migration(string $file): array
    {
        return require self::MIGRATIONS.$file;
    }

    /** @return array<string, mixed> */
    private function channel(int $id, string $slug, string $now, ?int $tagId = null): array
    {
        return [
            'id' => $id, 'type' => 'category', 'name' => $slug, 'slug' => $slug, 'status' => 'open', 'tag_id' => $tagId,
            'is_private' => 0, 'post_permission' => 'all', 'threading_enabled' => 0, 'auto_join' => 0,
            'auto_join_on_reply' => 0, 'post_discussions' => 0, 'allow_channel_wide_mentions' => 1,
            'messages_count' => 0, 'user_count' => 0, 'created_at' => $now, 'updated_at' => $now,
        ];
    }
}
