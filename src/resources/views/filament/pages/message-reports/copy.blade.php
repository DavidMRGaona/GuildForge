{{-- The frozen copy of a reported private message (core#906): never the live conversation --}}
<div class="space-y-6 text-sm">
    @if ($copy === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.gone') }}</p>
    @else
        <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
                <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.fields.reason') }}</dt>
                <dd class="mt-1 text-gray-950 dark:text-white">{{ $copy->reason }}</dd>
            </div>
            <div>
                <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.author') }}</dt>
                <dd class="mt-1 text-gray-950 dark:text-white">
                    @if ($authorUrl)
                        <a href="{{ $authorUrl }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">{{ $copy->authorName ?? __('messaging.people.erased') }}</a>
                    @else
                        {{ $copy->authorName ?? __('messaging.people.erased') }}
                    @endif
                    @if ($copy->signedAs)
                        <span class="block text-xs text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.signed_as', ['party' => $copy->signedAs]) }}</span>
                    @endif
                </dd>
            </div>
            @if ($copy->note)
                <div class="sm:col-span-2">
                    <dt class="font-medium text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.fields.note') }}</dt>
                    <dd class="mt-1 whitespace-pre-line text-gray-950 dark:text-white">{{ $copy->note }}</dd>
                </div>
            @endif
        </dl>

        <div>
            <h3 class="font-medium text-gray-950 dark:text-white">{{ __('filament.message_reports.copy.heading') }}</h3>
            <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.help') }}</p>
            <ol class="mt-3 space-y-3">
                @foreach ($copy->entries as $entry)
                    <li @class([
                        'rounded-lg border p-3',
                        'border-danger-300 bg-danger-50 dark:border-danger-700 dark:bg-danger-950/40' => $entry['reported'],
                        'border-gray-200 dark:border-white/10' => ! $entry['reported'],
                    ])>
                        @if ($entry['kind'] === 'message')
                            <p class="font-medium text-gray-950 dark:text-white">
                                {{ $entry['signer'] ?? __('messaging.people.erased') }}
                                @if ($entry['reported'])
                                    <span class="ml-1 text-xs font-semibold uppercase text-danger-700 dark:text-danger-400">{{ __('filament.message_reports.copy.reported') }}</span>
                                @endif
                            </p>
                            @if ($entry['text'] !== null)
                                <p class="mt-1 whitespace-pre-line break-words text-gray-700 dark:text-gray-200">{{ $entry['text'] }}</p>
                            @else
                                <p class="mt-1 italic text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.no_text') }}</p>
                            @endif
                        @else
                            <p class="italic text-gray-500 dark:text-gray-400">{{ __('filament.message_reports.copy.note_'.$entry['kind'], ['name' => $entry['subject'] ?? __('messaging.people.erased')]) }}</p>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
</div>
