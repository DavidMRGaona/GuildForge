{{--
    The labels a legal text may hold and what each shows now (core#1306). Plain HTML, no Livewire: it is
    drawn from LegalLabelsCatalog groups and can be placed under any editor (core#1286 uses it too).

    @var list<\App\Filament\Support\LegalLabels\LegalLabelGroup> $groups
    @var string|null $note  said once above the table
--}}
@php
    $limit = 110;
@endphp
<details wire:ignore.self class="fi-legal-labels group rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900">
    <summary class="flex cursor-pointer select-none items-center justify-between gap-3 px-4 py-3 text-sm font-semibold text-gray-950 dark:text-white">
        <span>{{ __('filament.pages.legal.labels_table.title') }}</span>
        <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5 shrink-0 text-gray-400 transition group-open:rotate-180" />
    </summary>

    <div class="space-y-5 border-t border-gray-200 px-4 py-4 dark:border-white/10">
        <div class="space-y-1 text-sm text-gray-600 dark:text-gray-400">
            <p>{{ __('filament.pages.legal.labels_table.intro') }}</p>
            @if (filled($note))
                <p>{{ $note }}</p>
            @endif
        </div>

        @foreach ($groups as $group)
            <section>
                <h3 class="mb-2 text-sm font-semibold text-gray-950 dark:text-white">{{ $group->title }}</h3>

                <div class="hidden gap-x-4 px-3 pb-1 text-xs font-medium uppercase tracking-wide text-gray-500 xl:grid xl:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_minmax(0,1.2fr)] dark:text-gray-400">
                    <span>{{ __('filament.pages.legal.labels_table.columns.label') }}</span>
                    <span>{{ __('filament.pages.legal.labels_table.columns.meaning') }}</span>
                    <span>{{ __('filament.pages.legal.labels_table.columns.now') }}</span>
                </div>

                <ul class="divide-y divide-gray-200 rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
                    @foreach ($group->rows as $row)
                        <li class="grid min-w-0 gap-x-4 gap-y-1 px-3 py-2.5 text-sm xl:grid-cols-[minmax(0,16rem)_minmax(0,1fr)_minmax(0,1.2fr)]">
                            <div class="flex min-w-0 flex-wrap items-start gap-x-2 gap-y-1" x-data="{ copied: false }">
                                <code class="min-w-0 break-all rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-950 dark:bg-white/10 dark:text-white">{{ $row->token }}</code>
                                <button
                                    type="button"
                                    class="shrink-0 rounded px-1.5 py-0.5 text-xs font-medium text-primary-600 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary-600 dark:text-primary-400"
                                    aria-label="{{ __('filament.pages.legal.labels_table.copy_label', ['token' => $row->token]) }}"
                                    x-on:click="navigator.clipboard.writeText(@js($row->token)).then(() => { copied = true; setTimeout(() => copied = false, 1500) })"
                                >
                                    <span x-show="! copied">{{ __('filament.pages.legal.labels_table.copy') }}</span>
                                    <span x-show="copied" x-cloak role="status">{{ __('filament.pages.legal.labels_table.copied') }}</span>
                                </button>
                            </div>

                            <p class="min-w-0 text-gray-700 dark:text-gray-300">{{ $row->description }}</p>

                            <div class="min-w-0 text-gray-950 dark:text-white">
                                <span class="mr-1 text-xs font-medium uppercase tracking-wide text-gray-500 xl:hidden dark:text-gray-400">{{ __('filament.pages.legal.labels_table.columns.now') }}:</span>
                                @if ($row->isMissing())
                                    <span class="text-gray-500 dark:text-gray-400">{{ $row->missing }}</span>
                                    @if (filled($row->link))
                                        <a href="{{ $row->link }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $row->linkLabel }}</a>
                                    @endif
                                @elseif (mb_strlen($row->value) > $limit)
                                    <span class="break-words">{{ \Illuminate\Support\Str::limit($row->value, $limit) }}</span>
                                    <details class="mt-1">
                                        <summary class="cursor-pointer text-xs font-medium text-primary-600 dark:text-primary-400">{{ __('filament.pages.legal.labels_table.show_full') }}</summary>
                                        <p class="mt-1 break-words">{{ $row->value }}</p>
                                    </details>
                                @else
                                    <span class="break-words">{{ $row->value }}</span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</details>
