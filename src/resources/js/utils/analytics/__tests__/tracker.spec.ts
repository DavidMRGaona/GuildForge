// Scripts are never fetched: happy-dom announces each one as loaded
// @vitest-environment-options {"settings":{"disableJavaScriptFileLoading":true,"handleDisabledFileLoadingAsSuccess":true}}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { AnalyticsSharedProps } from '@/types/analytics';
import type { UmamiTracker } from '../tracker';
import { setModulePageMapping } from '@/utils/resolveModulePage';
import { resetErrorLimitsForTests } from '../errors';

type Handler = (event: { detail: Record<string, unknown> }) => unknown;
const handlers: Record<string, Handler[]> = {};

// The component Inertia is drawing now (`usePage().component`); empty while nothing is
let drawnComponent = '';
let drawnUrl = '';
let drawnFails = false;

vi.mock(
    '@inertiajs/vue3',
    (): {
        router: { on: (name: string, callback: Handler) => () => undefined };
        usePage: () => { component: string; url: string };
    } => ({
        usePage: (): { component: string; url: string } => {
            if (drawnFails) {
                throw new Error('no page');
            }

            return { component: drawnComponent, url: drawnUrl };
        },
        router: {
            on: (name: string, callback: Handler): (() => undefined) => {
                (handlers[name] ??= []).push(callback);

                return () => undefined;
            },
        },
    })
);

const {
    beforeSend,
    bucketOf,
    fullNavigation,
    recordUsage,
    reportError,
    resetUsageAnalyticsForTests,
    startUsageAnalytics,
    trackedVisitsForTests,
} = await import('../tracker');
const { trackFilter, trackUsage } = await import('../index');
const { recordUsageForPage } = await import('../tracker');
const { trackSearch } = await import('../search');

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
    captureErrors: true,
    excludedPaths: ['/perfil', '/mensajes/*'],
    groupedPaths: ['/miembros/*'],
    events: {
        'core.page.viewed': {},
        'core.search.more': {},
        // As the server's catalogue declares them (CoreUsageEvents)
        'core.filter.applied': { filter: { type: 'key' }, value: { type: 'key' } },
        'core.search.performed': {
            scope: { type: 'key' },
            results_bucket: { type: 'bucket' },
            length_bucket: { type: 'choice', choices: ['1-2', '3-5', '6-10', '11-20', '21+'] },
            term: { type: 'text', maxLength: 50 },
        },
        'forum.thread.followed': { category: { type: 'choice', choices: ['rol', 'wargames'] } },
        'forum.post.shared': {
            replies: { type: 'bucket' },
            first: { type: 'boolean' },
            term: { type: 'text', maxLength: 10 },
            resource: { type: 'key' },
        },
    },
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
        captureException: (error: unknown) => {
            const caught = error as Error;

            return emit('error', {
                website: CONFIG.websiteId,
                name: caught.name,
                message: caught.message,
                stack: caught.stack ?? '',
                handled: true,
                url: '/stale',
            });
        },
    } as UmamiTracker;
}

function fire(name: string, detail: Record<string, unknown>): unknown {
    let result: unknown;
    for (const handler of handlers[name] ?? []) {
        result = handler({ detail });
    }

    return result;
}

let visitIds = 0;

/** A visit as Inertia makes it: a server visit passes `before` first */
function serverVisit(url: string, only: string[] = []): string {
    const id = `server-${++visitIds}`;
    fire('before', {
        visit: {
            id,
            only,
            except: [],
            method: 'get',
            prefetch: false,
            url: new URL(url, window.location.origin),
        },
    });

    return id;
}

