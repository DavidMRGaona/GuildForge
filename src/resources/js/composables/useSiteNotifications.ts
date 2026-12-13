import { computed, effectScope, readonly, ref, watch } from 'vue';
import type { ComputedRef, DeepReadonly, EffectScope, Ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useRealtimeChannel } from '@/composables/useRealtimeChannel';
import { useRoutes } from '@/composables/useRoutes';
import { csrfHeaders } from '@/utils/csrf';
import type { SiteNotificationItem, SiteNotificationsSharedProps } from '@/types/siteNotifications';

interface SharedProps {
    siteNotifications?: SiteNotificationsSharedProps | null;
    auth?: { user?: { mustVerifyEmail?: boolean } | null } | null;
}

/** How often the bell asks for the counter while the tab is visible and real time is not live. */
export const POLL_INTERVAL_MS = 60_000;

/**
 * How often it asks while the tab is hidden (core#672): rarely, but enough for the tab title to
 * say that something arrived while the person is elsewhere.
 */
export const HIDDEN_POLL_INTERVAL_MS = 5 * 60_000;

/**
 * How long a counter question may take: questions go one at a time, so one that never answers
 * would otherwise hold back every later one.
 */
export const COUNT_TIMEOUT_MS = 15_000;

/** What the account's channel says when a notice is delivered (core#493): nothing but that. */
export const DELIVERED_EVENT = 'site-notification.delivered';

export interface UseSiteNotificationsReturn {
    /** Unread rows (a group counts once): «Marcar todo como leído» shows while there are some. */
    unread: Readonly<Ref<number>>;
    /**
     * The bell's number and the tab title's (core#800): unread rows that arrived after the person
     * last opened the bell or the «Avisos» page. Never more than `unread`.
     */
    unseen: Readonly<Ref<number>>;
    /** The latest notices, loaded when the list opens. */
    items: Readonly<Ref<DeepReadonly<SiteNotificationItem[]>>>;
    loading: Readonly<Ref<boolean>>;
    /** The last load of the list failed (the counter keeps its last value). */
    failed: Readonly<Ref<boolean>>;
    /** Ask for the counter again (polling, back to the tab). */
    refreshCount: () => Promise<void>;
    /** Load the latest notices and the counters (when the list opens). */
    loadRecent: () => Promise<void>;
    /**
     * The person looks (the list opens, core#800): the number goes to 0 at once and the server
     * stores it; the notices stay unread. Answers to requests sent before it are dropped. True
     * when the server did; otherwise the counters are asked for again.
     */
    markSeen: () => Promise<boolean>;
    /** Mark every notice read; true when the server did. */
    markAllRead: () => Promise<boolean>;
    /** Mark one notice read or unread again without opening it (core#670); true when the server did. */
    setRead: (id: string, read: boolean) => Promise<boolean>;
    /** Hide one notice for the person (core#670): out of the list and the counter. */
    hide: (id: string) => Promise<boolean>;
    /**
     * Start asking every minute and on return to the tab; stops when the last user stops. With
     * real time live, a delivered notice is heard at once and the minute's question is skipped.
     */
    startPolling: () => () => void;
}

// One state for the whole page: the bell of the desktop bar and the one of the narrow header
// share it, and only one timer asks the server
const unread = ref(0);
const unseen = ref(0);
const items = ref<SiteNotificationItem[]>([]);
const loading = ref(false);
const failed = ref(false);
let pollers = 0;
let timer: ReturnType<typeof setInterval> | null = null;
// One listener for the whole page too, so a return to the tab asks once
let visibilityListener: (() => void) | null = null;
// One subscription for the whole page, however many bells it has
let realtimeScope: EffectScope | null = null;
let live = false;
// When the counter was last asked for, so a hidden tab asks only every few minutes
let lastAskedAt = 0;
// Bumped by every look (markSeen, core#800). An answer to a request sent before the latest look
// carries the counters from before it, and would bring the old number back until the next poll
let looks = 0;
// One counter question at a time, so an older answer never overwrites a newer one: a question
// asked meanwhile (a delivered notice, real time back) asks once more when it ends
let counting: Promise<void> | null = null;
let countAgain = false;
// Which run of questions `counting` belongs to, so a run cut short by a reset never forgets the next
let countingRun = 0;

