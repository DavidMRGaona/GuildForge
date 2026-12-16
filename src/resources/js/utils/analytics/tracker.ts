/**
 * Usage analytics in the site's browser (core#942): loads Umami's tracker when the server hands
 * the page an `analytics` prop and sends one visit per Inertia page, with the address already
 * cleaned (paths.ts), the Inertia component as its title (never the tab's) and, alongside it, a
 * `page` event with the page's module, component and audience (Umami keeps no data on a visit).
 * Browser errors (core#954) go through the same barrier, reduced to a type, a fixed phrase and
 * the site's own frames (errors.ts); `performance` stays closed.
 *
 * Nothing loads or leaves while the prop is null (off, excluded page, «do not track» asked,
 * impersonating) or the browser asks not to be tracked. `beforeSend` is the last barrier: only
 * visits, events and identify calls of a page being measured, always with that page's clean
 * address, referrer and title; events only when the catalogue declares them for the browser
 * (core#943), with their declared properties and the page's own.
 *
 * Heatmaps: Umami's recorder loads only on a page with a heatmap reached without query or
 * fragment. It cannot be unloaded, so leaving that page always loads the next one in full.
 */
import { router, usePage } from '@inertiajs/vue3';
import type { Page } from '@inertiajs/core';
import type { AnalyticsSharedProps, UsageEventData, UsagePropertyRule } from '@/types/analytics';
import { getModuleForPage } from '@/utils/resolveModulePage';
import { onHistoryPop } from '@/utils/historyPops';
import { analyticsPath, analyticsReferrer } from './paths';
import { cleanErrorPayload } from './errors';

/** What Umami's tracker sends: the fields this code reads or writes */
export interface UmamiPayload {
    url?: string;
    referrer?: string;
    title?: string;
    name?: string;
    data?: unknown;
    [field: string]: unknown;
}

/** The part of `window.umami` this code uses */
export interface UmamiTracker {
    track(payload: (props: UmamiPayload) => UmamiPayload): Promise<unknown> | void;
    track(name: string, data?: Record<string, unknown>): Promise<unknown> | void;
    identify(id: string, data?: Record<string, unknown>): Promise<unknown> | void;
    /** Present while the script was loaded with `data-errors` */
    captureException?(error: unknown, options?: Record<string, unknown>): Promise<unknown> | void;
}

declare global {
    interface Window {
        umami?: UmamiTracker;
        usageAnalyticsBeforeSend?: (type: string, payload: UmamiPayload) => UmamiPayload | false;
    }

    interface Navigator {
        globalPrivacyControl?: boolean;
    }
}

/** The global function Umami's `data-before-send` names */
const BEFORE_SEND_NAME = 'usageAnalyticsBeforeSend' as const;

/** rrweb records nothing inside an element with this class (Umami's recorder uses rrweb) */
const RECORDER_BLOCK_CLASS = 'rr-block';

/** Sent with every visit (Umami keeps no data on a visit) */
export const PAGE_EVENT = 'core.page.viewed';

/** Who sets a use going from the site's pages */
const ORIGIN = 'person';
/** Longest value of a declared property */
const MAX_VALUE_TEXT = 50;
/** A closed key (core#944): `set` and `none` included */
const KEY = /^[a-z0-9][a-z0-9_.:-]{0,49}$/;
/** Digits in a text past which it may be a phone, an id or a date of birth */
const MAX_TEXT_DIGITS = 6;
/** A word this long may be a token or an address */
const MAX_TEXT_WORD = 19;
const BUCKETS = ['0', '1', '2-5', '6-20', '21+'] as const;
/** An event's name: `<owner>.<thing>.<verb>` (the catalogue decides whether it is declared) */
const EVENT_NAME = /^[a-z0-9][a-z0-9_.-]{0,49}$/;
/** The server's rule for a value of a declared list (UsageFilterRule): checked again here */
const FILTER_VALUE = KEY;
const FILTER_KEY = /^[a-z][a-z0-9_]{0,39}$/;
const MAX_FILTER_VALUES = 200;
/** What a filter reports when it is cleared, and when its value is open or not in the declared list */
const FILTER_NONE = 'none';
const FILTER_SET = 'set';
/** How long an event waits for its page to be registered */
const PENDING_MILLISECONDS = 3000;
const MAX_PENDING = 5;

