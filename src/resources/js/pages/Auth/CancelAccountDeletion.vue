<script setup lang="ts">
import { Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { computed, ref, watchEffect } from 'vue';
import { useI18n } from 'vue-i18n';
import AuthLayout from '@/layouts/AuthLayout.vue';
import BaseButton from '@/components/ui/BaseButton.vue';
import { useAuth } from '@/composables/useAuth';
import { useRoutes } from '@/composables/useRoutes';
import type { AuthLayoutProps } from '@/types/layouts';
import { VENUE_TIMEZONE } from '@/utils/datetime';

interface Props {
    /** The account was just brought back. */
    cancelled: boolean;
    /** Until when it can be cancelled (ISO); null when the link no longer works. */
    dueAt: string | null;
    /** Signed address of this page: POST brings the account back. */
    actionUrl: string | null;
}

const props = defineProps<Props>();

defineOptions({ layout: AuthLayout });

const { t, locale } = useI18n();
const { isAuthenticated } = useAuth();
const routes = useRoutes();
const page = usePage();
const processing = ref(false);

type State = 'done' | 'confirm' | 'impersonating' | 'unavailable';

const state = computed<State>(() => {
    if (props.cancelled) {
        return 'done';
    }

    if (props.actionUrl === null) {
        return 'unavailable';
    }

    // The server refuses it then, in either mode: say why instead of a button that does nothing
    return (page.props.impersonation ?? null) === null ? 'confirm' : 'impersonating';
});

const deadline = computed(() =>
    props.dueAt === null
        ? ''
        : new Intl.DateTimeFormat(locale.value, {
              dateStyle: 'long',
              timeStyle: 'short',
              timeZone: VENUE_TIMEZONE,
          }).format(new Date(props.dueAt))
);

// Confirming comes back to this same page, which Inertia reuses: the title follows the state
watchEffect(() => {
    setLayoutProps<AuthLayoutProps>({
        title: t(`auth.cancelDeletion.title.${state.value}`),
        showBackLink: false,
    });
});

function cancelDeletion(): void {
    if (props.actionUrl === null) {
        return;
    }

    processing.value = true;
    router.post(
        props.actionUrl,
        {},
        {
            onFinish: () => {
                processing.value = false;
            },
        }
    );
}
</script>

<template>
    <div class="space-y-6">
        <p
            class="text-sm text-base-primary"
            :role="state === 'done' ? 'status' : undefined"
            data-testid="cancel-deletion-text"
        >
            {{ t(`auth.cancelDeletion.text.${state}`, { date: deadline }) }}
        </p>

        <BaseButton
            v-if="state === 'confirm'"
            variant="primary"
            class="w-full"
            :disabled="processing"
            @click="cancelDeletion"
        >
            {{ processing ? t('common.loading') : t('auth.cancelDeletion.submit') }}
        </BaseButton>

        <p v-else class="text-center text-sm">
            <Link
                :href="isAuthenticated ? routes.home : routes.auth.login"
                class="font-medium text-primary hover:opacity-80"
            >
                {{
                    isAuthenticated
                        ? t('auth.cancelDeletion.home')
                        : t('auth.cancelDeletion.signIn')
                }}
            </Link>
        </p>
    </div>
</template>
