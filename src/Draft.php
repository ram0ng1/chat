<?php

/*
 * This file is part of ramon/chat.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Ramon\Chat;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Rascunho do composer, por canal ou por thread. Fica no servidor para valer
 * entre dispositivos.
 *
 * @property int $id
 * @property int $user_id
 * @property int $channel_id
 * @property int|null $thread_id
 * @property string|null $content
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $user
 * @property-read Channel|null $channel
 * @property-read Thread|null $thread
 */
class Draft extends AbstractModel
{
    protected $table = 'chat_drafts';

    public $timestamps = true;

    protected $casts = [
        'user_id'    => 'integer',
        'channel_id' => 'integer',
        'thread_id'  => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    /** @return BelongsTo<Thread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class, 'thread_id');
    }

    /**
     * Upsert do rascunho. O índice único usa `coalesce(thread_id, 0)` (coluna
     * `thread_scope`, ou expressão no PostgreSQL), então vale também para o
     * rascunho do canal (`thread_id` null).
     */
    public static function store(User $user, Channel $channel, ?Thread $thread, ?string $content): ?static
    {
        $query = static::query()
            ->where('user_id', $user->id)
            ->where('channel_id', $channel->id)
            ->when(
                $thread === null,
                fn ($q) => $q->whereNull('thread_id'),
                fn ($q) => $q->where('thread_id', $thread->id)
            );

        $content = $content === null ? null : trim($content);

        if ($content === null || $content === '') {
            $query->delete();

            return null;
        }

        /** @var static|null $draft */
        $draft = $query->first();

        if ($draft === null) {
            $draft = new static();
            $draft->user_id = $user->id;
            $draft->channel_id = $channel->id;
            $draft->thread_id = $thread?->id;
        }

        $draft->content = $content;

        try {
            $draft->save();
        } catch (UniqueConstraintViolationException $e) {
            // Outra aba gravou o mesmo rascunho entre a leitura e o insert: o índice
            // único segurou, e o texto mais novo vai para a linha que já existe.
            /** @var static|null $existing */
            $existing = (clone $query)->first();

            if ($existing === null) {
                throw $e;
            }

            $existing->content = $content;
            $existing->save();

            return $existing;
        }

        return $draft;
    }
}
