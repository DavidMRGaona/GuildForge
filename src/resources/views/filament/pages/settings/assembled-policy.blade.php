{{--
    The assembled privacy policy, only to read (core#1286): see AssembledPolicyPanel::data() for what comes in, and
    AssembledPolicyPreview, whose view this is. What would come out now is asked for once, when the panel is first in
    sight: it takes a moment, and the page around it goes on meanwhile.
--}}
@php
    $notice = 'rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200';
@endphp
<div class="space-y-4 text-sm">
    <p class="text-gray-700 dark:text-gray-300">
        @if ($applied === null)
            {{ __('filament.pages.legal.policy.status.never') }}
        @elseif (! $inUse)
            {{ __('filament.pages.legal.policy.status.not_in_use') }}
        @elseif ($published)
            {{ __('filament.pages.legal.policy.status.in_use') }}
        @else
            {{ __('filament.pages.legal.policy.status.unpublished') }}
        @endif
        @if ($appliedAt !== null)
            {{ __('filament.pages.legal.policy.status.applied_at', ['date' => $appliedAt]) }}
        @endif
        @if ($willPublish)
            {{ __('filament.pages.legal.policy.status.will_publish') }}
        @endif
    </p>

    @if ($review['changes'] !== [] || $review['unrecorded'])
        <section @class([
            'space-y-2 rounded-lg border p-3',
            'border-warning-300 bg-warning-50 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200' => $review['notice'],
            'border-gray-200 text-gray-700 dark:border-white/10 dark:text-gray-300' => ! $review['notice'],
        ])>
            <h3 class="font-semibold">{{ __('filament.pages.legal.policy.review.'.($review['changes'] === [] ? 'title_unrecorded' : 'title')) }}</h3>
            @include('filament.pages.settings.assembled-policy-review-list', $review)
            {{-- Only when they are there: not while it is put together, nor when it could not be --}}
            @if ($review['unrecorded'] && $loaded && $modulesRead && ($blocks ?? []) !== [])
                <p>{{ __('filament.pages.legal.policy.review.unrecorded_below') }}</p>
            @endif
            <p>{{ __('filament.pages.legal.policy.review.'.($review['notice'] ? 'choose' : 'kept').($review['nothingToApply'] ? '_gaps' : ''), ['date' => $review['keptAt'] ?? '']) }}</p>
        </section>
    @endif

    @if ($busy)
        <p wire:key="busy" wire:poll.2s="assemble" role="status" class="flex items-center gap-2 text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-5 w-5 shrink-0" />
            {{ __('filament.pages.legal.policy.busy') }}
        </p>
    @elseif (! $loaded && ! $failed)
        <p wire:key="first" x-data x-intersect.once="$wire.assemble()" role="status" class="flex items-center gap-2 text-gray-500 dark:text-gray-400">
            <x-filament::loading-indicator class="h-5 w-5 shrink-0" />
            {{ __('filament.pages.legal.policy.assembling') }}
        </p>
    @elseif ($failed)
        <p role="alert" class="{{ $notice }}">{{ __('filament.pages.legal.policy.failed') }}</p>
    @elseif (! $modulesRead)
        <p role="alert" class="{{ $notice }}">{{ __('filament.pages.legal.policy.not_applied.modules_unread') }}</p>
    @else
        @if ($gaps !== [])
            @include('filament.pages.settings.assembled-policy-gaps', ['gaps' => $gaps])
        @endif

        @if ($same)
            {{-- With something new to say above, it would sound as if all were well --}}
            @if ($review['changes'] === [])
                <p class="rounded-lg border border-success-300 bg-success-50 p-3 text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-200">
                    {{ __('filament.pages.legal.policy.same') }}
                </p>
            @endif
        @elseif ($blocks === null)
            <p class="{{ $notice }}">{{ __('filament.pages.legal.history.compare_too_long') }}</p>
        @elseif ($applied !== null)
            <section class="space-y-3">
                <h3 class="font-semibold text-gray-950 dark:text-white">{{ __('filament.pages.legal.policy.changes_heading') }}</h3>
                <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.policy.changes_help') }}</p>
                @include('filament.pages.legal-history.diff', ['blocks' => $blocks, 'onlyChanges' => true])
            </section>
        @endif
    @endif

    @foreach (['applied' => $applied, 'now' => $same ? null : $now] as $which => $html)
        @if ($html !== null)
            <details wire:ignore.self class="group rounded-lg border border-gray-200 dark:border-white/10">
                <summary class="flex cursor-pointer select-none items-center justify-between gap-3 px-4 py-3 font-semibold text-gray-950 dark:text-white">
                    <span>{{ __('filament.pages.legal.policy.texts.'.$which) }}</span>
                    <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5 shrink-0 text-gray-400 transition group-open:rotate-180" />
                </summary>
                {{-- Cleaned by RichTextSanitizerInterface in AssembledPolicyPanel --}}
                <div lang="es" class="kb-prose max-h-[32rem] overflow-y-auto border-t border-gray-200 p-4 dark:border-white/10" tabindex="0">{!! $html !!}</div>
            </details>
        @endif
    @endforeach

    @if ($origins !== [])
        <details wire:ignore.self class="group rounded-lg border border-gray-200 dark:border-white/10">
            <summary class="flex cursor-pointer select-none items-center justify-between gap-3 px-4 py-3 font-semibold text-gray-950 dark:text-white">
                <span>{{ __('filament.pages.legal.policy.origins_heading') }}</span>
                <x-filament::icon icon="heroicon-m-chevron-down" class="h-5 w-5 shrink-0 text-gray-400 transition group-open:rotate-180" />
            </summary>
            <ul class="space-y-2 border-t border-gray-200 p-4 text-gray-700 dark:border-white/10 dark:text-gray-300">
                @foreach ($origins as $origin)
                    <li class="[overflow-wrap:anywhere]"><strong>{{ $origin['module'] }}.</strong> {{ $origin['text'] }}</li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($inUse && $review['checkedAt'] !== null)
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.policy.review.checked_at', ['date' => $review['checkedAt']]) }}</p>
    @endif

    @if ($loaded || $failed)
        <x-filament::button color="gray" size="sm" icon="heroicon-o-arrow-path" wire:click="assembleAgain">
            {{ __('filament.pages.legal.policy.assemble_again') }}
        </x-filament::button>
    @endif
</div>
