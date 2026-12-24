@php
    /** @var list<array{label: string, records: int, notice: string|null}> $with */
    /** @var list<string> $without */
@endphp

<div class="space-y-3">
    <h3 class="text-sm font-semibold text-gray-950 dark:text-white">{{ __('filament.data_requests.sources.heading') }}</h3>

    @if ($with === [])
        <p class="text-sm text-gray-600 dark:text-gray-300">{{ __('filament.data_requests.sources.nothing') }}</p>
    @else
        <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
            @foreach ($with as $source)
                <li class="flex items-center justify-between gap-4 py-2">
                    <span class="min-w-0 text-gray-950 [overflow-wrap:anywhere] dark:text-white">{{ $source['label'] }}</span>
                    <x-filament::badge :color="$source['notice'] === null ? 'gray' : 'warning'" class="shrink-0">
                        {{ $source['notice'] === null
                            ? trans_choice('filament.data_requests.sources.records', $source['records'], ['count' => $source['records']])
                            : __('filament.data_requests.sources.review') }}
                    </x-filament::badge>
                </li>
            @endforeach
        </ul>

        @if ($without !== [])
            <p class="text-sm text-gray-600 dark:text-gray-300">
                {{ __('filament.data_requests.sources.without', ['sources' => implode(', ', $without)]) }}
            </p>
        @endif
    @endif
</div>
