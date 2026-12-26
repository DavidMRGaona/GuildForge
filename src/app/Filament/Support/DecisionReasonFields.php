<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Domain\Moderation\ValueObjects\DecisionReason;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * The reason of a decision, for the person it is about to read (core#1317): always asked for, saying who will
 * read it. A usual one fills the text, which can be changed; one already written is never lost.
 */
final class DecisionReasonFields
{
    /**
     * @param  string  $usual  key of the usual ones, under `moderation.usual_reasons`
     * @param  string  $help  who will read it and what not to write
     * @return array{Select, Textarea}
     */
    public static function make(string $usual, string $help): array
    {
        $reasons = array_values(array_filter((array) __('moderation.usual_reasons.'.$usual), is_string(...)));

        return [
            Select::make('usual_reason')
                ->label(__('moderation.fields.usual_reason'))
                ->placeholder(__('moderation.fields.usual_reason_placeholder'))
                ->options(array_combine($reasons, $reasons))
                ->native(false)
                ->live()
                ->dehydrated(false)
                ->afterStateUpdated(static function (Get $get, Set $set, ?string $state) use ($reasons): void {
                    $written = trim((string) $get('reason'));

                    if ($state !== null && ($written === '' || in_array($written, $reasons, true))) {
                        $set('reason', $state);
                    } elseif ($state !== null && ! str_contains($written, $state)) {
                        $set('reason', $state.' '.$written);
                    }
                }),
            Textarea::make('reason')
                ->label(__('moderation.fields.reason'))
                ->helperText($help)
                ->required()
                ->maxLength(DecisionReason::MAX_LENGTH)
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || ! DecisionReason::isReadable($value)) {
                        $fail(__('moderation.fields.reason_required'));
                    }
                })
                ->rows(3),
        ];
    }
}
