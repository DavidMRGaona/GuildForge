import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { reactive } from 'vue';
import NotificationBell from '../NotificationBell.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import {
    COUNT_TIMEOUT_MS,
    DELIVERED_EVENT,
    HIDDEN_POLL_INTERVAL_MS,
    POLL_INTERVAL_MS,
    resetSiteNotificationsState,
    useSiteNotifications,
} from '@/composables/useSiteNotifications';
import { resetRealtimeConnection, setRealtimeClientFactory } from '@/utils/realtime/connection';
import type {
    RawListener,
    RealtimeChannelHandle,
    RealtimeClient,
    RealtimeConnectionState,
} from '@/utils/realtime/client';
import type { SiteNotificationItem } from '@/types/siteNotifications';

const page = reactive<{ url: string; props: Record<string, unknown> }>({
    url: '/',
    props: { siteNotifications: { unread: 3 } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

function notice(overrides: Partial<SiteNotificationItem> = {}): SiteNotificationItem {
    return {
        id: '0193b2c4-7f1e-7a00-9c3d-5e6f7a8b9c0d',
        title: 'Ana respondió en «La tumba»',
        body: 'Entro en la cripta.',
        icon: 'message-square',
        count: 1,
        unread: true,
        notifiedAt: new Date().toISOString(),
        href: '/avisos/0193b2c4-7f1e-7a00-9c3d-5e6f7a8b9c0d',
        ...overrides,
    };
}

function jsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

let fetchMock: ReturnType<typeof vi.fn>;

function hideTab(): void {
    Object.defineProperty(document, 'visibilityState', {
        configurable: true,
        get: () => 'hidden',
    });
}

function mountBell(): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(NotificationBell, { global: { plugins: [i18n] }, attachTo: document.body });
}

describe('NotificationBell', () => {
    beforeEach(() => {
        resetSiteNotificationsState();
        page.props = { siteNotifications: { unread: 3 } };
        fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        resetSiteNotificationsState();
        resetRealtimeConnection();
        setRealtimeClientFactory(null);
        vi.unstubAllGlobals();
        vi.useRealTimers();
        Reflect.deleteProperty(document, 'visibilityState');
        document.body.innerHTML = '';
    });

    it('shows the unread count of the page and says it to screen readers', () => {
        const wrapper = mountBell();

        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('3');
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-label')).toBe(
            'Avisos, 3 nuevos'
        );
        wrapper.unmount();
    });

    it('counts only what is new since the bell was last opened, never more than unread', async () => {
        page.props = { siteNotifications: { unread: 5, unseen: 2 } };
        const wrapper = mountBell();

        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('2');
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-label')).toBe(
            'Avisos, 2 nuevos'
        );

        page.props = { siteNotifications: { unread: 1, unseen: 4 } };
        await flushPromises();

        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('1');
        wrapper.unmount();
    });

    it('caps the badge at 9+ and hides it with nothing unread', async () => {
        page.props = { siteNotifications: { unread: 12 } };
        const wrapper = mountBell();

        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('9+');

        page.props = { siteNotifications: { unread: 0 } };
        await flushPromises();

        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-label')).toBe(
            'Avisos'
        );
        wrapper.unmount();
    });

    it('opens the latest notices and links each one through the core', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 2, unseen: 0 }))
            .mockResolvedValueOnce(
                jsonResponse({
                    unread: 2,
                    unseen: 0,
                    items: [
                        notice(),
                        notice({ id: 'b', href: '/avisos/b', unread: false, count: 4 }),
                    ],
                })
            );
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        // Seen first, then the list (core#800)
        expect(fetchMock).toHaveBeenNthCalledWith(
            1,
            '/avisos/vistos',
            expect.objectContaining({ method: 'POST' })
        );
        expect(fetchMock).toHaveBeenNthCalledWith(2, '/avisos/recientes', expect.anything());
        const entries = wrapper.findAll('[data-testid="site-notification"]');
        expect(entries).toHaveLength(2);
        expect(entries[0]?.attributes('href')).toBe('/avisos/0193b2c4-7f1e-7a00-9c3d-5e6f7a8b9c0d');
        expect(entries[0]?.text()).toContain('Sin leer:');
        expect(entries[1]?.get('[data-testid="site-notification-count"]').text()).toBe(
            'y 3 avisos más'
        );
        // Looked at: no number, the notices still unread and «Marcar todo como leído» there
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-label')).toBe(
            'Avisos'
        );
        expect(wrapper.find('[data-testid="notification-mark-all-read"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-expanded')).toBe(
            'true'
        );
        wrapper.unmount();
    });

    it('asks for the counters again when the server could not store the look', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ message: 'Error' }, 500))
            .mockResolvedValueOnce(jsonResponse({ unread: 2, unseen: 2 }))
            .mockResolvedValueOnce(jsonResponse({ unread: 2, unseen: 2, items: [notice()] }));
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenNthCalledWith(2, '/avisos/contador', expect.anything());
        expect(wrapper.findAll('[data-testid="site-notification"]')).toHaveLength(1);
        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('2');
        wrapper.unmount();
    });

    it('drops a counter answer that was sent before the bell was opened', async () => {
        vi.useFakeTimers();
        let answerOldCount: (response: Response) => void = () => undefined;
        fetchMock
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        answerOldCount = resolve;
                    })
            )
            .mockResolvedValueOnce(jsonResponse({ unread: 3, unseen: 0 }))
            .mockResolvedValueOnce(jsonResponse({ unread: 3, unseen: 0, items: [notice()] }));
        const wrapper = mountBell();
        // The minute's question is on its way
        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledWith('/avisos/contador', expect.anything());

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);

        // It answers with the number from before the look: dropped
        answerOldCount(jsonResponse({ unread: 3, unseen: 3 }));
        await flushPromises();

        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('counts a notice that arrives after the bell was opened', async () => {
        vi.useFakeTimers();
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 3, unseen: 0 }))
            .mockResolvedValueOnce(jsonResponse({ unread: 3, unseen: 0, items: [notice()] }))
            .mockResolvedValueOnce(jsonResponse({ unread: 4, unseen: 1 }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        await flushPromises();

        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('1');
        expect(wrapper.get('[role="status"]').text()).toBe('Tienes 1 aviso nuevo');
        wrapper.unmount();
    });

    it('keeps two lines of each excerpt and gives the full date on the time', async () => {
        fetchMock.mockImplementation(async () =>
            jsonResponse({
                unread: 1,
                items: [notice({ notifiedAt: '2026-12-19T18:00:00+01:00' })],
            })
        );
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        const excerpt = wrapper.get('[data-testid="site-notification-body"]');
        expect(excerpt.classes()).toContain('line-clamp-2');
        expect(excerpt.classes()).not.toContain('truncate');
        const time = wrapper.get('[data-testid="site-notification"] time');
        expect(time.attributes('datetime')).toBe('2026-12-19T18:00:00+01:00');
        expect(time.attributes('title')).toBe('19/12/2026, 18:00');
        wrapper.unmount();
    });

    it('moves the times on while the list is open', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-11-14T10:00:00Z'));
        fetchMock.mockImplementation(async () =>
            jsonResponse({ unread: 1, items: [notice({ notifiedAt: '2026-11-14T09:59:30Z' })] })
        );
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();
        expect(wrapper.get('[data-testid="site-notification"] time').text()).toBe('ahora');

        await vi.advanceTimersByTimeAsync(2 * 60_000);
        await flushPromises();

        expect(wrapper.get('[data-testid="site-notification"] time').text()).toBe('hace 2 minutos');
        wrapper.unmount();
    });

    it('links to the notice settings from its header', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 0, items: [] }));
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        const settings = wrapper.get('[data-testid="notification-settings"]');
        expect(settings.attributes('href')).toBe('/perfil?tab=mail');
        expect(settings.attributes('aria-label')).toBe('Elegir qué avisos y correos recibes');
        wrapper.unmount();
    });

    it('marks one notice unread again from its menu', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 0, unseen: 0 }))
            .mockResolvedValueOnce(
                jsonResponse({ unread: 0, unseen: 0, items: [notice({ unread: false })] })
            )
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0 }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        await wrapper.get('[data-testid="site-notification-menu"]').trigger('click');
        expect(wrapper.get('[data-testid="site-notification-toggle-read"]').text()).toBe(
            'Marcar como no leído'
        );
        await wrapper.get('[data-testid="site-notification-toggle-read"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith(
            '/avisos/0193b2c4-7f1e-7a00-9c3d-5e6f7a8b9c0d/no-leido',
            expect.objectContaining({ method: 'POST' })
        );
        expect(wrapper.get('[data-testid="site-notification"]').attributes('data-unread')).toBe(
            'true'
        );
        // Unread again but already seen: no number, «Marcar todo como leído» back
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="notification-mark-all-read"]').exists()).toBe(true);
        expect(wrapper.get('[role="status"]').text()).toBe('Aviso marcado como no leído.');
        // The keyboard stays in the bell: back on the «⋯» it came from
        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="site-notification-menu"]').element
        );
        wrapper.unmount();
    });

    it('hides a notice and moves the focus to the one in its place', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 2, unseen: 0 }))
            .mockResolvedValueOnce(
                jsonResponse({
                    unread: 2,
                    unseen: 0,
                    items: [notice(), notice({ id: 'b', href: '/avisos/b', title: 'Segundo' })],
                })
            )
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0 }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        await wrapper.findAll('[data-testid="site-notification-menu"]')[0]?.trigger('click');
        await wrapper.get('[data-testid="site-notification-hide"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith(
            '/avisos/0193b2c4-7f1e-7a00-9c3d-5e6f7a8b9c0d/ocultar',
            expect.objectContaining({ method: 'POST' })
        );
        const entries = wrapper.findAll('[data-testid="site-notification"]');
        expect(entries).toHaveLength(1);
        expect(document.activeElement).toBe(entries[0]?.element);
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        expect(wrapper.get('[role="status"]').text()).toBe('Aviso oculto.');
        wrapper.unmount();
    });

    it('places the «⋯» over the row through a wrapper, never on the menu root itself', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 1, items: [notice()] }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        // Two position classes on one element: the compiled CSS lets `relative` win
        const menuRoot = wrapper.get('[data-testid="site-notification-menu"]').element
            .parentElement;
        expect(menuRoot?.classList.contains('relative')).toBe(true);
        expect(menuRoot?.classList.contains('absolute')).toBe(false);
        expect(menuRoot?.parentElement?.classList.contains('absolute')).toBe(true);
        wrapper.unmount();
    });

    it('closes the menu with Escape and leaves the bell open', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 1, items: [notice()] }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();
        const menu = wrapper.get('[data-testid="site-notification-menu"]');

        await menu.trigger('click');
        await wrapper
            .get('[data-testid="site-notification-hide"]')
            .trigger('keydown', { key: 'Escape' });
        await flushPromises();

        expect(wrapper.find('[data-testid="site-notification-hide"]').exists()).toBe(false);
        expect(menu.attributes('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(menu.element);
        expect(wrapper.get('[data-testid="notification-bell"]').attributes('aria-expanded')).toBe(
            'true'
        );
        wrapper.unmount();
    });

    it('keeps the notice and says so when the server refuses', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0 }))
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0, items: [notice()] }))
            .mockResolvedValueOnce(jsonResponse({ message: 'Error' }, 500));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        await wrapper.get('[data-testid="site-notification-menu"]').trigger('click');
        await wrapper.get('[data-testid="site-notification-hide"]').trigger('click');
        await flushPromises();

        expect(wrapper.findAll('[data-testid="site-notification"]')).toHaveLength(1);
        expect(wrapper.get('[role="status"]').text()).toBe(
            'No se ha podido cambiar el aviso. Inténtalo de nuevo.'
        );
        expect(document.activeElement).toBe(
            wrapper.get('[data-testid="site-notification-menu"]').element
        );
        wrapper.unmount();
    });

    it('says when there is nothing yet', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 0, items: [] }));
        const wrapper = mountBell();

        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('No tienes avisos');
        wrapper.unmount();
    });

    it('closes with Escape and gives the focus back to the bell', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 1, items: [notice()] }));
        const wrapper = mountBell();
        const bell = wrapper.get('[data-testid="notification-bell"]');

        await bell.trigger('click');
        await flushPromises();
        await wrapper
            .get('[data-testid="site-notification"]')
            .trigger('keydown', { key: 'Escape' });
        await flushPromises();

        expect(bell.attributes('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(bell.element);
        wrapper.unmount();
    });

    it('moves between the notices with the arrows', async () => {
        fetchMock.mockImplementation(async () =>
            jsonResponse({ unread: 2, items: [notice(), notice({ id: 'b', href: '/avisos/b' })] })
        );
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();
        const entries = wrapper.findAll('[data-testid="site-notification"]');

        await wrapper
            .get('[data-testid="notification-bell"]')
            .trigger('keydown', { key: 'ArrowDown' });
        expect(document.activeElement).toBe(entries[0]?.element);

        await entries[0]?.trigger('keydown', { key: 'ArrowDown' });
        expect(document.activeElement).toBe(entries[1]?.element);

        await entries[1]?.trigger('keydown', { key: 'ArrowDown' });
        expect(document.activeElement).toBe(entries[0]?.element);
        wrapper.unmount();
    });

    it('marks everything read', async () => {
        fetchMock
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0 }))
            .mockResolvedValueOnce(jsonResponse({ unread: 1, unseen: 0, items: [notice()] }))
            .mockResolvedValueOnce(jsonResponse({ unread: 0, unseen: 0 }));
        const wrapper = mountBell();
        await wrapper.get('[data-testid="notification-bell"]').trigger('click');
        await flushPromises();

        const markAll = wrapper.get('[data-testid="notification-mark-all-read"]');
        // A button with its icon; on narrow screens the icon alone, its name kept for screen readers
        expect(markAll.text()).toBe('Marcar todo como leído');
        expect(markAll.attributes('title')).toBe('Marcar todo como leído');
        expect(markAll.find('svg').attributes('aria-hidden')).toBe('true');
        expect(markAll.get('span').classes()).toEqual(['sr-only', 'sm:not-sr-only']);
        await markAll.trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith(
            '/avisos/leidos',
            expect.objectContaining({ method: 'POST' })
        );
        expect(wrapper.find('[data-testid="notification-badge"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="site-notification"]').attributes('data-unread')).toBe(
            'false'
        );
        expect(wrapper.find('[data-testid="notification-mark-all-read"]').exists()).toBe(false);
        expect(wrapper.get('[role="status"]').text()).toBe('Todos los avisos están leídos.');
        wrapper.unmount();
    });

    it('asks for the counter every minute and announces a rise', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 7, unseen: 5 }));
        const wrapper = mountBell();

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/avisos/contador', expect.anything());
        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('5');
        expect(wrapper.get('[role="status"]').text()).toBe('Tienes 5 avisos nuevos');
        wrapper.unmount();
    });

    it('keeps asking every few minutes while the tab is hidden, for the tab title', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 6 }));
        const wrapper = mountBell();
        hideTab();

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(wrapper.find('[data-testid="notification-badge"]').text()).toBe('6');

        await vi.advanceTimersByTimeAsync(HIDDEN_POLL_INTERVAL_MS - POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });

    it('asks once on return to the tab, however many bells the page has', async () => {
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 4 }));
        const desktop = mountBell();
        const narrow = mountBell();

        document.dispatchEvent(new Event('visibilitychange'));
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        desktop.unmount();
        narrow.unmount();
    });

    it('keeps asking for the other bell when one stops twice', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 4 }));
        const desktop = mountBell();
        const narrow = mountBell();
        const stop = useSiteNotifications().startPolling();
        stop();
        stop();
        desktop.unmount();

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        narrow.unmount();
    });

    it('gives up on a counter question that never answers and asks again later', async () => {
        vi.useFakeTimers();
        fetchMock
            .mockReturnValueOnce(new Promise<Response>(() => undefined))
            .mockImplementation(async () => jsonResponse({ unread: 8, unseen: 8 }));
        const wrapper = mountBell();

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(COUNT_TIMEOUT_MS);
        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS - COUNT_TIMEOUT_MS);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('8');
        wrapper.unmount();
    });

    it('stops asking once unmounted', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(async () => jsonResponse({ unread: 5 }));
        const wrapper = mountBell();
        wrapper.unmount();

        await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 2);

        expect(fetchMock).not.toHaveBeenCalled();
    });

    describe('with real time', () => {
        const CHANNEL = 'core.site-notifications.user-1';
        let granted: Array<() => void>;
        let events: Map<string, RawListener>;
        let stateListeners: Array<(state: RealtimeConnectionState) => void>;
        let subscriptions: string[];

        function fakeClient(): RealtimeClient {
            let current: RealtimeConnectionState = 'connecting';

            return {
                state: () => current,
                onStateChange: (callback): void => {
                    stateListeners.push((state) => {
                        current = state;
                        callback(state);
                    });
                },
                subscribe: (name): RealtimeChannelHandle => {
                    subscriptions.push(name);

                    return {
                        onSubscribed: (callback) => granted.push(callback),
                        onError: () => undefined,
                        listen: (event, callback) => events.set(event, callback),
                        stopListening: (event) => events.delete(event),
                        whisper: () => undefined,
                        listenForWhisper: () => undefined,
                        stopListeningForWhisper: () => undefined,
                    };
                },
                leave: () => undefined,
                reconnect: () => undefined,
                disconnect: () => undefined,
            };
        }

        async function goLive(): Promise<void> {
            await flushPromises();
            stateListeners.forEach((listener) => listener('connected'));
            granted.forEach((grant) => grant());
            await flushPromises();
        }

        beforeEach(() => {
            granted = [];
            events = new Map();
            stateListeners = [];
            subscriptions = [];
            setRealtimeClientFactory(async () => fakeClient());
            page.props = {
                siteNotifications: { unread: 3, channel: CHANNEL },
                realtime: {
                    key: 'example-key',
                    host: 'example.test',
                    port: 443,
                    tls: true,
                    authEndpoint: '/broadcasting/auth',
                },
                auth: { user: { id: 'user-1' } },
            };
        });

        it('asks for the counter as soon as a notice is delivered', async () => {
            fetchMock.mockImplementation(async () => jsonResponse({ unread: 4, unseen: 4 }));
            const wrapper = mountBell();
            await goLive();

            expect(subscriptions).toEqual([CHANNEL]);
            events.get(DELIVERED_EVENT)?.({});
            await flushPromises();

            expect(fetchMock).toHaveBeenCalledWith('/avisos/contador', expect.anything());
            expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('4');
            wrapper.unmount();
        });

        it('hears a delivered notice in a hidden tab too', async () => {
            fetchMock.mockImplementation(async () => jsonResponse({ unread: 4 }));
            const wrapper = mountBell();
            await goLive();
            hideTab();

            events.get(DELIVERED_EVENT)?.({});
            await flushPromises();

            expect(fetchMock).toHaveBeenCalledWith('/avisos/contador', expect.anything());
            expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('4');
            wrapper.unmount();
        });

        it('asks for the counter once when it first turns live', async () => {
            fetchMock.mockImplementation(async () => jsonResponse({ unread: 4, unseen: 2 }));
            const wrapper = mountBell();
            await goLive();

            // A notice may have arrived between drawing the page and subscribing
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(fetchMock).toHaveBeenCalledWith('/avisos/contador', expect.anything());
            expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('2');
            wrapper.unmount();
        });

        it.each([
            ['only through «connecting»', 'connecting'],
            ['through «offline»', 'unavailable'],
        ] as const)(
            'asks again when it is back after a drop %s',
            async (_label, dropState: RealtimeConnectionState) => {
                fetchMock.mockImplementation(async () => jsonResponse({ unread: 3 }));
                const wrapper = mountBell();
                await goLive();
                expect(fetchMock).toHaveBeenCalledTimes(1);

                fetchMock.mockImplementation(async () => jsonResponse({ unread: 6, unseen: 6 }));
                stateListeners.forEach((listener) => listener(dropState));
                await flushPromises();
                expect(fetchMock).toHaveBeenCalledTimes(1);

                await goLive();

                expect(fetchMock).toHaveBeenCalledTimes(2);
                expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('6');
                wrapper.unmount();
            }
        );

        it('catches up in a hidden tab too, for its title', async () => {
            fetchMock.mockImplementation(async () => jsonResponse({ unread: 3 }));
            const wrapper = mountBell();
            await goLive();
            hideTab();

            fetchMock.mockImplementation(async () => jsonResponse({ unread: 5, unseen: 5 }));
            stateListeners.forEach((listener) => listener('connecting'));
            await goLive();

            expect(fetchMock).toHaveBeenCalledTimes(2);
            expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('5');
            wrapper.unmount();
        });

        it('never lets an older counter answer overwrite a newer one', async () => {
            let release: (value: Response) => void = () => undefined;
            fetchMock
                .mockImplementationOnce(async () => jsonResponse({ unread: 3 }))
                .mockReturnValueOnce(
                    new Promise<Response>((resolve) => {
                        release = resolve;
                    })
                )
                .mockImplementation(async () => jsonResponse({ unread: 5, unseen: 5 }));
            const wrapper = mountBell();
            await goLive();

            events.get(DELIVERED_EVENT)?.({});
            // Notices delivered while the first question is on its way ask once more after it
            events.get(DELIVERED_EVENT)?.({});
            events.get(DELIVERED_EVENT)?.({});
            await flushPromises();
            expect(fetchMock).toHaveBeenCalledTimes(2);

            release(jsonResponse({ unread: 4, unseen: 4 }));
            await flushPromises();

            expect(fetchMock).toHaveBeenCalledTimes(3);
            expect(wrapper.get('[data-testid="notification-badge"]').text()).toBe('5');
            wrapper.unmount();
        });

        it('skips the minute question while live and asks again once it is not', async () => {
            vi.useFakeTimers();
            fetchMock.mockImplementation(async () => jsonResponse({ unread: 3 }));
            const wrapper = mountBell();
            await goLive();
            // Turning live asks once; then the timer rests
            expect(fetchMock).toHaveBeenCalledTimes(1);

            await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3);
            expect(fetchMock).toHaveBeenCalledTimes(1);

            stateListeners.forEach((listener) => listener('unavailable'));
            await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS);
            expect(fetchMock).toHaveBeenCalledTimes(2);
            wrapper.unmount();
        });

        it('subscribes once for the two bells of the page', async () => {
            const desktop = mountBell();
            const narrow = mountBell();
            await goLive();

            expect(subscriptions).toEqual([CHANNEL]);
            desktop.unmount();
            narrow.unmount();
        });
    });
});
