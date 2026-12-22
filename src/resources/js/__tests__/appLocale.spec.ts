import { afterEach, describe, expect, it, vi } from 'vitest';
import type { App } from 'vue';

const inertia = vi.hoisted(() => ({ createInertiaApp: vi.fn() }));

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
    createInertiaApp: inertia.createInertiaApp,
}));

/** The options app.ts hands to Inertia, as far as this test reads them */
interface Setup {
    setup: (options: {
        el: HTMLElement;
        App: object;
        props: { initialPage: { props: Record<string, unknown> } };
        plugin: { install: (app: App) => void };
    }) => void;
}

/** Runs app.ts on a page declaring `lang` and returns the Vue app it builds, without mounting it */
async function appOnAPageDeclaring(lang: string): Promise<App> {
    document.documentElement.lang = lang;
    await import('@/app');

    let built: App | undefined;
    const options = inertia.createInertiaApp.mock.lastCall?.[0] as Setup;
    options.setup({
        el: document.createElement('div'),
        App: {},
        props: { initialPage: { props: {} } },
        plugin: {
            install(app: App): void {
                built = app;
                app.mount = (): never => undefined as never;
            },
        },
    });

    if (built === undefined) throw new Error('app.ts installed no plugin');

    return built;
}

/** The first test imports the whole application: slow machines need more than the usual 5 s */
const LOADS_THE_APP_MS = 30_000;

describe('app.ts', () => {
    afterEach(() => {
        vi.resetModules();
        inertia.createInertiaApp.mockReset();
        document.documentElement.removeAttribute('lang');
    });

    it.each([
        ['es', 'Cancelar'],
        ['en', 'Cancel'],
    ])(
        'speaks the language of a page declaring %j',
        async (lang, cancel) => {
            const app = await appOnAPageDeclaring(lang);

            expect(app.config.globalProperties.$t('common.cancel')).toBe(cancel);
        },
        LOADS_THE_APP_MS
    );
});
