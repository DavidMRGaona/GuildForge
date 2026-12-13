<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Info, Mail } from '@lucide/vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import BaseCard from '@/components/ui/BaseCard.vue';
import { useNotifications } from '@/composables/useNotifications';
import { useRoutes } from '@/composables/useRoutes';
import type { MessagingOpenTo, WhoCanWrite } from '@/types/messaging';

/**
 * «Quién puede escribirme» (core#903): who may open a free conversation with the person. Saved with
 * a button, like the mail choices; conversations already open are not touched by it.
 */
interface Props {
    whoCanWrite: WhoCanWrite;
    siteOpenTo: MessagingOpenTo;
    /** The account must verify its email first: the route is closed to it. */
    locked?: boolean;
}

const props = withDefaults(defineProps<Props>(), { locked: false });

const OPTIONS: readonly WhoCanWrite[] = ['anyone', 'association_members', 'nobody'];

const { t } = useI18n();
const routes = useRoutes();
const notifications = useNotifications();

const choice = ref<WhoCanWrite>(props.whoCanWrite);
const processing = ref(false);
const error = ref<string | null>(null);

// What the server answers after saving (or another tab saved) becomes the starting point again
watch(
    () => props.whoCanWrite,
    (saved) => {
        choice.value = saved;
    }
);

const hasChanges = computed(() => choice.value !== props.whoCanWrite);

function fail(): false {
    error.value = t('messaging.settings.saveError');

    // Shown under the choices instead of Inertia's error dialog
    return false;
}

function save(): void {
    if (processing.value || props.locked || !hasChanges.value) {
        return;
    }
    error.value = null;
    const saving = choice.value;

    router.put(
        routes.messages.preference,
        { whoCanWrite: saving },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                processing.value = true;
            },
            onSuccess: () => notifications.success(t('messaging.settings.saved')),
            onError: (errors) => {
                error.value = errors.whoCanWrite ?? t('messaging.settings.saveError');
            },
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () => {
                processing.value = false;
            },
        }
    );
}
</script>

<template>
    <BaseCard>
        <template #header>
            <div class="flex items-center gap-3">
                <div
                    class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-100 text-primary dark:bg-primary-900/30"
                >
                    <Mail class="h-5 w-5" aria-hidden="true" />
                </div>
                <h2 id="messaging-who-title" class="text-lg font-semibold text-base-primary">
                    {{ t('messaging.settings.whoTitle') }}
                </h2>
            </div>
        </template>

        <form class="space-y-5" novalidate @submit.prevent="save">
            <p id="messaging-who-intro" class="text-sm text-base-secondary">
                {{ t('messaging.settings.whoIntro') }}
            </p>

            <div
                v-if="siteOpenTo === 'off'"
                role="note"
                class="flex gap-3 rounded-lg border border-default bg-muted p-4"
                data-testid="messaging-site-off"
            >
                <Info class="mt-0.5 h-5 w-5 shrink-0 text-base-secondary" aria-hidden="true" />
                <div class="space-y-1 text-sm">
                    <p class="font-medium text-base-primary">
                        {{ t('messaging.settings.siteOff') }}
                    </p>
                    <p class="text-base-secondary">{{ t('messaging.settings.siteOffHint') }}</p>
                </div>
            </div>

            <fieldset
                class="min-w-0 space-y-1"
                aria-labelledby="messaging-who-title"
                aria-describedby="messaging-who-intro"
                data-testid="messaging-who"
            >
                <label
                    v-for="option in OPTIONS"
                    :key="option"
                    class="group flex min-h-[44px] items-start gap-3 rounded-md py-2"
                    :class="locked ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'"
                >
                    <input
                        v-model="choice"
                        type="radio"
                        name="messaging-who-can-write"
                        :value="option"
                        :disabled="locked || processing"
                        :aria-describedby="`messaging-who-${option}-hint`"
                        class="peer sr-only"
                    />
                    <span
                        class="mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full border-2 bg-surface transition-all duration-150 peer-focus-visible:ring-2 peer-focus-visible:ring-primary-500 peer-focus-visible:ring-offset-2 peer-focus-visible:ring-offset-surface"
                        :class="
                            choice === option
                                ? 'border-primary-600 dark:border-primary-500'
                                : 'border-neutral-300 group-hover:border-primary-400 dark:border-neutral-600 dark:group-hover:border-primary-500'
                        "
                        aria-hidden="true"
                    >
                        <span
                            class="h-2.5 w-2.5 rounded-full bg-primary-600 transition-all duration-150 dark:bg-primary-500"
                            :class="
                                choice === option ? 'scale-100 opacity-100' : 'scale-0 opacity-0'
                            "
                        />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-base-primary">
                            {{ t(`messaging.settings.who.${option}`) }}
                        </span>
                        <span
                            :id="`messaging-who-${option}-hint`"
                            class="block text-sm text-base-secondary"
                        >
                            {{ t(`messaging.settings.who.${option}Hint`) }}
                        </span>
                    </span>
                </label>
            </fieldset>

            <p v-if="error" role="alert" class="text-sm text-error">{{ error }}</p>

            <div class="flex flex-wrap items-center gap-3 border-t border-default pt-4">
                <BaseButton
                    type="submit"
                    :loading="processing"
                    :disabled="!hasChanges || locked"
                    data-testid="messaging-who-save"
                >
                    {{ t('messaging.settings.save') }}
                </BaseButton>
                <p v-if="hasChanges && !processing" class="text-sm text-base-secondary">
                    {{ t('messaging.settings.unsaved') }}
                </p>
            </div>
        </form>
    </BaseCard>
</template>
