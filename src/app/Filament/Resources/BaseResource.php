<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

abstract class BaseResource extends Resource
{
    protected static bool $hasTitleCaseModelLabel = false;

    public static function getTitleCaseModelLabel(): string
    {
        return mb_lcfirst(static::getModelLabel());
    }

    /**
     * Where a panel search result leads (core#978). Filament tries the edit page, the view page
     * and the list's view action, each only when the viewer may use it, and drops a result with
     * no address: whoever may only list a resource without a view action would find nothing at
     * all. Such a result leads to the list searched by the record's title instead.
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        $url = parent::getGlobalSearchResultUrl($record);

        if ($url !== null || ! static::hasPage('index') || ! static::canViewAny()) {
            return $url;
        }

        $title = static::getRecordTitle($record);
        $title = trim($title instanceof Htmlable ? strip_tags($title->toHtml()) : (string) $title);

        return static::getUrl('index', $title === '' ? [] : ['search' => $title]);
    }
}
