<x-filament-panels::page>
    @if ($this->mail === null)
        @php($groups = $this->groups())

        @forelse ($groups as $group)
            <x-filament::section :heading="$group['label']">
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($group['mails'] as $mail)
                        <li class="flex flex-col gap-2 py-3 sm:flex-row sm:items-center sm:justify-between">
                            <div class="min-w-0">
                                <a href="{{ $mail['url'] }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                    {{ $mail['label'] }}
                                </a>
                                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $mail['description'] }}</p>
                            </div>
                            <x-filament::badge
                                :color="match ($mail['status']) { 'customized' => 'success', 'review' => 'warning', default => 'gray' }"
                                class="shrink-0 self-start sm:self-center"
                            >
                                {{ __('filament.mail_content.status.'.$mail['status']) }}
                            </x-filament::badge>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @empty
            <x-filament::section>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('filament.mail_content.empty') }}</p>
            </x-filament::section>
        @endforelse
    @else
        @if ($this->needsReview())
            @php($originals = $this->originals())
            <x-filament::section :heading="__('filament.mail_content.review.heading')" icon="heroicon-o-exclamation-triangle" icon-color="warning">
                <p class="text-sm">{{ __('filament.mail_content.review.description') }}</p>
                <dl class="mt-3 grid gap-2 text-sm">
                    @foreach (['subject', 'body', 'sign_off'] as $part)
                        @if ($originals[$part] !== '')
                            <div>
                                <dt class="font-medium">{{ __('filament.mail_content.fields.'.$part) }}</dt>
                                <dd class="whitespace-pre-line text-gray-600 dark:text-gray-300">{{ $originals[$part] }}</dd>
                            </div>
                        @endif
                    @endforeach
                </dl>
            </x-filament::section>
        @endif

        <x-filament::section :heading="__('filament.mail_content.placeholders.heading')" :description="__('filament.mail_content.placeholders.description')" collapsible>
            <ul class="grid gap-1 text-sm sm:grid-cols-2">
                @foreach ($this->placeholders() as $placeholder)
                    <li>
                        <code class="rounded bg-gray-100 px-1 dark:bg-white/10">&#123;&#123;{{ $placeholder->name }}&#125;&#125;</code>
                        {{ $placeholder->label }}
                        @if ($placeholder->isLink)
                            <span class="text-gray-500">· {{ __('filament.mail_content.placeholders.link') }}</span>
                        @endif
                        @if ($placeholder->mayBeEmpty)
                            <span class="text-gray-500">· {{ __('filament.mail_content.placeholders.may_be_empty') }}</span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-filament::section>

        <form wire:submit="save" class="fi-sc-form">
            {{ $this->form }}

            <x-filament::actions :actions="$this->getFormActions()" />
        </form>
    @endif
</x-filament-panels::page>
