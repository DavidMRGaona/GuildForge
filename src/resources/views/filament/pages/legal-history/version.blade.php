{{-- One version of a legal page (core#1286): the page as it showed it, never the labels --}}
<div class="space-y-5 text-sm">
    @if ($version === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.gone') }}</p>
    @else
        @include('filament.pages.legal-history.details', ['details' => $details])

        @if ($version->redactedAt !== null)
            <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
                {{ __('filament.pages.legal.history.covered_notice', ['mark' => \App\Domain\Legal\Text\LegalDatumRedaction::MARK]) }}
            </p>
        @endif

        <div>
            <h3 class="font-medium text-gray-950 dark:text-white">{{ __('filament.pages.legal.history.shown_heading') }}</h3>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $version->published ? __('filament.pages.legal.history.shown_help') : __('filament.pages.legal.history.shown_help_unpublished') }}</p>
            <div lang="es" class="kb-prose mt-3 rounded-lg border border-gray-200 p-4 dark:border-white/10">
                @if (trim(strip_tags($html)) === '')
                    <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.empty_text') }}</p>
                @else
                    {!! $html !!}
                @endif
            </div>
        </div>
    @endif
</div>
