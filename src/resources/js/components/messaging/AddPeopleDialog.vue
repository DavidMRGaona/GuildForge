<script setup lang="ts">
import { computed, nextTick, ref, useId, useTemplateRef, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import BaseButton from '@/components/ui/BaseButton.vue';
import PeoplePicker from '@/components/messaging/PeoplePicker.vue';
import { useRoutes } from '@/composables/useRoutes';
import type { MessagingPerson } from '@/types/messaging';

/**
 * «Añadir personas» to a free conversation (core#902): a modal dialog with the people search
 * (leaving out who is already in it). Sent with Inertia: the page comes back with the note of
 * each one joining, or with the error under the field.
 */
interface Props {
    conversationId: string;
    /** How many more may join. */
    max: number;
}

const props = defineProps<Props>();
const open = defineModel<boolean>({ required: true });

const { t } = useI18n();
const routes = useRoutes();
const id = useId();
const dialog = useTemplateRef<HTMLDialogElement>('dialog');
const people = ref<MessagingPerson[]>([]);
const error = ref<string | null>(null);
const sending = ref(false);

const canSubmit = computed(() => people.value.length > 0 && !sending.value);

watch(open, async (isOpen) => {
    if (isOpen) {
        people.value = [];
        error.value = null;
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
    if (!canSubmit.value) {
        return;
    }
    const recipients = people.value.flatMap((person) =>
        person.handle === null ? [] : [person.handle]
    );
    router.post(
        routes.messages.addPeople(props.conversationId),
        { recipients },
        {
            preserveScroll: true,
            onStart: () => {
                sending.value = true;
            },
            onSuccess: () => close(),
            onError: (errors) => {
                error.value =
                    errors.recipients ??
                    Object.entries(errors).find(([key]) => key.startsWith('recipients'))?.[1] ??
                    t('messaging.show.error');
            },
            onFinish: () => {
                sending.value = false;
            },
        }
    );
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
            class="fixed inset-0 m-auto w-[min(32rem,calc(100vw-2rem))] max-w-none overflow-visible rounded-lg border-0 bg-transparent p-0 backdrop:bg-neutral-900/60"
            data-testid="add-people-dialog"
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
                    {{ t('messaging.show.addPeopleTitle') }}
                </h2>
                <p :id="`${id}-hint`" class="mt-1 text-sm text-base-secondary">
                    {{ t('messaging.show.addPeopleHint') }}
                </p>
                <div class="mt-4">
                    <PeoplePicker
                        v-if="open"
                        v-model="people"
                        :max="max"
                        :conversation-id="conversationId"
                        :error="error"
                        :label="t('messaging.show.addPeopleTitle')"
                        autofocus
                    />
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <BaseButton variant="secondary" size="sm" @click="close">
                        {{ t('messaging.show.cancel') }}
                    </BaseButton>
                    <BaseButton type="submit" size="sm" :disabled="!canSubmit" :loading="sending">
                        {{ t('messaging.show.addPeopleSubmit') }}
                    </BaseButton>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
