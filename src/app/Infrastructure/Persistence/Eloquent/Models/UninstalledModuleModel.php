<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $name
 * @property string $display_name
 * @property string|null $version the one whose data stayed
 * @property Carbon $uninstalled_at
 */
final class UninstalledModuleModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'uninstalled_modules';

    protected $primaryKey = 'name';

    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'display_name',
        'version',
        'uninstalled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'uninstalled_at' => 'datetime',
        ];
    }
}
