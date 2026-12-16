import { describe, expect, it, vi } from 'vitest';
import { createApp } from 'vue';

const Root = {};
const reportError = vi.fn();
vi.mock('../tracker', () => ({ reportError: (error: unknown): void => reportError(error) }));

const { installVueErrorReporting } = await import('../vueErrors');

describe('Vue error reporting', () => {
    it('reports the error and then calls the handler the app already had', () => {
        const previous = vi.fn();
        const app = createApp(Root);
        app.config.errorHandler = previous;
        installVueErrorReporting(app);
        const error = new Error('boom');

        app.config.errorHandler?.(error, null, 'render');

        expect(reportError).toHaveBeenCalledWith(error);
        expect(previous).toHaveBeenCalledWith(error, null, 'render');
    });

    it('logs the error as Vue does when the app had no handler', () => {
        const log = vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const app = createApp(Root);
        installVueErrorReporting(app);
        const error = new Error('boom');

        app.config.errorHandler?.(error, null, 'render');

        expect(log).toHaveBeenCalledWith(error);
        log.mockRestore();
    });

    it('still hands the error on when reporting throws', () => {
        reportError.mockImplementationOnce(() => {
            throw new Error('reporting failed');
        });
        const previous = vi.fn();
        const app = createApp(Root);
        app.config.errorHandler = previous;
        installVueErrorReporting(app);

        app.config.errorHandler?.(new Error('boom'), null, 'render');

        expect(previous).toHaveBeenCalledOnce();
    });
});
