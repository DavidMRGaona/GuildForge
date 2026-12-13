<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Messaging\Enums\EntryKind;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A message or a note of a conversation, numbered within it. `deleted_at` and `hidden_at` are state
 * marks, not SoftDeletes: the entry keeps its place and loses its text.
 *
 * @property string $id
 * @property string $conversation_id
 * @property int $number
 * @property EntryKind $kind
 * @property string|null $participant_id
 * @property string|null $author_user_id
 * @property string|null $subject_user_id
 * @property string|null $body
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 * @property Carbon|null $hidden_at
 * @property string|null $hidden_reason
 */
final class MessagingEntryModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'messaging_entries';

    protected $fillable = [
        'conversation_id',
        'number',
        'kind',
        'participant_id',
        'author_user_id',
        'subject_user_id',
        'body',
        'created_at',
        'deleted_at',
        'hidden_at',
        'hidden_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'kind' => EntryKind::class,
            'deleted_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }
}
