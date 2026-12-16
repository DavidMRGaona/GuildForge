/**
 * Usage analytics for modules (core#942), part of the public API: one instance per page, shared
 * with the core through the import map.
 */
import type { UsageEventData } from '@/types/analytics';
import { recordUsage } from './tracker';

export type { AnalyticsAudience, UsageEventData } from '@/types/analytics';

/**
 * Records a use of something on the current page: a name of `[A-Za-z0-9_.:-]`, up to 50
 * characters, and flat data of short texts, numbers and booleans, never anything somebody wrote.
 * The page's module, component and audience go with it. Does nothing while the page is not
 * measured (analytics off, excluded page, «do not track», impersonating) or Umami cannot load.
 */
export function trackUsage(name: string, data: UsageEventData = {}): void {
    recordUsage(name, data);
}
