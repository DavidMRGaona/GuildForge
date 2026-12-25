<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $module
 * @property string $version
 * @property string|null $ran_version the last version that could run, whatever it said
 * @property string $pieces JSON, never trusted: StoredPieces checks it when read
 * @property Carbon $kept_at
 */
final class KeptPolicyPiecesModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'kept_policy_pieces';

    protected $primaryKey = 'module';

    protected $keyType = 'string';

    protected $fillable = [
        'module',
        'version',
        'ran_version',
        'pieces',
        'kept_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kept_at' => 'datetime',
        ];
    }
}
