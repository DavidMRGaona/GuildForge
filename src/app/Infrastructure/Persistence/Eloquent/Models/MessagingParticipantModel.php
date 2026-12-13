<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Messaging\Enums\ParticipantKind;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Who takes part in a conversation: an account or a party. Leaving a free conversation deletes the row.
 *
 * @property string $id
 * @property string $conversation_id
 * @property ParticipantKind $kind
 * @property string|null $user_id
 * @property string|null $party_type
 * @property string|null $party_id
 * @property Carbon $joined_at
 */
final class MessagingParticipantModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    protected $table = 'messaging_participants';

    protected $fillable = [
        'conversation_id',
        'kind',
        'user_id',
        'party_type',
        'party_id',
        'joined_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ParticipantKind::class,
            'joined_at' => 'datetime',
        ];
    }
}
