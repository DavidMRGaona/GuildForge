<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import { useNotifications } from '@/composables/useNotifications';
import { useRoutes } from '@/composables/useRoutes';

/**
 * «Bloquear a …» in a conversation between two (core#903): asks first, saying what a block does,
 * then blocks the other person with Inertia. The page comes back without the option; nobody else
 * is told.
 */
interface Props {
    conversationId: string;
    /** Public name of the person to block. */
    name: string;
}

const props = defineProps<Props>();
const open = defineModel<boolean>({ required: true });
const busy = defineModel<boolean>('busy', { default: false });

const { t } = useI18n();
const routes = useRoutes();
const notifications = useNotifications();

function fail(): false {
    notifications.error(t('messaging.show.error'));

    // Told with a notice instead of Inertia's error dialog
    return false;
}

function block(): void {
    if (busy.value) {
        return;
    }
    const name = props.name;

    router.post(
        routes.messages.block(props.conversationId),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                busy.value = true;
            },
            onSuccess: () => notifications.success(t('messaging.show.blocked', { name })),
            onError: (errors) => {
                notifications.error(errors.conversation ?? t('messaging.show.error'));
            },
            onHttpException: fail,
            onNetworkError: fail,
            onFinish: () => {
                busy.value = false;
            },
        }
    );
}
</script>

<template>
    <ConfirmDialog
        v-model="open"
        :title="t('messaging.show.blockTitle', { name })"
        :message="t('messaging.show.blockMessage')"
        :confirm-label="t('messaging.show.blockConfirm')"
        :cancel-label="t('messaging.show.cancel')"
        confirm-variant="danger"
        @confirm="block"
    />
</template>
