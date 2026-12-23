<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Application\Mail\Services\MailCategoryOptOutStatisticsInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Filament\Concerns\ChecksPermissions;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Number;

/**
 * Who turned off each optional mail category (core#332): counts only, never names or
 * addresses. A lot of opt-outs in one category says its mail bothers people or arrives too often.
 */
class MailOptOutWidget extends TableWidget
{
    use ChecksPermissions;

    protected static ?int $sort = 82;

    // Shown on the mail statistics page only, not on the dashboard
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return self::userCan('mail.view_stats');
    }

    public function getTableHeading(): string
    {
        return __('filament.mail_opt_outs.heading');
    }

    public function table(Table $table): Table
    {
        $report = app(MailCategoryOptOutStatisticsInterface::class)->report();

        $records = [];
        foreach ($report->categories as $row) {
            $records[$row->key] = [
                'section' => $row->section,
                'label' => $row->label,
                'opted_out' => $row->optedOut,
                'eligible' => $row->eligible,
                'percentage' => $row->percentage,
                'in_digest' => $row->inDigest,
                'opted_in' => $row->optedIn,
            ];
        }

        return $table
            ->heading(__('filament.mail_opt_outs.heading'))
            ->description(trans_choice('filament.mail_opt_outs.paused', $report->pausedAccounts, [
                'count' => $report->pausedAccounts,
            ]))
            ->records(static fn (): array => $records)
            ->columns([
                TextColumn::make('label')
                    ->label(__('filament.mail_opt_outs.columns.category'))
                    // Few opt-outs mean nothing where nobody receives it until they turn it on (core#1071)
                    ->description(static fn (array $record): ?string => $record['opted_in'] === null
                        ? null
                        : trans_choice('filament.mail_opt_outs.off_by_default', $record['opted_in'], ['count' => $record['opted_in']]))
                    ->wrap(),
                TextColumn::make('section')
                    ->label(__('filament.mail_opt_outs.columns.section'))
                    ->wrap()
                    ->visibleFrom('2xl'),
                TextColumn::make('opted_out')
                    ->label(__('filament.mail_opt_outs.columns.opted_out'))
                    ->alignCenter(),
                TextColumn::make('eligible')
                    ->label(__('filament.mail_opt_outs.columns.eligible'))
                    ->alignCenter()
                    ->wrapHeader()
                    // The settings menu sits beside the page from md: 320 px are left at 1024 (core#1238)
                    ->visibleFrom('xl'),
                TextColumn::make('percentage')
                    ->label(__('filament.mail_opt_outs.columns.percentage'))
                    ->formatStateUsing(static fn (float $state): string => Number::format($state, maxPrecision: 1, locale: 'es').' %')
                    ->alignCenter()
                    ->wrapHeader(),
                // Only digestible categories offer it (core#333); the others show a dash
                TextColumn::make('in_digest')
                    ->label(__('filament.mail_opt_outs.columns.in_digest'))
                    ->placeholder('—')
                    ->alignCenter()
                    ->wrapHeader()
                    ->visibleFrom('2xl'),
            ])
            ->recordActions([
                RowDetailsAction::makeIconButton(),
            ])
            ->emptyStateHeading(__('filament.mail_opt_outs.empty'))
            ->paginated(false);
    }
}