/** A page being measured, as every payload sent from it carries it */
interface MeasuredPage {
    path: string;
    referrer: string;
    component: string;
    module: string;
    audience: AnalyticsSharedProps['audience'];
    /** Pseudonym and audience it was measured with */
    who: string | null;
    /** The filters the page declared: key → values it may report, null for an open one */
    filters: Record<string, string[] | null>;
}

/** An event of a page that was not on screen yet when it was asked for (a page's own first search) */
interface PendingEvent {
    component: string;
    /** The address it was asked for, when known: never sent on another one of the same component */
    path: string | null;
    name: string;
    data: UsageEventData;
    expires: number;
}

/** How the browser leaves a page in full; replaced in tests */
export const fullNavigation = {
    assign(url: string): void {
        window.location.assign(url);
    },
    reload(): void {
        window.location.reload();
    },
};

let config: AnalyticsSharedProps | null = null;
let current: MeasuredPage | null = null;
/** The page whose payload is being built: Umami calls beforeSend while track() runs */
let sending: MeasuredPage | null = null;
let previousPath = '';
let tracker: Promise<UmamiTracker | null> | null = null;
let identity: string | null = null;
let queue: Promise<unknown> = Promise.resolve();
/** Umami's tracker once its script settled (null: unavailable); undefined while it loads */
let loadedTracker: UmamiTracker | null | undefined;
/** Whether the current page's visit has begun to go out (its first call to Umami was made) */
let visitStarted = true;
/** Settles when the current page's visit has begun: events of that page go out after it */
let visitStart: Promise<void> = Promise.resolve();
/** The path the recorder was loaded on; null while it is not loaded */
let recorderPath: string | null = null;
/** Leaving a recorded page: the next page loads in full, nothing more is sent from this one */
let leaving = false;
/**
 * The settings of the server's latest answer, the only ones trusted for who is looking: the page
 * the history restores after Back or Forward carries those of its own day and session. Null
 * while nothing may be measured (off, «do not track», impersonating, an error page).
 */
let fresh: AnalyticsSharedProps | null = null;
/** Visits whose page `navigate` handled; the others replaced the page (`success` handles them) */
const navigatedVisits = new Set<string>();
/**
 * Visits that asked the server (every one passes `before`; `router.push()` and `router.replace()`
 * never do): whether they reload part of the page, whether the answer carries `analytics`
 * (otherwise the page keeps the props it had, maybe restored by the history) and the component
 * shown when they started, and whether they are instant visits (the `component` option): Inertia
 * swaps in a placeholder page of the expected component, built from props copied off the page being
 * left, and fires `navigate` for it with the visit's id before the server has answered.
 */
const serverVisits = new Map<
    string,
    { partial: boolean; carriesAnalytics: boolean; component: string | null; instant: boolean }
>();
/** Events asked for by a page while it was being drawn, sent once the page is registered */
let pending: PendingEvent[] = [];
/** The component on screen, measured or not */
let shownComponent: string | null = null;
/** More visits in flight than this means some never ended: forget them */
const MAX_TRACKED_VISITS = 50;
/** The next page is the first of this document: its referrer is the document's */
let firstOfDocument = true;
let started = false;
/** An error being reported by code (Vue's handler): it may have no stack to show */
let explicitCapture = false;

/**
 * Where a page comes from: the server (initial, visit, replace) or the browser (history: Back and
 * Forward; client: `router.push()` or `router.replace()` without a request).
 */
type PageSource = 'initial' | 'visit' | 'history' | 'replace' | 'client';

