<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat\Api;

use Flarum\Api\Context;
use Flarum\Foundation\ValidationException;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Support\Arr;

/**
 * Validação declarativa de `data.attributes` nos endpoints próprios.
 *
 * Os endpoints custom liam o corpo com `Arr::get()` e cast: `"abc"` virava 0,
 * uma lista virava `true`, e um array no lugar de texto estourava em TypeError
 * (500). Aqui cada endpoint declara as regras, e o que não passa volta como 422
 * com a mensagem do campo, no mesmo formato dos validators do core.
 */
class RequestAttributes
{
    public function __construct(
        protected Factory $validation
    ) {
    }

    /**
     * Devolve só os atributos com regra que vieram no corpo; os sem regra são
     * ignorados, para nada chegar à action sem ter sido conferido.
     *
     * @param  array<string, string|array<mixed>>  $rules
     * @param  array<string, string>  $messages  textos próprios por `campo.regra`
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(Context $context, array $rules, array $messages = []): array
    {
        $attributes = Arr::get($context->body() ?? [], 'data.attributes', []);

        if (! is_array($attributes)) {
            $this->check(['attributes' => $attributes], ['attributes' => 'array']);
        }

        /** @var array<string, mixed> $attributes */
        return $this->check($attributes, $rules, $messages);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|array<mixed>>  $rules
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    protected function check(array $data, array $rules, array $messages = []): array
    {
        $validator = $this->validation->make($data, $rules, $messages);

        if ($validator->fails()) {
            /** @var array<string, string[]> $messages */
            $messages = $validator->errors()->toArray();

            throw new ValidationException(array_map(fn (array $field) => (string) $field[0], $messages));
        }

        /** @var array<string, mixed> */
        return $validator->validated();
    }
}
