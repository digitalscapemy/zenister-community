<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A note the team writes on a conversation. Never sent to a platform.
 *
 * @property string $id
 * @property int $team_id
 * @property string $thread_id
 * @property int|null $author_id
 * @property string $body
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read InboxThread $thread
 * @property-read User|null $author
 */
#[Fillable(['team_id', 'thread_id', 'author_id', 'body'])]
class InboxNote extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /**
     * @return BelongsTo<InboxThread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(InboxThread::class, 'thread_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
