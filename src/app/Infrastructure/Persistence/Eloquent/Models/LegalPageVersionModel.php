<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Models;

use App\Domain\Legal\Enums\LegalVersionReason;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property Carbon|null $redacted_at the last day a datum was covered in it (LegalPageVersionCoveringModel has them all)
 * @property-read UserModel|null $actor
 *
 * @method static Builder<LegalPageVersionModel> withoutTexts()
 * @method static Builder<LegalPageVersionModel> latestShown(string $page)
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

    /**
     * Only the columns a list needs: the two texts of each version are never loaded in a list.
     *
     * @param  Builder<LegalPageVersionModel>  $query
     */
    public function scopeWithoutTexts(Builder $query): void
    {
        $query->select(['id', 'page', 'kind', 'reason', 'published', 'changed_by', 'created_at', 'redacted_at']);
    }

    /**
     * The newest version that says what a page shows: a text kept only so it is not lost (`Replaced`) is not one.
     *
     * @param  Builder<LegalPageVersionModel>  $query
     */
    public function scopeLatestShown(Builder $query, string $page): void
    {
        $query->where('page', $page)->where('reason', '!=', LegalVersionReason::Replaced->value)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * @return BelongsTo<UserModel, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'changed_by')->withTrashed();
    }
}
