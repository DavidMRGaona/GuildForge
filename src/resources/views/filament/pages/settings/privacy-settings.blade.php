<x-filament-panels::page>
    <form wire:submit="mountAction('save')" class="fi-sc-form">
        {{ $this->form }}

        <div class="fi-ac">
            {{ $this->saveAction }}
        </div>
    </form>

    {{ $this->table }}
</x-filament-panels::page>
