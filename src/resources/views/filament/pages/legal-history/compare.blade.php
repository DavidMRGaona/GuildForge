{{-- A version of a legal page against the text now (core#1286). Added and removed carry words as well as colour --}}
<div class="space-y-5 text-sm">
    @if ($version === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.gone') }}</p>
    @else
        @include('filament.pages.legal-history.details', ['details' => $details])

        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.compare_help') }}</p>

        @if ($blocks === null)
            <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
                {{ __('filament.pages.legal.history.compare_too_long') }}
            </p>
        @elseif ($sameText && $sameWords)
            <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
                {{ __('filament.pages.legal.history.compare_same_words') }}
            </p>
        @elseif ($sameText)
            <p class="rounded-lg border border-success-300 bg-success-50 p-3 text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-200">
                {{ __('filament.pages.legal.history.compare_same') }}
            </p>
        @else
            @if ($currentIsEmpty)
                <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.compare_current_empty') }}</p>
            @endif

            @include('filament.pages.legal-history.diff', ['blocks' => $blocks])
        @endif
    @endif
</div>
