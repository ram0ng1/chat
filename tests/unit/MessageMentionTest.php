<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramon\Chat\MessageMention;

/**
 * A forma de cada menção: `user` só com usuário, `group` só com grupo e
 * `here`/`all` sem nenhum dos dois. O banco não garante isso, o model sim.
 */
class MessageMentionTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: int|null, 2: int|null, 3: bool}> */
    public static function shapes(): iterable
    {
        yield 'user com usuário' => [MessageMention::TYPE_USER, 3, null, true];
        yield 'user sem usuário' => [MessageMention::TYPE_USER, null, null, false];
        yield 'user com grupo junto' => [MessageMention::TYPE_USER, 3, 4, false];
        yield 'group com grupo' => [MessageMention::TYPE_GROUP, null, 4, true];
        yield 'group sem grupo' => [MessageMention::TYPE_GROUP, null, null, false];
        yield 'group com usuário junto' => [MessageMention::TYPE_GROUP, 3, 4, false];
        yield 'here vazio' => [MessageMention::TYPE_HERE, null, null, true];
        yield 'here com usuário' => [MessageMention::TYPE_HERE, 3, null, false];
        yield 'all vazio' => [MessageMention::TYPE_ALL, null, null, true];
        yield 'all com grupo' => [MessageMention::TYPE_ALL, null, 4, false];
        yield 'tipo desconhecido' => ['everyone', null, null, false];
    }

    #[DataProvider('shapes')]
    public function test_shape(string $type, ?int $userId, ?int $groupId, bool $valid): void
    {
        $mention = new MessageMention();
        $mention->setRawAttributes(['type' => $type, 'user_id' => $userId, 'group_id' => $groupId]);

        $this->assertSame($valid, $mention->hasValidShape());
    }
}
