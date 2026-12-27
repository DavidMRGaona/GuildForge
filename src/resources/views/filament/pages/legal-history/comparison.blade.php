{{--
    What a comparison of two legal texts says (core#1286, core#1307): that they are the same, or what changes.

    @var \App\Filament\Support\LegalText\LegalTextComparison $comparison
    @var array{same: string, sameWords: string, empty: string} $says
    @var bool $onlyChanges  see the diff partial
    @var array{added: string, removed: string} $legend  see the diff partial
--}}
@if ($comparison->blocks === null)
    <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
        {{ __('filament.pages.legal.history.compare_too_long') }}
    </p>
@elseif ($comparison->sameWords)
    <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
        {{ $says['sameWords'] }}
    </p>
@elseif ($comparison->sameText)
    <p class="rounded-lg border border-success-300 bg-success-50 p-3 text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-200">
        {{ $says['same'] }}
    </p>
@else
    @if ($comparison->afterIsEmpty)
        <p class="text-gray-500 dark:text-gray-400">{{ $says['empty'] }}</p>
    @endif

    @include('filament.pages.legal-history.diff', ['blocks' => $comparison->blocks])
@endif
