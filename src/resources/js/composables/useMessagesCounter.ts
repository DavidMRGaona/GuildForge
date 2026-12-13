import { computed, effectScope, readonly, ref, watch } from 'vue';
import type { ComputedRef, EffectScope, Ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useRealtimeChannel } from '@/composables/useRealtimeChannel';
import { useRoutes } from '@/composables/useRoutes';
import type { MessagingSharedProps } from '@/types/messaging';

interface SharedProps {
    messaging?: MessagingSharedProps | null;
}

/** How often the envelope asks for the counter while the tab is visible (with the bell's rhythm). */
export const MESSAGES_POLL_INTERVAL_MS = 60_000;

/** How often it asks while the tab is hidden: rarely, as the bell does (core#672). */
export const MESSAGES_HIDDEN_POLL_INTERVAL_MS = 5 * 60_000;

/** What the account's inbox channel says when something changed in its conversations (core#907). */
export const INBOX_CHANGED_EVENT = 'inbox.changed';

export interface UseMessagesCounterReturn {
    /** Conversations with messages of others the person has not read. */
    unread: Readonly<Ref<number>>;
    /** Ask for the counter again. */
    refresh: () => Promise<void>;
    /**
     * Start asking every minute (every few while the tab is hidden) and on return to the tab, or
     * only when the inbox channel says so while real time is live (core#907); stops when the last
     * user stops. Nothing is asked while the page hides the envelope.
     */
    startPolling: () => () => void;
}

// One state for the whole page: the envelope of the desktop bar and the one of the narrow header
// share it, and only one timer asks the server
const unread = ref(0);
let pollers = 0;
let timer: ReturnType<typeof setInterval> | null = null;
let lastAskedAt = 0;
let visibilityListener: (() => void) | null = null;
// Whether the current page shows the envelope: a null prop never polls
let enabled = false;
// Real time (core#907): while live, the channel says when to ask and the timer rests
let realtimeScope: EffectScope | null = null;
let live = false;
// One request at a time, so an older answer never overwrites a newer one: a signal meanwhile asks
// once more when it ends
let inFlight: Promise<void> | null = null;
let askAgain = false;

function readNumber(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0
        ? Math.floor(value)
        : null;
}

function isHidden(): boolean {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

async function ask(
    url: string,
    { evenHidden = false }: { evenHidden?: boolean } = {}
): Promise<void> {
    if (!enabled || (isHidden() && !evenHidden)) {
        return;
    }
    if (inFlight !== null) {
        askAgain = true;

        return inFlight;
    }

    inFlight = fetchCount(url);
    try {
        await inFlight;
    } finally {
        inFlight = null;
    }
    if (askAgain) {
        askAgain = false;
        await ask(url, { evenHidden: true });
    }
}

async function fetchCount(url: string): Promise<void> {
    lastAskedAt = Date.now();

    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (!response.ok) {
            return;
        }
        const body = (await response.json()) as Record<string, unknown>;
        const count = readNumber(body.unread);
        if (count !== null && enabled) {
            unread.value = count;
        }
    } catch {
        // Offline, signed out in another tab or rate limited: keep the last count
    }
}

/**
 * Whether the page shows the envelope (core#902): the server sends `messaging` only to a signed-in
 * person who may use private messages now (never while the email must be verified or while
 * impersonating) and null otherwise.
 */
export function useMessagesEnvelopeVisible(): ComputedRef<boolean> {
    const page = usePage();

    return computed(() => {
        const props = page.props as SharedProps | undefined;

        return props?.messaging != null;
    });
}

/**
 * The counter of the header's envelope (core#902): seeded from the shared prop of every page and
 * asked again every minute while the tab is visible, as the bell does; with real time live, when
 * the account's inbox channel says something changed (core#907).
 */
export function useMessagesCounter(): UseMessagesCounterReturn {
    const routes = useRoutes();
    const page = usePage();

    // Each visit brings a fresh count (every envelope watches: they write the same value)
    watch(
        () => (page.props as SharedProps | undefined)?.messaging ?? null,
        (shared) => {
            enabled = shared !== null;
            const count = readNumber(shared?.unread);
            unread.value = count ?? 0;
        },
        { immediate: true }
    );

    const refresh = (): Promise<void> => ask(routes.messages.count);

    function listenInRealTime(): void {
        realtimeScope = effectScope(true);
        realtimeScope.run(() => {
            const { status } = useRealtimeChannel(
                () => (page.props as SharedProps | undefined)?.messaging?.channel ?? null,
                {
                    [INBOX_CHANGED_EVENT]: () =>
                        void ask(routes.messages.count, { evenHidden: true }),
                }
            );
            watch(status, (now, before) => {
                live = now === 'live';
                // Live at last (the first time, or back after a drop through «connecting» or
                // «offline»): something may have changed before the channel listened
                if (live && before !== 'live') {
                    void refresh();
                }
            });
        });
    }

    function startPolling(): () => void {
        pollers++;
        if (pollers === 1) {
            listenInRealTime();
            timer = setInterval(() => {
                if (live) {
                    return;
                }
                if (!isHidden()) {
                    void refresh();
                } else if (Date.now() - lastAskedAt >= MESSAGES_HIDDEN_POLL_INTERVAL_MS) {
                    void ask(routes.messages.count, { evenHidden: true });
                }
            }, MESSAGES_POLL_INTERVAL_MS);
            visibilityListener = (): void => {
                if (document.visibilityState === 'visible') {
                    void refresh();
                }
            };
            document.addEventListener('visibilitychange', visibilityListener);
        }

        let stopped = false;

        return () => {
            if (stopped) {
                return;
            }
            stopped = true;
            pollers = Math.max(0, pollers - 1);
            if (pollers === 0) {
                stopTimers();
            }
        };
    }

    return {
        unread: readonly(unread),
        refresh,
        startPolling,
    };
}

function stopTimers(): void {
    if (timer !== null) {
        clearInterval(timer);
        timer = null;
    }
    realtimeScope?.stop();
    realtimeScope = null;
    live = false;
    if (visibilityListener !== null) {
        document.removeEventListener('visibilitychange', visibilityListener);
        visibilityListener = null;
    }
}

/**
 * Ask for the counter now (a thread marked something read): the envelope follows at once instead
 * of at the next minute. Does nothing while the page hides the envelope.
 */
export function refreshMessagesCounter(url: string): Promise<void> {
    return ask(url, { evenHidden: true });
}

/** Only for tests: forget the shared state between them. */
export function resetMessagesCounterState(): void {
    unread.value = 0;
    pollers = 0;
    stopTimers();
    lastAskedAt = 0;
    enabled = false;
    inFlight = null;
    askAgain = false;
}
