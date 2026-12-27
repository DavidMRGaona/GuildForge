{{-- One version of a legal page (core#1286): the page as it showed it, never the labels --}}
<div class="space-y-5 text-sm">
    @if ($version === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.history.gone') }}</p>
    @else
        @include('filament.pages.legal-history.details', ['details' => $details])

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
