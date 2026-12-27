{{--
    The stored text of a legal page against the template of the site (core#1307), both as the page would show them.

    @var \App\Filament\Support\LegalText\LegalTextComparison $comparison
    @var string $template  the whole template, already cleaned
--}}
<div class="space-y-5 text-sm">
    <p class="text-gray-600 dark:text-gray-400">{{ __('filament.pages.legal.template.compare_help') }}</p>

    @include('filament.pages.legal-history.comparison', [
        'comparison' => $comparison,
        'onlyChanges' => true,
        'says' => [
            'same' => __('filament.pages.legal.template.compare_same'),
            'sameWords' => __('filament.pages.legal.history.compare_same_words'),
            'empty' => '',
        ],
        'legend' => [
            'added' => __('filament.pages.legal.template.legend_added'),
            'removed' => __('filament.pages.legal.template.legend_removed'),
        ],
    ])

    <details class="group rounded-lg border border-gray-200 dark:border-white/10">
        <summary class="flex cursor-pointer select-none items-center justify-between gap-3 px-4 py-3 font-semibold text-gray-950 dark:text-white">
            <span>{{ __('filament.pages.legal.template.read') }}</span>
            <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5 shrink-0 text-gray-400 transition group-open:rotate-180" />
        </summary>
        <div lang="es" class="kb-prose border-t border-gray-200 p-4 dark:border-white/10">{!! $template !!}</div>
    </details>
</div>
