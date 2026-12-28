{{--
    What the applied privacy policy no longer fits (core#1287): in the panel and in the dialog to keep it all the same.

    @var list<array{module: string, text: string}> $changes
    @var bool $unrecorded  there is no whole record of what it was made of
--}}
<div class="space-y-2 text-sm">
    @if ($changes !== [])
        <ul class="space-y-2">
            @foreach ($changes as $change)
                <li class="[overflow-wrap:anywhere]"><strong>{{ $change['module'] }}.</strong> {{ $change['text'] }}</li>
            @endforeach
        </ul>
    @endif
    @if ($unrecorded)
        <p>{{ __('filament.pages.legal.policy.review.unrecorded') }}</p>
    @endif
</div>
