<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Api\Endpoint;

use Closure;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Concerns\IncludesData;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Database\Eloquent\Collection;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function Tobyz\JsonApiServer\json_api_response;

/**
 * Endpoint próprio que responde com o documento do model devolvido pela action,
 * do mesmo jeito que o Show: includes e eager loads do endpoint, campos e
 * relacionamentos do resource.
 *
 * O Endpoint do core só serializa o resultado quando a rota tem `{id}` e a action
 * devolve aquele mesmo model, e nem assim aplica os eager loads. Aqui a action
 * pode devolver o model que achou ou criou (a conversa direta numa rota de
 * coleção, por exemplo), e o status e o `meta` do documento podem depender dele.
 * Se devolver null, a resposta é 204 sem corpo.
 */
class ShowModel extends Endpoint
{
    // Como no Show do core: getInclude() é privado no trait.
    use IncludesData;

    /** @var (Closure(Context, object): int)|null */
    protected ?Closure $status = null;

    /** @var (Closure(Context, object): array<string, mixed>)|null */
    protected ?Closure $documentMeta = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->response(function (Context $context, mixed $model): ResponseInterface {
            // A action não deixou registro (o rascunho vazio, que é exclusão).
            if ($model === null) {
                return new EmptyResponse(204);
            }

            if (! is_object($model)) {
                throw new RuntimeException('The action of endpoint ['.$this->name.'] must return a model.');
            }

            $context = $context->withModel($model);
            $include = $this->getInclude($context);

            // Recarrega mesmo o que a action já tinha carregado: a associação do
            // ator, por exemplo, acabou de mudar.
            $this->loadRelations(Collection::make([$model]), $context, $include);

            $document = $this->showResource($context, $model);

            if ($this->documentMeta !== null) {
                $document['meta'] = array_merge($document['meta'] ?? [], ($this->documentMeta)($context, $model));
            }

            return json_api_response($document)->withStatus(
                $this->status !== null ? ($this->status)($context, $model) : 200
            );
        });
    }

    /**
     * @param  Closure(Context, object): int  $status
     */
    public function status(Closure $status): static
    {
        $this->status = $status;

        return $this;
    }

    /**
     * @param  Closure(Context, object): array<string, mixed>  $meta
     */
    public function documentMeta(Closure $meta): static
    {
        $this->documentMeta = $meta;

        return $this;
    }
}
