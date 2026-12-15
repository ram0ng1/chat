<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Tests\integration\api;

use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\Testing\integration\TestCase;
use Mockery;
use Pusher\Pusher;
use Ramon\Chat\Realtime\BroadcastListener;
use Ramon\Chat\Realtime\ChatBroadcaster;
use Ramon\Chat\Tests\integration\ResetsVisibilityScopers;

/**
 * O canal privado do usuário segue o websocket do fórum.
 *
 * O flarum/realtime assina `private-user=<id>`; o flarum/pusher (e o Soketi atrás
 * dele) assina e autoriza `private-user<id>`. Mandar no formato errado é mandar
 * para um canal que ninguém assina: o chat ficava sem tempo real nesses fóruns.
 */
class RealtimeDriverTest extends TestCase
{
    use ResetsVisibilityScopers;

    private const CHATTER = 3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->resetVisibilityScopers();

        $this->extension('ramon-chat');

        $this->prepareDatabase([
            'users' => [
                ['id' => self::CHATTER, 'username' => 'chatter', 'email' => 'chatter@machine.local', 'password' => 'x', 'is_email_confirmed' => 1],
            ],
            'group_permission' => [
                ['group_id' => Group::MEMBER_ID, 'permission' => 'ramon-chat.use'],
            ],
        ]);
    }

    /**
     * @param  list<string>  $enabled  Extensões que o fórum diz ter ligadas.
     * @return list<string>  Os canais de cada envio.
     */
    private function channelsWith(array $enabled): array
    {
        $container = $this->app()->getContainer();

        $recorder = new class('key', 'secret', '1') extends Pusher {
            /** @var list<string> */
            public array $channels = [];

            public function trigger($channels, string $event, $data, array $params = [], bool $already_encoded = false): object
            {
                array_push($this->channels, ...(array) $channels);

                return new \stdClass();
            }
        };

        $container->instance(Pusher::class, $recorder);

        $extensions = Mockery::mock(ExtensionManager::class);
        $extensions->shouldReceive('isEnabled')->andReturnUsing(fn (string $id) => in_array($id, $enabled, true));
        $container->instance(ExtensionManager::class, $extensions);

        $container->make(ChatBroadcaster::class)->toUser(self::CHATTER, BroadcastListener::EVENT_MESSAGE, ['id' => 1]);

        return $recorder->channels;
    }

    public function test_flarum_pusher_and_soketi_get_their_channel_name(): void
    {
        $this->assertSame(['private-user'.self::CHATTER], $this->channelsWith(['flarum-pusher']));
    }

    public function test_flarum_realtime_keeps_its_channel_name(): void
    {
        $this->assertSame(['private-user='.self::CHATTER], $this->channelsWith(['flarum-realtime']));
    }

    public function test_with_both_on_the_realtime_name_wins(): void
    {
        $this->assertSame(['private-user='.self::CHATTER], $this->channelsWith(['flarum-realtime', 'flarum-pusher']));
    }
}
