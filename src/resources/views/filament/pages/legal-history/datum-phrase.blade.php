{{-- One phrase that says the datum and the versions it is in (core#1286). What is highlighted is exactly what is taken out, and is grey where nothing is --}}
@php($texts = 'filament.pages.legal.history.redaction.')
<div class="min-w-0 flex-1 space-y-1 text-sm">
    @php($tag = $group['coverable'] ? 'label' : 'div')
    <{{ $tag }} @if ($group['coverable']) for="datum-{{ $id }}" @endif class="block text-gray-700 [overflow-wrap:anywhere] dark:text-gray-300">
        @if ($group['kind'] !== 'text')
            <span class="mb-1 block text-gray-600 dark:text-gray-400">{{ __($texts.'kinds.'.$group['kind']) }}</span>
        @endif
        <span lang="es">{{ $group['before'] }}<mark @class([
            'rounded px-0.5 font-medium',
            'bg-warning-200 text-gray-950 dark:bg-warning-700 dark:text-white' => $group['coverable'],
            'bg-gray-200 text-gray-950 dark:bg-gray-700 dark:text-white' => ! $group['coverable'],
        ])>{{ $group['match'] }}</mark>{{ $group['after'] }}</span>
        @if ($group['link_text'] !== null)
            {{-- Inside the label: two links to one address are told apart by it, also by ear --}}
            <span class="mt-1 block text-gray-600 dark:text-gray-400">{{ __($texts.'link_text', ['text' => $group['link_text']]) }}</span>
        @endif
    </{{ $tag }}>
    @if ($group['as_written'] !== null)
        <p class="text-gray-600 [overflow-wrap:anywhere] dark:text-gray-400">{{ __($texts.'as_written') }} <span lang="es">{{ $group['as_written'] }}</span></p>
    @endif
    @if ($group['only_in'] !== null)
        <p class="text-gray-600 dark:text-gray-400">{{ __($texts.'only_in.'.$group['only_in']) }}</p>
    @endif
    @if ($group['latest'])
        <p class="text-gray-600 dark:text-gray-400">{{ $group['dates'][0] }}</p>
    @else
        <details wire:ignore.self class="text-gray-600 dark:text-gray-400">
            <summary class="scroll-mt-20 scroll-mb-48 cursor-pointer py-1">
                {{ trans_choice($texts.'in_versions', count($group['dates']), ['count' => count($group['dates'])]) }}@if ($group['count'] > count($group['dates'])) ({{ __($texts.'in_places', ['count' => $group['count']]) }})@endif.
                <span class="underline">{{ __($texts.'show_dates') }}</span>
            </summary>
            <ul class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                @foreach ($group['dates'] as $date)
                    <li>{{ $date }}</li>
                @endforeach
            </ul>
        </details>
    @endif
</div>
