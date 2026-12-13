import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { reactive } from 'vue';
import ConversationThread from '../ConversationThread.vue';
import en from '@/locales/en';
import es from '@/locales/es';
import { resetMessagesCounterState } from '@/composables/useMessagesCounter';
import type { ConversationHandle, MessageEntry, ThreadHandle } from '@/types/messaging';
import type { MaybeRefOrGetter } from 'vue';
import type { RealtimeListener, UseRealtimeChannelReturn } from '@/composables/useRealtimeChannel';
import type { useRealtimeChannel as useRealtimeChannelType } from '@/composables/useRealtimeChannel';

const page = reactive<{ url: string; props: Record<string, unknown> }>({
    url: '/mensajes/c1',
    props: { messaging: { unread: 0 } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

// A stand-in for the real-time channel (core#907): the test says what arrives and how it stands
const realtime = vi.hoisted(() => ({
    channel: null as string | null,
    listeners: {} as Readonly<Record<string, RealtimeListener>>,
    status: null as { value: string } | null,
}));

vi.mock(
    '@/composables/useRealtimeChannel',
    async (): Promise<{
        useRealtimeChannel: typeof useRealtimeChannelType;
    }> => {
        const { computed, ref, toValue, watchEffect } = await import('vue');

        return {
            useRealtimeChannel: (
                channel: MaybeRefOrGetter<string | null | undefined>,
                listeners: Readonly<Record<string, RealtimeListener>> = {}
            ): UseRealtimeChannelReturn => {
                const status = ref('off');
                realtime.status = status;
                realtime.listeners = { ...listeners };
                watchEffect(() => {
                    realtime.channel = toValue(channel) ?? null;
                });

                return {
                    status: status as UseRealtimeChannelReturn['status'],
                    live: computed(() => status.value === 'live'),
                    whisper: (): boolean => false,
                    onWhisper: (): (() => void) => (): void => undefined,
                };
            },
        };
    }
);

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

function contextHandle(overrides: Partial<ConversationHandle> = {}): ConversationHandle {
    return {
        conversationId: null,
        contextType: 'game-tables.campaign-request',
        contextId: 'r1',
        signature: 'La dirección de la campaña',
        canWrite: true,
        refusal: null,
        maxLength: 500,
        remaining: 2,
        unread: 0,
        ...overrides,
    };
}

function mountThread(props: { handle: ThreadHandle | ConversationHandle }): VueWrapper {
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

    describe('reporting a message (core#906)', () => {
        beforeEach(() => {
            HTMLDialogElement.prototype.showModal = vi.fn();
            HTMLDialogElement.prototype.close = vi.fn();
        });

        it('offers «Denunciar» only where the server allows it', async () => {
            const wrapper = mountThread({
                handle: handle({
                    entries: [
                        entry({ canReport: true }),
                        entry({ id: 'e2', number: 2, canReport: false }),
                        entry({ id: 'e3', number: 3, mine: true, author: null, canDelete: true }),
                    ],
                    lastNumber: 3,
                }),
            });

            const menus = wrapper.findAll('[data-testid="thread-message-menu"]');
            expect(menus).toHaveLength(2);
            await menus[0]?.trigger('click');
            expect(wrapper.find('[data-testid="thread-message-menu-report"]').exists()).toBe(true);
            expect(wrapper.find('[data-testid="thread-message-menu-delete"]').exists()).toBe(false);
        });

        it('sends the reason and the note, then stops offering it', async () => {
            fetchMock.mockResolvedValueOnce(jsonResponse({ reported: true }, 201));
            const wrapper = mountThread({
                handle: handle({ entries: [entry({ canReport: true })] }),
            });

            await wrapper.find('[data-testid="thread-message-menu"]').trigger('click');
            await wrapper.find('[data-testid="thread-message-menu-report"]').trigger('click');
            await flushPromises();

            const submit = document.querySelector<HTMLButtonElement>(
                '[data-testid="report-submit"]'
            );
            expect(submit?.disabled).toBe(true);
            document
                .querySelector<HTMLInputElement>('[data-testid="report-reason-harassment"]')
                ?.click();
            const note = document.querySelector<HTMLTextAreaElement>('[data-testid="report-note"]');
            if (note) {
                note.value = '  Insulta  ';
                note.dispatchEvent(new Event('input'));
            }
            await flushPromises();
            expect(submit?.disabled).toBe(false);
            document
                .querySelector('[data-testid="report-dialog"] form')
                ?.dispatchEvent(new Event('submit'));
            await flushPromises();

            const [url, init] = postCalls()[0] ?? [];
            expect(url).toBe('/mensajes/entradas/e1/denuncias');
            expect(JSON.parse(String((init as RequestInit).body))).toEqual({
                reason: 'harassment',
                note: 'Insulta',
            });
            expect(wrapper.find('[data-testid="thread-message-menu"]').exists()).toBe(false);
            expect(wrapper.text()).toContain('Denuncia enviada');
        });

        it('shows the server’s refusal in the dialog', async () => {
            fetchMock.mockResolvedValueOnce(
                jsonResponse(
                    { message: 'x', errors: { reason: ['Ya has denunciado este mensaje.'] } },
                    422
                )
            );
            const wrapper = mountThread({
                handle: handle({ entries: [entry({ canReport: true })] }),
            });

            await wrapper.find('[data-testid="thread-message-menu"]').trigger('click');
            await wrapper.find('[data-testid="thread-message-menu-report"]').trigger('click');
            await flushPromises();
            document.querySelector<HTMLInputElement>('[data-testid="report-reason-spam"]')?.click();
            await flushPromises();
            document
                .querySelector('[data-testid="report-dialog"] form')
                ?.dispatchEvent(new Event('submit'));
            await flushPromises();

            expect(
                document.querySelector('[data-testid="report-dialog"] [role="alert"]')?.textContent
            ).toContain('Ya has denunciado este mensaje.');
        });

        it('tells only the author why their message was hidden', () => {
            const wrapper = mountThread({
                handle: handle({
                    entries: [
                        entry({
                            state: 'hidden',
                            lines: [],
                            mine: true,
                            author: null,
                            hiddenReason: 'Publicidad',
                        }),
                        entry({ id: 'e2', number: 2, state: 'hidden', lines: [] }),
                    ],
                    lastNumber: 2,
                }),
            });

            const reasons = wrapper.findAll('[data-testid="thread-hidden-reason"]');
            expect(reasons).toHaveLength(1);
            expect(reasons[0]?.text()).toBe('Motivo: Publicidad');
        });
    });

    describe('what others write arrives by itself (core#907)', () => {
        afterEach(() => {
            vi.useRealTimers();
        });

        it('follows the conversation’s channel and asks for an entry it hears of', async () => {
            const wrapper = mountThread({
                handle: handle({ channel: 'core.conversations.c1' }),
            });
            expect(realtime.channel).toBe('core.conversations.c1');
            fetchMock.mockResolvedValueOnce(
                jsonResponse({
                    entries: [
                        entry({
                            id: 'e2',
                            number: 2,
                            lines: [[{ text: 'A las cinco', href: null }]],
                        }),
                    ],
                    hasOlder: false,
                    lastNumber: 2,
                })
            );

            realtime.listeners['entry.created']?.({ number: 2 });
            await flushPromises();

            expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/c1/entradas?despues=1');
            expect(wrapper.text()).toContain('A las cinco');
            // An entry already shown is not asked for again
            realtime.listeners['entry.created']?.({ number: 2 });
            await flushPromises();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            wrapper.unmount();
        });

        it('puts a deleted or hidden entry in place when its change is heard', async () => {
            const wrapper = mountThread({ handle: handle({ channel: 'core.conversations.c1' }) });
            fetchMock.mockResolvedValueOnce(
                jsonResponse({
                    entries: [entry({ state: 'hidden', lines: [] })],
                    hasOlder: false,
                    lastNumber: 1,
                })
            );

            realtime.listeners['entry.changed']?.({ number: 1 });
            await flushPromises();

            expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/c1/entradas?despues=0');
            expect(wrapper.find('[data-testid="thread-hidden"]').exists()).toBe(true);
            expect(wrapper.text()).not.toContain('¿Jugamos el sábado?');
            wrapper.unmount();
        });

        it('ignores what is not a number', async () => {
            const wrapper = mountThread({ handle: handle({ channel: 'core.conversations.c1' }) });

            realtime.listeners['entry.created']?.({ number: 'dos' });
            realtime.listeners['entry.changed']?.({});
            await flushPromises();

            expect(fetchMock).not.toHaveBeenCalled();
            wrapper.unmount();
        });

        it('asks every 15 seconds without real time and stops while it is live', async () => {
            vi.useFakeTimers();
            fetchMock.mockResolvedValue(
                jsonResponse({ entries: [], hasOlder: false, lastNumber: 1 })
            );
            const wrapper = mountThread({ handle: handle() });

            await vi.advanceTimersByTimeAsync(15_000);
            expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
                '/mensajes/c1/entradas?despues=1',
            ]);

            if (realtime.status) {
                realtime.status.value = 'live';
            }
            // Turning live catches up once; then the timer rests
            await vi.advanceTimersByTimeAsync(45_000);
            expect(fetchMock).toHaveBeenCalledTimes(2);
            wrapper.unmount();
        });

        it('catches up each time it turns live: the first time and after any drop', async () => {
            fetchMock.mockResolvedValue(
                jsonResponse({ entries: [], hasOlder: false, lastNumber: 1 })
            );
            const wrapper = mountThread({ handle: handle({ channel: 'core.conversations.c1' }) });
            const status = realtime.status;
            for (const next of ['connecting', 'live', 'connecting', 'live', 'offline', 'live']) {
                if (status) {
                    status.value = next;
                }
                await flushPromises();
            }

            // Written before the channel listened, or while a reconnection went through
            // «connecting» (as Pusher does) or «offline»
            expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
                '/mensajes/c1/entradas?despues=1',
                '/mensajes/c1/entradas?despues=1',
                '/mensajes/c1/entradas?despues=1',
            ]);
            wrapper.unmount();
        });

        it('never applies what waited for one conversation to the next one', async () => {
            let release: (value: Response) => void = () => undefined;
            fetchMock.mockReturnValueOnce(
                new Promise<Response>((resolve) => {
                    release = resolve;
                })
            );
            fetchMock.mockResolvedValue(
                jsonResponse({ entries: [], hasOlder: false, lastNumber: 1 })
            );
            const wrapper = mountThread({ handle: handle({ channel: 'core.conversations.c1' }) });

            realtime.listeners['entry.created']?.({ number: 5 });
            // While that request is on its way, another signal waits for it
            realtime.listeners['entry.created']?.({ number: 6 });
            await wrapper.setProps({
                handle: handle({ conversationId: 'c2', channel: 'core.conversations.c2' }),
            });
            release(jsonResponse({ entries: [], hasOlder: false, lastNumber: 6 }));
            await flushPromises();

            expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
                '/mensajes/c1/entradas?despues=1',
            ]);
            wrapper.unmount();
        });

        it('waits for a module’s first page before catching up', async () => {
            let release: (value: Response) => void = () => undefined;
            fetchMock.mockReturnValueOnce(
                new Promise<Response>((resolve) => {
                    release = resolve;
                })
            );
            const wrapper = mountThread({
                handle: contextHandle({ conversationId: 'c9', channel: 'core.conversations.c9' }),
            });
            if (realtime.status) {
                realtime.status.value = 'live';
            }
            await flushPromises();
            release(jsonResponse({ entries: [entry()], hasOlder: false, lastNumber: 1 }));
            await flushPromises();

            expect(fetchMock.mock.calls.map(([url]) => url)).toEqual(['/mensajes/c9/entradas']);
            expect(wrapper.text()).toContain('¿Jugamos el sábado?');
            wrapper.unmount();
        });

        it('listens to a module’s conversation once its first message opened it', async () => {
            const wrapper = mountThread({ handle: contextHandle() });
            expect(realtime.channel).toBeNull();
            fetchMock.mockResolvedValueOnce(
                jsonResponse(
                    {
                        conversationId: 'c7',
                        channel: 'core.conversations.c7',
                        entry: entry({ id: 'e7', mine: true, author: null }),
                        entries: [],
                    },
                    201
                )
            );

            await wrapper.find('textarea').setValue('Hola');
            await wrapper.find('form').trigger('submit');
            await flushPromises();

            expect(realtime.channel).toBe('core.conversations.c7');
            wrapper.unmount();
        });
    });

    describe('embedded in a module page (core#905)', () => {
        it('loads the entries of an existing conversation and shows who the viewer writes as', async () => {
            fetchMock.mockResolvedValueOnce(
                jsonResponse({ entries: [entry()], hasOlder: false, lastNumber: 1 })
            );
            const wrapper = mountThread({ handle: contextHandle({ conversationId: 'c9' }) });
            await flushPromises();

            expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/c9/entradas');
            expect(wrapper.text()).toContain('¿Jugamos el sábado?');
            expect(wrapper.find('[data-testid="thread-signs-as"]').text()).toContain(
                'Escribes como La dirección de la campaña'
            );
            expect(wrapper.find('[data-testid="thread-signs-as"]').text()).toContain(
                'Quedan 2 mensajes'
            );
            wrapper.unmount();
        });

        it('opens the conversation with the first message through the context route', async () => {
            const wrapper = mountThread({ handle: contextHandle() });
            await flushPromises();
            expect(fetchMock).not.toHaveBeenCalled();
            expect(wrapper.find('[data-testid="thread-empty"]').exists()).toBe(true);

            fetchMock.mockResolvedValueOnce(
                jsonResponse(
                    { conversationId: 'c9', entry: entry({ id: 'e2', mine: true }), entries: [] },
                    201
                )
            );
            await wrapper.find('textarea').setValue('Hola');
            await wrapper.find('form').trigger('submit');
            await flushPromises();

            expect(postCalls()[0]?.[0]).toBe('/mensajes/contexto/game-tables.campaign-request/r1');
            expect(wrapper.find('[data-testid="thread-signs-as"]').text()).toContain(
                'Queda 1 mensaje'
            );

            // The next one goes to the conversation it opened
            fetchMock.mockResolvedValueOnce(
                jsonResponse(
                    { entry: entry({ id: 'e3', number: 2, mine: true }), entries: [] },
                    201
                )
            );
            await wrapper.find('textarea').setValue('Otra');
            await wrapper.find('form').trigger('submit');
            await flushPromises();
            expect(postCalls()[1]?.[0]).toBe('/mensajes/c9');
            // The limit is reached: no composer any more
            expect(wrapper.find('textarea').exists()).toBe(false);
            wrapper.unmount();
        });

        it('says when the entries could not be loaded', async () => {
            fetchMock.mockResolvedValueOnce(jsonResponse({}, 500));
            const wrapper = mountThread({ handle: contextHandle({ conversationId: 'c9' }) });
            await flushPromises();

            expect(wrapper.find('[data-testid="thread-load-failed"]').exists()).toBe(true);
            wrapper.unmount();
        });

        it('shows a party signature, «Tú (como …)» and who of the party wrote', () => {
            const wrapper = mountThread({
                handle: handle({
                    entries: [
                        entry({
                            id: 'e1',
                            author: {
                                ...ANA,
                                name: 'La dirección',
                                handle: null,
                                profileUrl: null,
                            },
                            party: 'La dirección',
                            writtenBy: ANA,
                        }),
                        entry({ id: 'e2', number: 2, mine: true, party: 'La dirección' }),
                    ],
                }),
            });

            const signatures = wrapper.findAll('[data-testid="thread-signature"]');
            expect(signatures[0]?.text()).toBe('La dirección');
            expect(wrapper.find('[data-testid="thread-written-by"]').text()).toBe(
                'Escrito por Ana'
            );
            expect(signatures[1]?.text()).toBe('Tú (como La dirección)');
            wrapper.unmount();
        });
    });
});
