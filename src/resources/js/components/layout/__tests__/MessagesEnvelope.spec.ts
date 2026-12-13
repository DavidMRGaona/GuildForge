import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { reactive } from 'vue';
import MessagesEnvelope from '../MessagesEnvelope.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import {
    MESSAGES_HIDDEN_POLL_INTERVAL_MS,
    MESSAGES_POLL_INTERVAL_MS,
    resetMessagesCounterState,
} from '@/composables/useMessagesCounter';

const page = reactive<{ url: string; props: Record<string, unknown> }>({
    url: '/',
    props: { messaging: { unread: 3 } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

let fetchMock: ReturnType<typeof vi.fn>;

function jsonResponse(body: unknown): Response {
    return new Response(JSON.stringify(body), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

function mountEnvelope(): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(MessagesEnvelope, { global: { plugins: [i18n] }, attachTo: document.body });
}

describe('MessagesEnvelope', () => {
    beforeEach(() => {
        resetMessagesCounterState();
        page.props = { messaging: { unread: 3 } };
        fetchMock = vi.fn().mockResolvedValue(jsonResponse({ unread: 5 }));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        resetMessagesCounterState();
        vi.unstubAllGlobals();
        vi.useRealTimers();
        Reflect.deleteProperty(document, 'visibilityState');
        document.body.innerHTML = '';
    });

    it('links to the messages with the unread count in its name', () => {
        const wrapper = mountEnvelope();
        const link = wrapper.get('[data-testid="messages-envelope"]');

        expect(link.attributes('href')).toBe('/mensajes');
        expect(link.attributes('aria-label')).toBe('Mensajes sin leer: 3');
        expect(wrapper.get('[data-testid="messages-envelope-badge"]').text()).toBe('3');
        wrapper.unmount();
    });

    it('caps the badge at 9+ and hides it with nothing unread', async () => {
        page.props = { messaging: { unread: 12 } };
        const wrapper = mountEnvelope();

        expect(wrapper.get('[data-testid="messages-envelope-badge"]').text()).toBe('9+');

        page.props = { messaging: { unread: 0 } };
        await flushPromises();

        expect(wrapper.find('[data-testid="messages-envelope-badge"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="messages-envelope"]').attributes('aria-label')).toBe(
            'Mensajes'
        );
        wrapper.unmount();
    });

    it('is not drawn, and never asks, while the prop is null', async () => {
        vi.useFakeTimers();
        page.props = { messaging: null };
        const wrapper = mountEnvelope();

        expect(wrapper.find('[data-testid="messages-envelope"]').exists()).toBe(false);

        await vi.advanceTimersByTimeAsync(MESSAGES_POLL_INTERVAL_MS * 2);
        expect(fetchMock).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('asks every minute and announces a rise to screen readers', async () => {
        vi.useFakeTimers();
        const wrapper = mountEnvelope();

        await vi.advanceTimersByTimeAsync(MESSAGES_POLL_INTERVAL_MS);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/mensajes/contador', expect.anything());
        expect(wrapper.get('[data-testid="messages-envelope-badge"]').text()).toBe('5');
        expect(wrapper.get('[role="status"]').text()).toBe('Tienes 5 conversaciones sin leer');
        wrapper.unmount();
    });

    it('asks only every few minutes while the tab is hidden', async () => {
        vi.useFakeTimers();
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'hidden',
        });
        const wrapper = mountEnvelope();

        await vi.advanceTimersByTimeAsync(MESSAGES_POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(MESSAGES_POLL_INTERVAL_MS * 3);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(MESSAGES_HIDDEN_POLL_INTERVAL_MS);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        wrapper.unmount();
    });
});
