/**
 * How usage analytics writes an address before it leaves the browser (core#942): the path alone,
 * never a query or fragment; nothing for an excluded path; a grouped path as its pattern
 * (`/miembros/*`), and any segment that looks like an id or a token as `*`, so no account and no
 * secret link ever reaches Umami even from a page nobody listed.
 */

/** A list of the server's patterns: `/perfil` exactly, `/mensajes/*` for everything below */
export function matchesPattern(pattern: string, path: string): boolean {
    const normalised = normalisePath(path);

    if (!pattern.endsWith('/*')) {
        return normalised === normalisePath(pattern);
    }

    const base = pattern === '/*' ? '' : normalisePath(pattern.slice(0, -2));

    return normalised.startsWith(`${base}/`) && normalised.length > base.length + 1;
}

export function matchesAny(patterns: readonly string[], path: string): boolean {
    return patterns.some((pattern) => matchesPattern(pattern, path));
}

function normalisePath(path: string): string {
    const trimmed = path.replace(/\/+$/, '');

    return trimmed === '' ? '/' : trimmed;
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const HEX_TOKEN = /^[0-9a-f]{24,}$/i;
const OPAQUE_TOKEN = /^[A-Za-z0-9_-]{24,}$/;

/**
 * An id or a token rather than words: digits alone, a UUID, a long hexadecimal string, or a long
 * opaque one mixing digits, capitals and small letters (slugs are written in small letters). The
 * server writes the same ones as `*` (AnalyticsPathPattern::looksLikeIdentifier()).
 */
function looksLikeSecret(segment: string): boolean {
    const bare = segment.replace(/\.[a-z0-9]{1,5}$/i, '');

    return (
        /^\d+$/.test(bare) ||
        UUID.test(bare) ||
        HEX_TOKEN.test(bare) ||
        (OPAQUE_TOKEN.test(bare) && /\d/.test(bare) && /[A-Z]/.test(bare) && /[a-z]/.test(bare))
    );
}

export interface PathRules {
    excludedPaths: readonly string[];
    groupedPaths: readonly string[];
}

/**
 * The path of an address of this site as Umami gets it, or null when it must not be sent.
 */
export function analyticsPath(address: string, origin: string, rules: PathRules): string | null {
    let url: URL;
    try {
        url = new URL(address, origin);
    } catch {
        return null;
    }

    if (url.origin !== origin) {
        return null;
    }

    let path: string;
    try {
        path = decodeURIComponent(url.pathname);
    } catch {
        return null;
    }

    path = normalisePath(path);

    if (matchesAny(rules.excludedPaths, path)) {
        return null;
    }

    const group = rules.groupedPaths.find((pattern) => matchesPattern(pattern, path));
    if (group !== undefined) {
        return group;
    }

    return path
        .split('/')
        .map((segment) => (looksLikeSecret(segment) ? '*' : segment))
        .join('/');
}

/**
 * Where a visit came from: another page of this site as analyticsPath() writes it (nothing when
 * that page is excluded), another site by its origin alone, nothing otherwise.
 */
export function analyticsReferrer(referrer: string, origin: string, rules: PathRules): string {
    if (referrer === '') {
        return '';
    }

    let url: URL;
    try {
        url = new URL(referrer, origin);
    } catch {
        return '';
    }

    if (url.origin === origin) {
        return analyticsPath(url.href, origin, rules) ?? '';
    }

    return url.protocol === 'https:' || url.protocol === 'http:' ? `${url.origin}/` : '';
}
