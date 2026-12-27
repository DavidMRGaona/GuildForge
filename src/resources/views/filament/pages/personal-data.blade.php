<x-filament-panels::page>
    {{ $this->unfinished }}

    <form wire:submit="search" class="fi-sc-form">
        {{ $this->form }}

        <div class="fi-ac">
            <x-filament::button type="submit" icon="heroicon-m-magnifying-glass" wire:target="search">
                {{ __('filament.data_requests.search.submit') }}
            </x-filament::button>

            @if ($found !== null)
                <x-filament::button color="gray" wire:click="clear">
                    {{ __('filament.data_requests.search.clear') }}
                </x-filament::button>
            @endif
        </div>
    </form>

    <div aria-live="polite" @class(['hidden' => $found === null && $reply === null])>
        @if ($found !== null)
            <x-filament::section :heading="__('filament.data_requests.result')">
                <div class="space-y-6">
                    {{ $this->result }}

                    <div class="fi-ac">
                        {{ $this->exportAction }}
                        {{ $this->eraseAction }}
                    </div>
                </div>
            </x-filament::section>
        @endif

        @if ($reply !== null)
            <x-filament::section :heading="__('filament.data_requests.reply.heading')" :description="__('filament.data_requests.reply.description')">
                @include('filament.pages.personal-data.reply', ['text' => $reply])
            </x-filament::section>
        @endif
    </div>

    {{ $this->table }}
</x-filament-panels::page>
