<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time a personal datum was covered in a version of a legal page (core#1286): the day and who, never what it said.
 *
 * @property string $id
 * @property string $version_id
 * @property string|null $covered_by account id only, never a name
 * @property Carbon $covered_at the start of that day
 * @property-read LegalPageVersionModel $version
 * @property-read UserModel|null $actor
 */
final class LegalPageVersionCoveringModel extends Model
{
    use StoresInstantsInStorageTimezone;

    public $incrementing = false;

    public $timestamps = false;

    protected $table = 'legal_page_version_coverings';

    protected $keyType = 'string';

    protected $fillable = ['id', 'version_id', 'covered_by', 'covered_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['covered_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<LegalPageVersionModel, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(LegalPageVersionModel::class, 'version_id');
    }

    /**
     * @return BelongsTo<UserModel, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'covered_by')->withTrashed();
    }
}
