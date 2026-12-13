import { computed, readonly, ref, watch } from 'vue';
import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import { refreshMessagesCounter } from '@/composables/useMessagesCounter';
import { useRoutes } from '@/composables/useRoutes';
import { messagingRequest } from '@/utils/messagingApi';
import type {
    ConversationHandle,
    MessageEntry,
    MessageReportReason,
    ThreadEntriesPage,
    ThreadHandle,
} from '@/types/messaging';

/** Why a message was not sent: a refusal or invalid text (with the server's words), too fast, or anything else. */
export type SendOutcome =
    | { sent: true; entry: MessageEntry }
    | { sent: false; reason: 'invalid'; message: string | null }
    | { sent: false; reason: 'too_fast' | 'failed' };

export interface UseConversationThreadReturn {
    entries: Readonly<Ref<DeepReadonly<MessageEntry[]>>>;
    hasOlder: Readonly<Ref<boolean>>;
    loadingOlder: Readonly<Ref<boolean>>;
    olderFailed: Readonly<Ref<boolean>>;
    /** A module's thread whose entries could not be loaded (core#905). */
    loadFailed: Readonly<Ref<boolean>>;
    /** Messages left before the module's limit; null for no limit. */
    remaining: Readonly<Ref<number | null>>;
    /** Highest number shown. */
    lastShownNumber: ComputedRef<number>;
    loadOlder: () => Promise<boolean>;
    send: (body: string) => Promise<SendOutcome>;
    remove: (entryId: string) => Promise<boolean>;
    /** Reports somebody else's message (core#906); the server's words when it refuses. */
    report: (
        entryId: string,
        reason: MessageReportReason,
        note: string
    ) => Promise<{ reported: true } | { reported: false; message: string | null }>;
    /** The entries up to `through` were seen: tells the server once the number grew. */
    markRead: (through: number) => Promise<void>;
}

function isEntry(value: unknown): value is MessageEntry {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    return (
        'id' in value &&
        typeof value.id === 'string' &&
        'number' in value &&
        typeof value.number === 'number' &&
        'kind' in value &&
        typeof value.kind === 'string' &&
        'lines' in value &&
        Array.isArray(value.lines)
    );
}

function isEntriesPage(value: unknown): value is ThreadEntriesPage {
    return (
        typeof value === 'object' &&
        value !== null &&
        'entries' in value &&
        Array.isArray(value.entries) &&
        value.entries.every(isEntry) &&
        'hasOlder' in value &&
        typeof value.hasOlder === 'boolean'
    );
}

/** A module's handle carries no entries: the thread loads them (core#905). */
export function isContextHandle(
    handle: ThreadHandle | ConversationHandle
): handle is ConversationHandle {
    return !('entries' in handle);
}

function conversationIdOf(value: unknown): string | null {
    return typeof value === 'object' &&
        value !== null &&
        'conversationId' in value &&
        typeof value.conversationId === 'string'
        ? value.conversationId
        : null;
}

function entryOf(value: unknown): MessageEntry | null {
    if (typeof value === 'object' && value !== null && 'entry' in value && isEntry(value.entry)) {
        return value.entry;
    }

    return null;
}

/** Entries others wrote since the page last showed, sent back with one's reply. */
function sinceOf(value: unknown): MessageEntry[] {
    if (
        typeof value === 'object' &&
        value !== null &&
        'entries' in value &&
        Array.isArray(value.entries)
    ) {
        return value.entries.filter(isEntry);
    }

    return [];
}

/**
 * The state of one conversation's thread (core#902) and its JSON requests: older entries, sending,
 * deleting one's own message and marking read. It talks only to the `/mensajes/{id}/…` endpoints,
 * so the thread works the same on the core's page and embedded in a module's (core#905).
 */
