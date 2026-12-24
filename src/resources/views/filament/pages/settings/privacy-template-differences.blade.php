@php
    use App\Domain\Legal\Enums\TemplateDiffOutcome;
@endphp

{{-- Text only: every line is printed escaped, never as HTML (core#1061) --}}
<div class="space-y-4">
    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('filament.pages.legal.template_notice.differences_intro') }}</p>

    @if ($diff->outcome === TemplateDiffOutcome::Differences)
        <ul class="divide-y divide-gray-200 overflow-hidden rounded-lg border border-gray-200 text-sm dark:divide-white/10 dark:border-white/10" data-testid="template-diff">
            @foreach ($diff->lines as $line)
                @if ($line['type'] === 'gap')
                    <li class="bg-gray-50 px-3 py-1 text-xs italic text-gray-500 dark:bg-white/5 dark:text-gray-400">
                        {{ trans_choice('filament.pages.legal.template_notice.unchanged_lines', (int) $line['text'], ['count' => (int) $line['text']]) }}
                    </li>
                @else
                    <li @class([
                        'flex gap-2 px-3 py-1.5',
                        'bg-danger-50 text-danger-900 dark:bg-danger-500/10 dark:text-danger-200' => $line['type'] === 'removed',
                        'bg-success-50 text-success-900 dark:bg-success-500/10 dark:text-success-200' => $line['type'] === 'added',
                    ])>
                        <span class="w-4 shrink-0 select-none font-mono" aria-hidden="true">{{ $line['type'] === 'removed' ? '−' : ($line['type'] === 'added' ? '+' : '') }}</span>
                        <span class="sr-only">{{ __('filament.pages.legal.template_notice.line_'.$line['type']) }}:</span>
                        <span class="min-w-0 break-words">{{ $line['text'] }}</span>
                    </li>
                @endif
            @endforeach
        </ul>
        <p class="text-xs text-gray-500 dark:text-gray-400">{{ __('filament.pages.legal.template_notice.differences_legend') }}</p>
    @else
        <p class="rounded-lg bg-gray-50 p-3 text-sm dark:bg-white/5" data-testid="template-diff-message">{{ __('filament.pages.legal.template_notice.outcome_'.$diff->outcome->value) }}</p>
    @endif
</div>
