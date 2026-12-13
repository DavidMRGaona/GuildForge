<script setup lang="ts">
import { computed, useId, useTemplateRef } from 'vue';
import { useI18n } from 'vue-i18n';
import { SendHorizontal } from '@lucide/vue';
import BaseButton from '@/components/ui/BaseButton.vue';

/**
 * Where a message is written: Enter adds a line, Ctrl/Cmd+Enter sends. The counter counts code
 * points, as the server does, and nothing empty or too long is sent. The parent sends and answers
 * with the error to show, if any; the text is emptied once it was sent.
 */
interface Props {
    maxLength: number;
    sending?: boolean;
    error?: string | null;
    compact?: boolean;
}

const props = withDefaults(defineProps<Props>(), { sending: false, error: null, compact: false });

const emit = defineEmits<{
    send: [body: string];
}>();

const { t } = useI18n();
const text = defineModel<string>({ default: '' });
const field = useTemplateRef<HTMLTextAreaElement>('field');
const id = useId();

const length = computed(() => [...text.value].length);
const tooLong = computed(() => length.value > props.maxLength);
const canSend = computed(() => text.value.trim() !== '' && !tooLong.value && !props.sending);
const nearLimit = computed(() => length.value >= props.maxLength * 0.9);

function send(): void {
    if (canSend.value) {
        emit('send', text.value);
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        send();
    }
}

defineExpose({ focus: (): void => field.value?.focus() });
</script>

<template>
    <form class="space-y-2" novalidate data-testid="message-composer" @submit.prevent="send">
        <label :for="`${id}-body`" class="sr-only">{{ t('messaging.thread.composerLabel') }}</label>
        <textarea
            :id="`${id}-body`"
            ref="field"
            v-model="text"
            :rows="compact ? 2 : 3"
            :placeholder="t('messaging.thread.composerPlaceholder')"
            :aria-invalid="error || tooLong ? 'true' : 'false'"
            :aria-describedby="`${id}-hint ${id}-counter${error ? ` ${id}-error` : ''}`"
            class="block w-full resize-y rounded-md border border-default bg-surface px-3 py-2 text-sm text-base-primary placeholder:text-base-muted focus:border-primary-500 focus:outline-none focus:ring-2 focus:ring-primary-500"
            data-testid="message-composer-body"
            @keydown="onKeydown"
        />
        <p
            v-if="error"
            :id="`${id}-error`"
            role="alert"
            class="text-sm text-red-700 dark:text-red-400"
            data-testid="message-composer-error"
        >
            {{ error }}
        </p>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="flex flex-wrap gap-x-3 text-xs text-base-muted">
                <span :id="`${id}-hint`" class="hidden sm:inline">{{
                    t('messaging.thread.composerHint')
                }}</span>
                <span
                    :id="`${id}-counter`"
                    :class="
                        tooLong
                            ? 'font-semibold text-red-700 dark:text-red-400'
                            : nearLimit
                              ? 'text-base-secondary'
                              : ''
                    "
                    data-testid="message-composer-counter"
                    >{{ t('messaging.thread.counter', { count: length, max: maxLength }) }}</span
                >
            </p>
            <BaseButton
                type="submit"
                size="sm"
                :disabled="!canSend"
                :loading="sending"
                data-testid="message-composer-send"
            >
                <SendHorizontal class="mr-1.5 h-4 w-4" aria-hidden="true" />
                {{ sending ? t('messaging.thread.sending') : t('messaging.thread.send') }}
            </BaseButton>
        </div>
    </form>
</template>
