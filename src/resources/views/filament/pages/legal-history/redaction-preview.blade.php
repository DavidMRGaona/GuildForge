{{-- What covering the datum would do, counted before the person confirms (core#1286). The bits of text are only drawn here: they are never stored nor logged --}}
<div class="text-sm" aria-live="polite">
    @if ($refusal !== null)
        <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">{{ $refusal }}</p>
    @elseif ($preview !== null)
        <ul class="list-disc space-y-1 ps-5 text-gray-700 dark:text-gray-300">
            <li>{{ trans_choice('filament.pages.legal.history.redaction.in_version', $preview->inVersion, ['count' => $preview->inVersion]) }}</li>
            <li>{{ trans_choice('filament.pages.legal.history.redaction.in_others', $preview->inOtherVersions, ['count' => $preview->inOtherVersions]) }}</li>
            @if ($preview->stillIn !== [])
                <li>{{ __('filament.pages.legal.history.redaction.still_in', ['pages' => $stillInPages]) }}</li>
            @endif
            <li>{{ __('filament.pages.legal.history.redaction.only_this') }}</li>
        </ul>
        @if ($preview->snippets !== [])
            <div class="mt-3">
                <p class="font-medium text-gray-950 dark:text-white">{{ __('filament.pages.legal.history.redaction.snippets_heading') }}</p>
                <p class="text-gray-600 dark:text-gray-400">{{ __('filament.pages.legal.history.redaction.snippets_help') }}</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($preview->snippets as $snippet)
                        <li class="rounded-lg border border-gray-200 bg-gray-50 p-2 text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <span>…{{ $snippet->before }}</span><mark class="rounded bg-warning-200 px-0.5 text-gray-950 dark:bg-warning-700 dark:text-white">{{ $snippet->match }}</mark><span>{{ $snippet->after }}…</span>
                            @if ($snippet->cutsWord)
                                <span class="ms-1 text-warning-700 dark:text-warning-300">({{ __('filament.pages.legal.history.redaction.cuts_word') }})</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
        @if ($preview->wordCuts > 0)
            <p class="mt-3 rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">{{ trans_choice('filament.pages.legal.history.redaction.word_cuts', $preview->wordCuts, ['count' => $preview->wordCuts]) }}</p>
        @endif
        @if ($preview->inCurrentText)
            <p class="mt-3 rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">{{ __('filament.pages.legal.history.redaction.in_current') }}</p>
        @endif
    @endif
</div>
