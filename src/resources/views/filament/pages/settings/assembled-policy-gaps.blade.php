{{--
    What is missing from the assembled policy or cannot be trusted (core#1286).

    @var list<array{module: ?string, text: string}> $gaps
--}}
<div class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
    <p class="font-medium">{{ __('filament.pages.legal.policy.gaps_title') }}</p>
    <ul class="mt-2 space-y-2">
        @foreach ($gaps as $gap)
            <li class="[overflow-wrap:anywhere]">
                @if ($gap['module'] !== null)
                    <strong>{{ $gap['module'] }}.</strong>
                @endif
                {{ $gap['text'] }}
            </li>
        @endforeach
    </ul>
</div>
