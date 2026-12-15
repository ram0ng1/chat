<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Realtime;

use Flarum\Extension\ExtensionManager;

/**
 * Qual websocket o fórum usa. Os dois falam o protocolo do Pusher, mas nomeiam o
 * canal privado do usuário de um jeito diferente: o flarum/realtime usa
 * `private-user=<id>`, o flarum/pusher (e o Soketi atrás dele) `private-user<id>`.
 * Com os dois ligados vale o flarum/realtime, que é quem o cliente assina primeiro.
 */
final class Driver
{
    public const REALTIME = 'flarum-realtime';
    public const PUSHER = 'flarum-pusher';

    /** Se algum dos dois está ligado. */
    public static function active(ExtensionManager $extensions): bool
    {
        return $extensions->isEnabled(self::REALTIME) || $extensions->isEnabled(self::PUSHER);
    }

    /**
     * O começo do nome do canal privado de um usuário. Sem nenhum dos dois ligado (um
     * cliente Pusher registrado por outra extensão), fica o formato do flarum/realtime,
     * o que o chat sempre usou.
     */
    public static function userChannelPrefix(ExtensionManager $extensions): string
    {
        if (! $extensions->isEnabled(self::REALTIME) && $extensions->isEnabled(self::PUSHER)) {
            return 'private-user';
        }

        return 'private-user=';
    }
}