function navigate(
    url: string,
    component: string,
    analytics: AnalyticsSharedProps | null,
    type = 'visit'
): void {
    const visitId = type === 'visit' ? serverVisit(url) : undefined;
    fire('navigate', { page: { url, component, props: { analytics } }, type, visitId });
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
        resetErrorLimitsForTests();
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
            name: 'core.page.viewed',
            url: '/foro/hilos',
            title: 'Forum/Threads/Index',
            data: {
                module: 'forum',
                page: 'Forum/Threads/Index',
                audience: 'member',
                origin: 'person',
            },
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
        expect(beforeSend('event', { name: 'core.search.more' })).toMatchObject({
            url: '/eventos',
            title: 'Events/Index',
        });

        navigate('/perfil', 'Profile/Show', null);
        expect(beforeSend('event', { name: 'core.search.more' })).toBe(false);
    });

    it('lets only events the catalogue declares for the browser through', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        expect(beforeSend('event', { name: 'forum.thread.created' })).toBe(false);
        expect(beforeSend('event', { name: 'page' })).toBe(false);
        expect(beforeSend('event', { name: 'toString' })).toBe(false);
        expect(beforeSend('event', { name: '__proto__' })).toBe(false);
    });

    it('keeps only declared properties that fit their type, and the page ones', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        const result = beforeSend('event', {
            name: 'forum.post.shared',
            data: {
                replies: 7,
                first: 'yes',
                term: '  hola\u202E  mundo de los juegos ',
                resource: 'Bad Key',
                email: 'ana@example.org',
                module: 'forum',
                page: 'Forum/Index',
                audience: 'member',
                origin: 'person',
            },
        });

        expect(result && result.data).toEqual({
            replies: '6-20',
            term: 'hola mundo',
            module: 'core',
            page: 'Events/Index',
            audience: 'member',
            origin: 'person',
        });
    });

    it('takes the page, module, audience and origin from the measured page, never the caller', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        const event = beforeSend('event', {
            name: 'core.search.more',
            data: { module: 'evil', page: 'Ana García', audience: 'staff', origin: 'system' },
        });
        const identify = beforeSend('identify', {
            id: 'a'.repeat(32),
            data: { audience: 'staff' },
        });

        expect(event && event.data).toEqual({
            module: 'core',
            page: 'Events/Index',
            audience: 'member',
            origin: 'person',
        });
        expect(identify && identify.data).toEqual({ audience: 'member' });
    });

    it('keeps nothing but the audience on an identify call', () => {
        navigate('/eventos', 'Events/Index', CONFIG, 'initial');

        const result = beforeSend('identify', {
            id: 'a'.repeat(32),
            data: { audience: 'member', email: 'ana@example.org' },
        });

        expect(result && result.data).toEqual({ audience: 'member' });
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
            data: {
                category: 'rol',
                module: 'forum',
                page: 'Forum/Index',
                audience: 'member',
                origin: 'person',
            },
        });
    });

    it('leaves the core and the panel events to the core', async () => {
        navigate('/buscar', 'Search/Index', CONFIG, 'initial');
        await settle();
        sent.length = 0;

        trackUsage('core.search.performed', { scope: 'all', term: 'lo que alguien escribió' });
        trackUsage('panel.tag.created');
        await settle();
        expect(sent).toHaveLength(0);

        recordUsage('core.search.performed', {
            scope: 'all',
            results_bucket: 3,
            term: 'warhammer',
        });
        await settle();
        expect(sent[0]?.payload.data).toMatchObject({
            scope: 'all',
            results_bucket: '2-5',
            term: 'warhammer',
        });
    });

    it('never lets a search term that may name someone through', async () => {
        navigate('/buscar', 'Search/Index', CONFIG, 'initial');
        await settle();
        sent.length = 0;

        for (const term of [
            'ana@example.org',
            'llamar al 6001234567',
            'https://example.org',
            'Ab3dEfGhIjKlMnOpQrStUv',
        ]) {
            recordUsage('core.search.performed', { scope: 'all', term });
        }
        await settle();

        expect(sent).toHaveLength(4);
        for (const entry of sent) {
            expect(entry.payload.data).not.toHaveProperty('term');
        }
    });

    it('drops an undeclared use and undeclared values', async () => {
        navigate('/foro', 'Forum/Index', CONFIG, 'initial');
        await settle();
        sent.length = 0;

        trackUsage('forum.thread.unknown', { category: 'rol' });
        trackUsage('forum.thread.followed', { category: 'Ana García', email: 'ana@example.org' });
        await settle();

        expect(sent).toHaveLength(1);
        expect(sent[0]?.payload.data).toEqual({
            module: 'forum',
            page: 'Forum/Index',
            audience: 'member',
            origin: 'person',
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

    describe('pages that replace the current one', () => {
        function replaced(
            url: string,
            component: string,
            analytics: AnalyticsSharedProps | null,
            visitId: string,
            partial = false
        ): void {
            fire('before', {
                visit: {
                    id: visitId,
                    only: partial ? ['notices'] : [],
                    except: [],
                    method: 'get',
                    prefetch: false,
                    url: new URL(url, window.location.origin),
                },
            });
            fire('success', { page: { url, component, props: { analytics } }, visitId });
        }

        function visits(): Array<Record<string, unknown>> {
            return sent
                .filter((entry) => entry.type === 'event' && entry.payload.name === undefined)
                .map((entry) => entry.payload);
        }

        it('counts a visit that replaces the page with another one', async () => {
            navigate('/encuestas', 'Surveys/Index', CONFIG, 'initial');
            replaced('/encuestas/tendencias?anio=2026', 'Surveys/Trends', CONFIG, 'v1');
            await settle();

            expect(visits().map((visit) => [visit.url, visit.referrer, visit.title])).toEqual([
                ['/encuestas', '', 'Surveys/Index'],
                ['/encuestas/tendencias', '/encuestas', 'Surveys/Trends'],
            ]);
        });

        it('counts nothing for fresh data of the same page, nor for a partial reload', async () => {
            navigate('/encuestas/tendencias', 'Surveys/Trends', CONFIG, 'initial');
            replaced('/encuestas/tendencias?anio=2025', 'Surveys/Trends', CONFIG, 'v1');
            replaced('/encuestas/tendencias', 'Surveys/Trends', CONFIG, 'v2', true);
            await settle();

            expect(visits()).toHaveLength(1);
        });

        it('lets navigate count the visits it handles, never twice', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            fire('before', {
                visit: {
                    id: 'v1',
                    only: [],
                    except: [],
                    method: 'get',
                    prefetch: false,
                    url: new URL('/articulos', window.location.origin),
                },
            });
            fire('navigate', {
                page: {
                    url: '/articulos',
                    component: 'Articles/Index',
                    props: { analytics: CONFIG },
                },
                type: 'visit',
                visitId: 'v1',
            });
            fire('success', {
                page: {
                    url: '/articulos',
                    component: 'Articles/Index',
                    props: { analytics: CONFIG },
                },
                visitId: 'v1',
            });
            await settle();

            expect(visits()).toHaveLength(2);
        });

        describe('instant visits (the `component` option)', () => {
            /** Inertia swaps in a placeholder page of the target's component, then asks the server */
            function instantVisit(
                url: string,
                component: string | string[],
                visitId: string,
                extra: Record<string, unknown> = {}
            ): void {
                fire('before', {
                    visit: {
                        id: visitId,
                        only: [],
                        except: [],
                        method: 'get',
                        prefetch: false,
                        component,
                        url: new URL(url, window.location.origin),
                        ...extra,
                    },
                });
                // The placeholder carries props copied from the page being left, `analytics` too
                fire('navigate', {
                    page: {
                        url,
                        component: Array.isArray(component) ? 'Events/Show' : component,
                        props: { analytics: CONFIG },
                    },
                    type: 'visit',
                    visitId,
                });
            }

            it('never counts the placeholder, and counts the real answer once', async () => {
                const answer = { ...CONFIG, audience: 'guest' as const };
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                instantVisit('/eventos/campeonato', 'Events/Show', 'i1');
                await settle();

                expect(visits().map((visit) => visit.title)).toEqual(['Events/Index']);

                fire('success', {
                    page: {
                        url: '/eventos/campeonato',
                        component: 'Events/Show',
                        props: { analytics: answer },
                    },
                    visitId: 'i1',
                });
                fire('finish', { visit: { id: 'i1' } });
                await settle();

                expect(visits().map((visit) => [visit.url, visit.referrer, visit.title])).toEqual([
                    ['/eventos', '', 'Events/Index'],
                    ['/eventos/campeonato', '/eventos', 'Events/Show'],
                ]);
                expect(trackedVisitsForTests()).toBe(0);
            });

            it('counts the page the server really answered with, not the placeholder', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                instantVisit('/eventos/campeonato', 'Events/Show', 'i1');
                fire('success', {
                    page: {
                        url: '/iniciar-sesion',
                        component: 'Auth/Login',
                        props: { analytics: CONFIG },
                    },
                    visitId: 'i1',
                });
                await settle();

                expect(visits().map((visit) => visit.title)).toEqual([
                    'Events/Index',
                    'Auth/Login',
                ]);
            });

            it('counts an instant visit that replaces the page and ends with validation errors', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                instantVisit('/eventos/campeonato', 'Events/Show', 'i1', { replace: true });
                await settle();
                expect(visits().map((visit) => visit.title)).toEqual(['Events/Index']);

                fire('error', {
                    errors: { name: 'required' },
                    page: {
                        url: '/eventos/campeonato',
                        component: 'Events/Show',
                        props: { analytics: CONFIG },
                    },
                    visitId: 'i1',
                });
                fire('finish', { visit: { id: 'i1' } });
                await settle();

                expect(visits().map((visit) => visit.title)).toEqual([
                    'Events/Index',
                    'Events/Show',
                ]);
                expect(trackedVisitsForTests()).toBe(0);
            });

            it('ignores an error without a page', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                fire('error', { errors: {}, visitId: 'nada' });
                await settle();

                expect(visits()).toHaveLength(1);
            });

            it('treats an array of components as a plain visit (Inertia refuses it)', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                instantVisit('/eventos/campeonato', ['Events/Show', 'Events/Other'], 'i1');
                fire('success', {
                    page: {
                        url: '/eventos/campeonato',
                        component: 'Events/Show',
                        props: { analytics: CONFIG },
                    },
                    visitId: 'i1',
                });
                await settle();

                expect(visits().map((visit) => visit.title)).toEqual([
                    'Events/Index',
                    'Events/Show',
                ]);
            });

            it('follows nothing for the prefetch of an instant visit', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                fire('before', {
                    visit: {
                        id: 'p1',
                        only: [],
                        except: [],
                        method: 'get',
                        prefetch: true,
                        component: 'Events/Show',
                        url: new URL('/eventos/campeonato', window.location.origin),
                    },
                });
                // Were it followed as an instant visit, its placeholder would be ignored and its answer
                // counted as a page of its own: here nothing waits for it
                fire('navigate', {
                    page: {
                        url: '/eventos/campeonato',
                        component: 'Events/Show',
                        props: { analytics: CONFIG },
                    },
                    type: 'visit',
                    visitId: 'p1',
                });
                await settle();

                expect(trackedVisitsForTests()).toBe(0);
                expect(visits().map((visit) => visit.title)).toEqual(['Events/Index']);
            });

            it('counts nothing for an instant visit that never gets an answer', async () => {
                navigate('/eventos', 'Events/Index', CONFIG, 'initial');
                instantVisit('/eventos/campeonato', 'Events/Show', 'i1');
                fire('finish', { visit: { id: 'i1' } });
                await settle();

                expect(visits().map((visit) => visit.title)).toEqual(['Events/Index']);
                expect(trackedVisitsForTests()).toBe(0);
            });
        });

        it('takes the new pseudonym and audience after signing out on the same page', async () => {
            const guest = { ...CONFIG, pseudonym: 'b'.repeat(32), audience: 'guest' as const };
            navigate('/', 'Home', CONFIG, 'initial');
            replaced('/', 'Home', guest, 'logout');
            await settle();

            const identifies = sent.filter((entry) => entry.type === 'identify');
            expect(identifies.map((entry) => entry.payload.id)).toEqual([
                CONFIG.pseudonym,
                guest.pseudonym,
            ]);
            expect(visits()).toHaveLength(2);
            expect(sent.at(-1)?.payload).toMatchObject({ data: { audience: 'guest' } });
        });
    });

    describe('partial reloads', () => {
        function partial(
            url: string,
            component: string,
            analytics: AnalyticsSharedProps | null,
            visitId: string,
            only: string[]
        ): void {
            fire('before', {
                visit: {
                    id: visitId,
                    only,
                    except: [],
                    method: 'get',
                    prefetch: false,
                    url: new URL(url, window.location.origin),
                },
            });
            fire('success', { page: { url, component, props: { analytics } }, visitId });
            fire('finish', { visit: { id: visitId } });
        }

        it('never takes back who was looking from props the answer did not carry', async () => {
            const guest = { ...CONFIG, pseudonym: 'b'.repeat(32), audience: 'guest' as const };
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            navigate('/', 'Home', guest);
            // Back restores the search with the closed session's props
            navigate('/buscar', 'Search/Index', CONFIG, 'history');
            // «Cargar más»: the answer carries the results only, Inertia keeps the restored props
            partial('/buscar', 'Search/Index', CONFIG, 'more', ['results']);
            await settle();
            sent.length = 0;

            trackUsage('forum.thread.followed');
            await settle();

            expect(sent[0]?.payload).toMatchObject({ data: { audience: 'guest' } });
        });

        it('takes who is looking from an answer that carries it, without a new visit', async () => {
            const socio = { ...CONFIG, audience: 'socio' as const };
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            partial('/buscar', 'Search/Index', socio, 'reload', ['analytics']);
            await settle();
            sent.length = 0;

            trackUsage('forum.thread.followed');
            await settle();

            expect(sent.filter((entry) => entry.payload.name === undefined)).toHaveLength(0);
            expect(sent[0]?.payload).toMatchObject({ data: { audience: 'socio' } });
        });

        it('counts a partial reload that lands on another page as a visit', async () => {
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            const guest = { ...CONFIG, pseudonym: 'b'.repeat(32), audience: 'guest' as const };
            // The session expired: the partial reload is answered by the sign-in page
            partial('/iniciar-sesion', 'Auth/Login', guest, 'more', ['results']);
            await settle();

            expect(sent.at(-1)?.payload).toMatchObject({
                url: '/iniciar-sesion',
                data: { page: 'Auth/Login', audience: 'guest' },
            });
        });

        it('never keeps a prefetch nor a cancelled visit', async () => {
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            fire('before', {
                visit: {
                    id: 'hover',
                    only: [],
                    except: [],
                    method: 'get',
                    prefetch: true,
                    url: new URL('/eventos', window.location.origin),
                },
            });
            for (const handler of handlers['before'] ?? []) {
                handler({
                    detail: {
                        visit: {
                            id: 'cancelled',
                            only: [],
                            except: [],
                            method: 'get',
                            prefetch: false,
                            url: new URL('/foro', window.location.origin),
                        },
                    },
                    defaultPrevented: true,
                } as unknown as { detail: Record<string, unknown> });
            }
            await settle();

            expect(trackedVisitsForTests()).toBe(0);
        });

        it('forgets every visit once it ends', () => {
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            fire('before', {
                visit: {
                    id: 'a',
                    only: ['results'],
                    except: [],
                    method: 'get',
                    prefetch: false,
                    url: new URL('/buscar', window.location.origin),
                },
            });
            const b = serverVisit('/eventos');
            fire('navigate', {
                page: { url: '/eventos', component: 'Events/Index', props: { analytics: CONFIG } },
                type: 'visit',
                visitId: b,
            });
            fire('finish', { visit: { id: 'a' } });
            fire('finish', { visit: { id: b } });

            expect(trackedVisitsForTests()).toBe(0);
        });
    });

    describe('pages changed in the browser alone', () => {
        /** `router.push()`: Inertia fires `navigate` and then `clientVisit`, never `before` */
        function push(
            url: string,
            component: string,
            analytics: AnalyticsSharedProps | null,
            visitId: string
        ): void {
            const page = { url, component, props: { analytics } };
            fire('navigate', { page, type: 'visit', visitId });
            fire('clientVisit', { page, replace: false, visitId });
        }

        it('counts another page with who the server said was looking', async () => {
            navigate('/perfil-publico', 'Profiles/Index', CONFIG, 'initial');
            push('/perfil-publico/editar', 'Profiles/Edit', { ...CONFIG, audience: 'staff' }, 'c1');
            fire('clientVisit', {
                page: {
                    url: '/perfil-publico/editar',
                    component: 'Profiles/Edit',
                    props: { analytics: CONFIG },
                },
                replace: true,
                visitId: 'c2',
            });
            await settle();

            const visits = sent.filter(
                (entry) => entry.type === 'event' && entry.payload.name === undefined
            );
            expect(visits.map((entry) => entry.payload.url)).toEqual([
                '/perfil-publico',
                '/perfil-publico/editar',
            ]);
            expect(sent.at(-1)?.payload).toMatchObject({ data: { audience: 'member' } });
        });

        it('never sends the pseudonym of props the browser carried over', async () => {
            const guest = { ...CONFIG, pseudonym: 'b'.repeat(32), audience: 'guest' as const };
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            navigate('/', 'Home', guest);
            navigate('/eventos', 'Events/Index', CONFIG, 'history');
            // A push from the restored page keeps its props: the closed session's
            push('/eventos/filtros', 'Events/Filters', CONFIG, 'c1');
            await settle();

            const identifies = sent.filter((entry) => entry.type === 'identify');
            expect(identifies.at(-1)?.payload.id).toBe(guest.pseudonym);
            expect(JSON.stringify(sent.slice(2))).not.toContain(CONFIG.pseudonym as string);
        });

        it('never loads the recorder on a page the browser made alone', async () => {
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            window.history.replaceState(null, '', '/foro');
            push(
                '/foro',
                'Forum/Index',
                { ...CONFIG, recorderUrl: 'https://umami.example.org/recorder.js' },
                'c1'
            );
            await settle();

            expect(scripts().map((script) => script.src)).toEqual([CONFIG.scriptUrl]);
        });
    });

    describe('Back and Forward', () => {
        it('never sends the pseudonym or audience the history restores', async () => {
            const guest = { ...CONFIG, pseudonym: 'b'.repeat(32), audience: 'guest' as const };
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            // Signing out answers with a new session
            navigate('/', 'Home', guest);
            // Back restores the page as it was, props of the closed session included
            navigate('/eventos', 'Events/Index', CONFIG, 'history');
            await settle();

            expect(sent.filter((entry) => entry.type === 'identify').at(-1)?.payload.id).toBe(
                guest.pseudonym
            );
            const last = sent.at(-1)?.payload;
            expect(last).toMatchObject({ url: '/eventos', data: { audience: 'guest' } });
            expect(JSON.stringify(sent.slice(2))).not.toContain(CONFIG.pseudonym as string);
        });

        it('sends nothing when the latest answer said nothing may be measured', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            // Impersonating from here on: the server answers null on a page that is measured
            navigate('/articulos', 'Articles/Index', null);
            await settle();
            sent.length = 0;

            navigate('/eventos', 'Events/Index', CONFIG, 'history');
            await settle();

            expect(sent).toHaveLength(0);
        });

        it('counts a full load through Back with what the server served the document with', async () => {
            const served = { ...CONFIG, pseudonym: 'c'.repeat(32), audience: 'socio' as const };
            resetUsageAnalyticsForTests();
            for (const key of Object.keys(handlers)) {
                delete handlers[key];
            }
            const page = document.createElement('script');
            page.setAttribute('data-page', 'app');
            page.setAttribute('type', 'application/json');
            page.textContent = JSON.stringify({ props: { analytics: served } });
            document.body.appendChild(page);
            startUsageAnalytics();

            // Inertia draws the page the history kept, with the props of an older session
            navigate('/eventos', 'Events/Index', CONFIG, 'history');
            await settle();
            page.remove();

            expect(sent.filter((entry) => entry.type === 'identify').at(-1)?.payload.id).toBe(
                served.pseudonym
            );
            expect(sent.at(-1)?.payload).toMatchObject({
                url: '/eventos',
                data: { audience: 'socio' },
            });
        });

        it('keeps measuring after a page that is never measured', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            navigate('/perfil', 'Profile/Show', null);
            await settle();
            sent.length = 0;

            navigate('/eventos', 'Events/Index', CONFIG, 'history');
            await settle();

            expect(sent.at(-1)?.payload).toMatchObject({ url: '/eventos', referrer: '' });
        });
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

        it('counts the page after a form once: the full load does, the page Inertia draws does not', async () => {
            vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();
            sent.length = 0;

            fire('beforeUpdate', { page: { url: '/inscripciones/gracias' } });
            fire('navigate', {
                page: {
                    url: '/inscripciones/gracias',
                    component: 'Registrations/Thanks',
                    props: { analytics: CONFIG },
                },
                type: 'visit',
                visitId: 'v1',
            });
            await settle();

            expect(sent).toHaveLength(0);

            delete (window.history as unknown as Record<string, unknown>).pushState;
            delete (window.history as unknown as Record<string, unknown>).replaceState;
        });

        it('never loads the recorder when the browser asks not to be tracked', async () => {
            Object.defineProperty(navigator, 'doNotTrack', { value: '1', configurable: true });
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            expect(scripts()).toHaveLength(0);
            Object.defineProperty(navigator, 'doNotTrack', { value: null, configurable: true });
        });

        it('forgets the visit it cancels to load the next page in full', async () => {
            vi.spyOn(fullNavigation, 'assign').mockImplementation(() => undefined);
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', HEATMAP, 'initial');
            await settle();

            serverVisit('/articulos');

            expect(trackedVisitsForTests()).toBe(0);
        });

        it('never takes the recorder from a history entry the browser pushed', async () => {
            window.history.replaceState(null, '', '/eventos');
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            window.history.replaceState(null, '', '/foro');
            // Back to an entry `router.push()` left with the props of a page that had a heatmap
            navigate('/foro', 'Forum/Index', HEATMAP, 'history');
            await settle();

            expect(scripts().map((script) => script.src)).toEqual([CONFIG.scriptUrl]);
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
    describe('browser errors', () => {
        const ownStack = (): string =>
            `TypeError: x\n    at render (${window.location.origin}/build/abc.js:10:20)`;

        function uncaught(): Record<string, unknown> {
            return {
                website: CONFIG.websiteId,
                name: 'TypeError',
                message: "Cannot read properties of undefined (reading 'ana@example.org')",
                stack: ownStack(),
                handled: false,
                url: '/stale?token=1',
            };
        }

        it('asks Umami to capture errors only while the setting is on', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            await settle();
            expect(scripts()[0]?.getAttribute('data-errors')).toBe('true');

            resetUsageAnalyticsForTests();
            document.head.innerHTML = '';
            startUsageAnalytics();
            navigate('/eventos', 'Events/Index', { ...CONFIG, captureErrors: false }, 'initial');
            await settle();
            expect(scripts()[0]?.getAttribute('data-errors')).toBe('false');
        });

        it('sends an error of a measured page reduced to type, shape and own frames', () => {
            navigate('/foro/hilos?q=ana@example.org', 'Forum/Threads/Index', CONFIG, 'initial');

            const result = beforeSend('error', uncaught());

            expect(result).toMatchObject({
                name: 'TypeError',
                message: 'Cannot read properties of undefined',
                stack: 'at /build/abc.js:10:20',
                url: '/foro/hilos',
                tags: { module: 'forum', page: 'Forum/Threads/Index', audience: 'member' },
            });
            expect(JSON.stringify(result)).not.toContain('ana@example.org');
            expect(JSON.stringify(result)).not.toContain('token');
        });

        it('sends nothing with the setting off', () => {
            navigate('/eventos', 'Events/Index', { ...CONFIG, captureErrors: false }, 'initial');

            expect(beforeSend('error', uncaught())).toBe(false);
        });

        it('sends nothing on an excluded page, impersonating or without the switch', () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            // The server answers null for those: excluded page, impersonation, switch off
            navigate('/perfil', 'Profile/Show', null);

            expect(beforeSend('error', uncaught())).toBe(false);
        });

        it('sends nothing when the browser asks not to be tracked', () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            Object.defineProperty(navigator, 'doNotTrack', { value: '1', configurable: true });
            try {
                expect(beforeSend('error', uncaught())).toBe(false);
            } finally {
                Object.defineProperty(navigator, 'doNotTrack', { value: null, configurable: true });
            }
        });

        it('keeps performance reports closed', () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');

            expect(beforeSend('performance', uncaught())).toBe(false);
        });

        it('cuts a loop of the same error', () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');

            expect(beforeSend('error', uncaught())).not.toBe(false);
            expect(beforeSend('error', uncaught())).toBe(false);
        });

        it('reports an error code caught itself, even with no stack, through Umami', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            const error = new Error('typed by someone: ana@example.org');
            error.stack = '';
            reportError(error);
            await settle();

            expect(sent).toHaveLength(1);
            expect(sent[0]?.type).toBe('error');
            expect(sent[0]?.payload).toMatchObject({
                name: 'Error',
                message: 'Error',
                url: '/eventos',
            });
            expect(JSON.stringify(sent)).not.toContain('ana@');
        });

        it('reports nothing from a page that is not measured or with the setting off', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            await settle();
            navigate('/perfil', 'Profile/Show', null);
            sent.length = 0;

            reportError(new Error('x'));
            await settle();

            expect(sent).toHaveLength(0);
        });
    });
    describe('filters', () => {
        const FILTERED: AnalyticsSharedProps = {
            ...CONFIG,
            filters: { tag: ['torneo', 'campana'], text: null },
        };

        async function applied(): Promise<Sent[]> {
            await settle();

            return sent.filter((entry) => entry.payload.name === 'core.filter.applied');
        }

        it('sends a value of the declared list as it is, with the page and module', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('tag', 'torneo');

            expect((await applied())[0]?.payload).toMatchObject({
                name: 'core.filter.applied',
                url: '/eventos',
                data: {
                    filter: 'tag',
                    value: 'torneo',
                    module: 'core',
                    page: 'Events/Index',
                    audience: 'member',
                },
            });
        });

        it('sends set, never the value, for one outside the list', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('tag', 'ana@example.org');

            const [entry] = await applied();
            expect((entry?.payload.data as Record<string, unknown>).value).toBe('set');
            expect(JSON.stringify(sent)).not.toContain('ana@example.org');
        });

        it('sends set for an open filter, whatever its value', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('text', 'secreto');

            const [entry] = await applied();
            expect(entry?.payload.data).toMatchObject({ filter: 'text', value: 'set' });
            expect(JSON.stringify(sent)).not.toContain('secreto');
        });

        it('sends none when the filter is cleared', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('tag', null);
            trackFilter('text', '');

            const entries = await applied();
            expect(entries.map((entry) => (entry.payload.data as { value: string }).value)).toEqual(
                ['none', 'none']
            );
        });

        it('sends nothing for a filter the page did not declare', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('other', 'torneo');

            expect(await applied()).toHaveLength(0);
        });

        it('sends nothing from a page that declares none, nor takes the last page’s', async () => {
            navigate('/eventos', 'Events/Index', FILTERED, 'initial');
            navigate('/', 'Home', CONFIG);
            await settle();
            sent.length = 0;

            trackFilter('tag', 'torneo');

            expect(await applied()).toHaveLength(0);
        });

        it('sends nothing while the page is not measured', async () => {
            navigate('/eventos', 'Events/Index', null, 'initial');

            trackFilter('tag', 'torneo');

            expect(await applied()).toHaveLength(0);
        });

        it('ignores malformed declarations', async () => {
            const malformed = {
                ...CONFIG,
                filters: { Bad: ['a'], tag: 'torneo', other: [1, 'a'] },
            } as unknown as AnalyticsSharedProps;
            navigate('/eventos', 'Events/Index', malformed, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('Bad', 'a');
            trackFilter('tag', 'torneo');
            trackFilter('other', '1');

            const entries = await applied();
            expect(entries).toHaveLength(1);
            expect(entries[0]?.payload.data).toMatchObject({ filter: 'other', value: 'set' });
        });

        it('drops from a list any value the server would not have allowed', async () => {
            const odd = {
                ...CONFIG,
                filters: {
                    tag: ['ok', 'Ana@example.org', 'two words', 'set', 'none', 'x'.repeat(51)],
                },
            };
            navigate('/eventos', 'Events/Index', odd, 'initial');
            await settle();
            sent.length = 0;

            trackFilter('tag', 'ok');
            trackFilter('tag', 'Ana@example.org');
            trackFilter('tag', 'two words');

            const values = (await applied()).map(
                (entry) => (entry.payload.data as { value: string }).value
            );
            expect(values).toEqual(['ok', 'set', 'set']);
        });
    });

    describe('the site search', () => {
        it('sends what the search page tells, with its ranges, through the catalogue', async () => {
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            trackSearch({ id: 'search-1', scope: 'events', term: 'dragones' }, 3, 'dragones');
            trackSearch({ id: 'search-2', scope: 'all', term: null }, 40, 'a'.repeat(25));
            await settle();

            const searches = sent.filter((entry) => entry.payload.name === 'core.search.performed');
            expect(searches.map((entry) => entry.payload.data)).toEqual([
                {
                    scope: 'events',
                    results_bucket: '2-5',
                    length_bucket: '6-10',
                    term: 'dragones',
                    module: 'core',
                    page: 'Search/Index',
                    audience: 'member',
                    origin: 'person',
                },
                {
                    scope: 'all',
                    results_bucket: '21+',
                    length_bucket: '21+',
                    module: 'core',
                    page: 'Search/Index',
                    audience: 'member',
                    origin: 'person',
                },
            ]);
            // The search's id only keeps it from being counted twice: it never leaves
            expect(JSON.stringify(searches)).not.toContain('search-1');
        });
    });

    describe('events of a page that is being drawn', () => {
        it('goes out once the page is registered', async () => {
            navigate('/', 'Home', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            recordUsageForPage('Search/Index', 'core.search.performed', { scope: 'all' });
            await settle();
            expect(sent).toHaveLength(0);

            navigate('/buscar?q=dragones', 'Search/Index', CONFIG);
            await settle();

            const searches = sent.filter((entry) => entry.payload.name === 'core.search.performed');
            expect(searches).toHaveLength(1);
            expect(searches[0]?.payload).toMatchObject({
                url: '/buscar',
                data: { scope: 'all', module: 'core', page: 'Search/Index' },
            });
        });

        it('goes out at the first page of the document', async () => {
            recordUsageForPage('Search/Index', 'core.search.performed', { scope: 'all' });
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            await settle();

            expect(
                sent.filter((entry) => entry.payload.name === 'core.search.performed')
            ).toHaveLength(1);
        });

        it('is forgotten when another page is registered', async () => {
            recordUsageForPage('Search/Index', 'core.search.performed', { scope: 'all' });
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            navigate('/buscar', 'Search/Index', CONFIG);
            await settle();

            expect(
                sent.filter((entry) => entry.payload.name === 'core.search.performed')
            ).toHaveLength(0);
        });

        it('is never sent from a page that is not measured', async () => {
            recordUsageForPage('Search/Index', 'core.search.performed', { scope: 'all' });
            navigate('/buscar', 'Search/Index', null, 'initial');
            await settle();

            expect(sent).toHaveLength(0);
        });

        it('goes out at once when its page is already on screen', async () => {
            navigate('/buscar', 'Search/Index', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            recordUsageForPage('Search/Index', 'core.search.performed', { scope: 'events' });
            await settle();

            expect(
                sent.filter((entry) => entry.payload.name === 'core.search.performed')
            ).toHaveLength(1);
        });
    });

    describe('trackUsage() while the page is being drawn', () => {
        const SHARED = 'forum.post.shared';

        beforeEach(() => {
            drawnComponent = '';
            drawnUrl = '';
            drawnFails = false;
        });

        afterEach(() => {
            drawnComponent = '';
            drawnUrl = '';
            drawnFails = false;
            vi.useRealTimers();
        });

        const shared = (): Sent[] => sent.filter((entry) => entry.payload.name === SHARED);

        it('goes out once Inertia registers the page, with its module and component', async () => {
            navigate('/', 'Home', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, { first: true });
            await settle();
            expect(shared()).toHaveLength(0);

            navigate('/foro/hilo', 'Forum/Thread', CONFIG);
            await settle();

            expect(shared()).toHaveLength(1);
            expect(shared()[0]?.payload).toMatchObject({
                url: '/foro/hilo',
                data: { first: true, module: 'forum', page: 'Forum/Thread' },
            });
        });

        it('goes out at the first page of the document', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();

            expect(shared()).toHaveLength(1);
        });

        it('goes out at once when the page is already registered', async () => {
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            await settle();

            expect(shared()).toHaveLength(1);
        });

        it('is forgotten when another page is registered', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            navigate('/foro/hilo', 'Forum/Thread', CONFIG);
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('is forgotten when the page is not measured', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            navigate('/foro/hilo', 'Forum/Thread', null, 'initial');
            navigate('/foro/hilo', 'Forum/Thread', CONFIG);
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('sends nothing when analytics is off', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            await settle();

            expect(sent).toHaveLength(0);
        });

        it('still refuses core and panel events', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage('core.search.performed', { scope: 'all' });
            trackUsage('panel.thing.done', {});
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();

            expect(
                sent.filter((entry) => entry.payload.name === 'core.search.performed')
            ).toHaveLength(0);
            expect(
                sent.filter((entry) => String(entry.payload.name).startsWith('panel.'))
            ).toHaveLength(0);
        });

        it('keeps only the latest events up to the cap', async () => {
            drawnComponent = 'Forum/Thread';
            for (let i = 1; i <= 8; i++) {
                trackUsage(SHARED, { replies: i });
            }
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();

            expect(shared()).toHaveLength(5);
        });

        it('waits for its own address when another page of the same component is on screen', async () => {
            navigate('/eventos/a', 'Events/Show', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnComponent = 'Events/Show';
            drawnUrl = '/eventos/b';
            trackUsage(SHARED, {});
            await settle();
            expect(shared()).toHaveLength(0);

            navigate('/eventos/b', 'Events/Show', CONFIG);
            await settle();

            expect(shared()).toHaveLength(1);
            expect(shared()[0]?.payload).toMatchObject({ url: '/eventos/b' });
        });

        it('goes out at once when the page on screen has the same address', async () => {
            navigate('/eventos/a', 'Events/Show', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnComponent = 'Events/Show';
            drawnUrl = '/eventos/a?x=1';
            trackUsage(SHARED, {});
            await settle();

            expect(shared()).toHaveLength(1);
        });

        it('is dropped when the drawn address is excluded', async () => {
            navigate('/eventos', 'Events/Index', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnComponent = 'Profile/Show';
            drawnUrl = '/perfil';
            trackUsage(SHARED, {});
            navigate('/perfil', 'Profile/Show', CONFIG);
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('is forgotten after three seconds', async () => {
            vi.useFakeTimers({ toFake: ['Date'] });
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            vi.setSystemTime(Date.now() + 3001);
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            vi.useRealTimers();
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('is sent as it is when the page cannot be read', async () => {
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            drawnFails = true;
            trackUsage(SHARED, {});
            await settle();
            expect(shared()).toHaveLength(1);

            drawnFails = false;
            drawnComponent = '';
            trackUsage(SHARED, {});
            await settle();
            expect(shared()).toHaveLength(2);
        });

        it('is forgotten when the browser asks not to be tracked', async () => {
            Object.defineProperty(navigator, 'doNotTrack', { value: '1', configurable: true });
            try {
                drawnComponent = 'Forum/Thread';
                trackUsage(SHARED, {});
                navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
                await settle();
            } finally {
                Object.defineProperty(navigator, 'doNotTrack', { value: null, configurable: true });
            }
            navigate('/foro/hilo', 'Forum/Thread', CONFIG);
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('is forgotten while impersonating (the server sends no analytics)', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage(SHARED, {});
            navigate('/foro/hilo', 'Forum/Thread', null, 'initial');
            navigate('/foro/hilo', 'Forum/Thread', CONFIG);
            await settle();

            expect(shared()).toHaveLength(0);
        });

        it('drops an undeclared event and undeclared properties when it goes out', async () => {
            drawnComponent = 'Forum/Thread';
            trackUsage('forum.unknown.thing', {});
            trackUsage(SHARED, { first: true, bogus: 'x' });
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();

            expect(
                sent.filter((entry) => entry.payload.name === 'forum.unknown.thing')
            ).toHaveLength(0);
            expect(shared()).toHaveLength(1);
            expect(JSON.stringify(shared()[0]?.payload)).not.toContain('bogus');
        });

        it('keeps what it was asked for even if the caller changes its data', async () => {
            drawnComponent = 'Forum/Thread';
            const data = { replies: 3 };
            trackUsage(SHARED, data);
            data.replies = 99;
            navigate('/foro/hilo', 'Forum/Thread', CONFIG, 'initial');
            await settle();

            expect(shared()[0]?.payload).toMatchObject({
                data: { replies: bucketOf(3) },
            });
        });
    });

    describe('events and the visit that is still being answered (core#990)', () => {
        const NAME = 'forum.thread.followed';
        const followed = (): Sent[] => sent.filter((entry) => entry.payload.name === NAME);

        /** Umami's track() whose answer never arrives until the gate opens */
        function slowAnswers(): () => void {
            let open: () => void = () => undefined;
            const gate = new Promise<void>((resolve) => {
                open = resolve;
            });
            const umami = window.umami as unknown as {
                track: (...args: unknown[]) => Promise<void>;
            };
            const track = umami.track.bind(umami);
            umami.track = (...args: unknown[]): Promise<void> => track(...args).then(() => gate);

            return open;
        }

        it('goes out without waiting for the visit to be answered', async () => {
            const open = slowAnswers();
            navigate('/foro', 'Forum/Index', CONFIG, 'initial');
            await settle();

            trackUsage(NAME, { category: 'rol' });
            await settle();

            expect(followed()).toHaveLength(1);
            open();
        });

        it('does not make two events in a row wait for each other', async () => {
            const open = slowAnswers();
            navigate('/foro', 'Forum/Index', CONFIG, 'initial');
            await settle();

            trackUsage(NAME, { category: 'rol' });
            trackUsage(NAME, { category: 'wargames' });
            await settle();

            expect(
                followed().map((entry) => (entry.payload.data as { category: string }).category)
            ).toEqual(['rol', 'wargames']);
            open();
        });

        it('leaves in the same turn once the script has loaded', async () => {
            navigate('/foro', 'Forum/Index', CONFIG, 'initial');
            await settle();
            sent.length = 0;

            trackUsage(NAME, { category: 'rol' });

            expect(followed()).toHaveLength(1);
        });

        it('goes out after the visit once the script finishes loading', async () => {
            navigate('/foro', 'Forum/Index', CONFIG, 'initial');
            trackUsage(NAME, { category: 'rol' });
            expect(sent).toHaveLength(0);
            await settle();

            const names = sent.map((entry) => entry.payload.name ?? entry.type);
            expect(followed()).toHaveLength(1);
            expect(names.indexOf(NAME)).toBeGreaterThan(names.indexOf('core.page.viewed'));
        });
    });
});
