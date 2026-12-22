<?php

declare(strict_types=1);

namespace App\Infrastructure\Navigation\Persistence\Eloquent\Models;

use App\Domain\Navigation\Enums\LinkTarget;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Domain\Navigation\Enums\MenuVisibility;
use App\Infrastructure\Persistence\Eloquent\Casts\TolerantEnumCast;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Database\Factories\MenuItemModelFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * `location`, `target` and `visibility` read as null when the row holds a value this version does not know
 * (core#1035); the stored value stays until another one is set.
 *
 * @property string $id
 * @property MenuLocation|null $location
 * @property string|null $parent_id
 * @property string $label
 * @property string|null $url
 * @property string|null $route
 * @property array<string, mixed> $route_params
 * @property string|null $icon
 * @property LinkTarget|null $target
 * @property MenuVisibility|null $visibility
 * @property array<string> $permissions
 * @property int $sort_order
 * @property bool $is_active
 * @property bool $deactivated_with_module Set when disabling the module switched the link off
 * @property string|null $module
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MenuItemModel|null $parent
 * @property-read Collection<int, MenuItemModel> $children
 */
final class MenuItemModel extends Model
{
    use StoresInstantsInStorageTimezone;

    /** Value of `module` on the links the core seeds itself. */
    public const string CORE_MODULE = 'core';

    /** @use HasFactory<MenuItemModelFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'menu_items';

    protected static function newFactory(): MenuItemModelFactory
    {
        return MenuItemModelFactory::new();
    }

    protected $fillable = [
        'id',
        'location',
        'parent_id',
        'label',
        'url',
        'route',
        'route_params',
        'icon',
        'target',
        'visibility',
        'permissions',
        'sort_order',
        'is_active',
        'module',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'location' => TolerantEnumCast::class.':'.MenuLocation::class,
            'target' => TolerantEnumCast::class.':'.LinkTarget::class,
            'visibility' => TolerantEnumCast::class.':'.MenuVisibility::class,
            'route_params' => 'array',
            'permissions' => 'array',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
            'deactivated_with_module' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Switching a link on or off by hand decides its state from then on: enabling the module
        // again must not bring back one that was switched off meanwhile
        self::saving(function (self $item): void {
            if ($item->exists && $item->isDirty('is_active') && ! $item->isDirty('deactivated_with_module')) {
                $item->deactivated_with_module = false;
            }
        });
    }

    /**
     * @return BelongsTo<MenuItemModel, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<MenuItemModel, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order');
    }
}
