/**
 * Browser errors for usage analytics (core#954): what an error report may carry when it leaves.
 * Pure rules shared by the site (tracker.ts) and the panel (panel/usageErrors.ts), applied by
 * Umami's `data-before-send` to the `error` payload it builds:
 *
 * - the message never leaves as written (it may carry an email, a token or something somebody
 *   typed): only a fixed phrase for a message of a known shape, otherwise the error's type alone;
 * - the stack keeps only frames of this site's own scripts (`/build/…`, modules included), as
 *   `at <path>:<line>:<column>`: no query, fragment, argument or other origin;
 * - an error whose top frame is not the site's own (an extension, another origin, `Script error.`
 *   with nothing to show) is dropped;
 * - one report per error and page every few minutes in a tab, and a cap per tab.
 */
import type { UmamiPayload } from './tracker';

/** The page an error is reported from, as every payload of that page carries it */
export interface ErrorPage {
    path: string;
    component: string;
    module: string;
    audience: string;
}

export interface ErrorOptions {
    /** The site's origin: only scripts served from it are the site's own */
    origin: string;
    /** Reported by code (Vue's handler), which may have no stack at all */
    explicit?: boolean;
    now?: number;
}

/** Reports a tab sends in all */
export const MAX_ERRORS_PER_TAB = 20;
/** The same error on the same page is not reported again within this time */
export const ERROR_REPEAT_WINDOW_MS = 5 * 60 * 1000;
const MAX_FRAMES = 10;
const STORAGE_KEY = 'usage-analytics-errors';

/** Known messages, each reduced to a fixed phrase; no text of the message itself is ever kept */
type Shape = string | ((match: RegExpMatchArray) => string);

const SHAPES: ReadonlyArray<readonly [RegExp, Shape]> = [
    [
        /^Cannot (read|set) propert(?:y|ies) of (undefined|null)/i,
        (m: RegExpMatchArray): string =>
            `Cannot ${m[1]!.toLowerCase()} properties of ${m[2]!.toLowerCase()}`,
    ],
    [/^Cannot access .{1,80} before initialization/i, 'Cannot access before initialization'],
    [/ is not a function\b/i, 'Is not a function'],
    [/ is not a constructor\b/i, 'Is not a constructor'],
    [/ is not defined$/i, 'Is not defined'],
    [/ is not iterable\b/i, 'Is not iterable'],
    [
        /^(?:Failed to fetch dynamically imported module|Importing a module script failed|error loading dynamically imported module)/i,
        'Failed to import a module',
    ],
    [/^Loading (?:CSS )?chunk .{1,80} failed/i, 'Loading a chunk failed'],
    [
        /^(?:Failed to fetch|Load failed|NetworkError when attempting to fetch resource)/i,
        'Network request failed',
    ],
    [/^Unexpected end of (?:JSON )?input/i, 'Unexpected end of input'],
    [/^Unexpected token/i, 'Unexpected token'],
    [/^ResizeObserver loop/i, 'ResizeObserver loop'],
    [/^Maximum call stack size exceeded/i, 'Maximum call stack size exceeded'],
    [/^Non-Error (?:exception|promise rejection)/i, 'Non-Error exception'],
];

const TYPE_NAME = /^[A-Za-z][A-Za-z0-9_$.]{0,59}$/;
/** `location:line:column` closing a stack line, with or without `)` */
const FRAME_LOCATION = /((?:[a-z][a-z0-9+.-]*:)\/\/[^\s()]+?):(\d+)(?::(\d+))?\)?$/i;

/** A message reduced to a fixed phrase, or '' when it is not of a known shape */
export function errorShape(message: unknown): string {
    if (typeof message !== 'string') {
        return '';
    }

    const text = message.trim().slice(0, 500);
    for (const [pattern, shape] of SHAPES) {
        const match = text.match(pattern);
        if (match !== null) {
            return typeof shape === 'string' ? shape : shape(match);
        }
    }

    return '';
}

