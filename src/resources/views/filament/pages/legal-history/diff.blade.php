{{--
    Two legal texts compared (core#1286). Added and removed carry words as well as colour.

    @var list<\App\Domain\Legal\Text\LegalDiffBlock> $blocks
    @var bool $onlyChanges  leaves out the paragraphs that stay the same (a long text with one change)
    @var array{added: string, removed: string} $legend  what each colour is, when it is not a version against the text now
--}}
@php
    $onlyChanges ??= false;
    $legend ??= [
        'added' => __('filament.pages.legal.history.legend_added'),
        'removed' => __('filament.pages.legal.history.legend_removed'),
    ];
    $skipping = false;
@endphp
<ul class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-300" aria-label="{{ __('filament.pages.legal.history.legend') }}">
    <li><ins class="bg-success-100 px-1 text-success-900 underline dark:bg-success-900/50 dark:text-success-100">{{ $legend['added'] }}</ins></li>
    <li><del class="bg-danger-100 px-1 text-danger-900 line-through dark:bg-danger-900/50 dark:text-danger-100">{{ $legend['removed'] }}</del></li>
</ul>

<div lang="es" class="space-y-3 rounded-lg border border-gray-200 p-4 leading-relaxed dark:border-white/10">
    @foreach ($blocks as $block)
        @if ($onlyChanges && count($block->segments) === 1 && $block->segments[0]->kind === \App\Domain\Legal\Enums\LegalDiffKind::Same)
            @if (! $skipping)
                <p class="text-gray-400 dark:text-gray-500" aria-hidden="true">[…]</p>
            @endif
            @php $skipping = true; @endphp
            @continue
        @endif
        @php $skipping = false; @endphp
        <p class="[overflow-wrap:anywhere]">
            @foreach ($block->segments as $segment)
                @if ($segment->kind === \App\Domain\Legal\Enums\LegalDiffKind::Added)
                    <ins class="bg-success-100 text-success-900 underline decoration-success-600 dark:bg-success-900/50 dark:text-success-100"><span class="sr-only">{{ __('filament.pages.legal.history.sr_added') }}</span>{{ $segment->text }}<span class="sr-only">{{ __('filament.pages.legal.history.sr_end') }}</span></ins>
                @elseif ($segment->kind === \App\Domain\Legal\Enums\LegalDiffKind::Removed)
                    <del class="bg-danger-100 text-danger-900 line-through decoration-danger-600 dark:bg-danger-900/50 dark:text-danger-100"><span class="sr-only">{{ __('filament.pages.legal.history.sr_removed') }}</span>{{ $segment->text }}<span class="sr-only">{{ __('filament.pages.legal.history.sr_end') }}</span></del>
                @else
                    {{ $segment->text }}
                @endif
            @endforeach
        </p>
    @endforeach
</div>
