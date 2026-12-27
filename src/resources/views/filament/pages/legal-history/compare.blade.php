{{-- A version of a legal page against the text now (core#1286). Added and removed carry words as well as colour --}}
<div class="space-y-5 text-sm">
    @if ($version === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.gone') }}</p>
    @else
        @include('filament.pages.legal-history.details', ['details' => $details])

        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.compare_help') }}</p>

        @include('filament.pages.legal-history.comparison', [
            'comparison' => $comparison,
            'says' => [
                'same' => __('filament.pages.legal.history.compare_same'),
                'sameWords' => __('filament.pages.legal.history.compare_same_words'),
                'empty' => __('filament.pages.legal.history.compare_current_empty'),
            ],
        ])
    @endif
</div>
