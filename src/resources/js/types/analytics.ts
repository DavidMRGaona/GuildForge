/**
 * Shared prop `analytics` (core#942): what the browser's Umami tracker needs. Null, so nothing
 * loads or is sent, while usage analytics is off, the page is excluded, the browser asks not to
 * be tracked or someone is impersonating.
 */
export interface AnalyticsSharedProps {
    /** The tracker, `https://…/script.js` */
    scriptUrl: string;
    /** Base of Umami's API */
    hostUrl: string;
    websiteId: string;
    /** The site's host: Umami sends nothing from any other */
    domain: string;
    /** Changes every day and with every session; never who the person is */
    pseudonym: string | null;
    audience: AnalyticsAudience;
    /** Umami's session recorder, only on a page with a heatmap */
    recorderUrl: string | null;
    /** Whether browser errors are reported (core#954); off, Umami's error capture never starts */
    captureErrors: boolean;
    /** Paths never sent: `/perfil` exactly or `/mensajes/*` for everything below */
    excludedPaths: string[];
    /** Paths sent as their pattern (`/miembros/*`), so no single page is told apart */
    groupedPaths: string[];
    /**
     * The filters of this page its owner declared (core#944), by key: the values it may report, or
     * null for an open filter. Absent when the page declares none.
     */
    filters?: Record<string, string[] | null>;
    /**
     * The usage events the browser may send (core#943), by name, with the properties each may
     * carry: anything else is dropped before it leaves
     */
    events: UsageEventCatalog;
}

/** What a declared property may hold (core#943) */
export type UsagePropertyRule =
    | { type: 'choice'; choices: string[] }
    | { type: 'bucket' }
    | { type: 'boolean' }
    | { type: 'text'; maxLength: number }
    | { type: 'key' };

/** Declared usage events, by name, with their properties by key */
export type UsageEventCatalog = Record<string, Record<string, UsagePropertyRule>>;

export type AnalyticsAudience = 'guest' | 'member' | 'socio' | 'staff';

/** Values an event may carry: flat, short and never written by anybody */
export type UsageEventData = Record<string, string | number | boolean>;