function browserAsksNotToTrack(): boolean {
    const legacy = (window as unknown as { doNotTrack?: string }).doNotTrack;

    return (
        navigator.globalPrivacyControl === true || navigator.doNotTrack === '1' || legacy === '1'
    );
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

/** The bucket of a count: `0`, `1`, `2-5`, `6-20` or `21+`; null for anything else */
export function bucketOf(count: number): string | null {
    if (!Number.isInteger(count) || count < 0) {
        return null;
    }

    if (count <= 1) {
        return String(count);
    }

    return count <= 5 ? '2-5' : count <= 20 ? '6-20' : '21+';
}

/** A short text as it may leave: control, bidi and format characters dropped, cut */
function shortText(value: string, maxLength: number): string {
    const clean = value
        .replace(/[\p{Cc}\p{Cf}\u2028\u2029]+/gu, ' ')
        .replace(/\s+/gu, ' ')
        .trim();

    return Array.from(clean)
        .slice(0, Math.max(0, Math.min(maxLength, MAX_VALUE_TEXT)))
        .join('');
}

/**
 * Whether a short text may leave at all: never one with `@`, `://`, seven digits or more, or a
 * word of 20 characters or more. The server's rule for search terms comes first (core#944); this
 * is a second barrier.
 */
function isSafeText(text: string): boolean {
    return (
        !text.includes('@') &&
        !text.includes('://') &&
        (text.match(/\d/gu) ?? []).length <= MAX_TEXT_DIGITS &&
        text.split(/\s+/u).every((word) => Array.from(word).length <= MAX_TEXT_WORD)
    );
}

function valueOf(rule: UsagePropertyRule, value: unknown): string | boolean | null {
    switch (rule.type) {
        case 'choice':
            return typeof value === 'string' && rule.choices.includes(value) ? value : null;
        case 'bucket':
            if (typeof value === 'number') {
                return bucketOf(value);
            }

            return typeof value === 'string' && (BUCKETS as readonly string[]).includes(value)
                ? value
                : null;
        case 'boolean':
            return typeof value === 'boolean' ? value : null;
        case 'text': {
            const text = typeof value === 'string' ? shortText(value, rule.maxLength) : '';

            return text === '' || !isSafeText(text) ? null : text;
        }
        case 'key':
            return typeof value === 'string' && KEY.test(value) ? value : null;
        default:
            return null;
    }
}

/**
 * The declared properties of an event as they may leave; anything undeclared, or out of its
 * type, is dropped. Null when the event is not declared for the browser.
 */
function declaredData(name: string, data: unknown): Record<string, string | boolean> | null {
    const rules = config?.events?.[name];
    if (rules === undefined || !Object.prototype.hasOwnProperty.call(config?.events, name)) {
        return null;
    }

    const given = isRecord(data) ? data : {};
    const clean: Record<string, string | boolean> = {};
    for (const [key, rule] of Object.entries(rules)) {
        if (!Object.prototype.hasOwnProperty.call(given, key)) {
            continue;
        }

        const value = valueOf(rule, given[key]);
        if (value !== null) {
            clean[key] = value;
        }
    }

    return clean;
}

/** The properties every event gets from the page it is sent from: never what the caller says */
function pageData(page: MeasuredPage): Record<string, string> {
    return {
        module: page.module,
        page: page.component,
        audience: page.audience,
        origin: ORIGIN,
    };
}

/**
 * The filters a page declared, as far as they are well formed: anything else is left out, so a
 * filter without a valid declaration reports nothing.
 */
function cleanFilters(filters: unknown): Record<string, string[] | null> {
    if (filters === null || typeof filters !== 'object' || Array.isArray(filters)) {
        return {};
    }

    const clean: Record<string, string[] | null> = {};
    for (const [key, values] of Object.entries(filters as Record<string, unknown>)) {
        if (!FILTER_KEY.test(key)) {
            continue;
        }

        if (values === null) {
            clean[key] = null;
        } else if (Array.isArray(values)) {
            clean[key] = values
                .filter(
                    (value): value is string =>
                        typeof value === 'string' &&
                        FILTER_VALUE.test(value) &&
                        value !== FILTER_SET &&
                        value !== FILTER_NONE
                )
                .slice(0, MAX_FILTER_VALUES);
        }
    }

    return clean;
}

/**
 * Umami's `data-before-send`: what may leave, and how.
 */
export function beforeSend(type: string, payload: UmamiPayload): UmamiPayload | false {
    const page = sending ?? current;

    if (type === 'error') {
        return page === null || config === null || !config.captureErrors || browserAsksNotToTrack()
            ? false
            : cleanErrorPayload(payload, page, {
                  origin: window.location.origin,
                  explicit: explicitCapture,
              });
    }

    if ((type !== 'event' && type !== 'identify') || page === null || config === null) {
        return false;
    }

    const cleaned: UmamiPayload = {
        ...payload,
        url: page.path,
        referrer: page.referrer,
        title: page.component,
    };

    if (type === 'identify') {
        // Who is looking, as the page was measured, never anything else
        cleaned.data = { audience: page.audience };

        return cleaned;
    }

    if (payload.name === undefined) {
        // A visit: Umami keeps no data on it
        delete cleaned.data;

        return cleaned;
    }

    // Only events the catalogue declares for the browser, with their declared properties
    const declared =
        typeof payload.name === 'string' ? declaredData(payload.name, payload.data) : null;
    if (declared === null) {
        return false;
    }

    cleaned.data = { ...declared, ...pageData(page) };

    return cleaned;
}

/** Runs a call to Umami with the page its payloads belong to */
function from<T>(page: MeasuredPage, call: () => T): T {
    const previous = sending;
    sending = page;
    try {
        return call();
    } finally {
        sending = previous;
    }
}

function setAttributes(script: HTMLScriptElement, attributes: Record<string, string>): void {
    for (const [name, value] of Object.entries(attributes)) {
        script.setAttribute(name, value);
    }
}

function load(settings: AnalyticsSharedProps): Promise<UmamiTracker | null> {
    if (tracker !== null) {
        return tracker;
    }

    window[BEFORE_SEND_NAME] = beforeSend;

    tracker = new Promise((resolve) => {
        const script = document.createElement('script');
        script.src = settings.scriptUrl;
        script.defer = true;
        setAttributes(script, {
            'data-website-id': settings.websiteId,
            'data-host-url': settings.hostUrl,
            // Visits are sent by this code, per Inertia page and with a clean address
            'data-auto-track': 'false',
            'data-do-not-track': 'true',
            'data-exclude-search': 'true',
            'data-exclude-hash': 'true',
            'data-domains': settings.domain,
            'data-before-send': BEFORE_SEND_NAME,
            // Umami's own capture of uncaught errors and unhandled rejections (core#954)
            'data-errors': settings.captureErrors ? 'true' : 'false',
        });
        script.addEventListener('load', () => {
            loadedTracker = window.umami ?? null;
            resolve(loadedTracker);
        });
        // Blocked or unreachable: nothing is measured and nothing breaks
        script.addEventListener('error', () => {
            loadedTracker = null;
            resolve(null);
        });
        document.head.appendChild(script);
    });

    return tracker;
}

function send(page: MeasuredPage, pseudonym: string | null): void {
    const loading = tracker;
    if (loading === null) {
        return;
    }

    // Events of this page wait for the visit to begin, never for its answers (core#990)
    let begin: () => void = () => undefined;
    visitStarted = false;
    visitStart = new Promise<void>((resolve) => {
        begin = (): void => {
            visitStarted = true;
            resolve();
        };
    });

    queue = queue
        .then(() => loading)
        .then(async (umami) => {
            if (umami === null) {
                return;
            }

            const who = pseudonym === null ? null : `${pseudonym}|${page.audience}`;
            // Everything of the visit is started in this turn and in order (identify, page view,
            // its event); only then do events of the page go out, and none waits for the answers
            const answers: unknown[] = [];
            if (who !== null && who !== identity) {
                identity = who;
                answers.push(
                    from(page, () =>
                        umami.identify(pseudonym as string, { audience: page.audience })
                    )
                );
            }

            answers.push(
                from(page, () =>
                    umami.track((props) => ({
                        ...props,
                        url: page.path,
                        referrer: page.referrer,
                        title: page.component,
                    }))
                )
            );
            answers.push(from(page, () => umami.track(PAGE_EVENT, pageData(page))));
            begin();

            await Promise.all(answers);
        })
        .catch(() => undefined)
        .finally(begin);
}

function loadRecorder(settings: AnalyticsSharedProps): void {
    const recorderUrl = settings.recorderUrl;
    // Only an address without query or fragment: the recorder keeps the whole address
    if (
        recorderPath !== null ||
        recorderUrl === null ||
        window.location.search !== '' ||
        window.location.hash !== ''
    ) {
        return;
    }

    recorderPath = window.location.pathname;

    void tracker?.then((umami) => {
        if (umami === null) {
            return;
        }

        const script = document.createElement('script');
        script.src = recorderUrl;
        script.defer = true;
        setAttributes(script, {
            'data-website-id': settings.websiteId,
            'data-host-url': settings.hostUrl,
        });
        document.head.appendChild(script);
    });
}

function identityOf(settings: AnalyticsSharedProps): string | null {
    return settings.pseudonym === null ? null : `${settings.pseudonym}|${settings.audience}`;
}

/**
 * What the server's answer says about who is looking. A page left out of analytics answers null
 * too, and keeps who was looking; any other null stops measuring until an answer says otherwise.
 */
function trustServer(page: Page, settings: AnalyticsSharedProps | null): void {
    if (settings !== null) {
        fresh = settings;

        return;
    }

    const path = new URL(page.url, window.location.origin).pathname;
    if (fresh === null || analyticsPath(path, window.location.origin, fresh) !== null) {
        fresh = null;
    }
}

function onPage(
    page: Page,
    source: PageSource,
    partial: { carriesAnalytics: boolean } | null = null
): void {
    if (leaving) {
        return;
    }

    // A partial answer without `analytics`: the page keeps what it had, nothing to learn from it
    if (partial !== null && !partial.carriesAnalytics) {
        return;
    }

    shownComponent = page.component;

    const own = (page.props as { analytics?: AnalyticsSharedProps | null }).analytics ?? null;
    let settings: AnalyticsSharedProps | null;
    if (source === 'history' || source === 'client') {
        // Never the restored or client-made props' pseudonym or audience: those of the server's
        // latest answer. The recorder only when that answer was served for this very page (a full
        // load through Back): a history entry keeps whatever props it was pushed with
        const recorderUrl =
            source === 'history' && firstOfDocument ? (fresh?.recorderUrl ?? null) : null;
        settings = fresh === null ? null : { ...fresh, recorderUrl };
    } else {
        trustServer(page, own);
        settings = own;
    }

    config = settings;

    const origin = window.location.origin;
    const path =
        settings === null || browserAsksNotToTrack()
            ? null
            : analyticsPath(page.url, origin, settings);

    if (settings === null || path === null) {
        current = null;
        previousPath = '';
        pending = [];

        return;
    }

    const filters = cleanFilters(own?.filters);

    const first = firstOfDocument;
    firstOfDocument = false;

    if (
        (source === 'replace' || source === 'client') &&
        current !== null &&
        (partial !== null ||
            (current.path === path &&
                current.component === page.component &&
                current.who === identityOf(settings)))
    ) {
        // The same page with fresh data: no new visit
        current = { ...current, audience: settings.audience, who: identityOf(settings), filters };
        flushPending(page.component, path);

        return;
    }

    current = {
        path,
        referrer: first ? analyticsReferrer(document.referrer, origin, settings) : previousPath,
        component: page.component,
        module: getModuleForPage(page.component) ?? 'core',
        audience: settings.audience,
        who: identityOf(settings),
        filters,
    };
    previousPath = path;

    void load(settings);
    send(current, settings.pseudonym);
    loadRecorder(settings);
    flushPending(page.component, path);
}

/** Sends what a page asked for before it was registered, and forgets whatever is left */
function flushPending(component: string, path: string): void {
    const events = pending;
    pending = [];
    const now = Date.now();

    for (const event of events) {
        if (
            event.component === component &&
            (event.path === null || event.path === path) &&
            event.expires > now
        ) {
            recordUsage(event.name, event.data);
        }
    }
}

function remember(visits: Set<string>, visitId: string): void {
    if (visits.size >= MAX_TRACKED_VISITS) {
        visits.clear();
    }

    visits.add(visitId);
}

/**
 * The `analytics` prop of the page the server embedded in this document, null without one.
 */
function servedAnalytics(): AnalyticsSharedProps | null {
    const script = document.querySelector<HTMLScriptElement>(
        'script[data-page="app"][type="application/json"]'
    );

    try {
        const page = JSON.parse(script?.textContent ?? 'null') as {
            props?: { analytics?: AnalyticsSharedProps | null };
        } | null;

        return page?.props?.analytics ?? null;
    } catch {
        return null;
    }
}

/** How many visits are being followed: for tests */
export function trackedVisitsForTests(): number {
    return navigatedVisits.size + serverVisits.size;
}

/**
 * Stops whatever the recorder would see next and loads the address in full.
 */
function leaveRecordedPage(url: string): void {
    // The page Inertia still draws is never counted: the full load of the next one is
    leaving = true;
    // Neither Inertia nor the recorder changes the address any more: the next page loads in full
    history.pushState = (): void => undefined;
    history.replaceState = (): void => undefined;
    document.getElementById('app')?.classList.add(RECORDER_BLOCK_CLASS);
    fullNavigation.assign(url);
}

/**
 * The server answered a visit: counts it unless `navigate` already did, as the page that replaces
 * the one shown (a partial reload that lands on another page is a whole answer of the server).
 */
function answered(page: Page, visitId: string | undefined): void {
    if (visitId !== undefined && navigatedVisits.delete(visitId)) {
        serverVisits.delete(visitId);

        return;
    }

    const visit = visitId === undefined ? undefined : serverVisits.get(visitId);
    if (visitId !== undefined) {
        serverVisits.delete(visitId);
    }

    const partial =
        visit !== undefined && visit.partial && visit.component === page.component
            ? { carriesAnalytics: visit.carriesAnalytics }
            : null;
    onPage(page, 'replace', partial);
}

/**
 * Starts listening to Inertia's pages: once, before the app starts, so the first page counts.
 */
export function startUsageAnalytics(): void {
    if (started || typeof window === 'undefined') {
        return;
    }

    started = true;
    // The page this document was served with: what the server said about who is looking, even
    // when Inertia then draws the page the history kept (a full load through Back)
    fresh = servedAnalytics();

    router.on('before', (event) => {
        const visit = event.detail.visit;
        // A prefetch may never end (one already cached or in flight stops there): the visit that
        // uses it passes `before` on its own
        if (visit.prefetch) {
            return;
        }

        const only: string[] = Array.isArray(visit.only) ? visit.only : [];
        const except: string[] = Array.isArray(visit.except) ? visit.except : [];
        const partial = only.length > 0 || except.length > 0;
        if (serverVisits.size >= MAX_TRACKED_VISITS) {
            serverVisits.clear();
        }
        serverVisits.set(visit.id, {
            partial,
            carriesAnalytics: !partial
                ? true
                : only.length > 0
                  ? only.includes('analytics')
                  : !except.includes('analytics'),
            component: shownComponent,
            // Inertia sets `component` on the visit only for an instant one (a string, or an array
            // it refuses and empties before sending)
            instant: Array.isArray(visit.component) ? false : Boolean(visit.component),
        });

        // A visit some listener cancelled never ends: forgotten once every listener has spoken
        queueMicrotask(() => {
            if (event.defaultPrevented) {
                serverVisits.delete(visit.id);
            }
        });
    });

    router.on('navigate', (event) => {
        const { page, type, visitId } = event.detail;
        if (type === 'visit') {
            // `router.push()` fires `navigate` before `clientVisit`, with props made in the browser:
            // that one is the client visit's (below)
            const visit = visitId === undefined ? undefined : serverVisits.get(visitId);
            if (visitId === undefined || visit === undefined) {
                return;
            }

            // An instant visit's placeholder is no page the server answered: it is never counted,
            // and the real answer (`success`, which then replaces the page: a page of its own, or
            // the same component with its own props) is counted once, as any visit that replaces
            if (visit.instant) {
                return;
            }

            remember(navigatedVisits, visitId);
        }

        onPage(page, type);
    });

    // A visit that replaces the page (`replace`, or an answer at the same address, such as signing
    // out from the page one is on) fires no `navigate`
    router.on('success', (event) => {
        answered(event.detail.page, event.detail.visitId);
    });

    // An answer with validation errors fires `error` instead of `success`: an instant visit that
    // ends there (its swap is a `replace`) was never counted by `navigate` either
    router.on('error', (event) => {
        const { page, visitId } = event.detail;
        if (page !== undefined) {
            answered(page, visitId);
        }
    });

    // Whatever way a visit ends, it is forgotten
    router.on('finish', (event) => {
        navigatedVisits.delete(event.detail.visit.id);
        serverVisits.delete(event.detail.visit.id);
    });

    // `router.push()` and `router.replace()` change the page in the browser alone: no request, so
    // who is looking is still whatever the server said last
    router.on('clientVisit', (event) => {
        onPage(event.detail.page, 'client');
    });

    // A page with the recorder is left by loading the next one in full
    router.on('before', (event) => {
        if (recorderPath === null) {
            return;
        }

        const visit = event.detail.visit;
        if (visit.prefetch) {
            return false;
        }

        if (visit.method !== 'get') {
            // A form: its answer is checked before it is drawn (beforeUpdate)
            return;
        }

        if (
            visit.url.pathname === window.location.pathname &&
            visit.url.search === window.location.search
        ) {
            // The same page asking for fresh data
            return;
        }

        fullNavigation.assign(visit.url.href);
        serverVisits.delete(visit.id);

        return false;
    });

    router.on('beforeUpdate', (event) => {
        if (recorderPath === null) {
            return;
        }

        const next = new URL(event.detail.page.url, window.location.origin);
        if (next.pathname === recorderPath && next.search === '' && next.hash === '') {
            // A form answered by the same page
            return;
        }

        leaveRecordedPage(next.href);
    });

    // Back and Forward: the address has already changed, so that one loads in full
    onHistoryPop((event) => {
        if (recorderPath === null) {
            return;
        }

        event.stopImmediatePropagation();
        fullNavigation.reload();
    });
}

/**
 * Sends a declared event from the current page with its module, component, audience and origin.
 * An undeclared event is dropped, and so is any undeclared property or value out of its type. The
 * core's own entry point: it may send `core.*` events, which the public `trackUsage()` refuses.
 */
export function recordUsage(name: string, data: UsageEventData): void {
    const page = current;
    const declared = page === null ? null : declaredData(name, data);
    if (page === null || tracker === null || declared === null) {
        return;
    }

    const loading = tracker;
    const begun = visitStart;
    const track = (umami: UmamiTracker | null): void => {
        if (umami === null) {
            return;
        }

        try {
            // Not awaited: an event never waits for the answers to earlier sends. Umami sends with
            // `keepalive`, so a request still in flight survives the page being left
            void Promise.resolve(
                from(page, () => umami.track(name, { ...declared, ...pageData(page) }))
            ).catch(() => undefined);
        } catch {
            // Nothing is measured and nothing breaks
        }
    };

    // The script is loaded and the visit has begun: the event leaves in this very turn
    if (loadedTracker !== undefined && visitStarted) {
        track(loadedTracker);

        return;
    }

    void loading
        .then(async (umami) => {
            await begun;
            track(umami);
        })
        .catch(() => undefined);
}

/**
 * Reports an error somebody caught but did not handle (Vue's handler, a component that drops
 * itself): through Umami's own capture, so it passes the same barrier. Does nothing while the page
 * is not measured, errors are off or Umami cannot load.
 */
export function reportError(error: unknown): void {
    const page = current;
    const loading = tracker;
    if (page === null || loading === null || config === null || !config.captureErrors) {
        return;
    }

    void loading
        .then((umami) => {
            if (umami?.captureException === undefined) {
                return;
            }

            explicitCapture = true;
            try {
                // The barrier runs while this call builds the payload
                void from(page, () => umami.captureException?.(error));
            } finally {
                explicitCapture = false;
            }
        })
        .catch(() => undefined);
}

/**
 * Sends an event of a page that may not be registered yet: a page asking for it while it is drawn
 * (its first search) is ahead of Inertia's `navigate`, which registers it. It goes out once that
 * page is on screen and is forgotten if another page, or none, is.
 */
export function recordUsageForPage(
    component: string,
    name: string,
    data: UsageEventData,
    path: string | null = null
): void {
    if (current?.component === component && (path === null || current.path === path)) {
        recordUsage(name, data);

        return;
    }

    if (!started || !EVENT_NAME.test(name)) {
        return;
    }

    pending = [
        ...pending.slice(-(MAX_PENDING - 1)),
        { component, path, name, data: { ...data }, expires: Date.now() + PENDING_MILLISECONDS },
    ];
}

/**
 * The public `trackUsage()` (core#987): a component that asks while it is drawn runs ahead of
 * Inertia's `navigate`, which registers the page. The page being drawn is the router's current
 * one, never what the caller says; its event waits like `recordUsageForPage()`'s (short expiry,
 * cap, forgotten if another page, or none, is registered). It goes out at once only when the page
 * on screen is that page, same component and same address. With no page to read it is sent as is.
 */
export function recordUsageOfDrawnPage(name: string, data: UsageEventData): void {
    let component: unknown;
    let url: unknown;
    try {
        const drawn = usePage();
        component = drawn.component;
        url = drawn.url;
    } catch {
        component = null;
    }

    if (typeof component !== 'string' || component === '') {
        recordUsage(name, data);

        return;
    }

    // The same component on another address is another page: it waits for its own `navigate`
    let path: string | null = null;
    if (config !== null && typeof url === 'string' && url !== '') {
        path = analyticsPath(url, window.location.origin, config);
        if (path === null) {
            return;
        }
    }

    recordUsageForPage(component, name, data, path);
}

/**
 * A filter of the current page was changed (core#944): only a filter its page declared is ever sent,
 * with `value` as the declared list holds it, `set` for any other (and for every value of an open
 * filter) and `none` when it was cleared.
 */
export function recordFilter(key: string, value: string | null): void {
    const declared = current?.filters[key];
    if (declared === undefined) {
        return;
    }

    let reported = FILTER_NONE;
    if (value !== null && value !== '') {
        reported = declared !== null && declared.includes(value) ? value : FILTER_SET;
    }

    recordUsage('core.filter.applied', { filter: key, value: reported });
}

/** Back to the first load: for tests */
export function resetUsageAnalyticsForTests(): void {
    config = null;
    current = null;
    sending = null;
    previousPath = '';
    tracker = null;
    identity = null;
    queue = Promise.resolve();
    loadedTracker = undefined;
    visitStarted = true;
    visitStart = Promise.resolve();
    recorderPath = null;
    started = false;
    leaving = false;
    fresh = null;
    firstOfDocument = true;
    navigatedVisits.clear();
    serverVisits.clear();
    shownComponent = null;
    explicitCapture = false;
    pending = [];
    delete window[BEFORE_SEND_NAME];
}
