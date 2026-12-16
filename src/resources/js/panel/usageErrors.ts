/**
 * Browser errors in the panel (core#954). The panel is not an Inertia page and has no import map:
 * this entry is loaded by the panel's analytics script before Umami's, and only gives it the rules
 * of `utils/analytics/errors.ts`, the same ones the site applies.
 */
import { cleanErrorPayload, type ErrorPage } from '@/utils/analytics/errors';
import type { UmamiPayload } from '@/utils/analytics/tracker';

declare global {
    interface Window {
        usageAnalyticsCleanError?: (payload: UmamiPayload, page: ErrorPage) => UmamiPayload | false;
    }
}

window.usageAnalyticsCleanError = (payload, page): UmamiPayload | false =>
    cleanErrorPayload(payload, page, { origin: window.location.origin, panel: true });
