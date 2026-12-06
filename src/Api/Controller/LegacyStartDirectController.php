<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Api\Controller;

use Flarum\Api\JsonApi;
use Flarum\Http\RequestUtil;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramon\Chat\Api\Resource\ChannelResource;

/**
 * `POST /api/chat/direct`: a rota de antes da 0.5.0, mantida como alias de
 * `POST /api/chat-channels/direct` para clientes que ainda a chamam (temas com
 * cópia própria da janela "Nova mensagem", por exemplo).
 *
 * Não tem lógica própria: entrega o pedido ao endpoint `startDirect` do
 * ChannelResource, então corpo, autenticação, permissão, validação, limites e
 * resposta são os mesmos.
 *
 * @deprecated 0.5.1 Use `POST /api/chat-channels/direct`. Sai na 0.6.0.
 */
class LegacyStartDirectController implements RequestHandlerInterface
{
    public function __construct(
        protected JsonApi $api
    ) {
    }

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (! RequestUtil::isInternal($request)) {
            $this->api->validateQueryParameters($request);
        }

        return $this->api
            ->forResource(ChannelResource::class)
            ->forEndpoint('startDirect')
            ->handle($request);
    }
}
