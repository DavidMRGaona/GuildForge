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

            <ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-300" aria-label="{{ __('filament.pages.legal.history.legend') }}">
                <li><ins class="bg-success-100 px-1 text-success-900 underline dark:bg-success-900/50 dark:text-success-100">{{ __('filament.pages.legal.history.legend_added') }}</ins></li>
                <li><del class="bg-danger-100 px-1 text-danger-900 line-through dark:bg-danger-900/50 dark:text-danger-100">{{ __('filament.pages.legal.history.legend_removed') }}</del></li>
            </ul>

            <div lang="es" class="space-y-3 rounded-lg border border-gray-200 p-4 leading-relaxed dark:border-white/10">
                @foreach ($blocks as $block)
                    <p class="[overflow-wrap:anywhere]">
                        @foreach ($block->segments as $segment)
                            @if ($segment->kind === \App\Domain\Legal\Enums\LegalDiffKind::Added)
                                <ins class="bg-success-100 text-success-900 underline decoration-success-600 dark:bg-success-900/50 dark:text-success-100"><span class="sr-only">{{ __('filament.pages.legal.history.sr_added') }}</span>{{ $segment->text }}<span class="sr-only">{{ __('filament.pages.legal.history.sr_end') }}</span></ins>
                            @elseif ($segment->kind === \App\Domain\Legal\Enums\LegalDiffKind::Removed)
                                <del class="bg-danger-100 text-danger-900 line-through decoration-danger-600 dark:bg-danger-900/50 dark:text-danger-100"><span class="sr-only">{{ __('filament.pages.legal.history.sr_removed') }}</span>{{ $segment->text }}<span class="sr-only">{{ __('filament.pages.legal.history.sr_end') }}</span></del>
                            @else
                                {{ $segment->text }}
                            @endif
                        @endforeach
                    </p>
                @endforeach
            </div>
        @endif
    @endif
</div>
