import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, reactive } from 'vue';
import { resetMessagesCounterState, useMessagesCounter } from '@/composables/useMessagesCounter';
import type { MaybeRefOrGetter } from 'vue';
import type { RealtimeListener, UseRealtimeChannelReturn } from '@/composables/useRealtimeChannel';
import type { useRealtimeChannel as useRealtimeChannelType } from '@/composables/useRealtimeChannel';

const page = reactive<{ props: Record<string, unknown> }>({
    props: { messaging: { unread: 1, channel: 'core.messages.u1' } },
});

vi.mock('@inertiajs/vue3', () => ({
    usePage: (): typeof page => page,
}));

// A stand-in for the real-time channel (core#907)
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

function jsonResponse(body: unknown): Response {
    return new Response(JSON.stringify(body), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
    });
}

describe('useMessagesCounter', () => {
    let fetchMock: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        resetMessagesCounterState();
        fetchMock = vi.fn().mockResolvedValue(jsonResponse({ unread: 3 }));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        resetMessagesCounterState();
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('asks for the counter when the inbox channel says something changed (core#907)', async () => {
        const scope = effectScope();
        const counter = scope.run(() => useMessagesCounter());
        const stop = counter?.startPolling();
        await nextTick();

        expect(realtime.channel).toBe('core.messages.u1');
        realtime.listeners['inbox.changed']?.({});
        await vi.waitFor(() => expect(counter?.unread.value).toBe(3));
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/mensajes/contador');

        stop?.();
        scope.stop();
    });

    it('asks again after a reconnection that only went through «connecting»', async () => {
        const scope = effectScope();
        const counter = scope.run(() => useMessagesCounter());
        const stop = counter?.startPolling();
        for (const next of ['live', 'connecting', 'live']) {
            if (realtime.status) {
                realtime.status.value = next;
            }
            await nextTick();
            await vi.waitFor(() => expect(fetchMock.mock.calls.length).toBeGreaterThan(0));
        }

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        stop?.();
        scope.stop();
    });

    it('never lets an older answer overwrite a newer one', async () => {
        let release: (value: Response) => void = () => undefined;
        fetchMock.mockReset();
        fetchMock
            .mockReturnValueOnce(
                new Promise<Response>((resolve) => {
                    release = resolve;
                })
            )
            .mockResolvedValueOnce(jsonResponse({ unread: 5 }));
        const scope = effectScope();
        const counter = scope.run(() => useMessagesCounter());
        const stop = counter?.startPolling();
        await nextTick();

        realtime.listeners['inbox.changed']?.({});
        // A second signal while the first is on its way asks once more after it
        realtime.listeners['inbox.changed']?.({});
        realtime.listeners['inbox.changed']?.({});
        release(jsonResponse({ unread: 2 }));

        await vi.waitFor(() => expect(counter?.unread.value).toBe(5));
        expect(fetchMock).toHaveBeenCalledTimes(2);
        stop?.();
        scope.stop();
    });

    it('rests the minute timer while real time is live', async () => {
        vi.useFakeTimers();
        const scope = effectScope();
        const counter = scope.run(() => useMessagesCounter());
        const stop = counter?.startPolling();

        if (realtime.status) {
            realtime.status.value = 'live';
        }
        await nextTick();
        // Turning live asks once (something may have changed before it listened); then it rests
        await vi.advanceTimersByTimeAsync(180_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        if (realtime.status) {
            realtime.status.value = 'off';
        }
        await nextTick();
        await vi.advanceTimersByTimeAsync(60_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        stop?.();
        scope.stop();
    });
});
