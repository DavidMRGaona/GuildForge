<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Mail } from '@lucide/vue';
import { useMessagesCounter, useMessagesEnvelopeVisible } from '@/composables/useMessagesCounter';
import { useRoutes } from '@/composables/useRoutes';

/**
 * The envelope of the header (core#902), next to the bell: a link to «Mensajes» with the number
 * of conversations holding messages of others not read yet (up to «9+»). The header shows it only
 * while the page's `messaging` prop is not null. A rise of the number is announced to screen
 * readers, as the bell does.
 */
const { t } = useI18n();
const routes = useRoutes();
const counter = useMessagesCounter();
const { unread } = counter;
// Guarded here too, so it never shows (nor asks) on a page that hides it
const visible = useMessagesEnvelopeVisible();

const liveMessage = ref('');
const badge = computed(() => (unread.value > 9 ? '9+' : String(unread.value)));
const label = computed(() =>
    unread.value > 0
        ? t('messaging.envelopeWithUnread', { count: unread.value })
        : t('messaging.envelope')
);

// Only a rise is news: reading a conversation is the person's own doing
watch(unread, (count, previous) => {
    if (count > previous) {
        liveMessage.value = t('messaging.liveUnread', { count }, count);
    }
});

let stopPolling: (() => void) | null = null;

onMounted(() => {
    stopPolling = counter.startPolling();
});

onUnmounted(() => {
    stopPolling?.();
});
</script>

<template>
    <div v-if="visible" class="relative">
        <Link
            :href="routes.messages.index"
            :aria-label="label"
            :title="label"
            class="relative block p-2 rounded-md text-base-secondary hover:bg-muted hover:text-base-primary focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
            data-testid="messages-envelope"
        >
            <Mail class="h-5 w-5" aria-hidden="true" />
            <span
                v-if="unread > 0"
                class="absolute -right-0.5 -top-0.5 flex h-[1.125rem] min-w-[1.125rem] items-center justify-center rounded-full bg-primary-600 px-1 text-[0.6875rem] font-semibold leading-none text-white dark:bg-primary-500"
                aria-hidden="true"
                data-testid="messages-envelope-badge"
                >{{ badge }}</span
            >
        </Link>
        <span class="sr-only" role="status" aria-live="polite">{{ liveMessage }}</span>
    </div>
</template>
