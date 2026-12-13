<script setup lang="ts">
import { nextTick, ref, useTemplateRef } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Ban } from '@lucide/vue';
import PersonAvatar from '@/components/messaging/PersonAvatar.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import BaseCard from '@/components/ui/BaseCard.vue';
import { useNotifications } from '@/composables/useNotifications';
import { useRoutes } from '@/composables/useRoutes';
import type { BlockedPerson, MessagingPerson } from '@/types/messaging';

/**
 * «Personas bloqueadas» (core#903): whom the person blocked in private messages, each with
 * «Desbloquear». Unblocking needs no confirmation: blocking again is one click in a conversation.
 */
interface Props {
    people: BlockedPerson[];
    /** The account must verify its email first: the route is closed to it. */
    locked?: boolean;
}

const props = withDefaults(defineProps<Props>(), { locked: false });

const { t } = useI18n();
const routes = useRoutes();
const notifications = useNotifications();

/** The card's title: focus goes there once a row is gone, never to the page's start. */
const title = useTemplateRef<HTMLElement>('title');

/** Key of the row being unblocked, so only its button shows the spinner. */
const pending = ref<string | null>(null);

function asPerson(person: BlockedPerson): MessagingPerson {
    return {
        name: person.name,
        avatarUrl: person.avatarUrl,
        handle: null,
        profileUrl: null,
        erased: false,
    };
}

function unblock(person: BlockedPerson): void {
    if (pending.value !== null || props.locked) {
        return;
    }
    const fail = (): false => {
        notifications.error(t('messaging.settings.unblockError'));

        return false;
    };

    router.delete(routes.messages.unblock(person.key), {
        preserveScroll: true,
        preserveState: true,
        onStart: () => {
            pending.value = person.key;
        },
        onSuccess: () => {
            notifications.success(t('messaging.settings.unblocked', { name: person.name }));
            void nextTick(() => title.value?.focus());
        },
        onError: fail,
        onHttpException: fail,
        onNetworkError: fail,
        onFinish: () => {
            pending.value = null;
        },
    });
}
</script>

<template>
    <BaseCard>
        <template #header>
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-primary dark:bg-primary-900/30"
                >
                    <Ban class="h-5 w-5" aria-hidden="true" />
                </div>
                <h2
                    id="messaging-blocked-title"
                    ref="title"
                    tabindex="-1"
                    class="focus:outline-none text-lg font-semibold text-base-primary"
                >
                    {{ t('messaging.settings.blockedTitle') }}
                </h2>
            </div>
        </template>

        <section aria-labelledby="messaging-blocked-title" data-testid="messaging-blocked">
            <p class="text-sm text-base-secondary">{{ t('messaging.settings.blockedIntro') }}</p>

            <p
                v-if="people.length === 0"
                class="mt-4 rounded-lg border border-dashed border-default p-4 text-sm text-base-secondary"
                data-testid="messaging-blocked-empty"
            >
                {{ t('messaging.settings.blockedEmpty') }}
            </p>

            <ul v-else class="mt-4 rounded-lg border border-default">
                <li
                    v-for="(person, index) in people"
                    :key="`${index}-${person.name}`"
                    class="flex flex-col gap-3 border-default p-4 not-first:border-t sm:flex-row sm:items-center sm:justify-between"
                    :data-blocked="person.key"
                >
                    <div class="flex min-w-0 items-center gap-3">
                        <PersonAvatar :person="asPerson(person)" />
                        <span class="break-words text-sm font-medium text-base-primary">
                            {{ person.name }}
                        </span>
                    </div>
                    <BaseButton
                        type="button"
                        variant="secondary"
                        size="sm"
                        class="w-full shrink-0 sm:w-auto"
                        :loading="pending === person.key"
                        :disabled="locked || (pending !== null && pending !== person.key)"
                        :aria-label="t('messaging.settings.unblockLabel', { name: person.name })"
                        @click="unblock(person)"
                    >
                        {{ t('messaging.settings.unblock') }}
                    </BaseButton>
                </li>
            </ul>
        </section>
    </BaseCard>
</template>
