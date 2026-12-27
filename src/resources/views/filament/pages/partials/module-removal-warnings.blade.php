{{-- What a module leaves pending (core#1379). Its texts are never HTML --}}
@unless($warnings->isEmpty())
    <div id="{{ $id }}" class="mt-4 flex items-start gap-2 rounded-lg bg-yellow-50 p-3 text-sm text-yellow-800 dark:bg-yellow-900/20 dark:text-yellow-200">
        <x-heroicon-m-exclamation-triangle class="shrink-0" style="width: 1.25rem; height: 1.25rem;" />
        <div class="min-w-0 space-y-2 break-words">
            @foreach($warnings->texts as $text)
                <p>{{ $text }}</p>
            @endforeach
            @unless($warnings->checked)
                <p>{{ $unchecked }}</p>
            @endunless
        </div>
    </div>
@endunless
