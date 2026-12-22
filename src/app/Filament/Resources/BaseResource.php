<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Support\SentenceCase;
use Filament\Resources\Resource;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

abstract class BaseResource extends Resource
{
    protected static bool $hasTitleCaseModelLabel = false;

    public static function getTitleCaseModelLabel(): string
    {
        return SentenceCase::lowerFirst(static::getModelLabel());
    }

    /**
     * What Filament uses as a heading: list title, breadcrumb and menu entry (core#1091). Resources may
     * write their plural in lower case for the middle of a sentence, and that one is left as it is.
     */
    public static function getTitleCasePluralModelLabel(): string
    {
        return Str::ucfirst(static::getPluralModelLabel());
    }

    /**
     * Where a panel search result leads (core#978, #982): the edit page or the view page when the
     * viewer may use it, otherwise the list searched by the record's title, and nowhere (the
     * result is dropped) for whoever may not list the resource.
     *
     * Filament's own choice is not used: when the viewer passes the `view` policy it points at the
     * list's «Ver» action (`?tableAction=view`) whether the table has one or not, and without one
     * that address opens the whole list and nothing else.
     */
    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        if (static::hasPage('edit') && static::canEdit($record)) {
            return static::getUrl('edit', ['record' => $record]);
        }

        if (static::hasPage('view') && static::canView($record)) {
            return static::getUrl('view', ['record' => $record]);
        }

        if (! static::hasPage('index') || ! static::canViewAny()) {
            return null;
        }

        $title = static::getRecordTitle($record);
        $title = trim($title instanceof Htmlable ? strip_tags($title->toHtml()) : (string) $title);

        return static::getUrl('index', $title === '' ? [] : ['search' => $title]);
    }
}
