<script setup lang="ts">
import { computed } from 'vue';
import type { DeepReadonly } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { Flag, Trash2 } from '@lucide/vue';
import ActionsMenu from '@/components/messaging/ActionsMenu.vue';
import MessageLines from '@/components/messaging/MessageLines.vue';
import PersonAvatar from '@/components/messaging/PersonAvatar.vue';
import { useNow } from '@/composables/useNow';
import { formatAbsoluteTime, formatRelativeTime } from '@/utils/relativeTime';
import type { MessageEntry } from '@/types/messaging';

/**
 * One entry of a conversation: a message (avatar, signature, time and text; «Mensaje borrado» or
 * «Mensaje ocultado por la moderación» in its place), or a note when somebody joins or leaves.
 * The signature is «Tú» for one's own messages and the author's public name otherwise; a message a
 * party signs (core#905) shows the party's label, «Tú (como …)» to whoever wrote it, and «Escrito
 * por …» under it only for the other members of the party.
 */
interface Props {
    entry: DeepReadonly<MessageEntry>;
    /** Shown for a message of somebody else whose author the server leaves out. */
    labelForOther?: string | undefined;
    compact?: boolean;
    busy?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    labelForOther: undefined,
    compact: false,
    busy: false,
});

const emit = defineEmits<{
    delete: [];
    report: [];
}>();

const { t, locale } = useI18n();
const now = useNow();

const isNote = computed(() => props.entry.kind !== 'message');
const signature = computed(() => {
    if (props.entry.mine) {
        return props.entry.party
            ? t('messaging.thread.youAs', { party: props.entry.party })
            : t('messaging.you');
    }

    return props.entry.author?.name ?? props.labelForOther ?? t('messaging.thread.someone');
});
const writtenBy = computed(() =>
    props.entry.writtenBy
        ? t('messaging.thread.writtenBy', { name: props.entry.writtenBy.name })
        : null
);
const profileUrl = computed(() =>
    props.entry.mine ? null : (props.entry.author?.profileUrl ?? null)
);
const when = computed(() => formatRelativeTime(props.entry.createdAt, locale.value, now.value));
const fullDate = computed(() => formatAbsoluteTime(props.entry.createdAt, locale.value));
const note = computed(() => {
    const name = props.entry.subject?.name ?? t('messaging.thread.someone');
    if (props.entry.kind === 'added') {
        return t('messaging.thread.added', { name });
    }
    if (props.entry.kind === 'left') {
        return t('messaging.thread.left', { name });
    }

    return t('messaging.thread.closed');
});
type EntryMenuKey = 'delete' | 'report';
const menuItems = computed(() => {
    const items: { key: EntryMenuKey; label: string; icon: typeof Trash2; danger?: boolean }[] = [];
    if (props.entry.mine && props.entry.state === 'shown' && props.entry.canDelete) {
        items.push({
            key: 'delete',
            label: t('messaging.thread.delete'),
            icon: Trash2,
            danger: true,
        });
    }
    // Somebody else's message, to the moderation (core#906)
    if (props.entry.canReport === true) {
        items.push({ key: 'report', label: t('messaging.thread.report'), icon: Flag });
    }

    return items;
});

function onMenu(key: EntryMenuKey): void {
    if (key === 'delete') {
        emit('delete');
    } else {
        emit('report');
    }
}
</script>

<template>
    <div v-if="isNote" class="flex justify-center px-2 py-1" data-testid="thread-note">
        <p class="rounded-full bg-muted px-3 py-1 text-center text-xs text-base-secondary">
            {{ note }}
            <time
                v-if="entry.createdAt"
                :datetime="entry.createdAt"
                :title="fullDate"
                class="ml-1 text-base-muted"
            >
                · {{ when }}
            </time>
        </p>
    </div>

    <article
        v-else
        tabindex="-1"
        class="flex gap-2 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
        :class="[entry.mine ? 'flex-row-reverse' : '', compact ? 'sm:gap-2' : 'sm:gap-3']"
        :aria-label="signature"
        data-testid="thread-message"
    >
        <PersonAvatar v-if="!entry.mine" :person="entry.author" :size="compact ? 'sm' : 'md'" />
        <div
            class="min-w-0 max-w-[85%] sm:max-w-[75%]"
            :class="entry.mine ? 'items-end text-right' : ''"
        >
            <div class="flex items-center gap-2" :class="entry.mine ? 'justify-end' : ''">
                <Link
                    v-if="profileUrl"
                    :href="profileUrl"
                    class="truncate text-sm font-semibold text-base-primary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 rounded-sm"
                    data-testid="thread-signature"
                    >{{ signature }}</Link
                >
                <span
                    v-else
                    class="truncate text-sm font-semibold text-base-primary"
                    data-testid="thread-signature"
                    >{{ signature }}</span
                >
                <time
                    v-if="entry.createdAt"
                    :datetime="entry.createdAt"
                    :title="fullDate"
                    class="shrink-0 text-xs text-base-muted"
                    >{{ when }}</time
                >
                <ActionsMenu
                    v-if="menuItems.length > 0"
                    :label="t('messaging.thread.messageMenu')"
                    :items="menuItems"
                    :busy="busy"
                    test-id="thread-message-menu"
                    @select="onMenu"
                />
            </div>
            <p
                v-if="writtenBy"
                class="mt-0.5 text-xs text-base-muted"
                data-testid="thread-written-by"
            >
                {{ writtenBy }}
            </p>
            <div
                class="mt-1 inline-block rounded-2xl text-left"
                :class="[
                    compact ? 'px-3 py-1.5' : 'px-4 py-2',
                    entry.state !== 'shown'
                        ? 'border border-dashed border-default italic text-base-muted'
                        : entry.mine
                          ? 'bg-primary-light text-base-primary rounded-tr-sm'
                          : 'border border-default bg-surface text-base-primary rounded-tl-sm',
                ]"
            >
                <p v-if="entry.state === 'deleted'" class="text-sm" data-testid="thread-deleted">
                    {{ t('messaging.thread.deleted') }}
                </p>
                <template v-else-if="entry.state === 'hidden'">
                    <p class="text-sm" data-testid="thread-hidden">
                        {{ t('messaging.thread.hidden') }}
                    </p>
                    <!-- Only its author is told why (core#906) -->
                    <p
                        v-if="entry.hiddenReason"
                        class="mt-1 text-xs not-italic text-base-secondary"
                        data-testid="thread-hidden-reason"
                    >
                        {{ t('messaging.thread.hiddenReason', { reason: entry.hiddenReason }) }}
                    </p>
                </template>
                <MessageLines v-else :lines="entry.lines" />
            </div>
        </div>
    </article>
</template>
