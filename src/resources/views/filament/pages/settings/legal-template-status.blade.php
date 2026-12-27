{{--
    What the stored text of a legal page is next to the template of the site (core#1307).

    @var \App\Application\Legal\DTOs\LegalTemplateStatusDTO $status
--}}
<div class="space-y-2 text-sm">
    <p @class([
        'rounded-lg border border-warning-300 bg-warning-50 p-3 text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200' => $status->hasNotice(),
        'text-gray-700 dark:text-gray-300' => ! $status->hasNotice(),
    ])>{{ __('filament.pages.legal.template.states.'.$status->state->value) }}</p>
    @if ($status->state->asksForAttention())
        <p class="text-gray-600 dark:text-gray-400">{{ __('filament.pages.legal.template.'.($status->kept ? 'kept' : 'choose')) }}</p>
    @endif
</div>
