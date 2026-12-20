<div class="grid gap-6">
    @foreach ($previews as $preview)
        <div class="grid gap-2">
            @if ($preview['label'] !== null)
                <h3 class="text-sm font-medium">{{ $preview['label'] }}</h3>
            @endif
            <iframe
                sandbox
                srcdoc="{{ $preview['html'] }}"
                title="{{ $preview['label'] ?? __('filament.mail_content.actions.preview_heading') }}"
                style="width: 100%; height: 70vh; min-height: 28rem; border: 0; background: #fff;"
            ></iframe>
        </div>
    @endforeach
</div>
