<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\SystemErrors\Enums\SystemErrorNotice;
use App\Domain\SystemErrors\Enums\SystemErrorStatus;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\SystemErrors\SystemErrorDatabase;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A server error grouped by fingerprint (core#955). Every query goes through the connection of
 * SystemErrorDatabase, apart from the request's transaction, as the recorder's writes do: changes made
 * here are kept whatever the request does afterwards, so SystemErrors refuses them while impersonating.
 *
 * @property string $id
 * @property string $fingerprint
 * @property string $exception_class
 * @property string $file
 * @property int $line
 * @property string|null $origin_file where it was thrown, when outside the site's own code
 * @property int|null $origin_line
 * @property string $module
 * @property string|null $context_type route, job or command
 * @property string|null $context
 * @property int $occurrences
 * @property int $summarized_occurrences
 * @property SystemErrorStatus $status
 * @property SystemErrorNotice|null $pending_notice
 * @property Carbon|null $notified_at
 * @property Carbon $first_seen_at
 * @property Carbon $last_seen_at
 * @property Carbon|null $status_changed_at
 */
final class SystemErrorModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    public $timestamps = false;

    protected $table = 'system_errors';

    public function getConnectionName(): string
    {
        return app(SystemErrorDatabase::class)->name();
    }

    protected $fillable = [
        'fingerprint',
        'exception_class',
        'file',
        'line',
        'origin_file',
        'origin_line',
        'module',
        'context_type',
        'context',
        'occurrences',
        'summarized_occurrences',
        'status',
        'pending_notice',
        'notified_at',
        'first_seen_at',
        'last_seen_at',
        'status_changed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'origin_line' => 'integer',
            'occurrences' => 'integer',
            'summarized_occurrences' => 'integer',
            'status' => SystemErrorStatus::class,
            'pending_notice' => SystemErrorNotice::class,
            'notified_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'status_changed_at' => 'datetime',
        ];
    }
}
