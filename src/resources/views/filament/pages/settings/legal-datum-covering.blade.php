{{-- Covering a personal datum in the old versions of the legal pages (core#1286): look for it, mark the places, confirm --}}
@php($texts = 'filament.pages.legal.history.redaction.')
<x-filament-panels::page>
    <form wire:submit="search" class="fi-sc-form">
        {{ $this->form }}

        <div class="fi-ac">
            <x-filament::button type="submit" icon="heroicon-m-magnifying-glass" wire:target="search">
                {{ __($texts.'search') }}
            </x-filament::button>
            <span wire:loading wire:target="search" role="status" class="text-sm text-gray-600 dark:text-gray-400">{{ __($texts.'searching') }}</span>
        </div>
    </form>

    @if ($found !== null)
        @php($total = array_sum(array_column($found['groups'], 'count')))

        <div role="status" class="space-y-1 text-sm">
            @if ($total === 0)
                <p class="text-base font-semibold text-gray-950 dark:text-white">{{ __($texts.'none') }}</p>
                <p class="text-gray-600 dark:text-gray-400">{{ __($texts.'none_help') }}</p>
            @else
                <p class="text-base font-semibold text-gray-950 dark:text-white">{{ trans_choice($texts.'found', $total, ['count' => $total]) }}</p>
                <p class="text-gray-600 dark:text-gray-400">{{ __($texts.'found_help') }}</p>
            @endif
            @if ($found['in_editor'] !== [])
                <p class="text-warning-700 dark:text-warning-400">{{ __($texts.'still_in', ['pages' => implode(', ', array_map(static fn (string $slug): string => '"'.$pageNames[$slug].'"', $found['in_editor']))]) }}</p>
            @endif
            @foreach ($policyTexts as $text)
                <p class="text-warning-700 dark:text-warning-400">{{ $text }}</p>
            @endforeach
        </div>

        <form wire:submit="cover" class="space-y-6">
            @foreach ($pages as $slug => $kinds)
                <x-filament::section :heading="$pageNames[$slug]" wire:key="page-{{ $slug }}">
                    <div class="space-y-6">
                        @if (isset($kinds['coverable']))
                            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($kinds['coverable'] as $id => $group)
                                    <li wire:key="{{ $id }}" class="flex gap-3 py-3 first:pt-0 last:pb-0">
                                        <x-filament::input.checkbox id="datum-{{ $id }}" value="{{ $id }}" wire:model.live="marked" class="mt-0.5 shrink-0 scroll-mt-20 scroll-mb-48" />
                                        @include('filament.pages.legal-history.datum-phrase')
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @foreach (['latest', 'unsafe'] as $kind)
                            @if (isset($kinds[$kind]))
                                <div class="rounded-lg bg-gray-50 p-4 text-sm dark:bg-white/5">
                                    <h3 class="font-medium text-gray-950 dark:text-white">{{ __($texts.$kind.'_heading') }}</h3>
                                    <p class="mt-1 text-gray-600 dark:text-gray-400">
                                        {{ __($texts.$kind.($kind === 'latest' && $slug === $policy && $found['policy_assembled'] ? '_help_assembled' : '_help')) }}
                                        @if ($kind === 'latest')
                                            <x-filament::link :href="\App\Filament\Pages\Settings\LegalPagesSettings::getUrl()">{{ __($texts.'open_editor') }}</x-filament::link>
                                        @endif
                                    </p>
                                    <ul class="mt-2 divide-y divide-gray-200 dark:divide-white/10">
                                        @foreach ($kinds[$kind] as $id => $group)
                                            <li wire:key="{{ $id }}" class="flex py-3 last:pb-0">
                                                @include('filament.pages.legal-history.datum-phrase')
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </x-filament::section>
            @endforeach

            @if ($chosenPlaces > 0)
                {{-- In sight however long the list is. What the keyboard reaches keeps clear of it (`scroll-mb-48`) --}}
                <div class="sticky bottom-0 z-10 -mx-2 space-y-3 rounded-t-xl border border-gray-200 bg-white p-4 shadow-lg dark:border-white/10 dark:bg-gray-900" wire:key="confirm">
                    <p role="status" class="text-sm font-medium text-gray-950 dark:text-white">
                        {{ trans_choice($texts.'summary', $chosenPlaces, ['count' => $chosenPlaces, 'versions' => trans_choice($texts.'versions', $chosenVersions, ['count' => $chosenVersions])]) }}
                    </p>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <label class="flex items-center gap-3 text-sm text-gray-950 dark:text-white">
                                <x-filament::input.checkbox wire:model="confirmed" :valid="! $errors->has('confirmed')" aria-describedby="confirmed-error" />
                                {{ __($texts.'confirmation') }}
                            </label>
                            <p id="confirmed-error" role="alert" class="mt-1 text-sm text-danger-600 dark:text-danger-400">@error('confirmed'){{ $message }}@enderror</p>
                        </div>
                        <x-filament::button type="submit" color="danger" icon="heroicon-m-eye-slash" wire:target="cover, marked">
                            {{ __($texts.'submit') }}
                        </x-filament::button>
                    </div>
                </div>
            @endif
        </form>
    @endif
</x-filament-panels::page>
