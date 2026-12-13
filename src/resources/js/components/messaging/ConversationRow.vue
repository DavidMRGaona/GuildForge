<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useNow } from '@/composables/useNow';
import { formatAbsoluteTime, formatRelativeTime } from '@/utils/relativeTime';
import { peopleNames } from '@/utils/messagingNames';
import type { ConversationSummary } from '@/types/messaging';

/**
 * One conversation of «Mensajes»: its title or the names of the others («Ana, Luis y 2 más»), a
 * line of the last message, how long ago and whether something is unread. The whole row opens it.
 */
interface Props {
    conversation: ConversationSummary;
}

const props = defineProps<Props>();

const { t, locale } = useI18n();
const now = useNow();

const names = computed(() =>
    peopleNames(props.conversation.people, props.conversation.morePeople, locale.value, t)
);
const heading = computed(() => props.conversation.title ?? names.value);
const preview = computed(() => {
    const { previewState, preview: text, previewMine } = props.conversation;
    if (previewState === 'deleted') {
        return t('messaging.index.previewDeleted');
    }
    if (previewState === 'hidden') {
        return t('messaging.index.previewHidden');
    }
    if (previewState === 'none' || text === null) {
        return t('messaging.index.previewNone');
    }

    return previewMine ? t('messaging.index.previewMine', { text }) : text;
});
const muted = computed(
    () => props.conversation.previewState !== 'shown' || props.conversation.preview === null
);
const when = computed(() =>
    formatRelativeTime(props.conversation.lastActivityAt, locale.value, now.value)
);
const fullDate = computed(() =>
    formatAbsoluteTime(props.conversation.lastActivityAt, locale.value)
);
</script>

<template>
    <Link
        :href="conversation.url"
        class="flex items-start gap-3 px-4 py-3 hover:bg-muted focus:outline-none focus-visible:bg-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary-500"
        data-testid="messaging-row"
    >
        <span class="mt-2 flex size-2.5 shrink-0" aria-hidden="true">
            <span
                v-if="conversation.unread"
                class="size-2.5 rounded-full bg-primary-600 dark:bg-primary-500"
            />
        </span>
        <span class="min-w-0 flex-1">
            <span class="flex items-baseline justify-between gap-3">
                <span
                    class="truncate text-sm text-base-primary"
                    :class="conversation.unread ? 'font-semibold' : 'font-medium'"
                    >{{ heading }}</span
                >
                <time
                    v-if="conversation.lastActivityAt"
                    :datetime="conversation.lastActivityAt"
                    :title="fullDate"
                    class="shrink-0 text-xs text-base-muted"
                    >{{ when }}</time
                >
            </span>
            <span v-if="conversation.title" class="block truncate text-xs text-base-secondary"
                ><span
                    v-if="conversation.contextLabel"
                    class="font-medium"
                    data-testid="messaging-row-context"
                    >{{ conversation.contextLabel }} · </span
                >{{ names }}</span
            >
            <span
                class="mt-0.5 block truncate text-sm"
                :class="[
                    muted ? 'italic text-base-muted' : 'text-base-secondary',
                    conversation.unread ? 'text-base-primary' : '',
                ]"
                data-testid="messaging-preview"
                >{{ preview }}</span
            >
            <span v-if="conversation.unread" class="sr-only">{{
                t('messaging.index.unread')
            }}</span>
        </span>
    </Link>
</template>
