/**
 * Usage analytics for modules (core#942), part of the public API: one instance per page, shared
 * with the core through the import map.
 */
import type { UsageEventData } from '@/types/analytics';
import { recordFilter, recordUsageOfDrawnPage } from './tracker';

export type { AnalyticsAudience, UsageEventData } from '@/types/analytics';

/**
 * Records a use of something on the current page: an event the module declares for the browser
 * with `registerUsageEvents()` (core#943), `<module>.<thing>.<verb>`, and its declared properties
 * (closed values, counts, yes/no). Anything undeclared is dropped, and so is any `core.*` or
 * `panel.*` event: those are the core's alone. The page's module, component, audience and origin
 * go with it. An event sent while the page is being drawn (before Inertia
 * registers it) waits and goes out once that page is registered: 3 seconds at most, five events at
 * most, forgotten if another page, or none, is registered. Never call it from an unmount hook or a
 * watcher that reacts to the page swap: it would be counted on the incoming page.
 * Does nothing while the page is not measured (analytics off, excluded page, «do not track»,
 * impersonating) or Umami cannot load.
 */
export function trackUsage(name: string, data: UsageEventData = {}): void {
    // The core's and the panel's events are sent by the core alone
    if (name.startsWith('core.') || name.startsWith('panel.')) {
        return;
    }

    recordUsageOfDrawnPage(name, data);
}

/**
 * Says that somebody changed a filter of the current page (`core.filter.applied`), with `value` null
 * when it was cleared. Only filters the page's owner declared are sent (core#944, docs/modules/
 * usage-events.md), and only a value from the declared list, as is: any other value, and every
 * value of an open filter (free text, dates), goes out as `set`. Call it once per change, from the
 * handler that applies it, never from a watcher on the page's props.
 */
export function trackFilter(key: string, value: string | null): void {
    recordFilter(key, value);
}
