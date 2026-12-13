<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Messaging\Enums\ReportReason;
use App\Domain\Messaging\Enums\ReportResolution;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A report of a private message (core#906). `context` is the frozen copy the moderation reads,
 * never the conversation itself.
 *
 * @property string $id
 * @property string|null $message_id
 * @property string|null $message_author_id
 * @property string $reporter_id
 * @property ReportReason $reason
 * @property string|null $note
 * @property array<int, array<string, mixed>>|null $context the frozen copy: number, kind, body, signer, subject, reported per entry, read defensively
 * @property ReportResolution|null $resolution
 * @property string|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 */
final class MessagingReportModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public const UPDATED_AT = null;

    protected $table = 'messaging_reports';

    protected $fillable = [
        'message_id',
        'message_author_id',
        'reporter_id',
        'reason',
        'note',
        'context',
        'resolution',
        'resolved_by',
        'resolved_at',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reason' => ReportReason::class,
            'resolution' => ReportResolution::class,
            'context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