function readNumber(value: unknown): number | null {
    return typeof value === 'number' && Number.isFinite(value) && value >= 0
        ? Math.floor(value)
        : null;
}

/**
 * Take the counters of an answer. One without `unseen` (a page cached before core#800) counts
 * everything unread as new; `unseen` never goes past `unread`. With `sentAtLook` (the value of
 * `looks` when its request was sent), an answer sent before the latest look is dropped.
 */
function applyCounts(
    body: Record<string, unknown> | null | undefined,
    sentAtLook?: number
): boolean {
    if (sentAtLook !== undefined && sentAtLook !== looks) {
        return false;
    }

    const unreadCount = readNumber(body?.unread);
    if (unreadCount === null) {
        return false;
    }

    unread.value = unreadCount;
    unseen.value = Math.min(readNumber(body?.unseen) ?? unreadCount, unreadCount);

    return true;
}

async function getJson(
    url: string,
    signal: AbortSignal | null = null
): Promise<Record<string, unknown>> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });
    if (!response.ok) {
        throw new Error(`${url} answered ${response.status}`);
    }

    return (await response.json()) as Record<string, unknown>;
}

function isHidden(): boolean {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

/**
 * Ask for the counter. A hidden tab asks only when told to (a notice delivered in real time, or
 * the few-minutes question): its tab title shows the count (core#672). One question at a time:
 * asked while one is on its way, it asks once more after it, and resolves with the last answer.
 */
function refresh(
    routes: ReturnType<typeof useRoutes>,
    { evenHidden = false }: { evenHidden?: boolean } = {}
): Promise<void> {
    if (isHidden() && !evenHidden) {
        return Promise.resolve();
    }
    if (counting !== null) {
        countAgain = true;

        return counting;
    }

    const run = ++countingRun;
    counting = (async (): Promise<void> => {
        try {
            do {
                countAgain = false;
                await fetchCount(routes);
            } while (countAgain && run === countingRun);
        } finally {
            if (run === countingRun) {
                counting = null;
            }
        }
    })();

    return counting;
}

async function fetchCount(routes: ReturnType<typeof useRoutes>): Promise<void> {
    lastAskedAt = Date.now();
    const look = looks;
    const controller = new AbortController();
    let timeout: ReturnType<typeof setTimeout> | undefined;

    try {
        const body = await Promise.race([
            getJson(routes.notifications.count, controller.signal),
            new Promise<never>((_resolve, reject) => {
                timeout = setTimeout(() => {
                    controller.abort();
                    reject(new Error('The counter did not answer in time'));
                }, COUNT_TIMEOUT_MS);
            }),
        ]);
        applyCounts(body, look);
    } catch {
        // Offline, signed out in another tab, rate limited or too slow: keep the last count
    } finally {
        clearTimeout(timeout);
    }
}

/**
 * Whether the page shows the bell (core#491): signed in, not while the account must verify its
 * email (its routes are closed until then), and with the counter in the shared props. The header
 * and the tab title (core#672) ask the same question.
 */
export function useBellVisible(): ComputedRef<boolean> {
    const page = usePage();

    return computed(() => {
        const props = page.props as SharedProps | undefined;
        const user = props?.auth?.user ?? null;

        return user !== null && user.mustVerifyEmail !== true && props?.siteNotifications != null;
    });
}

/**
 * The notification centre of the header (core#491): the counters, which every page brings in its
 * shared props and the bell refreshes every minute and on return to the tab (a light JSON request,
 * never a page visit), and the latest notices, loaded when the list opens. The bell shows what is
 * new since the person last looked (core#800), apart from what is still unread. With real
 * time (core#493) the account's channel says when a notice arrives and the counter is asked then.
 */
export function useSiteNotifications(): UseSiteNotificationsReturn {
    const routes = useRoutes();
    const page = usePage();

    // Each visit brings fresh counts with it (every bell watches: they write the same values)
    watch(
        // The app root runs before Inertia sets the first page, so props may not exist yet
        () => {
            const shared = (page.props as SharedProps | undefined)?.siteNotifications;

            return [shared?.unread, shared?.unseen] as const;
        },
        ([unreadCount, unseenCount]) => {
            applyCounts({ unread: unreadCount, unseen: unseenCount });
        },
        { immediate: true }
    );

    async function loadRecent(): Promise<void> {
        loading.value = true;
        const look = looks;
        try {
            const body = await getJson(routes.notifications.recent);
            items.value = Array.isArray(body.items) ? (body.items as SiteNotificationItem[]) : [];
            applyCounts(body, look);
            failed.value = false;
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    }

    /** POST to the notice routes and take the new counters; false when it failed. */
    async function post(url: string): Promise<boolean> {
        const look = looks;
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...csrfHeaders(),
                },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                return false;
            }

            const body = (await response.json().catch(() => ({}))) as Record<string, unknown>;
            applyCounts(body, look);

            return true;
        } catch {
            return false;
        }
    }

    async function markSeen(): Promise<boolean> {
        // At once: the person is looking. Answers already on their way are from before the look
        looks++;
        unseen.value = 0;

        if (await post(routes.notifications.seen)) {
            return true;
        }

        // Not stored: the number the server still has, rather than a 0 that comes back later
        await refresh(routes, { evenHidden: true });

        return false;
    }

    async function markAllRead(): Promise<boolean> {
        if (!(await post(routes.notifications.readAll))) {
            return false;
        }
        items.value = items.value.map((item) => ({ ...item, unread: false }));

        return true;
    }

    async function setRead(id: string, read: boolean): Promise<boolean> {
        if (!(await post(read ? routes.notifications.read(id) : routes.notifications.unread(id)))) {
            return false;
        }
        items.value = items.value.map((item) =>
            item.id === id ? { ...item, unread: !read } : item
        );

        return true;
    }

    async function hide(id: string): Promise<boolean> {
        if (!(await post(routes.notifications.hide(id)))) {
            return false;
        }
        items.value = items.value.filter((item) => item.id !== id);

        return true;
    }

    function listenInRealTime(): void {
        realtimeScope = effectScope(true);
        realtimeScope.run(() => {
            const { status } = useRealtimeChannel(
                () => (page.props as SharedProps).siteNotifications?.channel ?? null,
                { [DELIVERED_EVENT]: () => void refresh(routes, { evenHidden: true }) }
            );
            watch(status, (now, before) => {
                live = now === 'live';
                // Live at last (the first time, or back after a drop through «connecting» or
                // «offline»): a notice may have arrived before the channel listened. A hidden
                // tab asks too, for its title, since the timer rests while live
                if (live && before !== 'live') {
                    void refresh(routes, { evenHidden: true });
                }
            });
        });
    }

    function startPolling(): () => void {
        pollers++;
        if (pollers === 1) {
            timer = setInterval(() => {
                if (live) {
                    return;
                }
                if (!isHidden()) {
                    void refresh(routes);
                } else if (Date.now() - lastAskedAt >= HIDDEN_POLL_INTERVAL_MS) {
                    void refresh(routes, { evenHidden: true });
                }
            }, POLL_INTERVAL_MS);
            listenInRealTime();
            visibilityListener = (): void => {
                if (document.visibilityState === 'visible') {
                    void refresh(routes);
                }
            };
            document.addEventListener('visibilitychange', visibilityListener);
        }

        let stopped = false;

        return () => {
            // Only once per start, so the other bell of the page keeps its timer
            if (stopped) {
                return;
            }
            stopped = true;
            pollers = Math.max(0, pollers - 1);
            if (pollers === 0) {
                stopPolling();
            }
        };
    }

    return {
        unread: readonly(unread),
        unseen: readonly(unseen),
        items: readonly(items) as Readonly<Ref<DeepReadonly<SiteNotificationItem[]>>>,
        loading: readonly(loading),
        failed: readonly(failed),
        refreshCount: () => refresh(routes),
        loadRecent,
        markSeen,
        markAllRead,
        setRead,
        hide,
        startPolling,
    };
}

function stopPolling(): void {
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

/** Only for tests: forget the shared state between them. */
export function resetSiteNotificationsState(): void {
    unread.value = 0;
    unseen.value = 0;
    items.value = [];
    loading.value = false;
    failed.value = false;
    pollers = 0;
    stopPolling();
    lastAskedAt = 0;
    looks = 0;
    counting = null;
    countAgain = false;
    countingRun++;
}
