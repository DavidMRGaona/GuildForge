<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Messaging\Enums\ConversationKind;
use App\Domain\Messaging\Enums\ConversationStatus;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A private conversation (core#902). Read only through ConversationAccessInterface's rule; never
 * shown in the panel, indexed or logged.
 *
 * @property string $id
 * @property ConversationKind $kind
 * @property string|null $context_type
 * @property string|null $context_id
 * @property string|null $title
 * @property ConversationStatus $status
 * @property string|null $closed_reason
 * @property Carbon|null $closed_at
 * @property int $last_number
 * @property int $last_message_number
 * @property Carbon|null $last_activity_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class MessagingConversationModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'messaging_conversations';

    protected $fillable = [
        'id',
        'kind',
        'context_type',
        'context_id',
        'title',
        'status',
        'closed_reason',
        'closed_at',
        'last_number',
        'last_message_number',
        'last_activity_at',
        'created_by',
    ];

    /**
     * @return HasMany<MessagingParticipantModel, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(MessagingParticipantModel::class, 'conversation_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ConversationKind::class,
            'status' => ConversationStatus::class,
            'closed_at' => 'datetime',
            'last_number' => 'integer',
            'last_message_number' => 'integer',
            'last_activity_at' => 'datetime',
        ];
    }
}
