<div
    class="scroll-mt-24 space-y-4"
    x-init="$nextTick(() => $el.scrollIntoView({ block: 'center' }))"
    x-data="{
        copied: false,
        async copy() {
            try {
                await navigator.clipboard.writeText(this.$refs.text.value)
            } catch {
                this.$refs.text.select()
                document.execCommand('copy')
            }
            this.copied = true
            setTimeout(() => (this.copied = false), 3000)
        },
    }"
>
    <textarea
        x-ref="text"
        readonly
        rows="12"
        aria-label="{{ __('filament.data_requests.reply.heading') }}"
        class="block w-full rounded-lg border-0 bg-white px-3 py-2 text-sm text-gray-950 shadow-sm ring-1 ring-gray-950/10 dark:bg-white/5 dark:text-white dark:ring-white/20"
    >{{ $text }}</textarea>

    <div class="flex flex-wrap items-center gap-3">
        <x-filament::button color="gray" icon="heroicon-m-clipboard-document" x-on:click="copy()">
            {{ __('filament.data_requests.reply.copy') }}
        </x-filament::button>

        <span role="status" class="text-sm text-gray-600 dark:text-gray-300">
            <span x-show="copied" x-cloak>{{ __('filament.data_requests.reply.copied') }}</span>
        </span>
    </div>
</div>
