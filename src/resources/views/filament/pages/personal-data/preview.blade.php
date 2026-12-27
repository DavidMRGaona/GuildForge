@php
    /** @var array{kept: list<array{label: string, reason: string, until: string|null, atLeast: bool, review: bool, restErased: bool, forStaff: string|null}>, erased: list<string>} $preview */
    $review = array_filter($preview['kept'], static fn (array $kept): bool => $kept['review']);
    $kept = array_diff_key($preview['kept'], $review);
    $part = array_filter($review, static fn (array $kept): bool => $kept['restErased']);
@endphp

<div class="space-y-5 text-sm text-gray-700 dark:text-gray-200">
    <div class="space-y-2">
        <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('filament.data_requests.erase.goes') }}</h3>
        <p class="[overflow-wrap:anywhere]">
            {{ $preview['erased'] === [] ? __('filament.data_requests.erase.goes_nothing') : implode(', ', $preview['erased']) }}
        </p>
    </div>

    @foreach (['stays' => $kept, 'review' => array_diff_key($review, $part), 'part_review' => $part] as $kind => $sources)
        @if ($sources !== [])
            <div class="space-y-2">
                <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('filament.data_requests.erase.'.$kind) }}</h3>
                @if ($kind !== 'stays')
                    <p>{{ __('filament.data_requests.erase.'.$kind.'_help') }}</p>
                @endif
                <ul class="space-y-3">
                    @foreach ($sources as $source)
                        <li class="border-s-2 ps-3 [overflow-wrap:anywhere] {{ $kind !== 'stays' ? 'border-warning-500' : 'border-gray-300 dark:border-white/20' }}">
                            <p class="font-medium text-gray-950 dark:text-white">{{ $source['label'] }}</p>
                            @if ($source['forStaff'] !== null)
                                <p>{{ __('filament.data_requests.review.for_staff', ['note' => $source['forStaff']]) }}</p>
                            @endif
                            <p>{{ __('filament.data_requests.erase.reason', ['reason' => $source['reason']]) }}</p>
                            <p>
                                {{ $source['until'] === null
                                    ? __('filament.data_requests.erase.no_end')
                                    : __('filament.data_requests.erase.'.($source['atLeast'] ? 'at_least_until' : 'until'), ['day' => $source['until']]) }}
                            </p>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endforeach

    <p>{{ __('filament.data_requests.erase.log') }}</p>
</div>
