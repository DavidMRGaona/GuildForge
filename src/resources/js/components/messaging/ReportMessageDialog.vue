<script setup lang="ts">
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import BaseButton from '@/components/ui/BaseButton.vue';
import type { MessageReportReason } from '@/types/messaging';

/**
 * «Denunciar» a private message (core#906): a modal dialog with the reason and an optional note.
 * The thread sends it; the dialog shows the answer's error, if any. The moderation only ever sees a
 * copy of the message and the few around it, never the whole conversation.
 */
interface Props {
    sending: boolean;
    error: string | null;
}

defineProps<Props>();
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{
    report: [reason: MessageReportReason, note: string];
}>();

const NOTE_MAX = 500;
const REASONS: MessageReportReason[] = [
    'spam',
    'offensive',
    'harassment',
    'personal_data',
    'other',
];

const { t } = useI18n();
const id = useId();
const dialog = useTemplateRef<HTMLDialogElement>('dialog');
const reason = ref<MessageReportReason | null>(null);
const note = ref('');
const noteLength = computed(() => [...note.value].length);

watch(open, async (isOpen) => {
    if (isOpen) {
        reason.value = null;
        note.value = '';
        await nextTick();
        dialog.value?.showModal();
    } else {
        dialog.value?.close();
    }
});

function close(): void {
    open.value = false;
}

function submit(): void {
    if (reason.value === null || noteLength.value > NOTE_MAX) {
        return;
    }
    emit('report', reason.value, note.value.trim());
}

function onBackdropClick(event: MouseEvent): void {
    if (event.target === dialog.value) {
        close();
    }
}
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialog"
            :aria-labelledby="`${id}-title`"
            :aria-describedby="`${id}-hint`"
            class="fixed inset-0 m-auto w-[min(32rem,calc(100vw-2rem))] max-w-none overflow-visible rounded-lg border-0 bg-transparent p-0 backdrop:bg-neutral-900/60"
            data-testid="report-dialog"
            @click="onBackdropClick"
            @cancel.prevent="close"
            @close="open = false"
        >
            <form
                class="rounded-lg bg-surface p-6 shadow-xl dark:shadow-depth"
                novalidate
                @submit.prevent="submit"
            >
                <h2 :id="`${id}-title`" class="text-lg font-semibold text-base-primary">
                    {{ t('messaging.report.title') }}
                </h2>
                <p :id="`${id}-hint`" class="mt-1 text-sm text-base-secondary">
                    {{ t('messaging.report.hint') }}
                </p>
                <fieldset class="mt-4">
                    <legend class="text-sm font-medium text-base-primary">
                        {{ t('messaging.report.reasonLabel') }}
                    </legend>
                    <div class="mt-2 space-y-2">
                        <label
                            v-for="option in REASONS"
                            :key="option"
                            class="flex cursor-pointer items-center gap-2 text-sm text-base-primary"
                        >
                            <input
                                v-model="reason"
                                type="radio"
                                :name="`${id}-reason`"
                                :value="option"
                                class="size-4 accent-primary-600"
                                :data-testid="`report-reason-${option}`"
                            />
                            {{ t(`messaging.report.reasons.${option}`) }}
                        </label>
                    </div>
                </fieldset>
                <label :for="`${id}-note`" class="mt-4 block text-sm font-medium text-base-primary">
                    {{ t('messaging.report.noteLabel') }}
                    <span class="font-normal text-base-muted">{{
                        t('messaging.report.optional')
                    }}</span>
                </label>
                <textarea
                    :id="`${id}-note`"
                    v-model="note"
                    rows="3"
                    class="mt-1 block w-full rounded-md border border-default bg-page px-3 py-2 text-sm text-base-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                    :aria-invalid="noteLength > NOTE_MAX"
                    data-testid="report-note"
                />
                <p
                    class="mt-1 text-xs"
                    :class="
                        noteLength > NOTE_MAX ? 'text-red-700 dark:text-red-400' : 'text-base-muted'
                    "
                >
                    {{ t('messaging.report.noteCount', { count: noteLength, max: NOTE_MAX }) }}
                </p>
                <p v-if="error" role="alert" class="mt-3 text-sm text-red-700 dark:text-red-400">
                    {{ error }}
                </p>
                <div class="mt-6 flex justify-end gap-3">
                    <BaseButton variant="secondary" size="sm" @click="close">
                        {{ t('messaging.show.cancel') }}
                    </BaseButton>
                    <BaseButton
                        type="submit"
                        size="sm"
                        variant="danger"
                        :disabled="reason === null || noteLength > NOTE_MAX"
                        :loading="sending"
                        data-testid="report-submit"
                    >
                        {{ t('messaging.report.submit') }}
                    </BaseButton>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
