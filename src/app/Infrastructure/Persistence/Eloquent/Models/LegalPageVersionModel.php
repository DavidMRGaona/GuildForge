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
 * @property string|null $changed_by account id only, never a name
 * @property Carbon $created_at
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
        'changed_by',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
