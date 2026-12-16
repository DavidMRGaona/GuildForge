/**
 * Vue's errors for usage analytics (core#954): `app.config.errorHandler` reports to the tracker
 * and then hands the error to whatever handler the app already had (or logs it, as Vue does
 * without one). A component that drops itself on an error (ModuleSlot, SiteBlock, ProfileSection)
 * stops Vue from reaching this handler, so it calls `reportError()` itself.
 */
import type { App } from 'vue';
import { reportError } from './tracker';

export function installVueErrorReporting(app: App): void {
    const previous = app.config.errorHandler;

    app.config.errorHandler = (error, instance, info): void => {
        try {
            reportError(error);
        } catch {
            // Reporting never breaks the page
        }

        if (previous !== undefined) {
            previous(error, instance, info);

            return;
        }

        console.error(error);
    };
}
