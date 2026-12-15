// Scripts are never fetched: happy-dom announces each one as loaded
// @vitest-environment-options {"settings":{"disableJavaScriptFileLoading":true,"handleDisabledFileLoadingAsSuccess":true}}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AnalyticsSharedProps } from '@/types/analytics';
import type { UmamiTracker } from '../tracker';
import { setModulePageMapping } from '@/utils/resolveModulePage';

type Handler = (event: { detail: Record<string, unknown> }) => unknown;
const handlers: Record<string, Handler[]> = {};

vi.mock(
    '@inertiajs/vue3',
    (): { router: { on: (name: string, callback: Handler) => () => undefined } } => ({
        router: {
            on: (name: string, callback: Handler): (() => undefined) => {
                (handlers[name] ??= []).push(callback);

                return () => undefined;
            },
        },
    })
);

const { beforeSend, fullNavigation, resetUsageAnalyticsForTests, startUsageAnalytics } =
    await import('../tracker');
const { trackUsage } = await import('../index');

interface Sent {
    type: string;
    payload: Record<string, unknown>;
}

const sent: Sent[] = [];

const CONFIG: AnalyticsSharedProps = {
    scriptUrl: 'https://umami.example.org/script.js',
    hostUrl: 'https://umami.example.org',
    websiteId: '11111111-2222-4333-8444-555555555555',
    domain: 'localhost',
    pseudonym: 'a'.repeat(32),
    audience: 'member',
    recorderUrl: null,
    excludedPaths: ['/perfil', '/mensajes/*'],
    groupedPaths: ['/miembros/*'],
};

/**
 * Umami's tracker as far as this code sees it: every call builds the base payload, hands it to the
 * `data-before-send` function synchronously and "sends" what it returns.
 */
function fakeUmami(): void {
    const base = (): Record<string, unknown> => ({
        website: CONFIG.websiteId,
        hostname: 'localhost',
        url: `${window.location.origin}/stale?token=x`,
        referrer: `${window.location.origin}/old`,
        title: 'Tab title with a name',
    });
    const emit = (type: string, payload: Record<string, unknown>): Promise<void> => {
        const result = window.usageAnalyticsBeforeSend?.(type, payload);
        if (result) {
            sent.push({ type, payload: result as Record<string, unknown> });
        }

        return Promise.resolve();
    };

    window.umami = {
        track: (nameOrBuilder: unknown, data?: Record<string, unknown>) => {
            if (typeof nameOrBuilder === 'function') {
                return emit('event', nameOrBuilder(base()));
            }

            return emit('event', { ...base(), name: nameOrBuilder, data });
        },
        identify: (id: string, data?: Record<string, unknown>) =>
            emit('identify', { ...base(), id, data }),
    } as UmamiTracker;
}

function fire(name: string, detail: Record<string, unknown>): unknown {
    let result: unknown;
    for (const handler of handlers[name] ?? []) {
        result = handler({ detail });
    }

    return result;
}

function navigate(
    url: string,
    component: string,
    analytics: AnalyticsSharedProps | null,
    type = 'visit'
): void {
    fire('navigate', { page: { url, component, props: { analytics } }, type });
}

