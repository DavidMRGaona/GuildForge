<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Illuminate\Support\HtmlString;

/**
 * What a panel table needs to fit a narrow container (core#383, core#1226, core#1238). The classes
 * are written out whole so the panel theme compiles them.
 */
final class NarrowTable
{
    /**
     * For `extraAttributes()` of a wrapping column with names or addresses: one without spaces
     * would set the width of the table, so it breaks anywhere, but only past a width where an
     * ordinary one stays whole.
     */
    public const string NAME = '[overflow-wrap:anywhere] min-w-36';

    /**
     * The same for an email, wider. From `sm`: on a phone «Ver detalles» leaves it less room.
     */
    public const string EMAIL = '[overflow-wrap:anywhere] sm:min-w-56';

    /** An email in the settings pages, which have a menu beside them: it gets its room from `2xl` */
    public const string EMAIL_IN_SETTINGS = '[overflow-wrap:anywhere] min-w-36 2xl:min-w-56';

    /** For a wrapping column of badges: a long one takes two lines instead of widening the column */
    public const string BADGES = '[&_.fi-badge]:whitespace-normal! [overflow-wrap:anywhere] min-w-36';

    /** Breakpoint a column shows from => the class that hides its copy under the main column from there */
    private const array HIDDEN_FROM = [
        'md' => 'md:hidden',
        'xl' => 'xl:hidden',
    ];

    /**
     * For `description()` of the main column: what has no column of its own until the breakpoint,
     * one per line, so a history still says who, what and when at a glance. «Ver detalles» lists
     * every column, so it leaves these out.
     *
     * @param  'md'|'xl'  $breakpoint  The one its columns show from.
     * @param  array<int|string, string>  $lines  Label => value; without a label, the value alone.
     */
    public static function until(string $breakpoint, array $lines): HtmlString
    {
        $html = '';

        foreach ($lines as $label => $value) {
            $html .= '<span class="block [overflow-wrap:anywhere]">'.e(is_string($label) ? $label.': '.$value : $value).'</span>';
        }

        return new HtmlString('<span class="block [.fi-row-details_&]:hidden '.self::HIDDEN_FROM[$breakpoint].'">'.$html.'</span>');
    }
}
