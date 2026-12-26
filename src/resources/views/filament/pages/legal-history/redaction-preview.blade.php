{{-- What covering the datum would do, counted before the person confirms (core#1286). The datum is never repeated here --}}
<div class="text-sm" aria-live="polite">
    @if ($refusal !== null)
        <p class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">{{ $refusal }}</p>
    @elseif ($preview !== null)
        <ul class="list-disc space-y-1 ps-5 text-gray-700 dark:text-gray-300">
            <li>{{ trans_choice('filament.pages.legal.history.redaction.in_version', $preview->inVersion, ['count' => $preview->inVersion]) }}</li>
            <li>{{ trans_choice('filament.pages.legal.history.redaction.in_others', $preview->inOtherVersions, ['count' => $preview->inOtherVersions]) }}</li>
            <li>{{ __('filament.pages.legal.history.redaction.only_this') }}</li>
        </ul>
        @if ($preview->inCurrentText)
            <p class="mt-3 rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">{{ __('filament.pages.legal.history.redaction.in_current') }}</p>
        @endif
    @endif
</div>
