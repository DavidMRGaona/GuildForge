/**
 * The site search as usage analytics tells it (core#944): the `core.search.performed` event with the tab searched,
 * how many results it had and how long the query was, in ranges, and the term only when the server
 * let it through (the rule of the searches without results: never an address with `@` or a long run
 * of digits, cut and normalized). Core only: not part of the public API.
 */
import { recordUsageForPage } from './tracker';

/** What the search page tells analytics: the tab and a term that passed the server's rule */
export interface SearchUsage {
    /** New for every answer of the server; Back and Forward restore the page with the same one */
    id?: string;
    scope: string;
    term: string | null;
}

/** The page that tells it: events of a page are never attributed to another */
const SEARCH_PAGE = 'Search/Index';
const MAX_TERM_LENGTH = 50;

/** How many results a search had, in ranges, so a count never tells one search from another */
export function resultsBucket(total: number): string {
    if (total <= 0) {
        return '0';
    }
    if (total === 1) {
        return '1';
    }
    if (total <= 5) {
        return '2-5';
    }

    return total <= 20 ? '6-20' : '21+';
}

/** How long a query was, in characters, in ranges */
export function lengthBucket(length: number): string {
    if (length <= 2) {
        return '1-2';
    }
    if (length <= 5) {
        return '3-5';
    }
    if (length <= 10) {
        return '6-10';
    }

    return length <= 20 ? '11-20' : '21+';
}

const SEEN_KEY = 'usage-searches-seen';
const MAX_SEEN = 20;
const seenInMemory: string[] = [];

/** Whether this search was already counted: in this tab, also across a reload of the document */
function alreadyCounted(id: string): boolean {
    let seen = seenInMemory;
    try {
        const stored = JSON.parse(window.sessionStorage.getItem(SEEN_KEY) ?? '[]') as unknown;
        if (Array.isArray(stored)) {
            seen = [
                ...new Set([
                    ...stored.filter((x): x is string => typeof x === 'string'),
                    ...seenInMemory,
                ]),
            ];
        }
    } catch {
        // Without storage only this document remembers
    }

    if (seen.includes(id)) {
        return true;
    }

    seenInMemory.push(id);
    seen = [...seen, id].slice(-MAX_SEEN);
    seenInMemory.splice(0, seenInMemory.length, ...seen);
    try {
        window.sessionStorage.setItem(SEEN_KEY, JSON.stringify(seen));
    } catch {
        // Without storage only this document remembers
    }

    return false;
}

export function trackSearch(usage: SearchUsage, total: number, query: string): void {
    const length = Array.from(query.trim()).length;
    if (length === 0 || (usage.id !== undefined && alreadyCounted(usage.id))) {
        return;
    }

    const data: Record<string, string> = {
        scope: usage.scope,
        results_bucket: resultsBucket(total),
        length_bucket: lengthBucket(length),
    };

    // The server decided; this only keeps a long one from travelling
    if (
        typeof usage.term === 'string' &&
        usage.term !== '' &&
        usage.term.length <= MAX_TERM_LENGTH
    ) {
        data.term = usage.term;
    }

    recordUsageForPage(SEARCH_PAGE, 'core.search.performed', data);
}
