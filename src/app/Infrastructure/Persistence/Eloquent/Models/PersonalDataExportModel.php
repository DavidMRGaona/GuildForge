<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\PersonalData\Exports\DataExportStatus;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A copy of their data somebody asked for (core#1058). `file` is the random name on the private disk,
 * only while the copy can be downloaded; `password_mark`, what AccountPasswordMark says of the password
 * it was asked for with. Written only through DataExportsInterface and its job.
 *
 * @property string $id
 * @property string $user_id
 * @property DataExportStatus $status
 * @property Carbon $requested_at
 * @property Carbon|null $ready_at
 * @property Carbon|null $expires_at
 * @property string|null $file
 * @property string|null $password_mark
 * @property list<string>|null $inactive_modules
 * @property list<string>|null $undeclared_modules
 * @property list<string>|null $failed_sources
 * @property string|null $reading_source the one being read, or where its process died (core#1093)
 */
final class PersonalDataExportModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'personal_data_exports';

    protected $fillable = [
        'user_id',
        'status',
        'requested_at',
        'ready_at',
        'expires_at',
        'file',
        'password_mark',
        'inactive_modules',
        'undeclared_modules',
        'failed_sources',
        'reading_source',
    ];

    /** @var list<string> */
    protected $hidden = ['file', 'password_mark'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DataExportStatus::class,
            'requested_at' => 'datetime',
            'ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'inactive_modules' => 'array',
            'undeclared_modules' => 'array',
            'failed_sources' => 'array',
        ];
    }
}
