<script setup lang="ts">
import {
    computed,
    nextTick,
    onErrorCaptured,
    onMounted,
    onUnmounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { reportError as reportUsageError } from '@/utils/analytics/tracker';
import { useI18n } from 'vue-i18n';
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue';
import MessageComposer from '@/components/messaging/MessageComposer.vue';
import ReportMessageDialog from '@/components/messaging/ReportMessageDialog.vue';
import ThreadEntry from '@/components/messaging/ThreadEntry.vue';
import { isContextHandle, useConversationThread } from '@/composables/useConversationThread';
import { useNotifications } from '@/composables/useNotifications';
import type { ConversationHandle, MessageReportReason, ThreadHandle } from '@/types/messaging';

/**
 * A private conversation (core#902): its entries oldest first, «Ver mensajes anteriores», a «⋯»
 * on one's own messages to delete them, and the composer (or why the person cannot write).
 * Whatever shows is marked read once the last entry is seen. It talks only to the JSON endpoints
 * of `/mensajes/{id}`.
 *
 * Public API (core#905): a module page passes the `ConversationHandle` the server gives
 * (`ConversationViewInterface::forContext()`); the thread loads its entries, and the first message
 * opens the conversation. If anything inside it fails it is not drawn, and the console says why.
 */
interface Props {
    handle: ThreadHandle | ConversationHandle;
    /** Signature for messages of others whose author the server leaves out. */
    labelForOther?: string | undefined;
    /** A smaller thread, for a module's page. */
    compact?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
    labelForOther: undefined,
    compact: false,
});

const { t } = useI18n();
const notifications = useNotifications();
const thread = useConversationThread(() => props.handle);
const { entries, hasOlder, loadingOlder, olderFailed, loadFailed, remaining, lastShownNumber } =
    thread;
const failed = ref(false);
/** How a module's thread signs the viewer's messages (their name or the party's label) */
const signature = computed(() => (isContextHandle(props.handle) ? props.handle.signature : null));
/** The module's limit reached since the page was drawn: no more writing */
const canWrite = computed(() => props.handle.canWrite && remaining.value !== 0);

// Like SiteBlock.vue: a broken thread never takes the module's page with it
onErrorCaptured((captured, _instance, info) => {
    // Dropping the component stops Vue from reaching the app's handler: report it here (core#954)
    reportUsageError(captured);

    failed.value = true;
    console.error('[ConversationThread] The conversation could not be drawn.', info, captured);

    return false;
});

const body = ref('');
const sending = ref(false);
const sendError = ref<string | null>(null);
const deleting = ref<string | null>(null);
const confirmingDelete = ref<string | null>(null);
const reporting = ref<string | null>(null);
const reportSending = ref(false);
const reportError = ref<string | null>(null);
const reportOpen = computed({
    get: () => reporting.value !== null,
    set: (open: boolean) => {
        if (!open) {
            reporting.value = null;
        }
    },
});

function startReport(entryId: string): void {
    reportError.value = null;
    reporting.value = entryId;
}

async function sendReport(reason: MessageReportReason, note: string): Promise<void> {
    const id = reporting.value;
    if (id === null || reportSending.value) {
        return;
    }
    reportSending.value = true;
    const outcome = await thread.report(id, reason, note);
    reportSending.value = false;
    if (outcome.reported) {
        reporting.value = null;
        liveMessage.value = t('messaging.report.sent');
        notifications.success(t('messaging.report.sent'));

        return;
    }
    reportError.value = outcome.message ?? t('messaging.report.failed');
}
const liveMessage = ref('');
const scroller = useTemplateRef<HTMLElement>('scroller');
const list = useTemplateRef<HTMLElement>('list');
const composer = useTemplateRef<InstanceType<typeof MessageComposer>>('composer');

const confirmOpen = computed({
    get: () => confirmingDelete.value !== null,
    set: (open: boolean) => {
        if (!open) {
            confirmingDelete.value = null;
        }
    },
});

function scrollToEnd(): void {
    const element = scroller.value;
    if (element) {
        element.scrollTop = element.scrollHeight;
    }
}

async function loadOlder(): Promise<void> {
    const element = scroller.value;
    const fromBottom = element ? element.scrollHeight - element.scrollTop : 0;
    if (!(await thread.loadOlder())) {
        return;
    }
    await nextTick();
    // The entries the person was reading stay where they were
    if (element) {
        element.scrollTop = element.scrollHeight - fromBottom;
    }
}

async function send(text: string): Promise<void> {
    sending.value = true;
    sendError.value = null;
    const outcome = await thread.send(text);
    sending.value = false;
    if (outcome.sent) {
        body.value = '';
        liveMessage.value = t('messaging.thread.sent');
        await nextTick();
        scrollToEnd();
        composer.value?.focus();

        return;
    }
    sendError.value =
        outcome.reason === 'invalid'
            ? (outcome.message ?? t('messaging.thread.failed'))
            : outcome.reason === 'too_fast'
              ? t('messaging.thread.tooFast')
              : t('messaging.thread.failed');
}

async function confirmDelete(): Promise<void> {
    const id = confirmingDelete.value;
    if (id === null) {
        return;
    }
    confirmingDelete.value = null;
    deleting.value = id;
    const done = await thread.remove(id);
    deleting.value = null;
    liveMessage.value = done
        ? t('messaging.thread.deletedLive')
        : t('messaging.thread.deleteFailed');
    await nextTick();
    // The «⋯» is gone with the text: the focus goes to the message itself
    list.value?.querySelector<HTMLElement>(`[data-entry-id="${CSS.escape(id)}"] article`)?.focus();
}