export function useConversationThread(
    handle: () => ThreadHandle | ConversationHandle
): UseConversationThreadReturn {
    const routes = useRoutes();
    const entries = ref<MessageEntry[]>([]);
    const hasOlder = ref(false);
    const loadingOlder = ref(false);
    const olderFailed = ref(false);
    const loadFailed = ref(false);
    const remaining = ref<number | null>(null);
    // The conversation, once there is one: a module's thread gets it with its first message
    const currentId = ref<string | null>(null);
    // What the server already counts as read: opening the page read everything it brought
    let markedThrough = 0;

    async function loadLatest(id: string): Promise<void> {
        loadingOlder.value = true;
        loadFailed.value = false;
        const answer = await messagingRequest<unknown>(routes.messages.entries(id));
        // Another conversation took its place meanwhile: this answer is not its
        if (currentId.value !== id) {
            return;
        }
        loadingOlder.value = false;
        if (!answer.ok || !isEntriesPage(answer.data)) {
            loadFailed.value = true;

            return;
        }
        entries.value = [...answer.data.entries];
        hasOlder.value = answer.data.hasOlder;
    }

    watch(
        handle,
        (current, before) => {
            olderFailed.value = false;
            if (isContextHandle(current)) {
                remaining.value = current.remaining;
                const same =
                    before !== undefined &&
                    isContextHandle(before) &&
                    before.contextType === current.contextType &&
                    before.contextId === current.contextId;
                if (same && currentId.value !== null) {
                    return;
                }
                entries.value = [];
                hasOlder.value = false;
                loadingOlder.value = false;
                loadFailed.value = false;
                // Nothing of it is read until it shows
                markedThrough = 0;
                currentId.value = current.conversationId;
                if (current.conversationId !== null) {
                    void loadLatest(current.conversationId);
                }

                return;
            }
            remaining.value = null;
            entries.value = [...current.entries];
            hasOlder.value = current.hasOlder;
            markedThrough =
                currentId.value === current.conversationId
                    ? Math.max(markedThrough, current.lastNumber)
                    : current.lastNumber;
            currentId.value = current.conversationId;
        },
        { immediate: true }
    );

    const conversationId = (): string | null => currentId.value;

    const lastShownNumber = computed(() =>
        entries.value.reduce((highest, entry) => Math.max(highest, entry.number), 0)
    );

    async function loadOlder(): Promise<boolean> {
        const first = entries.value[0];
        const id = conversationId();
        if (loadingOlder.value || first === undefined || id === null) {
            return false;
        }
        loadingOlder.value = true;
        olderFailed.value = false;
        const answer = await messagingRequest<unknown>(
            routes.messages.entriesBefore(id, first.number)
        );
        loadingOlder.value = false;
        if (currentId.value !== id) {
            return false;
        }
        if (!answer.ok || !isEntriesPage(answer.data)) {
            olderFailed.value = true;

            return false;
        }
        const known = new Set(entries.value.map((entry) => entry.id));
        const older = answer.data.entries.filter((entry) => !known.has(entry.id));
        entries.value = [...older, ...entries.value];
        hasOlder.value = answer.data.hasOlder;

        return true;
    }

    async function send(body: string): Promise<SendOutcome> {
        const id = conversationId();
        const current = handle();
        const url =
            id === null && isContextHandle(current)
                ? routes.messages.contextPost(current.contextType, current.contextId)
                : routes.messages.post(id ?? '');
        const answer = await messagingRequest<unknown>(url, 'POST', {
            body,
            // What others wrote after this comes back with the reply, so it is never skipped
            despues: lastShownNumber.value,
        });
        const entry = entryOf(answer.data);
        if (answer.ok && entry !== null) {
            // The first message of a module's thread opened its conversation
            currentId.value = currentId.value ?? conversationIdOf(answer.data);
            if (remaining.value !== null) {
                remaining.value = Math.max(0, remaining.value - 1);
            }
            const arrived = [...sinceOf(answer.data), entry];
            const known = new Set(entries.value.map((shown) => shown.id));
            const added = arrived.filter((shown) => {
                if (known.has(shown.id)) {
                    return false;
                }
                known.add(shown.id);

                return true;
            });
            entries.value = [...entries.value, ...added].sort((a, b) => a.number - b.number);
            // One's own message is never unread; what others wrote meanwhile is marked once seen
            if (added.every((shown) => shown.mine || shown.kind !== 'message')) {
                markedThrough = Math.max(markedThrough, entry.number);
            }

            return { sent: true, entry };
        }
        if (answer.status === 422) {
            return { sent: false, reason: 'invalid', message: answer.errorFor('body') };
        }

        return { sent: false, reason: answer.status === 429 ? 'too_fast' : 'failed' };
    }

    async function remove(entryId: string): Promise<boolean> {
        const answer = await messagingRequest<unknown>(
            routes.messages.deleteEntry(entryId),
            'DELETE'
        );
        if (!answer.ok) {
            return false;
        }
        const updated = entryOf(answer.data);
        entries.value = entries.value.map((entry) =>
            entry.id !== entryId
                ? entry
                : (updated ?? { ...entry, state: 'deleted', lines: [], canDelete: false })
        );

        return true;
    }

    async function report(
        entryId: string,
        reason: MessageReportReason,
        note: string
    ): Promise<{ reported: true } | { reported: false; message: string | null }> {
        const answer = await messagingRequest<unknown>(
            routes.messages.reportEntry(entryId),
            'POST',
            {
                reason,
                note: note === '' ? null : note,
            }
        );
        if (answer.ok) {
            entries.value = entries.value.map((entry) =>
                entry.id === entryId ? { ...entry, canReport: false } : entry
            );

            return { reported: true };
        }

        return {
            reported: false,
            message:
                answer.status === 422
                    ? (answer.errorFor('reason') ?? answer.errorFor('note'))
                    : null,
        };
    }

    async function markRead(through: number): Promise<void> {
        if (through <= markedThrough) {
            return;
        }
        const id = conversationId();
        if (id === null) {
            return;
        }
        const previous = markedThrough;
        // Only one's own messages since the last mark: nothing to read
        const news = entries.value.filter(
            (entry) => entry.number > previous && entry.number <= through
        );
        markedThrough = through;
        if (news.every((entry) => entry.mine)) {
            return;
        }
        const answer = await messagingRequest<unknown>(routes.messages.read(id), 'POST', {
            through,
        });
        if (!answer.ok) {
            // Asked again the next time something shows
            markedThrough = Math.min(markedThrough, previous);

            return;
        }
        void refreshMessagesCounter(routes.messages.count);
    }

    return {
        entries: readonly(entries) as Readonly<Ref<DeepReadonly<MessageEntry[]>>>,
        hasOlder: readonly(hasOlder),
        loadingOlder: readonly(loadingOlder),
        olderFailed: readonly(olderFailed),
        loadFailed: readonly(loadFailed),
        remaining: readonly(remaining),
        lastShownNumber,
        loadOlder,
        send,
        remove,
        report,
        markRead,
    };
}