interface Frame {
    own: boolean;
    location: string;
}

function framesOf(stack: unknown, origin: string): Frame[] {
    if (typeof stack !== 'string') {
        return [];
    }

    const frames: Frame[] = [];
    for (const line of stack.slice(0, 16000).split('\n')) {
        const found = line.trim().match(FRAME_LOCATION);
        if (found === null) {
            continue;
        }

        let own = false;
        let path = '';
        try {
            const url = new URL(found[1]!);
            own = url.origin === origin && url.pathname.startsWith('/build/');
            path = url.pathname;
        } catch {
            // Not an address: a foreign frame
        }

        frames.push({ own, location: `${path}:${found[2]}:${found[3] ?? '0'}` });
    }

    return frames;
}

interface LimitState {
    count: number;
    seen: Record<string, number>;
}

let memory: LimitState = { count: 0, seen: {} };

function readLimits(): LimitState {
    try {
        const raw = window.sessionStorage.getItem(STORAGE_KEY);
        if (raw !== null) {
            const state = JSON.parse(raw) as Partial<LimitState> | null;
            if (
                state !== null &&
                typeof state === 'object' &&
                typeof state.count === 'number' &&
                state.seen !== null &&
                typeof state.seen === 'object'
            ) {
                return { count: state.count, seen: { ...state.seen } };
            }
        }
    } catch {
        // No storage in this tab: the limits live in memory
    }

    return memory;
}

function writeLimits(state: LimitState): void {
    memory = state;
    try {
        window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch {
        // Kept in memory
    }
}

/** Whether this error may be sent now; counts it when it may */
function allowed(key: string, now: number): boolean {
    const state = readLimits();
    if (state.count >= MAX_ERRORS_PER_TAB) {
        return false;
    }

    const last = state.seen[key];
    if (typeof last === 'number' && now - last < ERROR_REPEAT_WINDOW_MS) {
        return false;
    }

    for (const [other, at] of Object.entries(state.seen)) {
        if (typeof at !== 'number' || now - at >= ERROR_REPEAT_WINDOW_MS) {
            delete state.seen[other];
        }
    }

    state.seen[key] = now;
    state.count += 1;
    writeLimits(state);

    return true;
}

/**
 * The `error` payload Umami built, rewritten to what may leave; false when nothing may.
 */
export function cleanErrorPayload(
    payload: UmamiPayload,
    page: ErrorPage,
    options: ErrorOptions
): UmamiPayload | false {
    const frames = framesOf(payload.stack, options.origin);
    if (frames.length === 0 ? options.explicit !== true : !frames[0]!.own) {
        return false;
    }

    const own = frames.filter((frame) => frame.own).slice(0, MAX_FRAMES);
    const name =
        typeof payload.name === 'string' && TYPE_NAME.test(payload.name) ? payload.name : 'Error';
    const shape = errorShape(payload.message);
    const top = own[0]?.location ?? '';

    if (!allowed([name, shape, top, page.path].join('|'), options.now ?? Date.now())) {
        return false;
    }

    const cleaned: UmamiPayload = {
        name,
        message: shape === '' ? name : shape,
        stack: own.map((frame) => `at ${frame.location}`).join('\n'),
        url: page.path,
        tags: { module: page.module, page: page.component, audience: page.audience },
        fingerprint: [name, shape, top].filter((part) => part !== ''),
    };

    // What Umami itself keeps to tell one report from another
    for (const field of [
        'version',
        'website',
        'eventId',
        'timestamp',
        'handled',
        'id',
        'salt',
        'screen',
        'language',
        'release',
        'environment',
    ]) {
        if (payload[field] !== undefined) {
            cleaned[field] = payload[field];
        }
    }

    return cleaned;
}

/** A tab with nothing sent yet: for tests */
export function resetErrorLimitsForTests(): void {
    memory = { count: 0, seen: {} };
    try {
        window.sessionStorage.removeItem(STORAGE_KEY);
    } catch {
        // Nothing to clear
    }
}
