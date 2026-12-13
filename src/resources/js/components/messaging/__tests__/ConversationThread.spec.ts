import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { reactive } from 'vue';
import ConversationThread from '../ConversationThread.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import { resetMessagesCounterState } from '@/composables/useMessagesCounter';
import type { MessageEntry, ThreadHandle } from '@/types/messaging';

const page = reactive<{ url: string; props: Record<string, unknown> }>({
    url: '/mensajes/c1',
    props: { messaging: { unread: 0 } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

const ANA = {
    name: 'Ana',
    avatarUrl: null,
    handle: 'ana',
    profileUrl: '/miembros/ana',
    erased: false,
};

function entry(overrides: Partial<MessageEntry> = {}): MessageEntry {
    return {
        id: 'e1',
        number: 1,
        kind: 'message',
        state: 'shown',
        mine: false,
        author: ANA,
        subject: null,
        lines: [[{ text: '¿Jugamos el sábado?', href: null }]],
        createdAt: new Date().toISOString(),
        canDelete: false,
        ...overrides,
    };
}

function handle(overrides: Partial<ThreadHandle> = {}): ThreadHandle {
    return {
        conversationId: 'c1',
        entries: [entry()],
        hasOlder: false,
        lastNumber: 1,
        canWrite: true,
        refusal: null,
        maxLength: 4000,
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

function mountThread(props: { handle: ThreadHandle }): VueWrapper {
    const i18n = createI18n({ legacy: false, locale: 'es', messages: { es, en } });

    return mount(ConversationThread, {
        props,
        global: { plugins: [i18n] },
        attachTo: document.body,
    });
}

function postCalls(): unknown[][] {
    return fetchMock.mock.calls.filter(
        ([, init]) => (init as RequestInit | undefined)?.method === 'POST'
    );
}

describe('ConversationThread', () => {
    beforeEach(() => {
        resetMessagesCounterState();
        fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('signs one’s own messages «Tú» and others’ with their public name', () => {
        const wrapper = mountThread({
            handle: handle({
                entries: [entry(), entry({ id: 'e2', number: 2, mine: true, author: null })],
                lastNumber: 2,
            }),
        });

        const signatures = wrapper.findAll('[data-testid="thread-signature"]');
        expect(signatures[0]?.text()).toBe('Ana');
        expect(signatures[0]?.attributes('href')).toBe('/miembros/ana');
        expect(signatures[1]?.text()).toBe('Tú');
        wrapper.unmount();
    });

    it('shows «Mensaje borrado» instead of a deleted message', () => {
        const wrapper = mountThread({
            handle: handle({ entries: [entry({ state: 'deleted', lines: [] })] }),
        });

        expect(wrapper.get('[data-testid="thread-deleted"]').text()).toBe('Mensaje borrado');
        wrapper.unmount();
    });

    it('shows the refusal instead of the composer when the person cannot write', () => {
        const wrapper = mountThread({
            handle: handle({ canWrite: false, refusal: 'Esta conversación está cerrada.' }),
        });

        expect(wrapper.find('[data-testid="message-composer"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="thread-refusal"]').text()).toBe(
            'Esta conversación está cerrada.'
        );
        wrapper.unmount();
    });

    it('sends with Ctrl+Enter, not with Enter, and adds the message', async () => {
        fetchMock.mockResolvedValue(
            jsonResponse(
                {
                    entry: entry({
                        id: 'e2',
                        number: 2,
                        mine: true,
                        author: null,
                        lines: [[{ text: 'Sí, a las cinco', href: null }]],
                    }),
                },
                201
            )
        );
        const wrapper = mountThread({ handle: handle() });
        const field = wrapper.get('[data-testid="message-composer-body"]');

        await field.setValue('Sí, a las cinco');
        await field.trigger('keydown', { key: 'Enter' });
        await flushPromises();
        expect(postCalls()).toHaveLength(0);

        await field.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flushPromises();

        const posts = postCalls();
        expect(posts).toHaveLength(1);
        expect(posts[0]?.[0]).toBe('/mensajes/c1');
        expect(JSON.parse(String((posts[0]?.[1] as RequestInit).body))).toEqual({
            body: 'Sí, a las cinco',
            despues: 1,
        });
        expect(wrapper.findAll('[data-testid="thread-message"]')).toHaveLength(2);
        expect((field.element as HTMLTextAreaElement).value).toBe('');
        wrapper.unmount();
    });

    it('shows what others wrote meanwhile, sent back with the reply, in order', async () => {
        fetchMock.mockResolvedValue(
            jsonResponse(
                {
                    entry: entry({
                        id: 'e3',
                        number: 3,
                        mine: true,
                        author: null,
                        lines: [[{ text: 'Respuesta', href: null }]],
                    }),
                    entries: [
                        entry({
                            id: 'e2',
                            number: 2,
                            lines: [[{ text: 'Mientras tanto', href: null }]],
                        }),
                        entry({
                            id: 'e3',
                            number: 3,
                            mine: true,
                            author: null,
                            lines: [[{ text: 'Respuesta', href: null }]],
                        }),
                    ],
                },
                201
            )
        );
        const wrapper = mountThread({ handle: handle() });
        const field = wrapper.get('[data-testid="message-composer-body"]');

        await field.setValue('Respuesta');
        await field.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flushPromises();

        const messages = wrapper.findAll('[data-testid="thread-message"]');
        expect(messages).toHaveLength(3);
        expect(messages[1]?.text()).toContain('Mientras tanto');
        expect(messages[2]?.text()).toContain('Respuesta');
        wrapper.unmount();
    });

    it('sends nothing while the text is empty or only blanks', async () => {
        const wrapper = mountThread({ handle: handle() });
        const field = wrapper.get('[data-testid="message-composer-body"]');

        await field.setValue('   \n ');
        await field.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await wrapper.get('[data-testid="message-composer"]').trigger('submit');
        await flushPromises();

        expect(postCalls()).toHaveLength(0);
        expect(
            wrapper.get('[data-testid="message-composer-send"]').attributes('disabled')
        ).toBeDefined();
        wrapper.unmount();
    });

    it('counts code points against the limit', async () => {
        const wrapper = mountThread({ handle: handle({ maxLength: 3 }) });
        const field = wrapper.get('[data-testid="message-composer-body"]');

        await field.setValue('🎲🎲🎲');
        expect(wrapper.get('[data-testid="message-composer-counter"]').text()).toBe(
            '3 de 3 caracteres'
        );
        expect(
            wrapper.get('[data-testid="message-composer-send"]').attributes('disabled')
        ).toBeUndefined();

        await field.setValue('🎲🎲🎲🎲');
        expect(
            wrapper.get('[data-testid="message-composer-send"]').attributes('disabled')
        ).toBeDefined();
        wrapper.unmount();
    });

    it('shows the server’s error under the field, and a notice when going too fast', async () => {
        fetchMock.mockResolvedValueOnce(
            jsonResponse({ message: 'x', errors: { body: ['Escribe un mensaje.'] } }, 422)
        );
        const wrapper = mountThread({ handle: handle() });
        const field = wrapper.get('[data-testid="message-composer-body"]');

        await field.setValue('Hola');
        await field.trigger('keydown', { key: 'Enter', metaKey: true });
        await flushPromises();
        expect(wrapper.get('[data-testid="message-composer-error"]').text()).toBe(
            'Escribe un mensaje.'
        );

        fetchMock.mockResolvedValueOnce(jsonResponse({ message: 'Too Many Attempts.' }, 429));
        await field.trigger('keydown', { key: 'Enter', metaKey: true });
        await flushPromises();
        expect(wrapper.get('[data-testid="message-composer-error"]').text()).toBe(
            'Vas demasiado rápido. Espera un momento.'
        );
        expect((field.element as HTMLTextAreaElement).value).toBe('Hola');
        wrapper.unmount();
    });

    it('loads earlier messages before the first one shown', async () => {
        fetchMock.mockResolvedValue(
            jsonResponse({
                entries: [entry({ id: 'e0', number: 1 })],
                hasOlder: false,
                lastNumber: 2,
            })
        );
        const wrapper = mountThread({
            handle: handle({
                entries: [entry({ id: 'e2', number: 2 })],
                hasOlder: true,
                lastNumber: 2,
            }),
        });

        await wrapper.get('[data-testid="thread-older"]').trigger('click');
        await flushPromises();

        expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/c1/entradas?antes=2');
        expect(wrapper.findAll('[data-testid="thread-message"]')).toHaveLength(2);
        expect(wrapper.find('[data-testid="thread-older"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('writes the notes of people joining and leaving', () => {
        const wrapper = mountThread({
            handle: handle({
                entries: [
                    entry({ id: 'n1', kind: 'added', author: null, subject: ANA, lines: [] }),
                    entry({
                        id: 'n2',
                        number: 2,
                        kind: 'left',
                        author: null,
                        subject: { ...ANA, name: 'Una cuenta eliminada', erased: true },
                        lines: [],
                    }),
                ],
            }),
        });

        const notes = wrapper.findAll('[data-testid="thread-note"]');
        expect(notes[0]?.text()).toContain('Ana se ha unido a la conversación');
        expect(notes[1]?.text()).toContain('Una cuenta eliminada ha salido de la conversación');
        wrapper.unmount();
    });
});
