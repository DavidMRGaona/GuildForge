{{--
    The labels of a legal text that nothing fills in (core#1286).

    @var list<string> $labels  as written
--}}
<div role="status" class="rounded-xl border border-warning-300 bg-warning-50 px-4 py-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
    <p class="font-medium">{{ __('filament.pages.legal.unknown_labels.title') }}</p>
    <p class="mt-1">{{ __('filament.pages.legal.unknown_labels.body') }}</p>
    <ul class="mt-2 flex flex-wrap gap-2">
        @foreach ($labels as $label)
            <li><code class="break-all rounded bg-warning-100 px-1.5 py-0.5 text-xs dark:bg-warning-900/60">{{ $label }}</code></li>
        @endforeach
    </ul>
</div>
