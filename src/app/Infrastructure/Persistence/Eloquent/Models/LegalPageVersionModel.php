<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $page
 * @property string $kind
 * @property string $reason
 * @property string $content
 * @property string $rendered
 * @property bool $published
 * @property string $fingerprint
 * @property string|null $changed_by account id only, never a name
 * @property Carbon $created_at
 * @property Carbon|null $redacted_at
 * @property string|null $redacted_by
 */
final class LegalPageVersionModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'legal_page_versions';

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'page',
        'kind',
        'reason',
        'content',
        'rendered',
        'published',
        'fingerprint',
        'changed_by',
        'created_at',
        'redacted_at',
        'redacted_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published' => 'boolean',
            'created_at' => 'datetime',
            'redacted_at' => 'datetime',
        ];
    }
}