/** Lets the scripts load and the queue run */
async function settle(): Promise<void> {
    for (let i = 0; i < 3; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
}

function scripts(): HTMLScriptElement[] {
    return [...document.head.querySelectorAll('script')];
}

describe('usage analytics tracker', () => {
    beforeEach(() => {
        sent.length = 0;
        document.head.innerHTML = '';
        for (const key of Object.keys(handlers)) {
            delete handlers[key];
        }
        resetUsageAnalyticsForTests();
        setModulePageMapping({ Forum: 'forum' });
        fakeUmami();
        startUsageAnalytics();
    });

    afterEach(() => {
        delete window.umami;
        window.history.replaceState(null, '', '/');
    });

    it('loads nothing while the page has no analytics', async () => {
        navigate('/eventos', 'Events/Index', null, 'initial');
        await settle();

        expect(scripts()).toHaveLength(0);
        expect(sent).toHaveLength(0);
    });

    it('loads the tracker with automatic tracking off and the barrier in place', async () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        await settle();

        const [script] = scripts();
        expect(script?.src).toBe(CONFIG.scriptUrl);
        expect(script?.defer).toBe(true);
        expect(script?.getAttribute('data-website-id')).toBe(CONFIG.websiteId);
        expect(script?.getAttribute('data-host-url')).toBe(CONFIG.hostUrl);
        expect(script?.getAttribute('data-auto-track')).toBe('false');
        expect(script?.getAttribute('data-do-not-track')).toBe('true');
        expect(script?.getAttribute('data-domains')).toBe('localhost');
        expect(script?.getAttribute('data-before-send')).toBe('usageAnalyticsBeforeSend');
    });

    it('sends the clean visit, then a page event with module, page and audience', async () => {
        navigate('/foro/hilos?orden=nuevos#x', 'Forum/Threads/Index', CONFIG, 'initial');
        await settle();

        expect(sent.map((entry) => entry.type)).toEqual(['identify', 'event', 'event']);
        expect(sent[0]?.payload).toMatchObject({
            id: CONFIG.pseudonym,
            data: { audience: 'member' },
        });
        expect(sent[1]?.payload).toMatchObject({
            url: '/foro/hilos',
            title: 'Forum/Threads/Index',
        });
        expect(sent[1]?.payload.name).toBeUndefined();
        expect(sent[2]?.payload).toMatchObject({
            name: 'page',
            url: '/foro/hilos',
            title: 'Forum/Threads/Index',
            data: { module: 'forum', page: 'Forum/Threads/Index', audience: 'member' },
        });
    });

    it('never sends the tab title, a query or the old address', async () => {
        navigate('/eventos?email=ana@example.org', 'Events/Index', CONFIG, 'initial');
        await settle();

        expect(sent.length).toBeGreaterThan(0);
        for (const entry of sent) {
            expect(JSON.stringify(entry.payload)).not.toContain('Tab title');
            expect(JSON.stringify(entry.payload)).not.toContain('email');
            expect(JSON.stringify(entry.payload)).not.toContain('token');
        }
    });

    it('gives each visit the previous page as its referrer', async () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        navigate('/miembros/ana-garcia', 'Profiles/Show', CONFIG);
        navigate('/articulos', 'Articles/Index', CONFIG);
        await settle();

        const visits = sent.filter(
            (entry) => entry.type === 'event' && entry.payload.name === undefined
        );
        expect(visits.map((entry) => [entry.payload.url, entry.payload.referrer])).toEqual([
            ['/eventos', ''],
            ['/miembros/*', '/eventos'],
            ['/articulos', '/miembros/*'],
        ]);
    });

    it('sends nothing from an excluded page, nor names it as a referrer', async () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        navigate('/mensajes/0190a8d2-7c1e-7cc4-9f3e-0123456789ab', 'Messaging/Show', CONFIG);
        navigate('/articulos', 'Articles/Index', CONFIG);
        await settle();

        expect(JSON.stringify(sent)).not.toContain('mensajes');
        const last = sent.filter((entry) => entry.payload.name === undefined).at(-1);
        expect(last?.payload).toMatchObject({ url: '/articulos', referrer: '' });
    });

    it('identifies again only when the audience or the pseudonym changes', async () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        navigate('/articulos', 'Articles/Index', CONFIG);
        navigate('/articulos', 'Articles/Index', { ...CONFIG, audience: 'socio' });
        await settle();

        expect(sent.filter((entry) => entry.type === 'identify')).toHaveLength(2);
    });

    it('lets only visits, events and identify calls of a measured page through', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        expect(beforeSend('performance', { url: '/eventos' })).toBe(false);
        expect(beforeSend('error', { url: '/eventos' })).toBe(false);
        expect(beforeSend('event', { name: 'bad name with spaces' })).toBe(false);
        expect(beforeSend('event', { name: 'x' })).toMatchObject({
            url: '/eventos',
            title: 'Events/Index',
        });

        navigate('/perfil', 'Profile/Show', null);
        expect(beforeSend('event', { name: 'x' })).toBe(false);
    });

    it('keeps event data flat and short', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        const result = beforeSend('event', {
            name: 'x',
            data: {
                ok: 'a'.repeat(300),
                n: 2,
                b: true,
                nested: { a: 1 },
                'bad key!': 'x',
                nan: Number.NaN,
            },
        });

        expect(result && result.data).toEqual({ ok: 'a'.repeat(100), n: 2, b: true });
    });

    it('lets modules track a use with the page they are on', async () => {
        navigate('/foro', 'Forum/Index', CONFIG, 'initial');
        await settle();
        sent.length = 0;

        trackUsage('forum.thread.followed', { category: 'rol', page: 'overwritten' });
        await settle();

        expect(sent).toHaveLength(1);
        expect(sent[0]?.payload).toMatchObject({
            name: 'forum.thread.followed',
            url: '/foro',
            data: { category: 'rol', module: 'forum', page: 'Forum/Index', audience: 'member' },
        });
    });

    it('does nothing for modules while the page is not measured', async () => {
        navigate('/perfil', 'Profile/Show', null, 'initial');
        trackUsage('forum.thread.followed');
        await settle();

        expect(sent).toHaveLength(0);
    });

    it('sends nothing when the browser asks not to be tracked', async () => {
        Object.defineProperty(navigator, 'globalPrivacyControl', {
            value: true,
            configurable: true,
        });
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        await settle();

        expect(scripts()).toHaveLength(0);
        Object.defineProperty(navigator, 'globalPrivacyControl', {
            value: undefined,
            configurable: true,
        });
    });

    it('stays silent when the tracker is blocked', async () => {
        delete window.umami;
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');
        await settle();

        expect(() => trackUsage('x')).not.toThrow();
        await settle();
        expect(sent).toHaveLength(0);
    });

    describe('heatmaps', () => {
        const HEATMAP = { ...CONFIG, recorderUrl: 'https://umami.example.org/recorder.js' };

        it('loads the recorder only on a page with a heatmap and a plain address', async () => {
            window.history.replaceState(null, '', '/eventos?page=2');
            navigate('/eventos?page=2', 'Events/Index', HEATMAP, 'initial');
            await settle();
            expect(scripts().map((script) => script.src)).toEqual([CONFIG.scriptUrl]);

            resetUsageAnalyticsForTests();
            document.head.innerHTML = '';
            startUsageAnalytics();
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            expect(scripts().map((script) => script.src)).toEqual([
                CONFIG.scriptUrl,
                HEATMAP.recorderUrl,
            ]);
            expect(scripts()[1]?.getAttribute('data-website-id')).toBe(CONFIG.websiteId);
        });

        it('leaves a recorded page by loading the next one in full', async () => {
            const assign = vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            const cancelled = fire('before', {
                visit: {
                    method: 'get',
                    prefetch: false,
                    url: new URL('/articulos?x=1', window.location.origin),
                },
            });

            expect(cancelled).toBe(false);
            expect(assign).toHaveBeenCalledWith(`${window.location.origin}/articulos?x=1`);
        });

        it('lets the same page ask for fresh data and cancels prefetching', async () => {
            const assign = vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            expect(
                fire('before', {
                    visit: {
                        method: 'get',
                        prefetch: false,
                        url: new URL('/eventos', window.location.origin),
                    },
                })
            ).toBeUndefined();
            expect(
                fire('before', {
                    visit: {
                        method: 'get',
                        prefetch: true,
                        url: new URL('/foro', window.location.origin),
                    },
                })
            ).toBe(false);
            expect(assign).not.toHaveBeenCalled();
        });

        it('blocks the recorder and loads in full when a form lands on another page', async () => {
            const assign = vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            const app = document.createElement('div');
            app.id = 'app';
            document.body.appendChild(app);
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            const pushState = window.history.pushState;
            fire('before', {
                visit: {
                    method: 'post',
                    prefetch: false,
                    url: new URL('/inscripciones', window.location.origin),
                },
            });
            fire('beforeUpdate', { page: { url: '/eventos' } });
            expect(assign).not.toHaveBeenCalled();

            fire('beforeUpdate', { page: { url: '/perfil?tab=x' } });
            expect(assign).toHaveBeenCalledWith(`${window.location.origin}/perfil?tab=x`);
            expect(app.classList.contains('rr-block')).toBe(true);

            // leaveRecordedPage() set no-ops on the instance: the prototype's methods come back
            delete (window.history as unknown as Record<string, unknown>).pushState;
            delete (window.history as unknown as Record<string, unknown>).replaceState;
            expect(window.history.pushState).toBe(pushState);
            app.remove();
        });

        it('does nothing special without the recorder', async () => {
            const assign = vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            await settle();

            expect(
                fire('before', {
                    visit: {
                        method: 'get',
                        prefetch: false,
                        url: new URL('/foro', window.location.origin),
                    },
                })
            ).toBeUndefined();
            expect(assign).not.toHaveBeenCalled();
        });
    });
});