// Marking read: once the last entry shows, everything up to it was seen
let observer: IntersectionObserver | null = null;

function observeLast(): void {
    observer?.disconnect();
    const last = list.value?.lastElementChild;
    if (observer && last) {
        observer.observe(last);
    }
}

onMounted(() => {
    scrollToEnd();
    if (typeof IntersectionObserver !== 'undefined') {
        observer = new IntersectionObserver((records) => {
            if (records.some((record) => record.isIntersecting)) {
                void thread.markRead(lastShownNumber.value);
            }
        });
        observeLast();
    }
});

watch(
    () => entries.value.length,
    () => void nextTick(observeLast)
);

// What others wrote arrives by itself (core#907): the thread follows it when the person was at
// the end, and screen readers hear of it. Runs before the DOM grows, so «at the end» is as it was
function nearEnd(): boolean {
    const element = scroller.value;

    return element === null || element.scrollHeight - element.scrollTop - element.clientHeight < 80;
}

watch(lastShownNumber, (now, before) => {
    if (before === 0 || now <= before) {
        return;
    }
    const fromOthers = entries.value.some(
        (entry) => entry.number > before && !entry.mine && entry.kind === 'message'
    );
    if (!fromOthers) {
        return;
    }
    liveMessage.value = t('messaging.thread.newMessages');
    if (nearEnd()) {
        void nextTick(scrollToEnd);
    }
});

watch(
    () => props.handle,
    () => {
        sendError.value = null;
        void nextTick(scrollToEnd);
    }
);

onUnmounted(() => observer?.disconnect());
</script>

<template>
    <section
        v-if="!failed"
        class="flex flex-col overflow-hidden rounded-lg border border-default bg-page"
        :aria-label="t('messaging.thread.label')"
        data-testid="conversation-thread"
    >
        <div
            ref="scroller"
            class="overflow-y-auto"
            :class="compact ? 'max-h-96 px-3 py-3' : 'max-h-[min(65vh,48rem)] px-3 py-4 sm:px-5'"
        >
            <div v-if="hasOlder" class="mb-4 flex flex-col items-center gap-1">
                <button
                    type="button"
                    class="rounded-md px-3 py-1.5 text-sm font-medium text-primary hover:bg-muted focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:opacity-50"
                    :disabled="loadingOlder"
                    data-testid="thread-older"
                    @click="loadOlder"
                >
                    {{ t('messaging.thread.older') }}
                </button>
                <p v-if="olderFailed" role="alert" class="text-xs text-red-700 dark:text-red-400">
                    {{ t('messaging.thread.olderFailed') }}
                </p>
            </div>

            <p
                v-if="loadFailed"
                role="alert"
                class="py-6 text-center text-sm text-red-700 dark:text-red-400"
                data-testid="thread-load-failed"
            >
                {{ t('messaging.thread.loadFailed') }}
            </p>

            <ol v-if="entries.length > 0" ref="list" class="space-y-4">
                <li v-for="entry in entries" :key="entry.id" :data-entry-id="entry.id">
                    <ThreadEntry
                        :entry="entry"
                        :label-for-other="labelForOther"
                        :compact="compact"
                        :busy="deleting === entry.id"
                        @delete="confirmingDelete = entry.id"
                        @report="startReport(entry.id)"
                    />
                </li>
            </ol>
            <p
                v-else-if="!loadFailed && !loadingOlder"
                class="py-6 text-center text-sm text-base-secondary"
                data-testid="thread-empty"
            >
                {{ t('messaging.thread.empty') }}
            </p>
        </div>

        <span class="sr-only" role="status" aria-live="polite">{{ liveMessage }}</span>

        <div class="border-t border-default bg-surface" :class="compact ? 'p-3' : 'p-3 sm:p-4'">
            <p
                v-if="canWrite && (signature !== null || remaining !== null)"
                class="mb-2 flex flex-wrap gap-x-3 gap-y-1 text-xs text-base-muted"
                data-testid="thread-signs-as"
            >
                <span v-if="signature !== null">{{
                    t('messaging.thread.signsAs', { name: signature })
                }}</span>
                <span v-if="remaining !== null">{{
                    t('messaging.thread.remaining', remaining)
                }}</span>
            </p>
            <MessageComposer
                v-if="canWrite"
                ref="composer"
                v-model="body"
                :max-length="handle.maxLength"
                :sending="sending"
                :error="sendError"
                :compact="compact"
                @send="send"
            />
            <p v-else class="text-sm text-base-secondary" data-testid="thread-refusal">
                {{ handle.refusal ?? t('messaging.thread.cannotWrite') }}
            </p>
        </div>

        <ReportMessageDialog
            v-model="reportOpen"
            :sending="reportSending"
            :error="reportError"
            @report="sendReport"
        />

        <ConfirmDialog
            v-model="confirmOpen"
            :title="t('messaging.thread.deleteTitle')"
            :message="t('messaging.thread.deleteMessage')"
            :confirm-label="t('messaging.thread.deleteConfirm')"
            :cancel-label="t('messaging.thread.cancel')"
            confirm-variant="danger"
            @confirm="confirmDelete"
        />
    </section>
</template>
